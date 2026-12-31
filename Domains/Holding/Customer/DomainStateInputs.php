<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use App\Enums\InvoiceTransactionStatus;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts;
use App\Models\{Credit, Invoice, InvoiceItem, InvoiceTransaction, Server, ServiceCancellation};
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalCycles, RenewalStop};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeCancellation;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDisplay};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
/** What DomainStates::project and OwnedDomains::pages read for a set of owned domains, in a fixed number of queries for up to 250 domains.
 * The Domains list loads a batch; the domain page loads its one domain and shares this reader between its parts, staff pages included.
 * It lives for one page. Reads only: no locks, writes or provider calls, and no check before a write asks it. */
final class DomainStateInputs
{
    private Collection $acquisitions, $cycles, $invoices, $items, $transactions, $cancel, $servers, $accounts;
    private AccountFacts $facts;
    private ?array $timing = null;
    /** @var array<int,true> ownedCycles() of these domains. */
    private array $owned = [];
    /** Invoice IDs with a recorded or processing payment. */
    private array $paying = [], $latestAttempts = [];
    /** @var array<int,RenewalAttempt> The current cycles' attempt facts by operation id, read once. */
    private array $renewals = [];
    /** @var Collection<int,int> Invoices whose money this page asks for, and what it has read (InvoiceMoney::reader). */
    private Collection $paid;
    private array $projected = [];
    private ?Collection $requests = null;
    private ?array $prices = null;
    /** @var array<int,array> DomainBilling::renewalChoices by domain id, kept from the check that offered Renew now. */
    public array $choices = [];
    /** @param array<int,Domain> $domains id => domain; @param array<int,\App\Models\Service> $services id => service */
    private function __construct(private array $domains, private array $services) {}
    /** The page's one reader of this domain. */
    public static function one(Domain $d): self
    { return AccountPageReads::get(__METHOD__, (int) $d->id, static fn () => self::of([$d])); }
    /** @param iterable<Domain> $domains */
    public static function of(iterable $domains): self
    { $domains = collect($domains)->keyBy('id'); return self::load($domains->all(), $domains->pluck('service')->filter()->keyBy('id')->all()); }
    /** Requests of these domains' current generation. */
    private static function current(array $ids): \Closure
    { return fn ($q) => $q->join('domains_domains as d', 'd.id', '=', 'domains_operations.domain_id')->whereIn('d.id', $ids)->whereColumn('d.authority_generation', 'domains_operations.authority_generation'); }
    public static function load(array $domains, array $services): self
    {
        $in = new self($domains, $services); $ids = array_keys($domains);
        $current = self::current($ids);
        $in->acquisitions = $ids ? Operation::withAcquisitionStep()->whereIn('id', Operation::selectRaw('max(domains_operations.id)')->tap($current)
            ->whereColumn('d.account_fingerprint', 'domains_operations.account_fingerprint')->whereIn('action', ['register', 'transfer'])->groupBy('domain_id'))
            ->limit(250)->get()->keyBy('domain_id') : collect();
        Operation::loadAcquisitionAttempts($in->acquisitions->each(fn ($op) => $op->setRelation('domain', $domains[$op->domain_id])),
            sends: $in->acquisitions->contains(fn ($op) => in_array($op->state, OperationEvent::UNSENT, true)));
        // The current cycle: the newest request under this expiry's renewal key or one of its replacements.
        $keys = array_map(fn ($d) => RenewalCycles::key($d), array_filter($domains, fn ($d) => $d->provider_expires_at !== null));
        // Groups of 25 domains keep the condition shallow: SQLite refuses one flat chain of 500 terms.
        $in->cycles = $keys ? Operation::whereIn('id', Operation::selectRaw('max(id)')->where('action', 'renew')->whereIn('domain_id', array_keys($keys))
            ->where(function ($q) use ($keys): void { foreach (array_chunk($keys, 25) as $group) { $q->orWhere(function ($q) use ($group): void {
                foreach ($group as $key) { $q->orWhereLike('operation_key', $key, caseSensitive: true)->orWhereLike('operation_key', $key.':replacement:%', caseSensitive: true); } }); } })
            ->groupBy('domain_id'))->limit(250)->get()->keyBy('domain_id') : collect();
        // Without an expiry nothing names the cycle, so its newest request in this generation stands for it.
        $missing = array_keys(array_diff_key($domains, $keys));
        if ($missing) { $in->cycles = $in->cycles->union(Operation::whereIn('id', Operation::selectRaw('max(domains_operations.id)')->tap($current)->whereIn('d.id', $missing)->where('action', 'renew')->groupBy('domain_id'))->limit(250)->get()->keyBy('domain_id')); }
        $cycleInvoices = $in->cycles->pluck('invoice_id')->filter()->all();
        // History can name older invoices. Bound those per domain, without dropping the order or current cycle.
        $renewals = Operation::select('invoice_id')->tap($current)->whereColumn('d.account_fingerprint', 'domains_operations.account_fingerprint')
            ->where('action', 'renew')->whereNotNull('invoice_id')->orderByDesc('domains_operations.updated_at')->orderByDesc('domains_operations.id')->groupLimit(100, 'domain_id');
        // Mixing a subquery and explicit keys with OR can scan every invoice. Fetch only the bounded keys.
        $invoiceIds = [...$cycleInvoices, ...$in->acquisitions->pluck('invoice_id')->filter(), ...$renewals->toBase()->pluck('invoice_id')];
        $in->invoices = $invoiceIds ? Invoice::whereKey($invoiceIds)->get()->keyBy('id') : collect();
        $in->paid = $in->acquisitions->filter(PendingOrder::readsOrderMoney(...))->concat($in->cycles->filter->moneyRecorded())->pluck('invoice_id');
        // An unpaid order's payments too: a cancelled order says nothing was charged only when no payment came in or is on its way.
        $ordered = $in->acquisitions->filter(fn ($op) => Operations::waitsForPayment($op) || $op->safe_code === UnpaidAcquisitionProof::CODE)->pluck('invoice_id')->filter()->all();
        $bills = array_values(array_unique([...$cycleInvoices, ...$ordered]));
        $in->items = InvoiceItem::whereIn('invoice_id', $bills)->get();
        $in->transactions = InvoiceTransaction::whereIn('invoice_id', $bills)->get();
        $in->paying = InvoiceMoney::movingInvoices($in->transactions);
        $in->latestAttempts = InvoiceMoney::latestAttempts($in->transactions);
        $serviceIds = array_map(fn ($d) => (int) $d->service_id, array_values($domains));
        $in->cancel = NativeCancellation::withIntents(ServiceCancellation::whereIn('service_id', $serviceIds)->get(), $serviceIds, true);
        // A renewal still being confirmed reads its account, domain and server for the registrar check.
        $waiting = $in->cycles->whereIn('state', OperationEvent::UNCONFIRMED)->each(fn ($op) => $op->setRelation('domain', $domains[$op->domain_id]));
        $in->servers = Server::with('settings')->whereIn('id', [...array_map(fn ($d) => $d->server_id, $domains), ...$waiting->pluck('server_id')->all()])->get()->keyBy('id');
        // One read of the current cycles' attempt facts serves every registrar check line on the page.
        $in->renewals = RenewalAttempt::loaded($in->cycles);
        $accounts = Account::whereIn('server_id', $in->servers->keys())->get();
        $in->facts = new AccountFacts($accounts, $in->servers);
        $in->accounts = $accounts->groupBy('server_id');
        $in->owned = self::ownedCycles($domains, $services, $in->cycles);
        return $in;
    }
    /** Domain ids whose renewal for this expiry billing won't replace. A retired or refunded one permits a replacement only when billing's proof holds over every request in the generation.
     * @param array<int,Domain> $domains id => domain  @param array<int,\App\Models\Service> $services id => service  @param Collection<int,Operation> $cycles domain id => newest renewal for this expiry  @return array<int,true> */
    public static function ownedCycles(array $domains, array $services, Collection $cycles): array
    {
        $owned = [];
        $retired = $cycles->filter(function ($op, $id) use ($domains, &$owned): bool {
            // One request that can't be read puts only its own domain under review, never the whole list.
            try { if (RenewalCycles::replacementCandidate($op, $domains[$id])) { return true; } } catch (DecryptException) {}
            $owned[$id] = true; return false;
        });
        if ($retired->isEmpty()) { return $owned; }
        $credits = Credit::whereIn('user_id', array_map(fn ($d) => $d->user_id, $domains))->where('currency_code', 'USD')->get()->keyBy('user_id');
        $ids = $retired->keys()->all();
        try {
            // Keep date validation in the shared proof; the writer computes the replacement number under locks.
            Operation::where('action', 'renew')->whereIn('domain_id', $ids)->chunkById(100, function ($ops) use ($credits, $domains, $services, &$owned): void {
                $invoices = $ops->pluck('invoice_id')->filter()->all();
                $chunk = ['invoices' => Invoice::whereIn('id', $invoices)->get()->keyBy('id'), 'items' => InvoiceItem::whereIn('invoice_id', $invoices)->get(),
                    'transactions' => InvoiceTransaction::whereIn('invoice_id', $invoices)->get()];
                $shared = ['invoice_peers' => InvoiceMoney::peers($invoices)]; // Read once here, or each proof reads its own.
                foreach ($ops->groupBy('domain_id') as $id => $group) {
                    $d = $domains[$id]; $group = $group->filter(fn ($op) => (int) $op->authority_generation === (int) $d->authority_generation)->values();
                    if ($group->isEmpty() || isset($owned[$id])) { continue; }
                    try { RenewalCycles::next(self::slice($d, $services[$d->service_id] ?? null, $group, $chunk) + $shared + ['credit' => $credits->get($d->user_id)]); }
                    catch (MissingAttributeException $bug) { throw $bug; } // A caller that read too few columns, not an answer about the domain.
                    catch (\Throwable) { $owned[$id] = true; }
                }
            });
        } catch (MissingAttributeException $bug) { throw $bug; } catch (\Throwable) { $owned += array_fill_keys($ids, true); }
        return $owned;
    }
    public function acquisition(Domain $d): ?Operation
    { return OwnedDomains::acquisition(collect(array_filter([$this->acquisitions->get($d->id)])), $d); }
    /** The owner's own invoice, or null. */
    public function invoice(?int $id, Domain $d): ?Invoice
    { $invoice = $this->invoices->get($id); return $invoice && (int) $invoice->user_id === (int) $d->user_id ? $invoice : null; }
    /** The newest payment attempt, from the same transaction batch as the renewal ledger. */
    public function paymentDeclined(Operation $cycle, Invoice $invoice): bool
    { return ($this->latestAttempts[$invoice->id]??null)===InvoiceTransactionStatus::Failed; }
    /** A payment for this invoice is on its way, so there is nothing to pay again. */
    public function paymentProcessing(Invoice $invoice): bool
    { return self::processing($this->transactions,$invoice); }
    /** The same rule on rows the caller read or locked. */
    public static function processing(Collection $transactions, Invoice $invoice): bool
    { return $transactions->where('invoice_id',$invoice->id)->contains('status',InvoiceTransactionStatus::Processing); }
    /** What an invoice still asks for, as its own page counts it, from the batch. */
    public function left(Invoice $invoice): string
    {
        foreach (['items' => $this->items, 'transactions' => $this->transactions] as $name => $rows) { $invoice->setRelation($name, $rows->where('invoice_id', $invoice->id)->values()); }
        return MoneyDisplay::charge((string) $invoice->remaining, $invoice->currency_code);
    }
    /** Invoice ids with a payment that succeeded or is processing, for PendingOrder::order. */
    public function paying(): array { return $this->paying; }
    /** Whether an unpaid or closed order's invoice was paid or took a payment, from the batch. */
    public function paid(Operation $op): bool
    { return $this->invoices->get($op->invoice_id)?->status === 'paid' || $this->transactions->where('invoice_id', $op->invoice_id)->contains('status', InvoiceTransactionStatus::Succeeded); }
    /** Money of the orders and renewals that recorded a return, and of $more invoices, each read once for the page (InvoiceMoney::reader). */
    public function money(?Collection $more = null): \Closure
    { $this->paid = $this->paid->concat($more ?? []); return InvoiceMoney::reader($this->paid, $this->projected); }
    public function account(Domain $d): ?Account { return $this->accounts->get($d->server_id)?->first(); }
    public function accountFacts(): AccountFacts { return $this->facts; }
    /** The renewal price the page shows (HolderPricing::shown). */
    public function price(Domain $d, \App\Models\Service $service, \DateTimeImmutable $now): string
    { $this->prices ??= HolderPricing::memo($this->domains); return HolderPricing::shown($d, $service, $now, $this->prices); }
    /** Requests of the domain's current generation and account, last changed first: the last SavedContacts::CONTACT_LIMIT that hold its contacts and as many others. */
    public function requests(Domain $d): Collection
    {
        if ($this->requests === null) {
            $rows = Operation::select('domains_operations.*')->tap(self::current(array_keys($this->domains)))->whereColumn('d.account_fingerprint', 'domains_operations.account_fingerprint')
                ->orderByDesc('domains_operations.updated_at')->orderByDesc('domains_operations.id')->groupLimit(SavedContacts::CONTACT_LIMIT, DB::raw("domains_operations.domain_id, domains_operations.action in ('".implode("', '", SavedContacts::CONTACT_ACTIONS)."')"))->get()
                ->sortBy([['updated_at', 'desc'], ['id', 'desc']])->each(fn ($op) => $op->setRelation('domain', $this->domains[$op->domain_id]));
            Operation::loadManagementAttempts($rows);
            $this->money($rows->where('action', 'renew')->filter->moneyRecorded()->pluck('invoice_id'));
            $this->requests = $rows->groupBy('domain_id');
        }
        return $this->requests->get($d->id, collect());
    }
    public function service(Domain $d): ?\App\Models\Service { return $this->services[$d->service_id] ?? null; }
    public function cycle(Domain $d): ?Operation { return $this->cycles->get($d->id); }
    public function owned(Domain $d): bool { return isset($this->owned[$d->id]); }
    /** A cancellation or native intent stops the service. */
    public function stopped(Domain $d): bool { return $this->cancel->contains('service_id', $d->service_id); }
    /** The RenewalStop read ledger. */
    public function stops(Domain $d): array
    { return ['domain' => $d, 'policy' => RenewalStop::policy($d), 'cancel' => $this->cancel->where('service_id', $d->service_id)->values()]; }
    /** The site's invoice days, read once per page; null when they can't be used. */
    public function timing(): ?array
    { return ($this->timing ??= [SiteRules::read('renewal_billing')])[0]; }
    /** The customer's registrar check line for this renewal request, from the batch. */
    public function check(Operation $cycle): array
    { return RegistrarCheck::forCustomer($cycle, $this->known($cycle), $this->renewals[$cycle->id] ?? null); }
    /** Whether an automatic check of this request is still to come, from the batch. */
    public function scheduled(Operation $op, ?RenewalAttempt $renewal): bool
    { return RegistrarCheck::scheduled($op, $this->known($op), $renewal); }
    private function known(Operation $op): array
    { return ['accounts' => $this->accounts->get($op->server_id, collect()), 'server' => $this->servers->get($op->server_id)]; }
    /** Use the same unpaid proof as the sweep, with the attempt facts already read for the page. */
    public function canRetireUnpaid(Domain $d, Operation $op): bool
    {
        return isset($this->renewals[$op->id]) && RenewalCycles::canRetireUnpaid($op, $this->ledger($d, collect([$op])), $this->renewals[$op->id]);
    }
    /** The billing ledger for these renewal requests, from the batch. */
    public function ledger(Domain $d, Collection $ops): array
    { return self::slice($d, $this->service($d), $ops, ['invoices' => $this->invoices, 'items' => $this->items, 'transactions' => $this->transactions]); }
    private static function slice(Domain $d, ?\App\Models\Service $service, Collection $ops, array $rows): array
    {
        $ids = $ops->pluck('invoice_id')->filter()->all();
        return ['advisory' => true, 'domain' => $d, 'service' => $service, 'operations' => $ops, 'invoices' => $rows['invoices']->only($ids)->values(),
            'items' => $rows['items']->whereIn('invoice_id', $ids)->values(), 'transactions' => $rows['transactions']->whereIn('invoice_id', $ids)->values()];
    }
}
