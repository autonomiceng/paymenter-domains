<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

use App\Models\{Server, Setting};
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts, CatalogueActivation, Context, OfferState, Query};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\{Models\Account, Models\SalesPolicy, Models\Tld, Money\MoneyDisplay};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, RetailLine};

/** Public prices come only from the daily table. Checkout and invoice payment use OfferAdmission. */
final class AcquisitionOffers
{
    public const OFFER_UNAVAILABLE = OfferAdmission::OFFER_UNAVAILABLE;
    private readonly OfferAdmission $admission;

    /** Endings per catalogue read: memory grows with it, and each batch costs one fixed set of queries. Pages keep
     * their query budget at 200 with ten registration and renewal prices each. Price checks retain more per row. */
    private const BATCH = 200;
    private const CHECK_BATCH = 50;

    public function __construct(private readonly CallerPorts $ports, private readonly AccountBindings $bindings,
        private readonly NativeCatalogue $native)
    { $this->admission = new OfferAdmission($ports, $bindings, $native); }

    /** A payment-only view; checkout and provider admission retain their processing gate. */
    public function forIssuedInvoice(): self
    { return new self($this->ports->forIssuedInvoice(),$this->bindings,$this->native); }

    public function selection(string $ending, string $action, int $term): SaleSelection
    { return $this->admission->selection($ending, $action, $term); }

    public function offer(string $ending, string $action, int $term): array
    { return $this->offers([[$ending, $action, $term]])[0]; }

    /** Local reads only: true when staff took this account's sale of the ending off sale. */
    public function offSale(int $serverId, string $ending, string $action, int $term): bool
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Sale checks require unlocked reads.'); }
        $b = AccountBindings::binding(Account::where('server_id', $serverId)->sole());
        return $this->ports->loadBatch([new Query($b, [$ending], $action, $term)], Context::Public)[0][0]->closed();
    }

    public function checkoutSelection(string $name, string $ending, string $action, int $term, ?SaleSelection $previous, CheckoutRefreshBudget $batch, int $serverId, string $fingerprint): SaleSelection
    { return $this->admission->checkoutSelection($name, $ending, $action, $term, $previous, $batch, $serverId, $fingerprint); }

    public function paymentSelection(SaleSelection $frozen, string $name, string $ceiling, string $total): SaleSelection
    { return $this->admission->paymentSelection($frozen, $name, $ceiling, $total); }

    public function listedRetail(SaleSelection $s): string
    { return $this->admission->listedRetail($s); }

    public function transfersOn(string $ending): bool
    { try { $this->offer($ending, 'transfer', 1); return true; } catch (\DomainException) { return false; } }

    public function offers(array $requests): array
    { return $this->admission->offers($requests); }

    public function admit(array $selections): array
    { return $this->admission->admit($selections); }

    public function validate(SaleSelection $selection, bool $locked = false, ?string $name = null): void
    { $this->admission->validate($selection, $locked, $name); }

    /** Per-invocation display only. Shared evaluator and batched native mapping, never cart authority. */
    public function display(array $endings, ?array &$transferOpen = null): array
    {
        $result = [];
        foreach ($this->displayEach($endings, $transferOpen) as $name => $offers) { $result[$name] = $offers; }
        return $result;
    }

    /** display(), one ending at a time: a whole-catalogue reader keeps only what it needs from each ending, never
     * every ending's native models at once. An ending's transferOpen entry is set before it is yielded.
     * $first: how many endings of an account to read first, for a caller that may stop early. */
    public function displayEach(array $endings, ?array &$transferOpen = null, ?int $first = null): \Generator
    {
        $generation = CatalogueActivation::generation(); $current = null; $offers = [];
        foreach ($this->eligibleRows($endings, transferOpen: $transferOpen, first: $first) as $offer) {
            extract($offer);
            if ($name !== $current) {
                if ($offers) { yield $current => $offers; }
                $current = $name; $offers = [];
            }
            if (($mismatch = self::nativePriceMismatch($product, $plan)) !== null) {
                try {
                    $day = app(Clock::class)->now()->format('Y-m-d');
                    if (Cache::add('domains.price-mismatch.'.$name.'.'.$price->action.'.'.$price->term.'.'.$day, true, 86400)) {
                        logger()->warning('Domain acquisition price mismatch; term hidden.',
                            ['tld' => $name, 'action' => $price->action, 'term' => $price->term,
                                'catalogue' => $price->retail, 'plan' => $mismatch]);
                    }
                } catch (\Throwable) { /* Diagnostics must not withdraw healthy sibling terms. */ }
                continue;
            }
            $revision = $row->decision->revision;
            $s = new SaleSelection($name, $b->serverId, $b->registrarKey, $b->fingerprint,
                $revision->selection, $price->action, $price->term, 'USD', $price->id, $price->revision,
                ['generation' => $generation, 'credential' => $credential, 'revision' => get_object_vars($revision),
                    'retail' => $price->retail, 'renewal' => $annual->retail]);
            $offers[$key] = ['selection' => $s, 'product' => $product, 'plan' => $plan,
                'price' => MoneyDisplay::charge($price->retail), 'renew' => MoneyDisplay::charge($annual->retail)];
        }
        if ($offers) { yield $current => $offers; }
    }

    /** Catalogue eligibility BEFORE native filtering. Local reads only; no warning/cache writes. */
    public function priceMatches(?array $endings = null, ?int $serverId = null): array
    {
        $result = [];
        foreach ($this->eligibleRows($endings ?? SalesPolicy::orderBy('tld')->pluck('tld')->all(), $serverId, batch: self::CHECK_BATCH) as $offer) {
            $price = $offer['price'];
            $result[] = ['tld' => $offer['name'], 'action' => $price->action, 'term' => $price->term,
                'catalogue' => $price->retail, 'plan' => $offer['plan']?->id,
                'mismatch' => self::nativePriceMismatch($offer['product'], $offer['plan'])];
        }
        return $result;
    }

    /** After a feed/publication turn, check only its selected endings; one warning per mismatch. */
    public function warnPriceMismatches(array $endings, int $serverId): void
    {
        foreach ($this->priceMatches($endings, $serverId) as $row) {
            if ($row['mismatch'] !== null) { logger()->warning('Domain acquisition price mismatch after catalogue publication.', $row); }
        }
    }

    /** The native plan prices are the published retail, so only the plan's own sale terms can be wrong. */
    public static function nativePriceMismatch(?\App\Models\Product $product, ?\App\Models\Plan $plan): ?string
    {
        if (!$product || !$plan) { return 'Missing, duplicate or invalid native product/annual plan.'; }
        if ($product->stock !== null) { return 'Native product has limited stock.'; }
        $prices = $plan->prices->where('currency_code', 'USD');
        if ($prices->count() !== 1) { return 'Expected one USD price; found '.$prices->count().'.'; }
        try {
            $usd = $prices->sole(); $amount = RetailLine::decimal($usd->price); $setup = RetailLine::decimal($usd->setup_fee);
            return $setup === '0.00' ? null : MoneyDisplay::charge($amount).'; setup '.MoneyDisplay::charge($setup).'.';
        } catch (\DomainException) { return 'Invalid native USD amount or setup fee.'; }
    }

    /** Evaluate every catalogue-supported acquisition term under the current public gates. Endings are read in
     * batches that are released before the next one, so a whole-catalogue read stays within a fixed memory size.
     * A database error always leaves: a caller must never take it for an ending nobody sells. */
    private function eligibleRows(array $endings, ?int $serverId = null, ?array &$transferOpen = null, int $batch = self::BATCH, ?int $first = null): \Generator
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Display requires unlocked reads.'); }
        $policies = SalesPolicy::whereIn('tld', $endings)->when($serverId !== null, static fn ($q) => $q->where('server_id', $serverId))->get();
        $ids = $policies->pluck('server_id')->filter()->unique();
        $accounts = Account::whereIn('server_id', $ids)->get()->keyBy('server_id');
        $settings = $transferOpen === null ? null : Setting::where('settingable_type', (new Server)->getMorphClass())
            ->whereIn('settingable_id', $ids)->where('key', TransferPrecheck::ENDINGS_KEY)->get()->keyBy('settingable_id');
        $now = app(Clock::class)->now();
        foreach ($policies->groupBy('server_id') as $id => $group) {
            try {
                $b = AccountBindings::binding($accounts[$id]);
                $credential = $this->bindings->offerCredentialRevision($b);
            } catch (\PDOException $error) { throw $error; } catch (\Throwable) { continue; /* Missing/disabled/invalid account withdraws only its own endings. */ }
            try { $savedEndings = $settings?->get($id)?->value; }
            catch (\Throwable) { $savedEndings = ''; }
            $names = $group->pluck('tld')->all();
            foreach (array_filter([array_slice($names, 0, $first ?? 0), ...array_chunk(array_slice($names, $first ?? 0), $batch)]) as $names) {
                $offers = $native = null; // the batch before this one
                $tlds = Tld::where('server_id', $id)->whereIn('tld', $names)->get()->keyBy('tld');
                try { $offers = $this->ports->displayBatch([new Query($b, $names, 'register')])[0]; }
                catch (\PDOException $error) { throw $error; } catch (\Throwable) { continue 2; /* An unreadable account withdraws only its own remaining endings. */ }
                // Only endings with something on sale need their products, plans and plan prices.
                $selling = array_filter($offers, static fn ($rows) => array_filter($rows, static fn ($row) => $row->decision->available && $row->decision->action !== 'renew'));
                $native = $this->native->displayBatch($tlds->intersectByKeys($selling)->all());
                foreach ($offers as $name => $rows) {
                    $tld = $tlds[$name] ?? null;
                    if ($settings !== null && ($rows['transfer:1'] ?? null)?->transferOpen($savedEndings, $now)) {
                        $transferOpen[$name] = true;
                    }
                    foreach ($rows as $key => $row) {
                        if ($row->decision->action === 'renew') { continue; }
                        try {
                            $price = $row->price(); $annual = $rows['renew:1']->price();
                            $action = $price->action; $term = $price->term;
                            $product = $native[$tld->id][$action]['product'] ?? null;
                            $plan = $native[$tld->id][$action]['plans'][$term] ?? null;
                            yield compact('name', 'key', 'b', 'credential', 'row', 'price', 'annual', 'product', 'plan');
                        } catch (\Throwable) { /* This ending/term is unavailable; keep healthy siblings. */ }
                    }
                }
            }
        }
    }

    /** Contact validation consumes the independently observed registry schema, never old TLD facts.
     * A transient copy keeps native contact/tax/owner validation intact without a legacy write. */
    public function contactTld(Tld $tld): Tld
    {
        $facts = OfferState::facts($tld->catalogue_facts);
        if (!$facts || !RegistryInputs::supported($tld->registrar_key, $tld->tld, $facts->registryFields)) {
            throw new \DomainException('Current registry details unavailable.');
        }
        $copy = clone $tld; $copy->registry_fields = $facts->registryFields;
        return $copy;
    }

    /** Writer commits advance the shared display revision (including pending publication/facts).
     * Hits read account state only; raw unrevisioned offer maintenance retains the display TTL bound.
     * Encrypted credential/enrollment/settings bytes fence rotation even when the account is unavailable. */
    public function cacheFence(): string
    {
        $ids = SalesPolicy::distinct()->pluck('server_id')->filter()->all();
        $accounts = Account::whereIn('server_id', $ids)->orderBy('id')->get()
            ->map(static fn (Account $account) => $account->authorityStampAttributes())->all();
        $rows = [$accounts]; $servers = (new \App\Models\Server)->getTable();
        foreach ([$servers, 'settings'] as $table) {
            $query = DB::table($table);
            if ($table === 'settings') { $query->where('settingable_type', (new \App\Models\Server)->getMorphClass())->whereIn('settingable_id', $ids); }
            else { $query->whereIn('id', $ids); }
            $rows[] = $query->orderBy('id')->get()->map(static fn ($r) => (array)$r)->all();
        }
        return hash('sha256', OfferState::json([CatalogueActivation::generation(), $rows]));
    }
}
