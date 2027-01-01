<?php
// Adapted from Enom 444f31c DomainController/DomainOrders/Catalogue; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront;

use Paymenter\Extensions\Servers\Domains\{Contracts\AvailabilityList, Contracts\Clock, Contracts\RegistrarDriver, Catalogue\TermSupport};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, Disposition, Evidence, Query, RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Presentation\{StaffTime, TermFacts, TransferWay};
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\CanonicalName, CurlGroup, Dispatch\CallConsumer};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, SalesPolicy, Tld};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\{TransferPrecheck, TransferRestriction};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\PolicyEndings;
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{ReadDeferred, RegistrarDown};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    AcquisitionOffers, CheckoutEligibility, EligibilityUnconfirmed,
};
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\{CartAdmission, CartHandoffFailure};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\{SearchAnswers, VisitorLimitReached};
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
use Illuminate\Support\Facades\{Cache, Log};

/** Explicit customer projection. No model, seller, cost, provider text or read evidence reaches Blade. */
class Storefront
{
    /** The installed active offer adapter owns all customer price and eligibility policy. */
    protected function catalogue(): ?AcquisitionOffers
    { return \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::resolve(AcquisitionOffers::class); }

    public function __construct(private readonly NativeCatalogue $native, private readonly AccountBindings $bindings,
        private readonly CheckoutEligibility $eligibility, private readonly Clock $clock) {}

    private function cache(): StorefrontCatalogueCache
    { $offers = $this->catalogue(); return new StorefrontCatalogueCache($this->clock, $offers ? $offers->cacheFence(...) : null); }

    /** A typed host, before validation. Keep www when it is the name, including on known endings such as co.uk. */
    public static function typedDomain(string $input, bool $allowLabel = false): string
    {
        $name = rtrim(strtolower(trim($input)), '.');
        if (!str_starts_with($name, 'www.')) { return $name; }
        $host = substr($name, 4);
        // Only registration search accepts a bare label such as www.example for example.com.
        if (!$allowLabel && !str_contains($host, '.')) { return $name; }
        return Tld::where('tld', $host)->exists() ? $name : $host;
    }

    public function endings(): array
    { return array_values(array_filter($this->catalogueEndings(), static fn ($row) => $row['terms'] || $row['transfer'] !== null)); }

    /** The transfer entry also needs endings sold only by request. */
    public function catalogueEndings(): array
    {
        return AccountPageReads::get(__METHOD__, '', fn () => $this->cache()->remember(fn () => AccountPageReads::during($this->catalogueRows(...))));
    }

    /** Display-only existence check with the same warm projection and eligibility as endings(). */
    public function hasTransferOffers(): bool
    {
        $rows = $this->cache()->cachedRows();
        if ($rows !== null) {
            foreach ($rows as $row) { if ($row['transfer'] !== null) { return true; } }
            return false;
        }
        $endings = SalesPolicy::where('transfer_enabled', true)->orderBy('tld')->pluck('tld')->all();
        $transferOpen = [];
        try {
            return AccountPageReads::during(function () use ($endings, &$transferOpen): bool {
                // The first ending that sells answers, so the first read of an account is small.
                foreach ($this->displayEach($endings, $transferOpen, 20) as $ending => $offers) {
                    if (isset($transferOpen[$ending], $offers['transfer:1'])) { return true; }
                }
                return false;
            });
        } catch (\Exception $error) { self::unavailable($error, 'price list'); return false; }
    }

    /** Whether a customer's search can ask this account's registrar: it sells or transfers an ending now. */
    public function asks(Account $account): bool
    {
        $endings = SalesPolicy::where('server_id', $account->server_id)->orderBy('tld')->pluck('tld')->all(); $transferOpen = [];
        return AccountPageReads::during(function () use ($endings, &$transferOpen): bool {
            foreach ($this->displayEach($endings, $transferOpen, 20) as $ending => $display) {
                if (array_filter($this->asked($display, isset($transferOpen[$ending])))) { return true; }
            }
            return false;
        });
    }

    /** What a search of an ending can ask its registrar about. With neither, it is answered here. @return array{0:array,1:?array} registration offers by years, the transfer offer */
    private function asked(array $display, bool $transferOpen): array
    { return [$this->registerOffers($display), $transferOpen ? ($display['transfer:1'] ?? null) : null]; }

    /** One ending's display offers at a time, for reads that walk the whole catalogue. */
    private function displayEach(array $endings, array &$transferOpen, ?int $first = null): \Generator
    {
        $catalogue = $this->catalogue();
        if ($catalogue !== null && $endings !== []) { yield from $catalogue->displayEach($endings, $transferOpen, $first); }
    }

    /** The native plans of termFacts(), shortest first, for host themes that read plans. */
    public function checkoutPlans(\App\Models\Product $product): \Illuminate\Support\Collection
    { return $this->checkoutPlanChoices($product)['plans']; }

    /** Native plan choices and read status for the stock cart editor. */
    public function checkoutPlanChoices(\App\Models\Product $product): array
    {
        ['facts' => $facts, 'failed' => $failed, 'persistent' => $persistent] = $this->termFacts($product);
        return ['plans' => collect($facts?->plans)->values(), 'failed' => $failed, 'persistent' => $persistent];
    }

    /**
     * A cart line's terms (TermFacts): what its own product sells now, from the same display offers as search, so a
     * line kept from an earlier seller is never described by the current one. Retained native rows alone never make a
     * term sellable; admission still rechecks the choice. `failed`: the local read failed (`persistent` when a reload
     * will not fix it), unlike a healthy catalogue with nothing on sale (`facts` null).
     *
     * @return array{facts: ?TermFacts, failed: bool, persistent: bool}
     */
    public function termFacts(\App\Models\Product $product): array
    { return AccountPageReads::get(__METHOD__, (int) $product->id, fn () => $this->readTermFacts($product)); }

    private function readTermFacts(\App\Models\Product $product): array
    {
        try { return $this->termFactsOf($product->newCollection([$product])->keyBy('id'))[$product->id]; }
        catch (\Throwable $error) {
            // Invalid saved activation state survives a reload.
            $cause = self::unavailable($error, 'cart term choices', ['product_id' => (int) $product->id]);
            return ['facts'=>null, 'failed'=>true, 'persistent'=>in_array($cause, CartHandoffFailure::PERSISTENT, true)];
        }
    }

    /** Reads the terms and endings of a cart's lines together, for termFacts() and PolicyEndings while its page is drawn. */
    public function shareTerms(\Illuminate\Database\Eloquent\Collection $products, array $names): void
    {
        PolicyEndings::share($names);
        try { $facts = $this->termFactsOf($products->keyBy('id')); }
        catch (\PDOException $error) { throw $error; } catch (\Throwable) { return; /* Each line then reads and reports its own. */ }
        foreach ($facts as $id => $read) { AccountPageReads::get(self::class.'::termFacts', $id, static fn () => $read); }
    }

    /** @return array<int, array{facts: ?TermFacts, failed: bool, persistent: bool}> by product */
    private function termFactsOf(\Illuminate\Database\Eloquent\Collection $products): array
    {
        $endings = array_map(static fn ($mapping) => $mapping['tld']->tld, array_filter($this->native->mappings($products)));
        $offers = !$endings ? [] : ($this->catalogue() ?? throw new \DomainException(FreshInstallation::MESSAGE))->display(array_values(array_unique($endings)));
        return $products->toBase()->map(static function ($product) use ($endings, $offers): array {
            if (!isset($endings[$product->id])) { return ['facts'=>null, 'failed'=>false, 'persistent'=>false]; }
            $own = array_filter($offers[$endings[$product->id]] ?? [], static fn ($offer) => $offer['product']->id === $product->id);
            return ['facts'=>TermFacts::of($own), 'failed'=>false, 'persistent'=>false];
        })->all();
    }

    /** Logs a failed customer read once a minute per cause. Allowlisted cause and place only; never exception text. */
    private static function unavailable(\Throwable $error, string $what, array $context = []): string
    {
        $cause = CartHandoffFailure::key($error);
        try {
            if (Cache::add('domains.unavailable:'.str_replace(' ', '-', $what).':'.implode(':', $context).':'.$cause, true, 60)) {
                Log::warning('Domains '.$what.' unavailable.', [...$context, 'cause' => $cause, ...UnexpectedError::cause($error)]);
            }
        } catch (\Throwable) { /* A failed log cannot turn a failed read into offers. */ }
        return $cause;
    }

    /** Null when the read failed, which is not an empty shop. */
    private function catalogueRows(): ?array
    {
        $environments = $this->sellerEnvironments();
        $endings = array_keys($environments);
        $read = []; $transferOpen = [];
        try {
            // Keep each ending's shown amounts only; its native models are released with its read batch.
            foreach ($this->displayEach($endings, $transferOpen) as $ending => $display) {
                $offers = $this->registerOffers($display); $transfer = $display['transfer:1'] ?? null;
                $facts = TermFacts::of($offers);
                $read[$ending] = ['terms' => $facts?->years() ?? [], 'register' => $offers[1]['price'] ?? null, 'saving' => isset($offers[1]) ? $facts->savingPercent(1) : null,
                    'renew' => $offers ? reset($offers)['renew'] : null,
                    'transfer' => $transfer === null ? null : ['price' => $transfer['price'], 'renew' => $transfer['renew']]];
            }
        } catch (\Exception $error) { self::unavailable($error, 'price list'); return null; }
        $rows = [];
        foreach ($endings as $ending) {
            $terms = $read[$ending]['terms'] ?? []; $open = isset($transferOpen[$ending]);
            $offer = $open ? ($read[$ending]['transfer'] ?? null) : null;
            if (!$terms && !$open) { continue; }
            $register = $read[$ending]['register'] ?? null;
            $rows[] = ['tld' => $ending, 'price' => $register, 'register' => $register, 'saving' => $read[$ending]['saving'] ?? null, 'transfer' => $offer['price'] ?? null,
                'transfersOn' => $open, 'renew' => $terms ? $read[$ending]['renew'] : ($offer['renew'] ?? null), 'terms' => $terms,
                'testEnvironment' => $environments[$ending] === 'test'];
        }
        return $rows;
    }

    /** The store's Test mode for its one notice: true when every TLD with a registrar for new orders uses a test account,
     * 'some' when only some do. One aggregate read, so a check costs the same whatever the catalogue size. */
    public function testMode(): bool|string
    {
        // Without an installed, readable catalogue nothing is on sale, as endings() reads it. Staff and owned-domain pages read
        // this mode for their tags, so a missing catalogue activation never stops those pages.
        try { if ($this->catalogue() === null) { return false; } } catch (\DomainException) { return false; }
        $seen = AccountPageReads::get(__METHOD__, 'store', static fn () => SalesPolicy::query()->join('domains_accounts', 'domains_accounts.server_id', '=', 'domains_sales_policies.server_id')
            ->where(static fn ($q) => $q->where('domains_sales_policies.register_enabled', true)->orWhere('domains_sales_policies.transfer_enabled', true))
            ->selectRaw("MAX(CASE WHEN domains_accounts.environment = 'test' THEN 1 ELSE 0 END) AS test, MAX(CASE WHEN domains_accounts.environment = 'test' THEN 0 ELSE 1 END) AS live")
            ->toBase()->first());
        return match (true) { !(int) ($seen->test ?? 0) => false, (bool) (int) ($seen->live ?? 0) => 'some', default => true };
    }

    /** An item's own Test tag shows only where its mode differs from the store's (Test mode ruling, Dec 17): a test item
     * in a store that is not all Test. Storefront rows, owned domains and staff records all read this one rule. */
    public static function differs(bool $test, bool|string $mode): bool { return $test && $mode !== true; }
    public static function tagged(?array $row, bool|string $mode): bool { return self::differs((bool) ($row['testEnvironment'] ?? false), $mode); }

    public function testEnvironment(array $rows): bool|string
    {
        $tests = count(array_filter($rows, static fn ($row) => $row['testEnvironment'] ?? false));
        return $tests === 0 ? false : ($tests === count($rows) ? true : 'some');
    }

    /** Test labels follow the selected seller, even when another account holds a reserved domain.
     * @return array<string,?string> environment by ending */
    private function sellerEnvironments(?array $endings = null): array
    {
        return SalesPolicy::query()->leftJoin('domains_accounts', 'domains_accounts.server_id', '=', 'domains_sales_policies.server_id')
            ->when($endings !== null, static fn ($q) => $q->whereIn('domains_sales_policies.tld', $endings))
            ->orderBy('domains_sales_policies.tld')->toBase()->pluck('domains_accounts.environment', 'domains_sales_policies.tld')->all();
    }

    /**
     * Safe public result only. Any reservation has the SAME response regardless of owner or lifecycle.
     * $suggestion: a suggested name on Register shows only when available, so a taken one needs no transfer read.
     */
    public function check(string $input, bool $transferOnly = false, bool $suggestion = false): array
    {
        $result = $this->checkAll([[$input, $suggestion]], $transferOnly)[0];
        return $result instanceof \Throwable ? throw $result : $result;
    }

    /**
     * One search: each [input, suggestion] pair's check() result under the same key, or the \Throwable that check() would
     * throw for it. The names a seller account reads in one list call share that call; others get full checks, a few at
     * once (group()). Every read shares one search deadline, and each answer is kept as it returns, however long later
     * reads take. The typed name's transfer read waits until every group has released its account. A name with an answer in
     * $answers is not asked again, and what this search learns is kept there; without it every name is read live.
     */
    public function checkAll(array $names, bool $transferOnly = false, ?SearchAnswers $answers = null, ?\Closure $reserveRead = null): array
    {
        $deadline = $this->clock->now()->modify('+'.self::SEARCH_SECONDS.' seconds');
        $results = []; $groups = [];
        // Reads from here only, once for all names; a registrar request below reads its account again.
        AccountPageReads::during(function () use ($names, $transferOnly, $answers, $reserveRead, &$results, &$groups): void {
            $asked = [];
            foreach ($names as $key => [$input]) {
                try {
                    $read = self::named($input);
                    // Whatever a live transfer check finds, or fails to find, is newer than what the last search kept.
                    if ($transferOnly && $answers === null) { $this->forgetAnswer($read[0]); }
                    $asked[$key] = $read;
                } catch (\Throwable $error) { $results[$key] = $error; }
            }
            try { $shop = $this->shop(array_values(array_unique(array_column($asked, 1)))); }
            catch (\Throwable $error) { $results += array_fill_keys(array_keys($asked), $error); return; }
            foreach ($asked as $key => [$name, $ending]) {
                try {
                    $row = $this->prepare($name, $ending, $shop, $transferOnly, $names[$key][1] && !$transferOnly, $answers, $reserveRead);
                    if ($row instanceof \Closure || !isset($row['read'])) { $results[$key] = $row; continue; }
                    $kept = $answers?->availability($row['read']['selection']->fingerprint, $name);
                    if ($kept === null) { $groups[$row['read']['selection']->serverId][$key] = $row['read']; continue; }
                    $this->catalogue()?->validate($row['read']['selection']);
                    $results[$key] = $this->answered($row['read'], $transferOnly, $kept, $answers);
                } catch (\Throwable $error) { $results[$key] = $error; }
            }
        });
        foreach ($groups as $serverId => $group) {
            try {
                foreach ($this->read($serverId, $group, $deadline, $reserveRead) as $key => $answer) {
                    try { $results[$key] = $answer instanceof \Throwable && !$answer instanceof ReadDeferred ? throw $answer : $this->project($group[$key], $transferOnly, $answer, $answers); }
                    catch (\Throwable $error) { $results[$key] = $error; }
                }
            } catch (\Throwable $error) { $results += array_fill_keys(array_keys($group), $error); }
        }
        foreach ($results as $key => $result) {
            if (!$result instanceof \Closure) { continue; }
            try { $results[$key] = $result(); }
            catch (VisitorLimitReached $limit) { $results[$key] = $limit; }
        }
        $answers?->save();
        return array_replace(array_fill_keys(array_keys($names), null), $results);
    }

    /** What the registrars said about these names in the last minutes, for one search. */
    public function answers(array $names): SearchAnswers
    {
        $names = array_values(array_unique(array_map(strtolower(...), array_filter($names, static fn ($name) => is_string($name) && strlen($name) <= 253))));
        $accounts = $this->accounts(array_map(self::ending(...), $names));
        return SearchAnswers::read(array_combine($names, array_map(static fn ($name) => $accounts[self::ending($name)] ?? null, $names)));
    }

    /** Before a live transfer check and after a refused Add to cart, so the next search asks again. */
    public function forgetAnswer(string $name): void
    { foreach ($this->accounts([self::ending($name)]) as $account) { SearchAnswers::forget($account, $name); } }

    /** @return array<string, string> the fingerprint of the account that sells each ending */
    private function accounts(array $endings): array
    {
        return SalesPolicy::query()->join('domains_accounts', 'domains_accounts.server_id', '=', 'domains_sales_policies.server_id')
            ->whereIn('domains_sales_policies.tld', $endings)->toBase()->pluck('domains_accounts.account_fingerprint', 'domains_sales_policies.tld')->all();
    }

    private static function ending(string $name): string { return strtolower(substr((string) strstr($name, '.'), 1)); }

    /**
     * Follow a taken result with the independent transfer precheck, without repeating the registration lookup.
     * Every answer has a `label`, the words the transfer page shows for it. Only `transferable` can be ordered: a `price`
     * with another status is what the transfer costs once the customer has done what `message` says.
     */
    public function transferForRegistered(string $name): array
    {
        [$name, $ending] = self::named($name);
        $this->forgetAnswer($name);
        $row = $this->prepare($name, $ending, $this->shop([$ending]), true, false);
        $row = match (true) {
            $row instanceof \Closure => $row(),
            isset($row['read']) => $this->transferResult($name, $row['read']['transfer'], $row['read']['base'], true),
            default => $row,
        };
        return $row + ['label' => TransferWay::label($row)];
    }

    /** @return array{string, string} the name as we keep it, and its ending */
    private static function named(string $input): array
    { $name = CanonicalName::normalize($input); return [$name, PolicyEndings::parse($name)['tld']]; }

    /** What the shop sells of these endings today, from one read. A failed read is thrown, so a row says it couldn't
     * check, never that we don't take the TLD.
     * @return array{offers: array<string, array>, transferOpen: array<string, true>, environments: array<string,?string>} */
    private function shop(array $endings): array
    {
        $transferOpen = [];
        return ['offers' => $this->catalogue()?->display($endings, $transferOpen) ?? [], 'transferOpen' => $transferOpen,
            'environments' => $this->sellerEnvironments($endings)];
    }

    /** The result decided before any registrar read, ['read' => what the availability read needs], or the transfer check still to run. $shop is shop() of its ending. */
    private function prepare(string $name, string $ending, array $shop, bool $transferOnly, bool $suggestion, ?SearchAnswers $answers = null, ?\Closure $reserveRead = null): array|\Closure
    {
        $base = ['domain' => $name, 'sld' => substr($name, 0, -strlen($ending)-1), 'tld' => $ending, 'status' => 'taken',
            'testEnvironment' => ($shop['environments'][$ending] ?? null) === 'test'];
        if ($transferOnly) { $base['transferPage'] = true; }
        $transferOpen = $shop['transferOpen']; $display = $shop['offers'][$ending] ?? [];
        [$offers, $transfer] = $this->asked($display, isset($transferOpen[$ending]));
        // A taken name on Register links to the transfer search when we transfer the ending, with the price it shows there.
        // Both depend on the ending only, so a local reservation still gets the same response.
        if (!$transferOnly && isset($transferOpen[$ending])) { $base['transfer'] = ['price' => $transfer['price'] ?? null]; }
        if (!$transferOnly && $transfer !== null) { $base['transferEnding'] = true; }
        if (DomainReservations::held($name)) { return $transferOnly ? $this->transferRefusal($base, 'local_unavailable') : $base; }
        if ($transferOnly && $transfer === null) {
            return isset($transferOpen[$ending])
                ? [...$base, 'status' => 'transfer_quote', 'message' => TransferWay::QUOTE_NOTE] : $this->transferRefusal($base, 'ending');
        }
        if (!$offers && !$transfer) { return [...$base, 'status' => 'held']; }
        if (!$offers) { return $suggestion ? [...$base, 'status' => 'held'] : fn () => $this->transferResult($name, $transfer, $base, $transferOnly, answers: $answers, reserveRead: $reserveRead); }
        return ['read' => ['name' => $name, 'base' => $base, 'offers' => $offers, 'transfer' => $transfer, 'suggestion' => $suggestion, 'reserveRead' => $reserveRead,
            'selection' => reset($offers)['selection']]];
    }

    /** One seller account's answers by key, each yielded as its read returns: [result, context, started, answered], null when busy, a ReadDeferred when
     * search has used its share of the day, or another \Throwable. */
    private function read(int $serverId, array $group, \DateTimeImmutable $deadline, ?\Closure $reserveRead): \Generator
    {
        $driver = $this->bindings->reader($serverId);
        $names = [];
        foreach ($group as $key => $row) {
            if ($driver->binding()->fingerprint !== $row['selection']->fingerprint) { yield $key => new \DomainException('Search account changed.'); }
            else { $names[$key] = $row['name']; }
        }
        $budget = Runtime::limiter(CallConsumer::Storefront);
        if (!$driver instanceof AvailabilityList && $budget instanceof AccountReadBudget && count($names) > 1) {
            yield from $this->group($driver, $budget, $group, $names, $deadline, $reserveRead);
            return;
        }
        if ($driver instanceof AvailabilityList && count($names) > 1) {
            try { $list = $this->admitted($driver, $deadline, static fn (RequestContext $context) => $driver->availabilityList(array_values($names), $context), $reserveRead); }
            catch (\Throwable $error) { $list = $error; }
            foreach ($names as $key => $name) { yield $key => $list instanceof \Throwable || $list === null ? $list : [$list[0][$name], ...array_slice($list, 1)]; }
            return;
        }
        foreach ($names as $key => $name) {
            $query = new Query($name, Action::Register, (int) array_key_first($group[$key]['offers']));
            try { $answer = $this->admitted($driver, $deadline, static fn (RequestContext $context) => $driver->availability($query, $context), $reserveRead); }
            catch (\Throwable $error) { $answer = $error; }
            yield $key => $answer;
        }
    }

    /**
     * Full checks, up to CurlGroup::PAGE_READS at once in page order (the typed name first), while one account lease holds the
     * shared read slot. Each wire is charged to the account's minute budget as it starts; a refused charge leaves its
     * row busy. The lease ends a little after the search deadline, so a crashed request frees the slot on its own.
     */
    private function group(RegistrarDriver $driver, AccountReadBudget $budget, array $group, array $names, \DateTimeImmutable $deadline, ?\Closure $reserveRead): \Generator
    {
        $binding = $driver->binding();
        try { $token = $this->admission($binding, static fn () => $budget->reserve($binding, RequestOrigin::Interactive, 0, $deadline->modify('+5 seconds'))); }
        catch (ReadDeferred $today) { $token = null; }
        if ($token === null) { yield from array_fill_keys(array_keys($names), $today ?? null); return; }
        $limiter = $budget->group($token); $reads = [];
        foreach ($names as $key => $name) {
            $query = new Query($name, Action::Register, (int) array_key_first($group[$key]['offers']));
            $reads[$key] = function () use ($driver, $binding, $query, $deadline, $limiter, $reserveRead): array|ReadDeferred|null {
                $started = $this->clock->now();
                $context = new RequestContext($binding, CallConsumer::Storefront, RequestOrigin::Interactive, $deadline, new RequestBudget(1), $this->clock, $limiter, reserveRead: $reserveRead);
                try { return [$driver->availability($query, $context), $context, $started, $this->clock->now()]; }
                catch (ReadDeferred $deferred) { return $deferred->today() ? $deferred : null; }
            };
        }
        try { yield from CurlGroup::run($reads, CurlGroup::PAGE_READS); }
        finally { $budget->release($binding, RequestOrigin::Interactive, $token); }
    }

    /**
     * One read inside one search deadline. A refusal here is local admission only: no request reached the registrar.
     * Background reads give way to a waiting search, so keep asking for a free place for a few seconds.
     */
    private function admitted(RegistrarDriver $driver, \DateTimeImmutable $deadline, \Closure $read, ?\Closure $reserveRead): ?array
    {
        $started = $this->clock->now();
        return $this->admission($driver->binding(), function () use ($driver, $deadline, $read, $started, $reserveRead): array {
            $context = new RequestContext($driver->binding(), CallConsumer::Storefront, RequestOrigin::Interactive, $deadline, new RequestBudget(1), $this->clock, Runtime::limiter(CallConsumer::Storefront), reserveRead: $reserveRead);
            return [$read($context), $context, $started, $this->clock->now()];
        });
    }

    /** $admit's result, asked again while the account is busy; null when it stays busy. A used share of the day is thrown: waiting can't help. */
    private function admission(AccountBinding $binding, \Closure $admit): mixed
    {
        $admitUntil = $this->clock->now()->modify('+'.self::ADMISSION_SECONDS.' seconds');
        for ($wait = 0; ; $wait++) {
            try { return $admit(); }
            catch (RegistrarDown) { return null; } // The registrar is not answering: busy at once, with no wait for a slot.
            catch (ReadDeferred $deferred) { if ($deferred->today()) { throw $deferred; } }
            if ($wait >= self::ADMISSION_WAITS) { return null; }
            $this->waitForRead();
            if ($this->clock->now() >= $admitUntil) { return null; }
        }
    }

    private function project(array $row, bool $transferOnly, array|ReadDeferred|null $answer, ?SearchAnswers $answers): array|\Closure
    {
        $base = $row['base'];
        if (!is_array($answer)) { return $this->busy($base, $answer); }
        [$r, $context, $started, $answered] = $answer; // A late answer is judged when its read returned.
        $context->binding->requireMatch($r->binding);
        $this->catalogue()?->validate($row['selection']);
        if ($r->disposition !== Disposition::Accepted || $answered >= $context->deadline) {
            // Safe diagnostics only: whether the answer came too late, and the read's disposition.
            \Illuminate\Support\Facades\Log::warning('Domains search failed.',[...CartHandoffFailure::context(new EligibilityUnconfirmed($r->registrarCode),'search'),
                'read_disposition' => $r->disposition->value, 'deadline_passed' => $answered >= $context->deadline,
                'seconds' => $answered->getTimestamp() - $started->getTimestamp()]);
            return $transferOnly?$this->transferRefusal($base):$this->unchecked($base);
        }
        $result = $this->answered($row, $transferOnly, $r->evidence(), $answers);
        if (!is_array($result) || $result['status'] !== 'error') { $answers?->keepAvailability($row['selection']->fingerprint, $row['name'], $r->evidence()); }
        return $result;
    }

    /** The row for an accepted answer, just read or kept: today's offers, prices and transfer terms over what the registrar said. */
    private function answered(array $row, bool $transferOnly, Evidence $evidence, ?SearchAnswers $answers): array|\Closure
    {
        ['name' => $name, 'base' => $base, 'offers' => $offers, 'transfer' => $transfer, 'suggestion' => $suggestion] = $row;
        if ($evidence->premium === true) { return $transferOnly ? $this->transferRefusal($base, 'premium') : [...$base, 'status' => 'premium']; }
        // A taken name may have no registration price class. On Transfer, require the transfer read’s own class below.
        if (!$transferOnly && $evidence->available === false && $evidence->premium === null) { return $base; }
        if ($evidence->available === null || ($evidence->available && $evidence->premium !== false)) { return $transferOnly?$this->transferRefusal($base):$this->unchecked($base,answered:true); }
        if ($evidence->available) {
            if ($transferOnly) { return $this->transferRefusal($base, 'transfer_not_registered'); }
            $offers = array_filter($offers, $evidence->allowsRegistrationTerm(...), ARRAY_FILTER_USE_KEY);
            if (!$offers) { return [...$base, 'status' => 'held']; }
            $facts = TermFacts::of($offers); $term = $facts->pick(null);
            return [...$base, 'status' => 'available', 'price' => $offers[$term]['price'], 'renew' => $offers[$term]['renew'],
                'term' => $term, 'terms' => array_map(static fn ($offer) => $offer['price'], $offers), 'facts' => $facts];
        }
        // The typed name's transfer read needs the account's read slot, so checkAll() runs it once the search's reads are done.
        return $transfer && !$suggestion ? fn () => $this->transferResult($name, $transfer, $base, $transferOnly, registrationTaken: !$transferOnly, answers: $answers, reserveRead: $row['reserveRead']) : $base;
    }

    /** Transfer eligibility has its own registrar/RDAP checks; registration term gates grant no authority here. */
    private function transferResult(string $name, array $transfer, array $base, bool $transferOnly, bool $registrationTaken = false, ?SearchAnswers $answers = null, ?\Closure $reserveRead = null): array
    {
        $account = $transfer['selection']->fingerprint;
        $kept = $answers?->transfer($account, $name);
        try {
            if ($kept instanceof TransferRestriction) { throw $kept; }
            if ($kept) {
                $this->catalogue()?->validate($transfer['selection'], name: $name);
            } else {
                $this->eligibility->observe($name, $transfer['selection'], ['storefront'], consumer: CallConsumer::Storefront, reserveRead: $reserveRead);
                $answers?->keepTransfer($account, $name, true);
            }
            return [...$base, 'status' => 'transferable', 'price' => $transfer['price'], 'cents' => TermFacts::of([$transfer])->totals[1], 'renew' => $transfer['renew'], 'term' => 1];
        } catch (VisitorLimitReached $limit) {
            return $registrationTaken ? $base : throw $limit;
        } catch (ReadDeferred $deferred) {
            return $registrationTaken ? $base : $this->busy($base, $deferred);
        } catch (\Throwable $error) {
            if ($error instanceof TransferRestriction && $kept === null) { $answers?->keepTransfer($account, $name, $error); }
            if ($transferOnly) {
                // Only known local reason codes can reach customers, never exception/provider text.
                $reason = $error instanceof WriteHeld ? $error->reason : ($error instanceof TransferRestriction ? $error->getMessage()
                    : ($error::class === \DomainException::class && $error->getMessage() === TransferPrecheck::ENDING_REFUSED ? 'ending' : null));
                return $this->transferRefusal($base, $reason, $error instanceof TransferRestriction ? ($error->appliedDays ?? [60, 60]) : [60, 60],
                    $error instanceof TransferRestriction ? $error->retryAt : null, $error instanceof TransferRestriction && $error->registrarLocked, $transfer['price']);
            }
        }
        return $base;
    }

    /** Fixed public wording; an unknown refusal remains unknown and offers a safe next step. */
    private function transferRefusal(array $base, ?string $reason = null, array $days = [60, 60], ?\DateTimeImmutable $retryAt = null, bool $registrarLocked = false, ?string $price = null): array
    {
        $until = $retryAt ? ' Try transferring it after '.StaffTime::day(StaffTime::local($retryAt->getTimestamp())).'.' : ' Wait for the transfer lock to end.';
        $message = match ($reason) {
            'transfer_locked' => 'Unlock this domain at your current registrar.',
            'transfer_creation_lock' => 'This domain was registered less than '.$days[0].' days ago.'.$until,
            'transfer_previous_lock' => 'This domain was transferred less than '.$days[1].' days ago.'.$until,
            'transfer_not_registered' => 'This domain isn’t registered. Check the spelling, or register it here.',
            'local_unavailable' => 'This domain can’t be transferred here.',
            'ending', TransferPrecheck::ENDING_REFUSED => TransferWay::refusal($base['tld']).' Renew at your current registrar.',
            'transfer_pending' => 'A transfer is already in progress. Wait for it to finish, then try again.',
            'transfer_redemption' => 'This domain is in redemption. Restore it at your current registrar before transferring it.',
            'transfer_pending_delete' => 'This domain is pending deletion. Contact your current registrar about recovery before transferring it.',
            'transfer_maximum_term' => 'A transfer would exceed this domain’s maximum registration term.',
            'premium', 'premium_name' => 'We don’t offer transfers for premium domains.',
            'registrar_read_failed' => 'The registrar didn’t confirm whether this domain can transfer. Try again in a few minutes.',
            default => 'We couldn’t check this transfer right now. Try again in a few minutes.',
        };
        $dated = $registrarLocked && in_array($reason, ['transfer_creation_lock', 'transfer_previous_lock'], true);
        if ($dated) { $message .= ' Unlock this domain at your current registrar before transferring it.'; }
        $known = in_array($reason, ['transfer_locked', 'transfer_creation_lock', 'transfer_previous_lock', 'transfer_not_registered',
            'local_unavailable', 'ending', TransferPrecheck::ENDING_REFUSED, 'transfer_pending', 'transfer_redemption', 'transfer_pending_delete',
            'transfer_maximum_term', 'premium', 'premium_name'], true);
        $wait = in_array($reason, ['transfer_creation_lock', 'transfer_previous_lock', 'transfer_pending'], true);
        // The customer or the calendar ends these, and the transfer then costs this.
        $later = $price !== null && in_array($reason, ['transfer_locked', 'transfer_creation_lock', 'transfer_previous_lock'], true);
        $action = in_array($reason, ['transfer_locked', 'transfer_redemption', 'transfer_pending_delete'], true);
        return [...$base, 'status' => !$known ? 'transfer_unconfirmed' : ($wait ? 'transfer_wait' : 'transfer_refused'),
            'refusalTone' => $reason === 'transfer_pending' ? 'prog' : (($action || $wait) ? 'warn' : 'off'), 'message' => $message, 'locked' => $dated || $reason === 'transfer_locked', 'register' => $reason === 'transfer_not_registered',
            'support' => !$known || in_array($reason, ['local_unavailable', 'ending', TransferPrecheck::ENDING_REFUSED, 'transfer_maximum_term', 'premium', 'premium_name'], true),
            ...($later ? ['price' => $price, 'term' => 1] : [])];
    }

    /** A name nobody was asked about. The page asks again by itself, except once the day's checks are used up. */
    private function busy(array $base, ?ReadDeferred $deferred): array
    { return [...$base, 'status' => 'busy', ...($deferred?->today() ? ['today' => true, 'message' => self::LIMIT_REACHED]
        : (($base['transferPage'] ?? false) ? ['message' => TransferWay::UNCHECKED] : []))]; }

    /** A failed registrar check always says why and what to do next. */
    /** $answered: the registrar replied in time but left out whether the name is premium or free. */
    private function unchecked(array $base, bool $answered = false): array
    {
        return [...$base, 'status' => 'error', 'support' => true,
            'message' => $answered ? 'The registrar’s answer for this name was incomplete. Retry in a minute.'
                : 'We couldn’t get an answer from the registrar for this name. Retry in a minute.'];
    }

    /** The visitor's or the shop's checks of the day are used up. */
    public const LIMIT_REACHED = 'We’ve reached the limit for domain checks. Try again later.';
    /** One search request may read for this long in all (its route lock covers it). Enom TEST sometimes needs more than 10 seconds to answer a Check. */
    public const SEARCH_SECONDS = 20;
    /** Admission waits for one search: up to 25 short waits and 4 seconds, leaving the rest of the search deadline for the read. */
    private const ADMISSION_WAITS = 25;
    private const ADMISSION_SECONDS = 4;
    /** Short pause while another read holds the slot; no provider call or lock is held. */
    protected function waitForRead(): void { usleep(150000); }

    /** The current seller's registration offers for an ending, by years (search and the price list read TermFacts of
     * them). A held term does not imply an unavailable longer term. */
    private function registerOffers(array $display): array
    {
        $offers = [];
        foreach (TermSupport::years() as $term) {
            if (isset($display['register:'.$term])) { $offers[$term] = $display['register:'.$term]; }
        }
        return $offers;
    }

    /** Native cart input for a registration. Pass the cents shown at Check so admission can reject a changed quote. */
    public static function registrationConfig(string $domain, string $quotedCents): array
    {
        return ['domain' => $domain, CartAdmission::QUOTED_TOTAL => $quotedCents];
    }

    /** Server-only resolution; links and forms never carry native identities. Cart admission rechecks independently. */
    public function offer(string $ending, string $action, int $term): array
    {
        return ($this->catalogue() ?? throw new \DomainException(FreshInstallation::MESSAGE))->offer($ending, $action, $term);
    }
}
