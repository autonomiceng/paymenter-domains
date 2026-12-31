<?php
// Enom d1392a8 DomainBilling::complimentary/retireUnpaidRenewals; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Paymenter\Extensions\Servers\Domains\Money\Native\{HoldingNativeLocks, InvoiceScope};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Money\Native\MoneyLockContext;
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionAttempt, AcquisitionRetryProof, OperationClaims, OperationEvent, Operations, OperationWriter,
    Transition,
};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteMoney};
use Paymenter\Extensions\Servers\Domains\{Models\Domain, Models\Operation, Money\MoneyDisplay, Catalogue\TermSupport, Renewal\BillingCalendar, Renewal\PaymentClearance, Renewal\PaymentClearanceFailure};
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{DisputeRecoveries, ReceiptReturns, RefundPayment, RefundProof, ReturnOutcome};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingAnchor;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
/** Explicit internal financial transitions. Native UI/scheduling are separate consumers. */
final readonly class RenewalCycles
{
    public const EARLY_DAYS = 7;
    private const EARLY_REASON = 'Early renewal not paid';
    private const OFF_REASON = 'Auto-renew turned off';
    private const EXPIRY_DAY_REASON = 'Unpaid on expiry day';
    public const OFF_REFUSED = 'We couldn’t cancel the renewal invoice. Auto-renew is still on. Try again or contact support.';
    public function __construct(private AccountBindings $bindings, private Clock $clock) {}
    public static function key(Domain $d): string { return 'renew:'.$d->id.':g'.$d->authority_generation.':'.$d->provider_expires_at->format('Y-m-d'); }
    /** Current-cycle presentation evidence, oldest first. Does not grant renewal authority. */
    public static function current(Domain $d, \Illuminate\Support\Collection $operations): \Illuminate\Support\Collection
    {
        return $operations->filter(fn($op)=>$op->action==='renew'&&$op->authority_generation===$d->authority_generation
            &&$op->account_fingerprint===$d->account_fingerprint&&$d->provider_expires_at!==null
            &&$op->base_expires_at?->format('Y-m-d')===$d->provider_expires_at->format('Y-m-d'))->sortBy('id');
    }
    private static function cycle(array $l): \Illuminate\Support\Collection
    {
        return $l['operations']->filter(fn ($op) => $op->action === 'renew'
            && $op->authority_generation === $l['domain']->authority_generation && $op->base_expires_at == $l['domain']->provider_expires_at);
    }
    public static function next(array $l): string { return self::proveNext($l, self::cycle($l)); }
    private static function proveNext(array $l, \Illuminate\Support\Collection $cycle): string
    {
        $key = self::key($l['domain']);
        if(($l['advisory']??true)&&$cycle->isNotEmpty()){$l['invoice_peers']??=InvoiceMoney::peers($cycle->pluck('invoice_id')->filter()->unique()->all());}
        foreach ($cycle as $op) {
            if ($op->funding_basis === 'paid_invoice' && $l['invoices']->firstWhere('id', $op->invoice_id)?->status === 'pending') {
                throw new \DomainException('A renewal obligation already owns this cycle.');
            }
            if (RenewalReplacements::reviewed($op,$l['domain'])) { RenewalReplacements::requireSettled($op,$l); continue; }
            if (self::receiptRetired($op)) { self::requireSettledReceiptRetirement($op, $l); continue; }
            if (!OperationTerminalProof::safe($op, $l['domain']) || $op->safe_code !== 'renewal_cancelled_unpaid'
                || (($l['invoices']->firstWhere('id', $op->invoice_id)?->status !== 'cancelled'
                    || self::moneyMoved($l, $op->invoice_id)) && !RefundPayment::retiredSettled($op, $l))) {
                throw new \DomainException('A renewal obligation already owns this cycle.');
            }
        }
        return $cycle->isEmpty() ? $key : $key.':replacement:'.$cycle->count();
    }
    /** All new debt and complimentary authority pass the same proved cycle before creating anything. */
    public static function issue(array $l, \Closure $create): mixed
    {
        return $create(self::nextCleared($l));
    }

    /** A checked preview proves the exact same new cycle and clearance without creating debt. */
    public static function nextCleared(array $l): string
    {
        $cycle = self::cycle($l); $key = self::proveNext($l, $cycle);
        PaymentClearance::requireClear($l, $cycle->where('funding_basis', 'paid_invoice')->pluck('invoice_id'));
        return $key;
    }
    /** A retained retirement can reach cycle selection; its current money proof is checked there. */
    public static function replacementCandidate(Operation $op, Domain $d): bool
    {
        return $op->safe_code === 'renewal_cancelled_unpaid' || self::receiptRetired($op) || RenewalReplacements::reviewed($op, $d);
    }
    public static function receiptRetired(Operation $op): bool
    {
        return $op->action === 'renew' && $op->safe_code === FundsWaits::RENEWAL_CLOSED
            && array_key_exists('early_receipt_retirement', $op->policy ?? []);
    }
    /** Shared proof for new debt and its pre-send funding check. The advisory ledger only reads local evidence. */
    public static function requireSettledReceiptRetirement(Operation $op, array $l): void
    {
        $d = $l['domain'];
        $policy = $op->policy;
        $calendar = $policy['calendar'] ?? [];
        $early = $policy['early_receipt_retirement'] ?? [];
        $at = is_string($early['at'] ?? null) ? \DateTimeImmutable::createFromFormat(DATE_ATOM, $early['at']) : false;
        $issue = $calendar['issue'] ?? null;
        $date = is_string($issue) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $issue) : false;
        $renewal = RenewalAttempt::of($op);
        $ids = $renewal->terminal()['evidence']['transactions'] ?? null;
        if (!self::receiptRetired($op) || !FundsWaits::closedRenewal($op, $d)
            || !is_array($early) || array_keys($early) !== ['issue', 'at']
            || !$at || $at->format(DATE_ATOM) !== $early['at'] || $at->getTimestamp() !== $op->completed_at?->getTimestamp()
            || !$date || $date->format('Y-m-d') !== $issue || $issue !== ($early['issue'] ?? null)
            || $at->format('Y-m-d') >= $issue || !is_string($calendar['due'] ?? null) || $calendar['due'] <= $issue
            || isset($policy['renewal']['late']) || $op->base_expires_at?->format('Y-m-d') !== $d->provider_expires_at?->format('Y-m-d')
            || $renewal->sealed() || ($op->cost ?? []) !== []
            || $op->returnDecided()
            || !is_array($ids) || !array_is_list($ids) || !$ids || count($ids) !== count(array_unique($ids, SORT_REGULAR))
            || !$renewal->closedOnlyWith(['operation_key' => $op->operation_key, 'generation' => $op->authority_generation,
                'invoice_id' => $op->invoice_id, 'transactions' => $ids])) {
            throw new \DomainException('Early renewal retirement requires review.');
        }
        RefundProof::requireUnsent($op, $d);
        [$invoice] = RefundPayment::requireLine($op, $l);
        if ($invoice->status !== 'cancelled' || ($calendar['expiry'] ?? null) !== $op->base_expires_at?->format('Y-m-d')
            || $calendar['due'] > $calendar['expiry']) {
            throw new \DomainException('Early renewal invoice changed.');
        }
        $rows = $l['transactions']->where('invoice_id', $invoice->id);
        if (array_filter($ids, fn ($id) => !is_int($id) || $id <= 0) || array_diff($ids, $rows->pluck('id')->all())) {
            throw new \DomainException('Early renewal receipt identity changed.');
        }
        $advisory = $l['advisory'] ?? true;
        $peers = $advisory
            ? ($l['invoice_peers'] ?? InvoiceMoney::peers([$invoice->id]))->where('invoice_id', $invoice->id)
            : HoldingNativeLocks::rows(Operation::where('invoice_id', $invoice->id));
        if ($peers->count() !== 1 || $peers->first()->id !== $op->id) {
            throw new \DomainException('Early renewal invoice has another obligation.');
        }
        $money = $advisory ? InvoiceMoney::project($invoice, $rows, $peers) : InvoiceMoney::lockedRecord($l, $invoice->id, $peers);
        if (!InvoiceMoney::settledWithoutHold($money) || array_filter($money['receipts'], fn ($r) => $r['net'] !== 0)) {
            throw new \DomainException('Early renewal receipts must be fully returned.');
        }
        // Each credit the closed renewal returned names the customer's own Credit.
        $credits = array_column(ReceiptReturns::returns($op, $money), 'credit_id');
        foreach ($money['released'][$op->id] ?? [] as $release) { $credits[] = $release['credit_id']; }
        if (!ReceiptReturns::ownsCredits($invoice, array_values(array_filter($credits)), $l['credit'] ?? null)) {
            throw new OperationRefused(OperationFailure::PaymentReview,'Closed payment credit owner changed. Review the credit account before retrying.');
        }
    }
    /** A declined card leaves a failed row and no money. */
    public static function moneyMoved(array $l, ?int $invoice): bool
    {
        if ($invoice !== null) { InvoiceScope::cover($l, $invoice); }
        return $l['transactions']->contains(fn ($row) => (int) $row->invoice_id === $invoice && $row->status !== InvoiceTransactionStatus::Failed);
    }
    /** Retire the full eligible set; one open invoice defers it until the next decision.
     * @return list<Operation> */
    private static function retirePicked(Domain $seed, \Closure $pick, string $reason, Clock $clock): array
    {
        return self::decide($seed, static fn (array $l): array => self::retireEligible($l, $pick, $reason, $clock)) ?? [];
    }
    private static function retireEligible(array $l, \Closure $pick, string $reason, Clock $clock): array
    {
        $eligible = $l['operations']->filter(fn ($op) => $pick($op, $l) && self::canRetireUnpaid($op, $l));
        PaymentClearance::requireClear($l, $eligible->pluck('invoice_id'));
        return $eligible->map(fn ($op) => self::retireLocked($op, $l, $reason, $clock))->values()->all();
    }
    /** One decision under the holding's locks; null while an open payment can't be cancelled, with nothing saved. */
    private static function decide(Domain $seed, \Closure $decision, ?int $staff = null): ?array
    {
        try {
            return PaymentClearance::run((int) $seed->user_id, static fn (): array => $decision(HoldingLocks::take($seed, $staff)));
        } catch (PaymentClearanceFailure $e) {
            if ($e->openInvoices !== null) { return null; }
            throw new \DomainException($e->getMessage(), 0, $e);
        }
    }
    /** The one way Auto-renew turns off, for the customer, staff, a refund and the daily run: Off is saved and every unpaid renewal closes, or neither.
     * $check proves the actor before any payment is cancelled and returns the save. Without a save Off already stands, and only renewals issued before it close. */
    public static function turnOff(Domain $seed, Clock $clock, ?\Closure $check = null, ?int $staff = null): void
    {
        $save = null;
        $closed = self::decide($seed, static function (array $l) use ($check, $clock, &$save): array {
            $save = $check ? $check($l) : null;
            $closed = self::closeForOffLocked($l, $clock, changing: $save !== null);
            if ($save) { $save(); }
            return $closed;
        }, $staff);
        if ($closed === null && $save) { throw new \DomainException(self::OFF_REFUSED); }
    }

    /** The caller saves the switch in this same decision. A later cleanup only closes earlier orders. */
    public static function closeForOffLocked(array $l, Clock $clock, bool $changing): array
    {
        $off = $changing ? null : self::offSince($l['domain']);
        $closed = self::retireEligible($l, static fn ($op): bool => $changing || ($off !== null && $op->created_at < $off), self::OFF_REASON, $clock);
        if (!$changing) { return $closed; }
        foreach ($l['operations'] as $op) {
            if (self::payable($op, $l) && self::offEffect($op, $l) !== 'keep') { throw new \DomainException(self::OFF_REFUSED); }
        }
        return $closed;
    }
    /** When the customer or staff last turned Auto-renew off; null while it is on. */
    private static function offSince(Domain $d): ?\DateTimeInterface
    {
        $policy = RenewalStop::policy($d);
        return max(($policy['owner_auto_renew'] ?? true) === false ? OwnerAutoRenew::changedAt((int) $d->id) : null,
            ($policy['renewals_stopped'] ?? false) ? StaffHoldingReview::stoppedAt($policy) : null);
    }
    private static function payable(Operation $op, array $l): bool
    {
        return $op->action === 'renew' && $op->funding_basis === 'paid_invoice' && !in_array($op->state, RequestStatus::FINISHED, true)
            && $l['invoices']->firstWhere('id', $op->invoice_id)?->status === 'pending';
    }
    /** What turning Auto-renew off does to an open renewal invoice: cancel it, keep it for the payment being processed, or refuse while it is partly paid. Null when none of them can be proven. */
    public static function offEffect(?Operation $op, array $l): ?string
    {
        if (!$op || !self::payable($op, $l)) { return null; }
        if (self::canRetireUnpaid($op, $l)) { return 'cancel'; }
        // The same proof must close the invoice if that payment fails.
        if (self::canRetireUnpaid($op, [...$l, 'transactions' => $l['transactions']->where('status', '!=', InvoiceTransactionStatus::Processing)])) { return 'keep'; }
        return self::moneyMoved($l, (int) $op->invoice_id) ? 'partial' : null;
    }
    /** An invoice kept for a payment closes once that payment fails. One ordered after Auto-renew was turned off stays. */
    public function closeOffUnpaid(int $domainId): void
    {
        OperationClaims::outside(); $seed = Domain::findOrFail($domainId);
        // Every domain passes here each day; take row locks only when an unpaid renewal may remain.
        if (!$seed->operations()->where('action', 'renew')->whereIn('state', OperationEvent::UNSENT)->exists() || !self::offSince($seed)) { return; }
        self::turnOff($seed, $this->clock);
    }
    /** Local expiry cleanup, independent of renewal preferences and billing switches. */
    public function expireUnpaid(int $domainId): void
    {
        OperationClaims::outside(); $seed = Domain::findOrFail($domainId); $now = $this->clock->now();
        if (!DomainBilling::expired($seed, $now)) { return; }
        // Expired holdings stay in the cursor; take row locks only when an unpaid renewal may remain.
        if (!$seed->operations()->where('action', 'renew')->whereIn('state', OperationEvent::UNSENT)->exists()) { return; }
        self::retirePicked($seed, static fn ($op, $l) => DomainBilling::expired($l['domain'], $now) && self::expiredInvoice($op, $now),
            BillingCalendar::passed($seed->provider_expires_at->format('Y-m-d'), $now) ? 'Domain expired' : self::EXPIRY_DAY_REASON, $this->clock);
    }
    /** Late invoices keep their own precise deadline, rather than immediately closing at the old expiry. */
    public static function expiredInvoice(Operation $op, \DateTimeImmutable $now): bool
    {
        return ($until = self::closesAt($op, $now->getTimezone())) !== null && $now >= $until;
    }
    public static function closesAt(Operation $op, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        return LateRenewalQuote::deadline($op) ?? ($op->base_expires_at
            ? new \DateTimeImmutable($op->base_expires_at->format('Y-m-d'), $zone) : null);
    }
    /** An early renewal nobody paid closes after a week, or at once when its invoice is cancelled: nothing is owed yet and the scheduled invoice still comes on its date. */
    public function closeEarlyUnpaid(int $domainId): void
    {
        OperationClaims::outside(); $seed = Domain::findOrFail($domainId); $now = $this->clock->now(); $cutoff = $now->modify('-'.self::EARLY_DAYS.' days');
        // Every domain passes here each sweep; take row locks only when an old unpaid renewal exists.
        $closable = fn ($q) => $q->where('created_at', '<=', $cutoff)->orWhereIn('invoice_id', Invoice::where('status', 'cancelled')->select('id'));
        if (!$seed->operations()->where('action', 'renew')->where('state', 'waiting')->where($closable)->exists()) { return; }
        self::retirePicked($seed, static fn ($op, $l) => $l['invoices']->firstWhere('id', $op->invoice_id)?->status === 'cancelled'
            ? self::early($op, $now) !== null
            : ($at = self::earlyCloseAt($op, $now)) !== null && $at <= $now, self::EARLY_REASON, $this->clock);
    }
    /** The scheduled issue day ends early cleanup, even if the invoice is then a week old. */
    public static function earlyCloseAt(Operation $op, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if (self::early($op, $now) === null) { return null; }
        return self::unpaidCloseAt($op->policy['calendar']['issue'], $op->created_at->toDateTimeImmutable()->setTimezone($now->getTimezone()));
    }
    /** The unpaid week must end before regular issue, whether the order time is projected or recorded. */
    public static function unpaidCloseAt(string $issue, \DateTimeImmutable $ordered): ?\DateTimeImmutable
    {
        $at = $ordered->modify('+'.self::EARLY_DAYS.' days');
        return BillingCalendar::reached($issue, $at) ? null : $at;
    }
    /** The same right after an invoice is cancelled, so its owner can renew again at once. */
    public function closeEarlyCancelled(int $invoiceId): void
    {
        $domain = Operation::where(['invoice_id' => $invoiceId, 'action' => 'renew', 'state' => 'waiting'])->value('domain_id');
        if ($domain !== null) { $this->closeEarlyUnpaid((int) $domain); }
    }
    /** Due date of a renewal invoice nobody has paid while its issue date is still ahead. */
    public static function early(Operation $op, ?\DateTimeImmutable $now = null): ?string
    {
        if ($op->action !== 'renew' || $op->state !== 'waiting') { return null; }
        try { $calendar = $op->policy['calendar'] ?? null; } catch (\Exception) { return null; }
        $issue = $calendar['issue'] ?? null; $due = $calendar['due'] ?? null;
        return is_string($issue) && is_string($due) && !BillingCalendar::reached($issue, $now ?? app(Clock::class)->now()) ? $due : null;
    }
    /** Closed before anything was owed: nobody paid an early renewal, or Auto-renew was turned off. */
    public static function closedEarly(Operation $op): bool
    {
        if ($op->safe_code !== 'renewal_cancelled_unpaid') { return false; }
        try { return in_array($op->policy['unpaid_retirement']['reason'] ?? null, [self::EARLY_REASON, self::OFF_REASON], true); } catch (\Exception) { return false; }
    }
    /** Where a renewal's returned money went: the original payment, account credit or both. $settled leaves out a return that isn't finished or can't be read. */
    public static function lateNote(Operation $op, bool $settled = false, ?\Closure $moneyFor = null): ?string
    {
        if($op->action!=='renew'||!$op->moneyRecorded()){return null;}
        $review=$settled?null:ReceiptReturns::REVIEW[1];
        // Account credit alone has no original-payment plan for status(); unreadable money still reads as a check.
        try{$money=($moneyFor??InvoiceMoney::project(...))((int)$op->invoice_id);
            if($status=ReceiptReturns::status($op,$money)){return $settled&&in_array($status[0],['review','pending','sent'],true)?null:(ReceiptReturns::customerSummary($op,$money)[1]??null);}
            if(InvoiceMoney::returnBlocked($money)||DisputeRecoveries::creditRemoved($op,$money)){return $review;}
            $minor=ReturnOutcome::of($op,$money)->amount();}catch(\Throwable){return $review;}
        if($minor<=0){return null;}
        return self::closedEarly($op)?RequestStatus::lateCredit(MoneyDisplay::notice(PricingRule::decimal($minor))):ReceiptReturns::credited($minor);
    }
    /** Read-only eligibility proof, independent of expiry. Writes require the current locked ledger. */
    public static function canRetireUnpaid(?Operation $op, array $l, ?RenewalAttempt $attempt = null): bool
    {
        [$invoice] = $op ? DomainBilling::renewalLine($op, $l) ?? [null] : [null];
        return $invoice && in_array($invoice->status, ['pending', 'cancelled'], true) && !self::moneyMoved($l, (int) $invoice->id)
            && in_array($op->state, OperationEvent::UNSENT, true) && self::registrarVirgin($op, $attempt);
    }
    /** Departure confirmation only: the caller's money decision already holds the full locks. */
    public static function retireDeparted(Operation $op, array $l, string $reason, Clock $clock): Operation
    {
        if (!MoneyLockContext::ownsFullHolding($l) || ($l['advisory'] ?? true) || !$l['operations']->contains(static fn ($row) => $row === $op) || !self::canRetireUnpaid($op, $l)) {
            throw new \DomainException('Unpaid terminal proof unavailable.');
        }
        return self::retireLocked($op, $l, $reason, $clock);
    }
    private static function retireLocked(Operation $op, array $l, string $reason, Clock $clock): Operation
    {
        PaymentClearance::requireClear($l, [$op->invoice_id]);
        $invoice = $l['invoices']->firstWhere('id', $op->invoice_id);
        // Retain the same local financial audit shape as unpaid acquisition retirement.
        $audit = ['actor_id' => null, 'reason' => $reason, 'at' => $clock->now()->format(DATE_ATOM),
            'operation_key' => $op->operation_key, 'generation' => $op->authority_generation, 'invoice_id' => $invoice->id,
            'before' => ['invoice' => $invoice->status, 'operation' => $op->state],
            'after' => ['invoice' => 'cancelled', 'operation' => 'rejected']];
        if (!$invoice->update(['status' => 'cancelled'])) { throw new \DomainException('Renewal invoice cancellation failed.'); }
        if (!Operations::apply($op, OperationEvent::Close, ['safe_code' => 'renewal_cancelled_unpaid', 'completed_at' => $clock->now(),
            'policy' => [...($op->policy ?? []), 'unpaid_retirement' => $audit]])) { throw new \DomainException('Renewal closure failed.'); }
        // The closure proof is the terminal row alone.
        $terminal = ['operation_key' => $op->operation_key, 'generation' => $op->authority_generation, 'invoice_id' => $invoice->id, 'transactions' => []];
        if ((new OperationWriter($clock))->recordTerminal((int) $op->id, 'renewal_cancelled_unpaid', $terminal)
            !== Transition::Applied) { throw new \DomainException('Renewal already has terminal proof.'); }
        return $op;
    }
    public function complimentary(int $domainId, User $actor, int $years, Money $cap, string $reason): Operation
    {
        OperationClaims::outside(); $seed = Domain::findOrFail($domainId);
        return PaymentClearance::manual((int) $seed->user_id, function () use ($seed, $actor, $years, $cap, $reason): Operation {
            $l = HoldingLocks::take($seed, (int) $actor->id); $staff = $l['staff'];
            if (!$staff || !$staff->hasPermission('admin.domains.manage') || !$staff->hasPermission('admin.domains.fund')
                || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $reason) || $cap->currency !== 'USD' || WriteMoney::compare($cap->amount, '0.00') <= 0) {
                throw new \DomainException('Audited complimentary funding required.');
            }
            $d = $l['domain']; $s = $l['service']; $binding = AccountBindings::binding($l['account']);
            $this->bindings->requireProcessingLocked($l['server'], $l['account']);
            if (!TermSupport::valid($years) || TermSupport::beyondHorizon(TermSupport::extend($d->provider_expires_at, $years), $this->clock->now())
                || $s->status !== 'active' || RenewalStop::blocksRenewal($l) || ($d->renewal_policy['automatic_spend_paused'] ?? false)) { throw new \DomainException('Complimentary lifecycle unavailable.'); }
            $anchor = HoldingAnchor::resolve($l);
            if ($anchor->operation) { RenewalAuthority::requireCostAnchor($anchor->operation); }
            $key = self::key($d); $existing = $l['operations']->filter(fn ($op) => $op->operation_key === $key || str_starts_with($op->operation_key, $key.':replacement:'))->last();
            if ($existing && $existing->funding_basis === 'complimentary') {
                if ((int) $existing->term !== $years || ($existing->policy['renewal']['cost_cap'] ?? null) !== ['amount' => $cap->amount, 'currency' => 'USD']) { throw new \DomainException('Complimentary term and cap are fixed.'); }
                return $existing;
            }
            if(RenewalStop::stopped($l)){throw new \DomainException('Future renewals are stopped for this domain.');}
            $terms = DomainBilling::renewalTerms($l, $this->clock->now());
            TermSupport::cap($terms, $years);
            $term = $terms[$years]['rule'];
            if ($term !== null) {
                if (WriteMoney::compare($cap->amount, $term['cost']['amount']) < 0) { throw new \DomainException('Complimentary cap is below the registrar cost.'); }
            }
            if ($l['operations']->contains(fn ($op) => RenewalAuthority::blocksRenewal($op, $l))) { throw new \DomainException('Prior renewal outcome unavailable.'); }
            $authorization = ['actor' => (int) $staff->id, 'reason' => $reason, 'generation' => $d->authority_generation,
                'expiry' => $d->provider_expires_at->format('Y-m-d'), 'years' => $years, 'cap' => ['amount' => $cap->amount, 'currency' => 'USD'], 'at' => $this->clock->now()->format(DATE_ATOM)];
            return self::issue($l, function (string $key) use ($d, $s, $staff, $years, $reason, $authorization, $term): Operation {
                $d->update(['renewal_policy' => [...$d->renewal_policy, 'complimentary' => $authorization]]);
                return Operations::issue(['domain_id' => $d->id, 'service_id' => $s->id, 'server_id' => $d->server_id, 'registrar_key' => $d->registrar_key,
                    'account_fingerprint' => $d->account_fingerprint, 'authority_generation' => $d->authority_generation, 'operation_key' => $key,
                    'action' => 'renew', 'term' => $years, 'funding_basis' => 'complimentary', 'state' => 'queued', 'authorized_by' => $staff->id, 'funding_reason' => $reason, 'base_expires_at' => $d->provider_expires_at,
                    'expected_expires_at' => TermSupport::extend($d->provider_expires_at, $years), 'payload' => [],
                    'policy' => ['complimentary' => $authorization, 'renewal' => ['confirmed_revision' => $d->confirmed_revision,
                        'provider_domain_id' => $d->provider_domain_id, 'term' => $years, 'product_id' => (int) $s->product_id, 'annual_plan_id' => (int) $s->plan_id,
                        'user_id' => (int) $s->user_id, 'order_id' => (int) $s->order_id, 'cost_cap' => $authorization['cap'],
                        ...($term !== null ? ['term_rule' => $term] : [])]]]);
            });
        });
    }
    /** Staff complimentary form: the owner's renewal years, each with its new expiry and the exact registrar cost we cover. */
    public function complimentaryOptions(int $domainId, User $actor): array
    {
        $l = HoldingLocks::page(Domain::findOrFail($domainId), (int) $actor->id); $staff = $l['staff'];
        if (!$staff || !$staff->hasPermission('admin.domains.manage') || !$staff->hasPermission('admin.domains.fund')) { throw new \DomainException('Audited complimentary funding required.'); }
        if (!$l['domain']->provider_expires_at) { throw new \DomainException('Complimentary lifecycle unavailable.'); }
        $offered = array_map(static fn (array $t) => array_intersect_key($t, ['years' => 1, 'expiry' => 1, 'cost' => 1]),
            array_filter(DomainBilling::renewalTerms($l, $this->clock->now()), static fn (array $t) => $t['available']));
        return ['terms' => $offered, 'max_years' => $offered === [] ? 0 : max(array_keys($offered)),
            'horizon' => TermSupport::horizon($this->clock->now())->format('Y-m-d')];
    }
    public static function virgin(Operation $op): bool
    {
        return self::registrarVirgin($op);
    }
    /** No registrar attempt, or only attempts released with their local refusal. Native funding must still be checked before admission. */
    public static function registrarVirgin(Operation $op, ?RenewalAttempt $attempt = null): bool
    {
        $untouched = match (true) {
            $op->action === 'renew' => ($attempt ?? RenewalAttempt::of($op))->untouched(),
            AcquisitionAttempt::key($op->action) !== null => AcquisitionRetryProof::virgin($op),
            default => !$op->managementAttempt()?->recorded(),
        };
        return $untouched && ($op->cost ?? []) === [] && RefundProof::registrarUnattempted($op)
            && $op->provider_order_id === null && $op->confirmed_expires_at === null
            && !array_key_exists('dispatch_attempted_at', $op->policy ?? []);
    }
}
