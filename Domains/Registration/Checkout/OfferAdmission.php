<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts, CatalogueActivation, Context, Cost, OfferState, Pricing, Query, Retail, Revision};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PricingRule, RetailLine};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Dispatch\CallConsumer};
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferReader;
use Paymenter\Extensions\Servers\Domains\Contracts\{AcquisitionPriceReader, Clock, ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\{
    Action, Query as OrderQuery, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Models\{Account, SalesPolicy, Tld};
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;

/** Registration and transfer share the same seller, quote and price checks. Native checkout takes its locks
 * before admit() locks the catalogue for the whole batch. */
final readonly class OfferAdmission
{
    public const OFFER_UNAVAILABLE = 'Offer unavailable.';

    public function __construct(private CallerPorts $ports, private AccountBindings $bindings, private NativeCatalogue $native) {}

    public function selection(string $ending, string $action, int $term): SaleSelection
    { return $this->offers([[$ending, $action, $term]])[0]['selection']; }

    /**
     * What each cart line buys now, from one set of local reads for all of them. `closed`: staff took the sale away.
     * `selection`: the offer at the saved prices, null while a cost is out of date (checkoutSelection() asks for that
     * price) or when any line is closed, because the caller removes those first.
     *
     * @param array<array-key, array{tld: Tld, action: string, term: int}> $mappings
     * @return array<array-key, array{closed: bool, selection: ?SaleSelection}>
     */
    public function lines(array $mappings): array
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Cart offers require unlocked reads.'); }
        if (!$mappings) { return []; }
        return AccountPageReads::during(function () use ($mappings): array {
            $tlds = array_column($mappings, 'tld'); $queries = $lines = $seeds = [];
            $accounts = Account::whereIn('server_id', array_column($tlds, 'server_id'))->get()->keyBy('server_id');
            $policies = SalesPolicy::whereIn('tld', array_column($tlds, 'tld'))->get()->keyBy('tld');
            foreach ($mappings as ['tld' => $tld, 'action' => $action, 'term' => $term]) {
                $queries[] = new Query(AccountBindings::binding($accounts[$tld->server_id]), [$tld->tld], $action, $term);
            }
            $rows = $this->ports->loadBatch($queries, Context::Public);
            foreach (array_keys($mappings) as $i => $key) { $lines[$key] = ['closed' => $rows[$i][0]->closed(), 'selection' => null]; }
            if (in_array(true, array_column($lines, 'closed'), true)) { return $lines; }
            $now = app(Clock::class)->now();
            foreach (array_keys($mappings) as $i => $key) {
                ['tld' => $tld, 'action' => $action, 'term' => $term] = $mappings[$key]; $b = $queries[$i]->binding; $policy = $policies[$tld->tld];
                if ((int) $policy->server_id !== $b->serverId || $policy->account_fingerprint !== $b->fingerprint
                    || $policy->registrar_key !== $b->registrarKey) { throw new \DomainException('Seller changed.'); }
                foreach ($rows[$i][0]->pricingInputs() as $cost) { if (!$cost?->fresh($now)) { continue 2; } }
                $seeds[$key] = new SaleSelection($tld->tld, $b->serverId, $b->registrarKey, $b->fingerprint, $policy->revision, $action, $term, 'USD', 0, 0);
            }
            if (!$seeds) { return $lines; }
            $native = $this->native->displayBatch($tlds);
            foreach (array_combine(array_keys($seeds), $this->load(array_values($seeds), false, false)) as $key => ['selection' => $selection]) {
                ['product' => $product, 'plans' => $plans] = $native[$mappings[$key]['tld']->id][$selection->action] ?? ['product' => null, 'plans' => []];
                if (AcquisitionOffers::nativePriceMismatch($product, $plans[$selection->term] ?? null) !== null) { throw new \DomainException(self::OFFER_UNAVAILABLE); }
                $lines[$key]['selection'] = $selection;
            }
            return $lines;
        });
    }

    /** Checkout alone may repair stale prices. Public/search offers remain daily-table only. */
    public function checkoutSelection(string $name, string $ending, string $action, int $term, ?SaleSelection $previous, CheckoutRefreshBudget $batch, int $serverId, string $fingerprint, ?ReadLimiter $limiter = null): SaleSelection
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Order quotes require unlocked reads.'); }
        if (!in_array($action, ['register', 'transfer'], true) || $action === 'transfer' && $term !== 1) { throw new \DomainException('Acquisition term unavailable.'); }
        if (isset($previous?->catalogue['order_quote'])) {
            try {
                $quote = $this->orderQuote($previous);
                if ($quote['name'] !== $name || $previous->action !== $action) { throw new \DomainException('Order quote name changed.'); }
                $this->validate($previous); return $previous;
            } catch (\DomainException) { /* Expired or changed local evidence needs a new quote. */ }
        }
        $policy = SalesPolicy::where('tld', $ending)->sole();
        $account = Account::where('server_id', $serverId)->sole(); $b = AccountBindings::binding($account);
        if ($b->fingerprint !== $fingerprint || !$this->ports->issuedInvoice && ((int) $policy->server_id !== $serverId
            || $policy->account_fingerprint !== $b->fingerprint || $policy->registrar_key !== $b->registrarKey)) { throw new \DomainException('Seller changed.'); }
        $seed = new SaleSelection($ending, $b->serverId, $b->registrarKey, $b->fingerprint, $policy->revision, $action, $term, 'USD', 0, 0);
        $rows = $this->ports->loadBatch([new Query($b, [$ending], $action, $term), new Query($b, [$ending], 'renew')], Context::Public);
        [$acquire, $renew] = [$rows[0][0], $rows[1][0]];
        $observations = $acquire->pricingInputs();

        $clock = app(Clock::class);
        $current = true;
        foreach ($observations as $cost) { if (!$cost?->fresh($clock->now())) { $current = false; } }
        if ($current) {
            return $this->offers([[$ending, $action, $term]], $serverId)[0]['selection'];
        }
        $tld = Tld::where(['server_id' => $b->serverId, 'tld' => $ending])->sole();
        $rule = Pricing::rule($tld);
        $stamp = ['binding' => [$b->serverId, $b->registrarKey, $b->fingerprint, $ending, $action, $term],
            'generation' => CatalogueActivation::generation(), 'credential' => $this->bindings->offerCredentialRevision($b),
            'revision' => get_object_vars($acquire->decision->revision), 'prices' => [$acquire->identity(), $renew->identity()], 'rule' => $rule];
        $costs = $retail = []; $driver = null;
        try {
            foreach ($observations as $cost) {
                if (!$cost?->enabled) { throw new \DomainException('Order price unavailable.'); }
                if ($cost->fresh($clock->now())) { continue; }
                // A successful first quote survives a pacing deferral on the second read.
                $key = 'domains.order-price.'.hash('sha256', OfferState::json([$name, $stamp, $cost->key()]));
                $saved = Cache::get($key);
                $fresh = is_array($saved) ? OfferState::cost($saved) : null;
                if (!$fresh?->fresh($clock->now())) {
                    $driver ??= $this->bindings->reader($b->serverId); $b->requireMatch($driver->binding());
                    $q = new OrderQuery($name,
                        Action::from($cost->action), $cost->term);
                    $deadline = $clock->now()->modify('+'.min(10000, $batch->remainingMilliseconds()).' milliseconds');
                    $context = new RequestContext($b, $this->ports->issuedInvoice ? CallConsumer::Cart : CallConsumer::shopper(),
                        RequestOrigin::Interactive, $deadline,
                        new RequestBudget(3), $clock, $limiter ?? Runtime::limiter());
                    $result = $driver instanceof AcquisitionPriceReader ? $driver->acquisitionQuote($q, $context) : $driver->quote($q, $context);
                    $batch->remainingMilliseconds();
                    $fresh = Cost::advisory($result, $b, $q, $ending, $clock->now());
                    if ($clock->now() >= $deadline) { throw new CheckoutRefreshTimeout; }
                    Cache::put($key, OfferState::encodeCost($fresh), 300);
                }
                $costs[$cost->key()] = OfferState::encodeCost($fresh);
                $observations[$cost->key()] = $fresh;
            }
            foreach ($observations as $key => $cost) { $retail[$key] = Retail::quote($cost, $rule, $observations); }
            $token = bin2hex(random_bytes(32));
            Cache::put('domains.order-quote.'.$token, [...$stamp, 'name' => $name, 'costs' => $costs, 'retail' => $retail,
                'native_retail' => $acquire->listedRetail()], 300);
            $seed = new SaleSelection(...[...get_object_vars($seed), 'catalogue' => ['order_quote' => $token]]);
            return $this->load([$seed], false, false)[0]['selection'];
        }
        catch (\DomainException $e) {
            $quoted = $costs[$acquire->observation()?->key()] ?? null;
            throw $quoted === null ? $e : new OrderQuoteRefused($e, OfferState::cost($quoted));
        }
    }

    /** Pending invoices outlive cart quotes and staff saves. Recheck the same sale against the current offer:
     * same seller, account, action, term and currency, still sold now, and the current cost within both the
     * issued total and the frozen spending ceiling. Revisions and retail may move; the issued amount stands. */
    public function paymentSelection(SaleSelection $frozen, string $name, string $ceiling, string $total): SaleSelection
    {
        try {
            $current = $this->checkoutSelection($name, $frozen->tld, $frozen->action, $frozen->term, $frozen,
                new CheckoutRefreshBudget, $frozen->serverId, $frozen->fingerprint);
        } catch (\DomainException $e) {
            $this->costRefusal($frozen, $name, $ceiling, $total, $e instanceof OrderQuoteRefused ? $e->cost : null); throw $e;
        }
        $sale = static fn (SaleSelection $s) => [$s->tld, $s->serverId, $s->registrar, $s->fingerprint, $s->action, $s->term,
            $s->currency, $s->catalogue['generation'] ?? null, $s->catalogue['credential'] ?? null];
        if ($sale($frozen) !== $sale($current)) { throw new \DomainException('Seller or account changed.'); }
        $price = $this->load([$current], false, true)[0]['snapshot'];
        if (!self::fits($price->wholesale, $ceiling, $total)) { throw new PaymentPriceChanged($name); }
        return $current;
    }

    /** The registrar cost fits both the issued total and the spending ceiling frozen with it. */
    public static function fits(string $cost, string $ceiling, string $total): bool
    { return PricingRule::covers($total, $cost) && PricingRule::units($cost) <= PricingRule::units($ceiling); }

    /** A refused current offer whose fresh cost (daily table, or this request's refreshed quote) no longer fits
     * the invoice is a price change (a fixed retail below the new cost, for example), not a temporary stop.
     * Staff or seller stops keep their own refusal. */
    private function costRefusal(SaleSelection $s, string $name, string $ceiling, string $total, ?Cost $quoted = null): void
    {
        try {
            $b = AccountBindings::binding(Account::where('server_id', $s->serverId)->sole());
            if ($b->fingerprint !== $s->fingerprint || $b->registrarKey !== $s->registrar) { return; }
            $row = $this->ports->loadBatch([new Query($b, [$s->tld], $s->action, $s->term)], Context::Public)[0][0];
            $cost = $row->closed() ? null : ($quoted ?? $row->observation());
        } catch (\Throwable) { return; }
        if ($cost?->enabled && $cost->total !== null && $cost->fresh(app(Clock::class)->now()) && !self::fits($cost->total, $ceiling, $total)) {
            throw new PaymentPriceChanged($name);
        }
    }

    /** Native list row still has to match its original publication, even for a cart-only quote. */
    public function listedRetail(SaleSelection $s): string
    { return isset($s->catalogue['order_quote']) ? $this->orderQuote($s)['native_retail'] : $s->catalogue['retail']; }

    private function orderQuote(SaleSelection $s): array
    {
        $token = $s->catalogue['order_quote'] ?? '';
        $quote = is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token) ? Cache::get('domains.order-quote.'.$token) : null;
        if (!is_array($quote) || $quote['binding'] !== [$s->serverId, $s->registrar, $s->fingerprint, $s->tld, $s->action, $s->term]) {
            throw new \DomainException('Order quote expired or changed.');
        }
        return $quote;
    }

    /** Public batches resolve ONLY the selected account, never a cheaper candidate. $serverId: the account an order already names. */
    public function offers(array $requests, ?int $serverId = null): array
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Public offers require unlocked reads.'); }
        $selections = [];
        foreach ($requests as [$ending, $action, $term]) {
            $policy = SalesPolicy::where('tld', $ending)->sole();
            $account = Account::where('server_id', $serverId ?? $policy->server_id)->sole();
            $b = AccountBindings::binding($account);
            if ($serverId === null && ($b->fingerprint !== $policy->account_fingerprint || $b->registrarKey !== $policy->registrar_key)) { throw new \DomainException('Seller changed.'); }
            $selections[] = new SaleSelection($ending, $b->serverId, $b->registrarKey, $b->fingerprint,
                $policy->revision, $action, $term, 'USD', 0, 0);
        }
        $batch = $this->load($selections, false, false); $result = [];
        foreach ($batch as $i => $row) {
            $s = $row['selection']; $tld = Tld::where(['server_id' => $s->serverId, 'tld' => $s->tld])->sole();
            $product = $this->native->product($tld, $s->action);
            if (!$product || $product->stock !== null) { throw new \DomainException(self::OFFER_UNAVAILABLE); }
            $plan = $product->plans()->where('billing_period', $s->term)->sole(); $this->native->mapping($product, $plan);
            $native = $plan->prices()->where('currency_code', 'USD')->sole();
            if (RetailLine::decimal($native->setup_fee) !== '0.00') { throw new \DomainException('Native offer changed.'); }
            $result[] = ['selection' => $s, 'product' => $product, 'plan' => $plan,
                'price' => MoneyDisplay::charge($row['snapshot']->retail), 'renew' => MoneyDisplay::charge($row['renewal']->retail)];
        }
        return $result;
    }

    public function admit(array $selections): array
    {
        if (DB::transactionLevel() === 0) { throw new \LogicException('Admission requires native locks.'); }
        return $this->load($selections, true, true);
    }

    /** Receipt reuse and post-provider reads validate locally, without another provider call. */
    public function validate(SaleSelection $selection, bool $locked = false, ?string $name = null): void
    {
        if ($name !== null) { $this->requireQuoteName($selection, $name); }
        $this->load([$selection], $locked, true);
    }

    /** validate() outside locks for the names of one cart, from one set of reads. @param array<string, SaleSelection> $byName */
    public function validateAll(array $byName): void
    {
        foreach ($byName as $name => $selection) { $this->requireQuoteName($selection, (string) $name); }
        $this->load(array_values($byName), false, true);
    }

    private function requireQuoteName(SaleSelection $selection, string $name): void
    {
        if (isset($selection->catalogue['order_quote']) && $this->orderQuote($selection)['name'] !== $name) {
            throw new \DomainException('Order quote name changed.');
        }
    }

    private function load(array $selections, bool $locked, bool $expected): array
    {
        if (!$selections || count($selections) > 250) { throw new \DomainException('Invalid acquisition batch.'); }
        $queries = $bindings = $accounts = $credentials = [];
        foreach ($selections as $s) {
            $b = $accounts[$s->serverId] ??= AccountBindings::binding(Account::where('server_id', $s->serverId)->sole());
            if ($b->fingerprint !== $s->fingerprint || $b->registrarKey !== $s->registrar) { throw new \DomainException(OfferReader::BINDING_CHANGED); }
            $bindings[] = $b;
            $revision = $expected ? new Revision(...($s->catalogue['revision'] ?? throw new \DomainException('Refresh the domain offer.'))) : null;
            foreach ([[$s->action, $s->term], ['renew', 1]] as [$action, $term]) {
                $queries[] = new Query($b, [$s->tld], $action, $term, $s->currency, $revision ? [$s->tld => $revision] : []);
            }
        }
        $loaded = $this->ports->loadBatch($queries, $locked ? Context::Locked : Context::Public);
        // All servers/accounts are now locked in batch order, including other cart accounts.
        $generation = CatalogueActivation::generation(); $result = [];
        foreach ($selections as $i => $s) {
            $acquire = $loaded[2*$i][0]; $renew = $loaded[2*$i+1][0];
            $credential = $credentials[$s->serverId] ??= $this->bindings->offerCredentialRevision($bindings[$i]);
            $quote = isset($s->catalogue['order_quote']) ? $this->orderQuote($s) : null;
            if ($quote !== null) {
                $tld = Tld::where(['server_id' => $s->serverId, 'tld' => $s->tld])->sole();
                if ($quote['generation'] !== $generation || $quote['credential'] !== $credential
                    || $quote['revision'] !== get_object_vars($acquire->decision->revision)
                    || $quote['prices'] !== [$acquire->identity(), $renew->identity()]
                    || $quote['rule'] !== Pricing::rule($tld)) {
                    throw new \DomainException('Order quote authority changed.');
                }
                $costs = array_map(OfferState::cost(...), $quote['costs']);
                $now = app(Clock::class)->now();
                $acquire = $acquire->forOrder($costs, $quote['retail'], $now);
                $renew = $renew->forOrder($costs, $quote['retail'], $now);
            }
            $price = $acquire->price(); $annual = $renew->price();
            $fence = ['generation' => $generation, 'credential' => $credential,
                'revision' => get_object_vars($acquire->decision->revision), 'retail' => $price->retail,
                'renewal' => $annual->retail, ...($quote === null ? [] : ['order_quote' => $s->catalogue['order_quote']])];
            if ($expected && ($s->catalogue !== $fence || $s->priceId !== $price->id || $s->priceRevision !== $price->revision
                || $s->policyRevision !== $acquire->decision->revision->selection)) {
                throw new \DomainException('Refresh the domain offer.');
            }
            $selected = new SaleSelection($s->tld, $s->serverId, $s->registrar, $s->fingerprint,
                $acquire->decision->revision->selection, $s->action, $s->term, $s->currency, $price->id, $price->revision, $fence);
            $result[] = ['selection' => $selected, 'snapshot' => $price, 'renewal' => $annual];
        }
        return $result;
    }
}
