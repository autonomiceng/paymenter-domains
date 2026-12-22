<?php
// Enom 444f31c/d1392a8 Services/Refunds.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;

use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\{AccountCredit, FundsWaits, Posting};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Management\Changes\PrivacyRetirement;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDecisions};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Money\Native\MoneyOutcome;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{ContactRecovery, RegistrationRefusals};
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{OperationTerminalProof, RegistrarAnswers};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionRetryProof, OperationClaims, OperationEvent, Operations, OperationWriter,
};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    AcquisitionRetirement, PayCheck, UnpaidAcquisitionProof,
};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Staff\Access\StaffFinancialRights;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections;

trait CreditsRejectedRequests
{
    public function refundHeld(User $actor, int $id, string $reason, ?StaffOperationReview $review = null): ?array
    {
        OperationClaims::outside(); $seed = Operation::findOrFail($id)->domain()->firstOrFail();
        $closed = FreshTransaction::run(function () use ($seed, $actor, $id, $reason, $review): bool {
            $l = HoldingLocks::take($seed, (int) $actor->id, foreignInvoices:true); $review?->check($l); $staffId = StaffFinancialRights::require($l, $reason);
            $op = $l['operations']->firstWhere('id', $id);
            if (!$op) { throw new \DomainException('Missing refund obligation.'); }
            if ($op->closeAuthority(true) !== null) {
                if ($review || $op->state !== 'rejected') { throw new \DomainException('Invalid retained refund disposition.'); }
                return false;
            }
            if ($op->state !== 'held' || $op->returnDecided()) { throw new \DomainException('Only held unpaid-to-provider requests may be closed.'); }
            $now = $this->clock->now();
            $purchase = in_array($op->action, ['register', 'transfer'], true);
            if($purchase&&$op->funding_basis==='paid_invoice'&&AcquisitionRetryProof::virgin($op)
                &&$l['invoices']->firstWhere('id',$op->invoice_id)?->status==='cancelled'){
                try{app(AcquisitionRetirement::class)->closeLocked($l,$op,$staffId,$reason,PayCheck::notice('cancelled'));}
                catch(OperationRefused $e){
                    $next=match($e->getMessage()){
                        UnpaidAcquisitionProof::NOT_RETIRABLE,UnpaidAcquisitionProof::UNPROVEN=>' Review the order and registrar request before retrying.',
                        UnpaidAcquisitionProof::PAYMENT_SEEN=>' Check the invoice and pending payments before retrying.',
                        default=>null,
                    };
                    if($next!==null){throw new OperationRefused($e->reason,$e->getMessage().$next,$e);}
                    throw $e;
                }
                catch(\DomainException $e){throw new OperationRefused(OperationFailure::PaymentReview,'Order closure could not be verified. Review the request, service and invoice before retrying.',$e);}
                $review?->record($l);
                return true;
            }
            if ($reason === OperationWriter::STAFF_REFUND) { throw new \DomainException('This request cannot set a partial refund. Use Refund on the payment to choose the amount.'); }
            self::closeUnsentLocked($l, $op, $reason, $now);
            $review?->record($l);
            return false;
        });
        return $closed?$this->creditClosed(Operation::findOrFail($id)):$this->creditRejected($id);
    }

    /** The caller holds this request and its invoice. Only the payment action may stop queued work without a waiver. */
    public static function closeUnsentLocked(array $l, Operation $op, string $reason, \DateTimeImmutable $now): void
    {
        $staffId = StaffFinancialRights::require($l, $reason);
        if (($l['advisory'] ?? true) || !$l['operations']->contains(fn($row)=>$row===$op) || $op->returnDecided()) {
            throw new StaffReviewRefused(StaffOperationReview::CHANGED);
        }
        if ($reason === OperationWriter::STAFF_REFUND && Operations::unclaimed($op)) {
            Operations::apply($op, OperationEvent::Hold);
        }
        $purchase = in_array($op->action, ['register', 'transfer'], true);
        $prior = $purchase ? OperationTerminalProof::requireClosable($op, $l['domain'], $l['operations'], $now)
            : RefundProof::requireUnsent($op, $l['domain']);
        RefundPayment::requireCurrent($op, $l, closing:true);
        if ($purchase) { OperationTerminalProof::recordUnsent($op, $prior, $now); }
        ContactRecovery::financialDisposition($op, ['actor_id' => $staffId, 'reason' => $reason,
            'operation_key' => $op->operation_key, 'generation' => $op->authority_generation], $now);
        if ($purchase) { TransferInputs::clearTerminalCode($op); }
        AcquisitionRetirement::retainClosure($op,$l['transactions']->where('invoice_id',$op->invoice_id),
            $l['invoices']->firstWhere('id',$op->invoice_id)?->status,$now);
        // The order and its service end in this commit, before any money moves: a refund that fails later leaves
        // a cancelled service and a retryable refund, never a refund for a live service.
        if ($purchase) {
            $l['domain']->update(['status' => $op->action === 'transfer' ? 'transfer_rejected' : 'registration_rejected']);
            NativeDomainGuard::terminal($l, $op);
        }
        elseif ($op->funding_basis==='paid_invoice' && !RefundCandidates::staffClosed($op)) { InvoiceMoney::waive($op,$l); }
    }

    /** $operation: its id, or a row the caller just read; the decision reads it again under its locks. */
    public function creditRejected(int|Operation $operation, ?StaffOperationReview $review = null): ?array
    {
        OperationClaims::outside();
        $id = $operation instanceof Operation ? (int) $operation->id : $operation;
        if ($review && ($review->action !== 'credit' || $review->operationId !== $id)) {
            throw new StaffReviewRefused(StaffOperationReview::CHANGED);
        }
        $seen = $operation instanceof Operation ? $operation : Operation::withCloseAuthority()->findOrFail($id); $staff = $review !== null;
        if (RefundCandidates::staffClosed($seen)) {
            if ($staff) { throw new StaffReviewRefused(RefundCandidates::STAFF_CLOSED); }
            return null;
        }
        // A departed holding released its name: its late money is credited on the released row, never a new holding.
        if ($seen->domain?->status === 'departed') { return $this->creditDeparted($seen, $review); }
        // Automatic work first releases an earlier card return and stops while it is pending (release()); a request without
        // one reads money once, in the decision. A staff review is answered now on the full scope.
        $returned = null;
        for ($settled = $review !== null; ; $settled = true) {
            $earlier = false;
            $decision = ReceiptReturns::close($seen, self::request($seen, $review ? null : self::REJECTED, $review?->actorId),
                function (array $l, array $prepared) use ($id, $review, $settled, &$earlier): ?array {
                    $money=null;
                    if(!$settled&&($earlier=ReceiptReturns::earlier($l['operations']->firstWhere('id',$id),$l,$money))){return null;}
                    $release=false;$overdrawn=null;$value=$this->creditRejectedLocked($l,$id,$review,$prepared,$release,$overdrawn,$money);
                    RefundRepairs::finishLocked($l['operations']->firstWhere('id',$id),$l,$this->clock->now()->getTimestamp(),release:$release,overdrawn:$overdrawn,money:$money);
                    return $value;
                });
            if (!$earlier || $decision->outcome === MoneyOutcome::Deferred || $decision->error) { break; }
            $returned = ReceiptReturns::release($id, $this->clock->now(), self::REJECTED, $deferred);
            if ($deferred) { return $returned; }
            if (ReturnOutcome::of($seen->refresh())->pending()>0) { return $returned; }
        }
        if ($decision->outcome === MoneyOutcome::Deferred) { if ($staff) { throw new StaffReviewRefused(MoneyDecisions::BUSY); } return $returned ?? null; }
        if ($decision->error) { if(!$decision->error instanceof StaffReviewRefused){RefundRepairs::failed($id,$this->clock->now()->getTimestamp());} if($staff&&$decision->error instanceof OperationRefused){throw new StaffReviewRefused($decision->error->getMessage());} throw $decision->error; }
        return $decision->value ?? $returned ?? null;
    }

    /** $money: in, the decision's money record if already read; out, a record whose card returns are still current, else null. */
    private function creditRejectedLocked(array $l, int $id, ?StaffOperationReview $review, array $prepared, bool &$release, ?bool &$overdrawn, ?array &$money = null): ?array
    {
        $read = $money; $money = null;
        $review?->check($l); $op = $l['operations']->firstWhere('id', $id);
        if ($op && RefundCandidates::staffClosed($op)) {
            if ($review) { throw new StaffReviewRefused(RefundCandidates::STAFF_CLOSED); }
            return null;
        }
        // A cancelled in-flight receipt and later money use incremental returns; neither assumes full settlement.
        if ($op?->state === 'rejected' && (RefundProof::retired($op, $l['domain'])
            || (($op->returnDecided()||self::closedReceipts($op)!==null)&&FundsWaits::closedRenewal($op,$l['domain'])))) {
            $value=$this->creditLate($op,$l,$review,prepared:$prepared);$overdrawn=false;return $value;
        }
        if (!$op || $op->state !== 'rejected') { if($review){throw new StaffReviewRefused('No pending account credit. Reload this page.');} $release=$op?->state==='rejected';return null; }
        $existing=$op->returnDecided();
        if($existing){
            $priorMoney=$read??InvoiceMoney::load($l,(int)$op->invoice_id);
            if(ReceiptReturns::remainingLine($op,$priorMoney)===0||$priorMoney['returnable']===0){$money=$priorMoney;$release=true;$review?->record($l);return null;}
        }
        RefundProof::requireReturnable($op, $l['domain'], $sentReason);
        $staffRequired = $sentReason !== null && $sentReason !== RegistrationRefusals::CODE && $op->funding_basis === 'paid_invoice'
            && in_array($op->action, ['register', 'transfer'], true);
        // Existing receipt plans resume above. A verified registration refusal returns the payment; any other registrar answer
        // needs Staff Credit before a paid purchase return.
        if ($staffRequired && !$review && !$existing) { return null; }
        $approved = $op->closeAuthority(true);
        if ($approved !== null && (array_keys($approved) !== ['actor_id', 'reason', 'operation_key', 'generation']
            || !is_int($approved['actor_id']) || $approved['actor_id'] < 1 || !is_string($approved['reason']) || !preg_match('/^[a-z][a-z0-9_]{4,63}$/D', $approved['reason'])
            || $approved['operation_key'] !== $op->operation_key || $approved['generation'] !== $op->authority_generation)) {
            throw new \DomainException('Refund authorization identity changed.');
        }
        $timeout = RefundProof::transferTimeout($op, $l['domain']);
        $terminal = !$timeout && (OperationTerminalProof::safe($op, $l['domain']) || PrivacyRetirement::safe($op, $l['domain']));
        if ($op->action === 'transfer' && $sentReason !== TransferRejections::CODE && !$timeout && !$terminal) {
            throw new \DomainException('Transfer timeout proof required.');
        }
        $approvedReturn = $approved && ($op->action !== 'register' || $sentReason !== null || $terminal);
        if (!$approvedReturn && !$staffRequired && !$timeout && !$terminal && !RefundProof::retired($op, $l['domain'])) {
            throw new \DomainException('No retained refund disposition.');
        }
        if($op->funding_basis==='complimentary'){
            ComplimentaryInvoices::require($op,$l);
            if(in_array($op->action,['register','transfer'],true)){
                $l['domain']->update(['status'=>$op->action==='transfer'?'transfer_rejected':'registration_rejected']);
                NativeDomainGuard::terminal($l,$op);
            }
            $review?->record($l);return null;
        }
        // Recording a final registrar answer is independent of today's funding; moving money is not.
        if($sentReason!==null&&!in_array($l['invoices']->firstWhere('id',$op->invoice_id)?->status,['paid','cancelled'],true)){
            throw new OperationRefused(OperationFailure::PaymentReview,'The invoice is not paid or proven closed. Review its current payment status before returning money.');
        }
        $payment = $sentReason!==null?RefundPayment::requireSent($op,$l):RefundPayment::requireCurrent($op,$l,closing:true);
        if (in_array($op->action, ['register', 'transfer'], true)) {
            $l['domain']->update(['status' => $op->action === 'transfer' ? 'transfer_rejected' : 'registration_rejected']);
            NativeDomainGuard::terminal($l, $op);
        }
        else { InvoiceMoney::waive($op, $l); }
        $money = InvoiceMoney::load($l, (int)$op->invoice_id, $peers);$overdrawn=$money['overdrawn'];
        InvoiceMoney::requireDebt($money);
        // A proved unsent closure of a dedicated invoice retains the issued amount after native cancellation.
        $wholeCancellation = !$existing && $sentReason === null && ($terminal || $timeout)
            && !isset($money['closedLineShares'][$op->invoice_item_id]) && $peers->count() === 1
            && $l['invoices']->firstWhere('id',$op->invoice_id)?->status==='cancelled'
            && $l['items']->where('invoice_id',$op->invoice_id)->count() === 1;
        $cap = $wholeCancellation ? PricingRule::minor($op->amount) : ReceiptReturns::remainingLine($op,$money);
        $left = min($cap, $money['returnable']);
        if ($left === 0) { $review?->record($l); return null; }
        $payment['amount'] = PricingRule::decimal($left); $payment['payments'] = [];
        $payment['invoice_total_minor']=$money['T'];
        foreach ($money['receipts'] as $receiptId => $receipt) {
            $minor = min($left, array_sum(InvoiceMoney::heldFor($money, $receiptId)));
            if ($minor > 0) { $payment['payments'][] = ['id'=>$receiptId, 'amount_minor'=>$minor]; $left -= $minor; }
            if ($left === 0) { break; }
        }
        // Staff chose account credit for this answer, so the card return is skipped and the credit below applies.
        $chosen = RegistrarAnswers::creditOnly($op, $l['domain']);
        if (!$chosen && ReceiptReturns::reserve($op, $l, $payment, $money, $prepared)) { $money = null; $review?->record($l); return null; }
        AccountCredit::post($l, Posting::returned($op, $money, PricingRule::minor($payment['amount']), array_column($payment['payments'],'amount_minor','id')));
        ReceiptReturns::decide($op, 'account_credit');
        $review?->record($l);
        return ['amount' => $payment['amount'], 'currency' => 'USD'];
    }
}
