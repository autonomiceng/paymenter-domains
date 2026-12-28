<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Publication;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CatalogueFreshness, Context, Decision, Evaluator, OfferState, Query, Retail, Revision, StaffCatalogue, TermSupport};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;

use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};

/** Local loader. Authorization and readiness callbacks must never resolve a provider.
 * Locked batches join checkout AFTER all native item/product/plan/price locks. */
final class OfferReader
{
    public const PRICE_BINDING_CHANGED='Offer or price binding changed.';
    public const BINDING_CHANGED='Offer binding changed.';
    public function __construct(private readonly Clock $clock, private readonly \Closure $authorize,
        private readonly \Closure $ready, private readonly ?\Closure $current = null, private readonly bool $issuedInvoice = false) {}

    /** Server-only rows share the evaluator with the display batch.
     * Lock mode is independent of Holder business context; it never turns it into public admission.
     * @param non-empty-list<Query> $queries @return list<list<ReadOffer>> */
    public function loadBatch(array $queries, Context $context, bool $lock = false): array
    { return $this->load($queries, $context, $lock); }

    /** One bounded public display invocation; never receipt reuse or locked admission. */
    public function displayBatch(array $queries, Context $context = Context::Public, ?\Closure $project = null): array
    { return $this->load($queries, $context, false, true, $project); }

    private function load(array $queries, Context $context, bool $lock, bool $display = false, ?\Closure $project = null): array
    {
        if ($display && DB::transactionLevel() !== 0) { throw new \LogicException('Display requires unlocked reads.'); }
        $lock = $lock || $context === Context::Locked;
        if ($lock && DB::transactionLevel() === 0) { throw new \LogicException('Locked reads require caller native locks and transaction.'); }
        if ($queries === [] || !array_is_list($queries) || count($queries) > 500) { throw new \InvalidArgumentException('Invalid offer batch.'); }
        $bindings = []; $names = []; $count = 0;
        foreach ($queries as $query) {
            if (!$query instanceof Query || ($count += count($query->tlds)) > 500) { throw new \InvalidArgumentException('Invalid offer batch.'); }
            ($this->authorize)($query, $context);
            $id = $query->binding->serverId;
            if (isset($bindings[$id])) { $bindings[$id]->requireMatch($query->binding); }
            $bindings[$id] = $query->binding;
            foreach ($query->tlds as $name) { $names[$name] = true; }
        }
        ksort($bindings, SORT_NUMERIC); $ids = array_keys($bindings); $names = array_keys($names); sort($names, SORT_STRING);
        $fetch = static fn ($q) => $lock ? $q->lockForUpdate() : $q;
        // Acquire the whole prefix once. Never lock another account after policies or offers.
        $servers = $fetch(Server::whereIn('id', $ids)->orderBy('id'))->get()->keyBy('id');
        $accounts = $fetch(Account::whereIn('server_id', $ids)->orderBy('server_id'))->get(Account::AUTHORITY_COLUMNS)->keyBy('server_id');
        if ($this->current) { ($this->current)(); }
        $defaults = $readiness = $ready = [];
        foreach ($bindings as $id => $binding) {
            $server = $servers[$id] ?? throw new \DomainException('Offer server disappeared.');
            $account = $accounts[$id] ?? throw new \DomainException('Offer account disappeared.');
            $binding->requireMatch(AccountBindings::binding($account));
            // Display leaves defaults it can't decode to each ending's own refusal, so a staff page still opens to repair them.
            try { $defaults[$id] = OfferState::decode($account->catalogue_defaults); }
            catch (\JsonException|\TypeError $error) { if (!$display) { throw $error; } $defaults[$id] = null; }
            foreach ($queries as $i => $query) {
                if ($query->binding->serverId !== $id) { continue; }
                ($this->authorize)($query, $context);
                // One answer per action over the rows this load holds, however many lines ask for it.
                $readiness[$i] = !$display && ($ready[$id.':'.$query->action] ??= $server->enabled && $server->extension === 'Domains'
                    && ($this->ready)($binding, $server, $account, $query, $context));
            }
        }
        $policies = $fetch(DB::table('domains_sales_policies')->whereIn('tld', $names)->orderBy('tld'))->get()->keyBy('tld');
        // Exact account/ending pairs avoid loading another account's unrelated cart candidates.
        $scope = static function ($q) use ($queries): void {
            foreach ($queries as $query) {
                $q->orWhere(static fn ($q) => $q->where('server_id', $query->binding->serverId)->whereIn('tld', $query->tlds));
            }
        };
        $tlds = $fetch(OfferState::query('domains_tlds')->where($scope)->orderBy('id'))->get()->keyBy(static fn ($t) => $t->server_id.':'.$t->tld);
        $prices = $fetch(OfferState::prices()->where($scope)->orderBy('id'))->get()->groupBy(static fn ($p) => $p->server_id.':'.$p->tld);
        // Native plan prices are read, not locked: locked callers already hold their native locks.
        $models = Tld::hydrate($tlds->map(static fn ($t) => (array) $t)->all());
        $native = NativeCatalogue::retail($models);
        // Longer renewals have no native plan. Staff see the same current retail rule as the owner.
        if ($context === Context::Staff) {
            $once = [];
            foreach ($models as $model) {
                $rule = null;
                foreach ($prices[$model->server_id.':'.$model->tld] ?? [] as $p) {
                    if ($p->action !== 'renew' || (int) $p->term === 1 || $p->currency !== 'USD') { continue; }
                    $cost = OfferState::savedCost($p);
                    if (!$cost?->enabled) { continue; }
                    try { $native[$model->id][$cost->key()] = Retail::quote($cost, $rule ??= StaffCatalogue::ruleOnce($model, $once)); }
                    catch (\InvalidArgumentException|\DomainException|\JsonException) { break; }
                }
            }
        }
        $retail = $tlds->map(static fn ($t) => $native[$t->id]);
        $freshness = $display ? CatalogueFreshness::readable() : CatalogueFreshness::current($lock);
        if ($display) { return $this->displayRows($queries, $servers, $accounts, $defaults, $policies, $models, $prices, $retail, $context, $freshness, $project); }
        $result = []; $evaluator = new Evaluator; $now = $this->clock->now();
        foreach ($queries as $i => $query) {
            $binding = $query->binding; $d = $defaults[$binding->serverId]; $batch = [];
            foreach ($query->tlds as $name) {
                $key = $binding->serverId.':'.$name; $tld = $tlds[$key] ?? null; $policy = $policies[$name] ?? null;
                // An issued invoice stays with the account it was ordered at after new orders go to another one.
                if ($this->issuedInvoice && $policy?->server_id !== null && (int) $policy->server_id !== $binding->serverId) {
                    $policy = (object) [...(array) $policy, 'server_id' => $binding->serverId, 'registrar_key' => $binding->registrarKey,
                        'account_fingerprint' => $binding->fingerprint, 'register_enabled' => true, 'transfer_enabled' => true];
                }
                $rows = $prices[$key] ?? collect();
                foreach ([$tld, ...$rows] as $row) {
                    if ($row !== null && ($row->account_fingerprint !== $binding->fingerprint || $row->registrar_key !== $binding->registrarKey)) {
                        throw new \DomainException(self::PRICE_BINDING_CHANGED);
                    }
                }
                if ($tld === null) {
                    $snapshot = null;
                    $decision = new Decision($name, $query->action, $query->term, false, null,
                        new Revision(0, $d['_revision'] ?? 0, (int) ($policy?->revision ?? 0)), 'unavailable');
                } else {
                    $snapshot = OfferState::snapshot($binding, $tld, $d, $policy, $rows, $retail[$key], $readiness[$i], freshness: $freshness);
                    $decision = $evaluator->evaluate($snapshot, $query, $context, $now);
                }
                $price = $rows->first(static fn ($p) => $p->action === $query->action && (int) $p->term === $query->term && $p->currency === $query->currency);
                $batch[] = new ReadOffer($decision, $binding, $price, $context, $freshness, $snapshot ?? null, $query);
            }
            $result[] = $batch;
        }
        return $result;
    }

    private function displayRows(array $queries, $servers, $accounts, array $defaults, $policies, $models, $prices, $retail, Context $context, ?CatalogueFreshness $freshness, ?\Closure $project): array
    {
        $result = []; $ready = []; $evaluator = new Evaluator; $now = $this->clock->now();
        foreach ($queries as $query) {
            $b = $query->binding; $id = $b->serverId; $batch = [];
            foreach ($query->tlds as $name) {
                $batch[$name] = []; $model = $models[$id.':'.$name] ?? null;
                try {
                    if (!$model || !$freshness) { continue; }
                    $tld = (object) $model->getAttributes(); $rows = $prices[$id.':'.$name] ?? collect();
                    foreach ([$tld, ...$rows] as $row) {
                        if ($row->account_fingerprint !== $b->fingerprint || $row->registrar_key !== $b->registrarKey) { throw new \DomainException(self::BINDING_CHANGED); }
                    }
                    $usd = [];
                    foreach ($rows as $price) {
                        if ($price->currency === 'USD') { $usd[$price->action.':'.(int) $price->term] = $price; }
                    }
                    $snapshots = []; // Actions differ only in readiness: share one snapshot per readiness, not one per action.
                    foreach (['register', 'renew', 'transfer'] as $action) {
                        $seed = new Query($b, [$name], $action);
                        $key = $id.':'.$action;
                        $ready[$key] ??= $servers[$id]->enabled && $servers[$id]->extension === 'Domains'
                            && ($this->ready)($b, $servers[$id], $accounts[$id], $seed, $context);
                        $snapshot = $snapshots[(int) $ready[$key]] ??= OfferState::snapshot($b, $tld, $defaults[$id] ?? throw new \DomainException('Account defaults unreadable.'), $policies[$name] ?? null, $rows, $retail[$id.':'.$name], $ready[$key], freshness: $freshness);
                        foreach ($context === Context::Public ? TermSupport::saleYears($action) : TermSupport::publicYears($action) as $term) {
                            // load() authorized this query's binding and context once; per-term reads add no new grant.
                            $q = new Query($b, [$name], $action, $term);
                            $d = $evaluator->evaluate($snapshot, $q, $context, $now);
                            $termKey = $action.':'.$term;
                            $batch[$name][$termKey] = new ReadOffer($d, $b, $usd[$termKey] ?? null, $context, $freshness, $snapshot, $q);
                        }
                    }
                } catch (\PDOException $error) { throw $error; } catch (\Throwable) { $batch[$name] = []; } // One malformed ending cannot poison its siblings.
                finally {
                    if ($project !== null) { $batch[$name] = $project($b, $name, $batch[$name], $policies[$name] ?? null, $model); }
                }
            }
            $result[] = $batch;
        }
        return $result;
    }
}
