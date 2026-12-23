<?php
// Enom 444f31c/d1392a8 Services/Refunds.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Paymenter\Extensions\Servers\Domains\Operations\{FairDueScan, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureProof;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDecisions};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDiagnostics;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\{AccountCredit, FundsWaits, Posting};
use Paymenter\Extensions\Servers\Domains\Money\Native\{InvoiceScope, MoneyOutcome, MoneyRequest, MoneyScope};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Money\Native\MoneyLockContext;
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Credit, InvoiceTransaction};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionRetirement, UnpaidAcquisitionProof};
use Paymenter\Extensions\Servers\Domains\Renewal\{Execution\RenewalAttempt, PaymentClearance, PaymentClearanceFailure};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, OperationEvent};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
/** Proved no-send returns. Commit credit or a receipt plan atomically, then let the gateway return its receipts. */
final readonly class Refunds
{
    use CreditsRejectedRequests;

    private const REJECTED='refund_rejected', CLOSED='refund_closed';
    /** Renewal states that could still be sent. */
    public const OPEN = ['waiting', 'queued', 'held'];
    public function __construct(private Clock $clock) {}
    /** Departure confirmation only: the caller's money decision holds the full locks and has just closed this paid renewal
     * unsent. In the same decision its card shares are reserved for their cards and the rest becomes account credit.
     * @return array{int,int} the reserved card return and the new account credit in minor units */
    public function departLocked(array $l, Operation $op, array $prepared): array
    {
        if (!MoneyLockContext::ownsFullHolding($l) || ($l['advisory'] ?? true) || !$l['operations']->contains(static fn ($row) => $row === $op)
            || $op->state !== 'rejected' || self::closedReceipts($op) === null || !FundsWaits::closedRenewal($op, $l['domain'])) {
            throw new \DomainException('Closed renewal proof unavailable.');
        }
        // An earlier renewal in this departure may have created the credit row; reuse it.
        $l['credit'] ??= Credit::where('user_id', $l['user']->id)->where('currency_code', 'USD')->first();
        $local = $this->creditLocal($op, $l);
        $this->creditLate($op, $l, null, $prepared);
        $money = InvoiceMoney::load($l, (int) $op->invoice_id);
        return [ReturnOutcome::of($op, $money)->pending(), PricingRule::minor($local['amount'] ?? '0.00')];
    }
    /** Credit the shares no card paid before a card return is reserved: that holds everything else on the invoice. */
    private function creditLocal(Operation $op, array $l): ?array
    {
        $money = InvoiceMoney::load($l, (int) $op->invoice_id);
        $local = array_filter(RefundPayment::uncreditedShares($money), fn ($p) => InvoiceMoney::heldFor($money, $p['id'])['card'] === 0);
        return $local ? $this->late($op, $l, $money, array_values($local)) : null;
    }
    /** Return incremental net funds received after retirement, however little or much arrives. Callers run inside
     * ReceiptReturns::close, or prepare the receipt owners as it does, and first adopt or reserve the original-payment return.
     * $money and $peers: in, the decision's record and invoice peers if read; $money out, a record whose card returns are
     * still current, else null. */
    private function creditLate(Operation $op, array $l, ?StaffOperationReview $review, array $prepared = [], ?array &$money = null, ?\Illuminate\Support\Collection $peers = null): ?array
    {
        RefundProof::requireUnsent($op, $l['domain']); RefundPayment::requireLine($op, $l);
        return $this->returnLate($op, $l, $review, $prepared, $money, $peers);
    }
    /** creditLate() without its proof of an unsent order: a complimentary order may have been sent. */
    private function returnLate(Operation $op, array $l, ?StaffOperationReview $review, array $prepared, ?array &$money = null, ?\Illuminate\Support\Collection $peers = null): ?array
    {
        if (ReceiptReturns::adoptClosed($op, $l, $this->clock->now(), $prepared, $money, $peers)) { $money = null; $review?->record($l); return null; }
        $payments = RefundPayment::uncreditedShares($money); $minor = array_sum(array_column($payments, 'amount_minor'));
        if ($minor <= 0) { if($review){throw new StaffReviewRefused('No pending account credit. Reload this page.');} return null; }
        $credited = $this->late($op, $l, $money, $payments);
        $review?->record($l);
        return $credited;
    }
    /** Post receipt shares received after closure as account credit; its native row is the late return's record. */
    private function late(Operation $op, array $l, array $money, array $payments): array
    {
        AccountCredit::post($l, Posting::late($op, $money, $payments));
        ReceiptReturns::decide($op, 'late');
        return ['amount' => PricingRule::decimal(array_sum(array_column($payments, 'amount_minor'))), 'currency' => 'USD'];
    }
    /** Only a taken name ends a paid registration here. Staff review premium names and unsupported orders.
     * Complimentary registrations have no payment to return. FundsWaits owns the separate funding deadline. */
    public function closeRefused(Account $account,bool $funds=true): void
    {
        OperationClaims::outside();
        if($funds){(new RuntimeDiagnostics($this->clock))->attempt('funds_wait',fn()=>FundsWaits::sweep($account,$this->clock->now()),(int)$account->server_id);}
        $q=Operation::where('server_id',$account->server_id)->where('action','register')->where('state','held')
            ->whereIn('safe_code',WriteHeld::FINAL_REFUSALS)
            ->where(fn($query) => $query->where('safe_code','name_unavailable')->orWhere('funding_basis','complimentary'))
            ->select('id');
        foreach(FairDueScan::rows('refused',(int)$account->server_id,$q,25) as $row){
            $id=$row->id;
            try { OperationTerminalProof::encode(app(OperationClaims::class), (int) $id); $this->creditRejected((int) $id); }
            catch (\Throwable $e) { logger()->warning('Domains refused order stays with staff.', ['operation_id' => (int) $id, 'exception_class' => $e::class]); }
        }
    }
    /** A stale pay form can pay an order we closed. Return its funds only with the retained no-send proof.
     * One order takes the held invoice pool, with every peer return counted under the invoice locks.
     * The cursor gives every order a turn and moves past an order
     * even when a decision defers or needs staff.
     * @return list<int> Domains that got credit, for the caller's notice. */
    public function creditRetired(Account $account,bool $renewals=true): array
    {
        OperationClaims::outside(); $credited = []; $inspected = []; $domains = []; $observations = null; $failure = null;
        $retirement = app(AcquisitionRetirement::class);
        $page = static function ($rows) use (&$domains): void { $domains = $rows->pluck('domain_id')->unique()->all(); };
        try {
            $q = Operation::where('server_id', $account->server_id)->where('state', 'rejected')->where('safe_code', UnpaidAcquisitionProof::CODE)
                ->whereIn('invoice_id', InvoiceTransaction::select('invoice_id')->where('status', InvoiceTransactionStatus::Succeeded))
                ->where('id','>',FairDueScan::position('closed_credit',(int)$account->server_id)->after_id)->selectRaw('min(id) as id')->groupBy('invoice_id');
            foreach (FairDueScan::rows('closed_credit',(int)$account->server_id,Operation::whereIn('id',$q),100,null,$page) as $op) {
                try {
                    if ($this->creditClosed($op) !== null) { $credited[] = (int) $op->domain_id; continue; }
                }
                catch (\Throwable $e) {
                    try { RefundRepairs::failed((int)$op->id, $this->clock->now()->getTimestamp()); }
                    catch (\Throwable $repair) { $failure ??= $repair; }
                    try { logger()->warning('Domains late payment stays with staff.', ['operation_id' => (int) $op->id, 'exception_class' => $e::class]); }
                    catch (\Throwable $logging) { $failure ??= $logging; }
                }
                // The scan has already moved past this row, so its domain is inspected inside the row, once per pass.
                // The first inspection reads the whole page's history; a page that credits every row reads none.
                if (!isset($inspected[(int) $op->domain_id])) { $inspected[(int) $op->domain_id] = true;
                    $observations ??= AcquisitionRetirement::observe($domains); $retirement->inspect((int) $op->domain_id, $observations); }
            }
        } catch (\Throwable $e) { $failure ??= $e; }
        // Renewal receipts run even when a closed order failed above.
        try { if($renewals){$credited = [...$credited, ...$this->creditRenewalSweep($account)];} } catch (\Throwable $e) { $failure ??= $e; }
        if ($failure !== null) { throw $failure; }
        return $credited;
    }
    /** After core commits a receipt on a renewal or complimentary invoice: credit a cancelled renewal's or a complimentary receipt's money. */
    public function creditRenewalReceipts(int $invoice): array
    {
        $credited = []; $failure = null;
        // A retried renewal shares its invoice: one row needing staff does not stop the next from crediting.
        foreach (Operation::where('invoice_id', $invoice)->where(static fn ($q) => $q->where('action', 'renew')->orWhere('funding_basis', 'complimentary'))->orderBy('id')->pluck('id') as $id) {
            try { if ($this->creditCancelledRenewal((int) $id) !== null) { $credited[] = (int) $id; } }
            catch (\Throwable $e) { $failure ??= $e; }
        }
        if ($failure !== null) { throw $failure; }
        return $credited;
    }
    /** A receipt on a cancelled renewal invoice is recorded and the invoice stays cancelled (NativeDomainGuard). Close the
     * renewal unsent with its receipts, then return them once as account credit, keyed by payment row (creditLate). */
    public function creditCancelledRenewal(int $id): ?array
    {
        OperationClaims::outside(); $seen = Operation::findOrFail($id);
        // Complimentary registrations, transfers and renewals all take payments on their zero paid receipt.
        if ($seen->funding_basis === 'complimentary') { return $this->creditComplimentary($seen); }
        if ($seen->action !== 'renew') { return null; }
        if (in_array($seen->state, self::OPEN, true)) {
            $seed = $seen->domain()->firstOrFail();
            try { PaymentClearance::run((int) $seed->user_id, function () use ($seed, $id): void {
                $l = HoldingLocks::take($seed); $op = $l['operations']->firstWhere('id', $id);
                $receipts = $l['transactions']->where('invoice_id', $op?->invoice_id)->filter(static fn ($row) => $row->status !== InvoiceTransactionStatus::Failed);
                if (!$op || !in_array($op->state, self::OPEN, true) || $l['invoices']->firstWhere('id', $op->invoice_id)?->status !== 'cancelled' || $receipts->isEmpty()) { return; }
                $now = $this->clock->now();
                $early = RenewalCycles::early($op, $now) !== null && !isset($op->policy['renewal']['late']);
                try { FundsWaits::closeRenewal($op, $l, $now, $receipts->pluck('id')->values()->all()); }
                // A renewal that may have reached the registrar keeps its money with staff.
                catch (\DomainException) { Operations::apply($op, OperationEvent::Hold, ['safe_code' => 'renewal_funding_or_authority']); return; }
                if ($early) {
                    // Callback and sweep save the same locked observation with the actual terminal receipt list.
                    Operations::apply($op, OperationEvent::Note, ['policy' => [...$op->policy, 'early_receipt_retirement' => [
                        'issue' => $op->policy['calendar']['issue'], 'at' => $now->format(DATE_ATOM),
                    ]]]);
                }
            }); } catch (PaymentClearanceFailure $e) {
                if ($e->openInvoices !== null) { return null; }
                throw $e;
            }
        }
        // Only a renewal closed with its receipts is credited here; one closed before any payment keeps the native late path.
        $seen->refresh();
        if ($seen->state !== 'rejected' || (self::closedReceipts($seen) ?? []) === []
            || \App\Models\Invoice::whereKey($seen->invoice_id)->value('status') !== 'cancelled') { return null; }
        return $this->creditRejected($id);
    }
    /** A complimentary order's receipt is a zero paid invoice, so a payment on it goes back once: to its card, or as account
     * credit. A departed holding's receipt returns to its old owner only on the verified released row, as departed renewals do. */
    private function creditComplimentary(Operation $seen): ?array
    {
        $released = $seen->domain()->firstOrFail()->status === 'departed';
        $returned = ReceiptReturns::release((int) $seen->id, $this->clock->now(), self::CLOSED, $deferred);
        if ($deferred || ReturnOutcome::of($seen->fresh())->pending() > 0) { return $returned; }
        $decision = ReceiptReturns::close($seen, self::request($seen, null, released: $released), function (array $l, array $prepared) use ($seen, $released): ?array {
            $op = $l['operations']->firstWhere('id', $seen->id);
            if ($released && !DepartureProof::verified($l['domain'])) { throw new \DomainException('Departed complimentary proof is unavailable.'); }
            if (!$op || $op->funding_basis !== 'complimentary' || $op->invoice_id === null) { return null; }
            $local = $this->creditLocal($op, $l); $rest = $this->returnLate($op, $l, null, $prepared);
            RefundRepairs::finishLocked($op,$l,$this->clock->now()->getTimestamp(),receipt:true,overdrawn:false);
            return $local ?? $rest;
        });
        if ($decision->error) { throw $decision->error; }
        return $decision->value ?? $returned;
    }
    /** The sweep for receipts the after-commit credit missed. A processing receipt can establish the time of an
     * early cancellation while it waits to settle. Credit is keyed by payment row.
     * @return list<int> Domains that got credit. */
    public function creditRenewalSweep(Account $account): array
    {
        $credited = [];
        $q = Operation::where('server_id', $account->server_id)
            ->where(fn ($q) => $q->where('funding_basis', 'complimentary')
                ->orWhere(fn ($q) => $q->where('action', 'renew')->whereIn('invoice_id', \App\Models\Invoice::select('id')->where('status', 'cancelled'))))
            ->whereIn('invoice_id', InvoiceTransaction::select('invoice_id')->where(fn ($q) => $q
                ->where('status', InvoiceTransactionStatus::Succeeded)
                ->orWhere(fn ($q) => $q->where('status', InvoiceTransactionStatus::Processing)
                    ->where('domains_operations.action', 'renew')->where('domains_operations.state', 'waiting'))))
            ->select('id','domain_id');
        foreach (FairDueScan::rows('renewal_credit',(int)$account->server_id,$q,100) as $row) {
            try { if ($this->creditCancelledRenewal((int) $row->id) !== null) { $credited[] = (int) $row->domain_id; } }
            catch (\Throwable $e) {
                // The payment stays recorded; staff see the existing money-return check, and later sweeps keep trying.
                // Contention alone is retried by the next sweep and is not a repair.
                try { if (!MoneyDecisions::contention($e)) { RefundRepairs::failed((int)$row->id,$this->clock->now()->getTimestamp(),receipt:true); } }
                catch (\Throwable) { /* An alert that cannot be written cannot stop the remaining receipts. */ }
                try { logger()->warning('Domains renewal receipt credit stays with staff.', ['operation_id' => (int) $row->id, 'exception_class' => $e::class]); }
                catch (\Throwable) { /* Logging cannot stop the remaining renewals. */ }
            }
        }
        return $credited;
    }
    private function creditClosed(Operation $seen): ?array
    {
        // An earlier card return is released first and stops a new return while pending (release()); without one the decision
        // reads money once.
        $returned=null;
        for($settled=false;;$settled=true){
            $earlier=false;
            $decision = ReceiptReturns::close($seen, self::request($seen, self::CLOSED, released: true), function (array $l, array $prepared) use ($seen,$settled,&$earlier): ?array {
                $op = $l['operations']->firstWhere('id', $seen->id);$money=$peers=null;
                if(!$settled&&($earlier=ReceiptReturns::earlier($op,$l,$money,$peers))){return null;}
                if (!$op || !UnpaidAcquisitionProof::terminal($op, $l['domain'])) { throw new \DomainException('Closed order proof is unavailable.'); }
                // Paid already started this invoice's services. Credit on top would give the money back and keep them, so a person decides.
                // A scope without this invoice reruns on the full scope; it never reads as an invoice that is not cancelled.
                InvoiceScope::cover($l, (int) $op->invoice_id);
                if ($l['invoices']->firstWhere('id', $op->invoice_id)?->status !== 'cancelled') { return null; }
                $value=$this->creditLate($op,$l,null,prepared:$prepared,money:$money,peers:$peers);
                RefundRepairs::finishLocked($op,$l,$this->clock->now()->getTimestamp(),overdrawn:false,money:$money);return $value;
            });
            if(!$earlier||$decision->outcome===MoneyOutcome::Deferred||$decision->error){break;}
            $returned=ReceiptReturns::release((int)$seen->id, $this->clock->now(), self::CLOSED,$deferred);
            if($deferred){return $returned;}
            if (ReturnOutcome::of($seen->fresh())->pending()>0) { return null; }
        }
        if ($decision->outcome === MoneyOutcome::Deferred) { return $returned; }
        if ($decision->error) { throw $decision->error; }
        return $decision->value ?? $returned;
    }
    /** Late money on a departed holding's closed renewal returns to its old owner, card money to its card. Existing return plans
     * release first on their own released decisions; this decision reuses the released row's locks only. */
    private function creditDeparted(Operation $seen, ?StaffOperationReview $review): ?array
    {
        $staff = $review !== null;
        if (!$review) {
            $returned = ReceiptReturns::release((int) $seen->id, $this->clock->now(), self::REJECTED, $deferred);
            if ($deferred) { return $returned; }
            if (ReturnOutcome::of($seen->fresh())->pending() > 0) { return $returned; }
        }
        $decision = ReceiptReturns::close($seen, self::request($seen, $review ? null : self::REJECTED, $review?->actorId, true), function (array $l, array $prepared) use ($seen, $review): ?array {
            $review?->check($l); $op = self::departedOperation($l, (int) $seen->id);
            $value=$this->creditLate($op,$l,$review,$prepared);
            RefundRepairs::finishLocked($op,$l,$this->clock->now()->getTimestamp(),overdrawn:false);return $value;
        });
        if ($decision->outcome === MoneyOutcome::Deferred) { if ($staff) { throw new StaffReviewRefused(MoneyDecisions::BUSY); } return $returned ?? null; }
        if ($decision->error) { if(!$decision->error instanceof StaffReviewRefused){RefundRepairs::failed((int)$seen->id,$this->clock->now()->getTimestamp());} throw $decision->error; }
        return $decision->value ?? $returned ?? null;
    }
    private static function departedOperation(array $l, int $id): Operation
    {
        $op = $l['operations']->firstWhere('id', $id);
        if (!DepartureProof::verified($l['domain']) || !$op || $op->action !== 'renew' || $op->state !== 'rejected'
            || (!RefundProof::retired($op, $l['domain']) && !FundsWaits::closedRenewal($op, $l['domain']))) {
            throw new \DomainException('Departed renewal proof is unavailable.');
        }
        return $op;
    }
    /** Automatic work locks only the order's invoice; a miss reruns on the full scope. Staff and orders with no invoice use the full scope. */
    private static function request(Operation $seen, ?string $retryRecord, ?int $staffId = null, bool $released = false): MoneyRequest
    {
        $scoped = $retryRecord !== null && $seen->invoice_id !== null;
        // Reuse a domain the caller already read; the locks check this seed against the locked row.
        $seed = $seen->relationLoaded('domain') && $seen->domain !== null ? $seen->domain : $seen->domain()->firstOrFail();
        return new MoneyRequest($seed, $staffId, $released,
            $scoped ? MoneyScope::Invoice : MoneyScope::Full, $scoped ? (int) $seen->invoice_id : null, retryRecord: $retryRecord);
    }
    /** Bounded caller-selected retry batch using the same refund candidates as the runtime. */
    public function retryPending(int $afterId = 0, int $limit = 100): int
    {
        OperationClaims::outside();
        if ($afterId < 0 || $limit < 1 || $limit > 100) { throw new \InvalidArgumentException('Invalid refund batch.'); }
        $done = 0;
        $page = RefundCandidates::query(Operation::where('id', '>', $afterId)->withAcquisitionStep())->orderBy('id')->limit($limit)->get();
        foreach ($page as $op) {
            $id = (int) $op->id;
            try {
                if (!RefundCandidates::staffClosed($op) && !RefundCandidates::waitsForStaff($op)) { $done += $this->creditRejected($op) !== null ? 1 : 0; }
            } catch (\Throwable $e) {
                try { logger()->warning('Domains refund retry failed.', ['operation_id' => (int) $id, 'exception_class' => $e::class]); }
                catch (\Throwable) { /* Logging cannot interrupt the remaining retries. */ }
            }
        }
        return $done;
    }
    /** The receipts a renewal's local terminal proof closed it with; null when it has none. */
    private static function closedReceipts(Operation $op): ?array
    { return RenewalAttempt::of($op)->terminal()['evidence']['transactions'] ?? null; }
}
