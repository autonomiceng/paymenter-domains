<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Publication;

use App\Models\Server;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{
    CatalogueFreshness, Command, Edit, FactsObserved, FeedObserved, Intent, OfferState, Pricing, Projection, Revision,
    StaffCommands,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Storefront\StorefrontCatalogueCache;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CurrentCost, PriceWriter};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;

/** One offer group's write inside the caller's transaction: locks, revision check, mutation, native publication and audit. */
final class OfferPublication
{
    public const ACCOUNT_OFF='Seller account off.';
    public const GROUP_CHANGED='Seller offer group changed; retry.';
    public const OFFER_GONE='Offer disappeared.';
    private readonly PriceWriter $prices;
    /** What the batch's own locks and settings keep the same for every TLD it writes. One publication serves one transaction. */
    private array $once = [];
    /** Each TLD's policy, offer rows and cost rows, as the batch locked them, for that TLD's first write only. */
    private array $locked = [];

    public function __construct(private readonly Projection $projection, private readonly Clock $clock,
        private readonly \Closure $authorize, private readonly \Closure $ready, private readonly ?int $actorId, private readonly ?\Closure $current)
    { $this->prices = new PriceWriter; }

    private function once(string $key, \Closure $read): mixed
    { return array_key_exists($key, $this->once) ? $this->once[$key] : $this->once[$key] = $read(); }

    /** Lock the policy, offer rows and cost rows of every TLD a batch may write, in that order. Nothing writes them before each
     * TLD's first write, so that write starts from these rows. A second write of a TLD, or one that creates its offer, reads its own. */
    public function lock(array $names): void
    {
        $policies = DB::table('domains_sales_policies')->whereIn('tld', $names)->orderBy('tld')->lockForUpdate()->get()->keyBy('tld');
        $offers = self::offers()->whereIn('tld', $names)->orderBy('id')->lockForUpdate()->get()->groupBy('tld');
        $prices = OfferState::query('domains_prices')->whereIn('tld', $names)->orderBy('id')->lockForUpdate()->get()->groupBy('tld');
        foreach ($names as $name) { $this->locked[$name] = [$policies[$name] ?? null, $offers[$name] ?? collect(), $prices[$name] ?? collect()]; }
    }

    private static function offers(): Builder
    { return Tld::select('*')->selectRaw('CAST(catalogue_retained_annual_retail AS CHAR) AS catalogue_retained_annual_retail'); }

    public function write(Command $command, Revision $expectedRevision, array $seeds, ?array $native, bool $reviewed = false): Revision
    {
        $binding = $command->binding(); $name = $command->tld();
        $seller = $command instanceof Edit && $command->publishesSeller();
        $locked = $this->locked[$name] ?? null; unset($this->locked[$name]);
        [$servers, $accounts] = $this->lockAccounts($command, $seeds, $seller, $reviewed, $locked[1] ?? null);
        $ids = array_keys($servers);
        $policy = $locked ? $locked[0] : DB::table('domains_sales_policies')->where('tld', $name)->lockForUpdate()->first();
        $created = $this->create($seeds, $binding, $name);
        if ($created) { $locked = null; }
        $offers = $locked ? $locked[1]->whereIn('server_id', $ids)->values()
            : self::offers()->where('tld', $name)->whereIn('server_id', $ids)->orderBy('id')->lockForUpdate()->get();
        $rows = $locked ? $locked[2]->whereIn('server_id', $ids)->values()
            : OfferState::query('domains_prices')->whereIn('server_id', $ids)->where('tld', $name)->orderBy('id')->lockForUpdate()->get();
        $target = $offers->firstWhere('server_id', $binding->serverId) ?? throw new \DomainException(self::OFFER_GONE);
        $account = $accounts[$binding->serverId];
        $defaultsEdit = $command instanceof Edit && $command->kind === 'defaults';
        $defaults = $defaultsEdit ? OfferState::replaceableDefaults($account->catalogue_defaults, $binding->serverId) : OfferState::decode($account->catalogue_defaults);
        $revision = OfferState::revision($target, $defaults, $policy); $revision->requireMatch($expectedRevision);
        OfferTerms::validateGroup($offers, $rows, $servers, $accounts);
        // Reauthorize after taking mutexes, before any command mutation.
        ($this->authorize)($command, null); $now = $this->clock->now();
        if ($this->current && !$reviewed) { ($this->current)(); }
        if ($defaultsEdit) { return $this->saveDefaults($command, $servers[$binding->serverId], $account, $revision, $now, $reviewed); }
        if ($command instanceof Edit && $command->kind === 'sync') { return $revision; }
        $targetPrices = $rows->where('server_id', $binding->serverId); $offerPrices = $targetPrices->whereIn('action', Tld::ACTIONS);
        if ($command instanceof Edit && $command->expectedPricing !== null) {
            if (!Pricing::matchesPublication($target, $command->expectedPricing)) { throw new \DomainException('TLD pricing changed during publication.'); }
            $freshness = CatalogueFreshness::current();
            if (!Pricing::currentCosts($target, $offerPrices->where('currency', 'USD'), $freshness, $this->clock)) {
                throw new \DomainException('Current costs required.');
            }
        }
        $preserveRetained = $command instanceof Edit && ($command->kind === 'seller' || $command->kind === 'override'
            && ($command->rule === (OfferState::decode($target->catalogue_intent)['pricing_rule'] ?? null)));
        $basis = $command instanceof FeedObserved || $command instanceof FactsObserved ? self::basis($target, $offerPrices) : null;
        $changed = (new OfferMutation($this->prices))->apply($command, $target, $targetPrices, $now) || $created;
        if (!$changed) { return $revision; }
        $policy = $this->select($command, $target, $policy, $revision, $now, $seller);
        foreach ($seller ? $offers : [$target] as $offer) {
            if (!$this->publish($command, $offer, $servers, $accounts, $policy, $native, $preserveRetained, $now, $basis, $rows)) { return $revision; }
        }
        $result = OfferState::revision($target, $defaults, $policy);
        if (!$reviewed) { $this->audit($servers[$binding->serverId], $command, $revision, $result, $now, $targetPrices); }
        $this->afterCommit();
        return $result;
    }

    /** Lock every server and account in the group, in id order, and recheck the command's binding. A reviewed batch checked the active catalogue under its own locks.
     * @param ?Collection<int,Tld> $group Every offer row of the TLD, as the batch locked them.
     * @return array{0:array<int,Server>,1:array<int,Account>} */
    private function lockAccounts(Command $command, array $seeds, bool $seller, bool $reviewed, ?Collection $group): array
    {
        $binding = $command->binding();
        if ($seller && ($group?->pluck('id') ?? Tld::where('tld', $command->tld())->orderBy('id')->pluck('id'))->all() !== array_map(static fn ($s) => $s->id, $seeds)) {
            throw new \DomainException(self::GROUP_CHANGED);
        }
        $ids = array_values(array_unique(array_map(static fn ($s) => (int) $s->server_id, $seeds))); sort($ids, SORT_NUMERIC);
        $servers = $accounts = [];
        foreach ($ids as $id) { $servers[$id] = $this->once('server:'.$id, static fn () => Server::whereKey($id)->lockForUpdate()->firstOrFail()); }
        foreach ($ids as $id) { $accounts[$id] = $this->once('account:'.$id, static fn () => Account::where('server_id', $id)->lockForUpdate()->sole(Account::AUTHORITY_COLUMNS)); }
        if (!isset($accounts[$binding->serverId])) { throw new \DomainException(StaffCommands::OFFER_MISSING); }
        if ($seller && $command->actions !== [] && !$servers[$binding->serverId]->enabled) {
            throw new \DomainException(self::ACCOUNT_OFF);
        }
        $binding->requireMatch(AccountBindings::binding($accounts[$binding->serverId]));
        if ($this->current && !$reviewed) { ($this->current)(); }
        return [$servers, $accounts];
    }

    /** A feed or facts observation for a new ending creates its offer row. */
    private function create(array $seeds, AccountBinding $binding, string $name): bool
    {
        if ($seeds[0]->exists || Tld::where('server_id', $binding->serverId)->where('tld', $name)->exists()) { return false; }
        DB::table('domains_tlds')->insert(['server_id' => $binding->serverId, 'registrar_key' => $binding->registrarKey,
            'account_fingerprint' => $binding->fingerprint, 'tld' => $name,
            'catalogue_intent' => OfferState::json(new Intent)]);
        return true;
    }

    /** Account defaults contain selling intent only. Rule and fee have one global store. */
    private function saveDefaults(Edit $command, Server $server, Account $account, Revision $revision, \DateTimeImmutable $now, bool $reviewed): Revision
    {
        $defaults = OfferState::nextDefaults($command->intent, $account->catalogue_defaults, $revision->defaults);
        DB::table('domains_accounts')->where('server_id', $command->binding()->serverId)->update(['catalogue_defaults' => OfferState::json($defaults)]);
        $this->once = [];
        $next = new Revision($revision->offer, $revision->defaults + 1, $revision->selection);
        if (!$reviewed) { $this->audit($server, $command, $revision, $next, $now); }
        // Affected offers republish under the new defaults. Until then each one sells only what both the old and
        // the new defaults allow, so already sold TLDs stay on sale.
        $this->afterCommit();
        return $next;
    }

    /** Seller selection and the explicit transfer switch, for the same chosen registrar only. */
    private function select(Command $command, Tld $target, ?object $policy, Revision $revision, \DateTimeImmutable $now, bool $seller): ?object
    {
        $binding = $command->binding(); $name = $command->tld();
        if ($command instanceof Edit && $command->sellerTransfers !== null && $policy
            && (bool) $policy->transfer_enabled !== $command->sellerTransfers
            && (int) $policy->server_id === $binding->serverId && $policy->account_fingerprint === $binding->fingerprint
            && $policy->registrar_key === $binding->registrarKey && (!$command->sellerTransfers || OfferTerms::transfersSupported($target, $now))) {
            // An explicit transfer switch updates only the same chosen registrar; registrations stay as they were.
            DB::table('domains_sales_policies')->where('id', $policy->id)->update(['transfer_enabled' => $command->sellerTransfers, 'revision' => $revision->selection + 1, 'updated_at' => $now]);
            $policy = DB::table('domains_sales_policies')->where('tld', $name)->first();
        }
        if (!$seller) { return $policy; }
        $values = ['server_id' => $command->actions ? $binding->serverId : null,
            'registrar_key' => $command->actions ? $binding->registrarKey : null,
            'account_fingerprint' => $command->actions ? $binding->fingerprint : null,
            'register_enabled' => in_array('register', $command->actions, true),
            'transfer_enabled' => in_array('transfer', $command->actions, true), 'revision' => $revision->selection + 1, 'updated_at' => $now];
        if ($policy) { DB::table('domains_sales_policies')->where('id', $policy->id)->update($values); }
        else { DB::table('domains_sales_policies')->insert(['tld' => $name, 'created_at' => $now, ...$values]); }
        return DB::table('domains_sales_policies')->where('tld', $name)->first();
    }

    /** What an offer publishes from, without the ages of its costs and facts. */
    private static function basis(Tld $offer, $prices): array
    {
        $facts = OfferState::savedFacts($offer->catalogue_facts); $costs = [];
        foreach ($prices as $p) {
            if ($cost = OfferState::savedCost($p)) { $costs[$p->id] = array_diff_key(OfferState::encodeCost($cost), ['observed_at' => 1, 'fresh_until' => 1]); }
        }
        return [$facts ? array_diff_key(get_object_vars($facts), ['observedAt' => 1, 'freshUntil' => 1]) : $offer->catalogue_facts, $costs];
    }

    /** Publish one offer's prices and native projection, then persist its checked revisions. Returns false for a published
     * offer whose price or facts read ($basis is what it held before) moved only ages: those are saved and nothing else is written.
     * $locked holds the group's cost rows as the write locked them. Only a feed observation has saved costs since. */
    private function publish(Command $command, Tld $offer, array $servers, array $accounts, ?object $policy, ?array $native, bool $preserveRetained, \DateTimeImmutable $now, ?array $basis, Collection $locked): bool
    {
        $id = (int) $offer->server_id; $account = $accounts[$id]; $b = AccountBindings::binding($account);
        $defaults = OfferState::decode($account->catalogue_defaults); $freshness = $this->once('freshness', static fn () => CatalogueFreshness::current());
        // A damaged saved cost stays out of the quotes and the snapshot, so only its own offer stays closed until a price sync replaces it.
        $prices = ($command instanceof FeedObserved ? OfferState::prices()->where('server_id', $id)->where('tld', $command->tld())->orderBy('id')->get()
            : $locked->where('server_id', $id)->whereIn('action', Tld::ACTIONS)->values())
            ->filter(static fn ($p) => OfferState::savedCost($p) !== null);
        $repeats = $basis !== null && OfferState::isPublished($offer, $defaults, $policy) && OfferState::equivalent($basis, self::basis($offer, $prices));
        $offer->catalogue_revision = (int) $offer->catalogue_revision + 1;
        $annual = $offer->catalogue_retained_annual_retail;
        // A retained renewal edit keeps the published registration and transfer prices; any other change quotes them again.
        $retailEdit = $command instanceof Edit && $command->kind === 'retail';
        $quoted = $retailEdit ? null : $this->prices->quote($offer, $prices, $freshness, $now);
        $published = $quoted !== null || $retailEdit && $this->prices->rule($offer) !== null;
        // Keep unreadable own pricing closed, including when the feed/facts change.
        if (!$published) { $offer->catalogue_published_revision = null; }
        if ($preserveRetained || $command instanceof Edit && $command->kind === 'sales_setup'
            && ($id !== $command->binding()->serverId || !$command->ruleChanged)) { $offer->catalogue_retained_annual_retail = $annual; }
        $snapshot = OfferState::snapshot($b, $offer, $defaults, $policy, $prices,
            $quoted ?? $this->projection->published($offer), $servers[$id]->enabled && $this->once('ready:'.$id, fn () => ($this->ready)($b, $servers[$id], $account)), $published, $freshness);
        $wrote = $this->projection->write($offer, $snapshot, $native);
        if ($repeats && !$wrote && OfferState::money($annual, 2) === OfferState::money($offer->catalogue_retained_annual_retail, 2)) {
            if ($offer->isDirty('catalogue_facts')) { DB::table('domains_tlds')->where('id', $offer->id)->update(['catalogue_facts' => $offer->catalogue_facts]); }
            return false;
        }
        // Each quoted cost row's revision fences sales quoted from it.
        if ($quoted !== null) { DB::table('domains_prices')->whereIn('id', $prices->where('currency', 'USD')->pluck('id'))->increment('revision'); }
        $offer->catalogue_published_revision = $published ? OfferState::json($snapshot->revision) : null;
        // Persist the checked revisions without firing model observers.
        DB::table('domains_tlds')->where('id', $offer->id)->update([
            'catalogue_intent' => $offer->catalogue_intent, 'catalogue_facts' => $offer->catalogue_facts,
            'catalogue_revision' => $offer->catalogue_revision, 'catalogue_published_revision' => $offer->catalogue_published_revision,
            'catalogue_retained_annual_retail' => $offer->catalogue_retained_annual_retail]);
        return true;
    }

    /** A price read keeps how many costs it saw and only those that differ from the saved ones ($prices) in more than age. */
    private function audit(Server $server, Command $command, Revision $before, Revision $after, \DateTimeImmutable $now, iterable $prices = []): void
    {
        $saved = static fn ($cost) => OfferState::savedCost(collect($prices)->first(static fn ($p) => $p->action === $cost->action && (int) $p->term === $cost->term && $p->currency === 'USD'));
        StaffSettingsReview::append($server, ['key' => bin2hex(random_bytes(16)), 'actor_id' => $this->actorId,
            'at' => $now->format(DATE_ATOM), 'action' => 'catalogue_'.($command instanceof Edit ? $command->kind : ($command instanceof FeedObserved ? 'feed' : 'facts')),
            'phase' => 'completed', 'tld' => $command->tld(), 'before' => get_object_vars($before), 'after' => get_object_vars($after),
            'input' => $command instanceof Edit ? ['intent' => $command->intent, 'pricing_rule' => $command->rule,
                'retained_annual_retail' => $command->retail, 'seller_actions' => $command->actions]
                : ($command instanceof FeedObserved ? ['observed' => count($command->costs), 'observations' => array_map(OfferState::encodeCost(...), array_filter($command->costs, static fn ($cost) => ($old = $saved($cost)) === null || !CurrentCost::repeats($old, $cost)))]
                    : ['facts' => OfferState::decode(OfferState::encodeFacts($command->facts))])]);
    }

    private function afterCommit(): void
    {
        // Carts keep their lines: checkout re-prices them and drops only a sale staff stopped (CartAdmission::refresh).
        $this->once('storefront', StorefrontCatalogueCache::invalidateAfterCommit(...));
    }
}
