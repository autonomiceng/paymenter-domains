<?php
// Enom 444f31c/d1392a8 Services/Refunds.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;

use App\Models\{Credit, User};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionRetryProof;
use Paymenter\Extensions\Servers\Domains\Services\{AcquisitionRetirement, ComplimentaryInvoices, ContactRecovery,
    FreshTransaction, FundsWaits, HoldingLocks, InvoiceMoney, MoneyDecisions, MoneyOutcome, NativeDomainGuard,
    OperationClaims, OperationFailure, OperationRefused, PayCheck, PricingRule, PrivacyRetirement, RefundProof, RegistrarAnswers, RenewalRetries,
    StaffFinancialRights, StaffOperationReview, StaffReviewRefused, TransferInputs, TransferRejections};

trait CreditsRejectedRequests
{
    public function refundHeld(User $actor, int $id, string $reason, ?StaffOperationReview $review = null): ?array
    {
        OperationClaims::outside(); $seed = Operation::findOrFail($id)->domain()->firstOrFail();
        $closed = FreshTransaction::run(function () use ($seed, $actor, $id, $reason, $review): bool {
            $l = HoldingLocks::take($seed, (int) $actor->id, foreignInvoices:true); $review?->check($l); $staffId = StaffFinancialRights::require($l, $reason);
            $op = $l['operations']->firstWhere('id', $id);
            if (!$op) { throw new \DomainException('Missing refund obligation.'); }
            if (array_key_exists('refund_authorization', $op->funding ?? [])) {
                if ($review || $op->state !== 'rejected') { throw new \DomainException('Invalid retained refund disposition.'); }
                return false;
            }
            if ($op->state !== 'held' || array_key_exists('refund', $op->funding ?? [])) { throw new \DomainException('Only held unpaid-to-provider requests may be closed.'); }
            $now = $this->clock->now();
            $purchase = in_array($op->action, ['register', 'transfer'], true);
            if($purchase&&$op->funding_basis==='paid_invoice'&&AcquisitionRetryProof::virgin($op)
                &&$l['invoices']->firstWhere('id',$op->invoice_id)?->status==='cancelled'){
                try{app(AcquisitionRetirement::class)->closeLocked($l,$op,$staffId,$reason,PayCheck::notice('cancelled'));}
                catch(OperationRefused $e){
                    $next=match($e->getMessage()){
                        'Only an unpaid order with no other requests or registrar evidence can be retired.','Unpaid terminal proof is unavailable.'=>' Review the order and registrar request before retrying.',
                        'This order has a payment or payment attempt, so it cannot be retired. The name stays reserved.'=>' Check the invoice and pending payments before retrying.',
                        'The registrar may have received this request.'=>' Review its outcome before retrying.',
                        default=>null,
                    };
                    if($next!==null){throw new OperationRefused($e->reason,$e->getMessage().$next,$e);}
                    throw $e;
                }
                catch(\DomainException $e){throw new OperationRefused(OperationFailure::PaymentReview,'Order closure could not be verified. Review the request, service and invoice before retrying.',$e);}
                $review?->record($l);
                return true;
            }
            $prior = $purchase ? OperationTerminalProof::requireClosable($op, $l['domain'], $l['operations'], $now)
                : RefundProof::requireUnsent($op, $l['domain']);
            RefundPayment::requireCurrent($op, $l, closing:true);
            if ($purchase) { OperationTerminalProof::recordUnsent($op, $prior, $now); }
            $audit = ['actor_id' => $staffId, 'reason' => $reason, 'at' => $now->format(DATE_ATOM),
                'operation_key' => $op->operation_key, 'generation' => $op->authority_generation];
            // Retain the decision if credit fails; retryPending independently rechecks funding and negative proof.
            ContactRecovery::financialDisposition($op, ['state' => 'rejected', 'safe_code' => 'refund_approved',
                'funding' => [...($op->funding ?? []), 'refund_authorization' => $audit]]);
            if ($purchase) { TransferInputs::clearTerminalCode($op); }
            // The customer pending-refund step belongs only to this paid held-order cancellation, never a zero receipt or registrar refusal.
            if(in_array($op->action,['register','transfer'],true)&&$op->funding_basis==='paid_invoice'){
                $op->update(['policy'=>[...($op->policy??[]),'held_order_refund'=>true]]);
            }
            AcquisitionRetirement::retainClosure($op,$l['transactions']->where('invoice_id',$op->invoice_id),
                $l['invoices']->firstWhere('id',$op->invoice_id)?->status,$this->clock->now());
            // The order and its service end in this commit, before any money moves: a refund that fails later leaves
            // a cancelled service and a retryable refund, never a refund for a live service.
            if (in_array($op->action, ['register', 'transfer'], true)) {
                $l['domain']->update(['status' => $op->action === 'transfer' ? 'transfer_rejected' : 'registration_rejected']);
                NativeDomainGuard::terminal($l, $op);
            }
            elseif ($op->funding_basis==='paid_invoice') { InvoiceMoney::waive($op,$l); }
            $review?->record($l);
            return false;
        });
        return $closed?$this->creditClosed(Operation::findOrFail($id)):$this->creditRejected($id);
    }

    public function creditRejected(int $id, ?StaffOperationReview $review = null): ?array
    {
        OperationClaims::outside();
        if ($review && ($review->action !== 'credit' || $review->operationId !== $id)) {
            throw new StaffReviewRefused(StaffOperationReview::CHANGED);
        }
        $seen = Operation::findOrFail($id); $staff = $review !== null;
        // A departed holding released its name: its late money is credited on the released row, never a new holding.
        if ($seen->domain?->status === 'departed') { return $this->creditDeparted($seen, $review); }
        if (!$review && ReceiptReturns::plans($seen)) {
            $returned = ReceiptReturns::release($id, $this->clock->now(), self::REJECTED, $deferred);
            if ($deferred) { return $returned; }
            $seen->refresh();
            if (ReceiptReturns::malformed($seen) || ReceiptReturns::outstanding($seen)>0) { return $returned; }
        }
        // A staff review is answered now on the full scope; automatic work locks only the order's invoice.
        $decision = ReceiptReturns::close($seen, self::request($seen, $review ? null : self::REJECTED, $review?->actorId),
            function (array $l, array $prepared) use ($id, $review): ?array {
                $release=false;$overdrawn=null;$value=$this->creditRejectedLocked($l,$id,$review,$prepared,$release,$overdrawn);
                RefundRepairs::finishLocked($l['operations']->firstWhere('id',$id),$l,$this->clock->now()->getTimestamp(),release:$release,overdrawn:$overdrawn);
                return $value;
            });
        if ($decision->outcome === MoneyOutcome::Deferred) { if ($staff) { throw new StaffReviewRefused(MoneyDecisions::BUSY); } return $returned ?? null; }
        if ($decision->error) { if(!$decision->error instanceof StaffReviewRefused){RefundRepairs::failed($id,$this->clock->now()->getTimestamp());} if($staff&&$decision->error instanceof OperationRefused){throw new StaffReviewRefused($decision->error->getMessage());} throw $decision->error; }
        return $decision->value ?? $returned ?? null;
    }

    private function creditRejectedLocked(array $l, int $id, ?StaffOperationReview $review, array $prepared, bool &$release, ?bool &$overdrawn): ?array
    {
        $review?->check($l); $op = $l['operations']->firstWhere('id', $id);
        // A cancelled in-flight receipt and later money use incremental returns; neither assumes full settlement.
        if ($op?->state === 'rejected' && (RefundProof::retired($op, $l['domain'])
            || ((isset($op->funding['refund'])||self::closedReceipts($op)!==null)&&FundsWaits::closedRenewal($op,$l['domain'])))) {
            $value=$this->creditLate($op,$l,$review,prepared:$prepared);$overdrawn=false;return $value;
        }
        if (!$op || $op->state !== 'rejected') { if($review){throw new StaffReviewRefused('No pending account credit. Reload this page.');} $release=$op?->state==='rejected';return null; }
        $existing=array_key_exists('refund',$op->funding??[]);
        if($existing){
            $priorMoney=InvoiceMoney::load($l,(int)$op->invoice_id);
            if(ReceiptReturns::remainingLine($op,$priorMoney)===0||$priorMoney['returnable']===0){$release=true;$review?->record($l);return null;}
        }
        if(RenewalRetries::resolved($op,$l['domain'])){$review?->record($l);return null;} // Its paid debt belongs to the proved retry, not a refund.
        RefundProof::requireReturnable($op, $l['domain'], $sentReason);
        $staffRequired = $sentReason !== null && $op->funding_basis === 'paid_invoice'
            && in_array($op->action, ['register', 'transfer'], true);
        // Existing receipt plans resume above. A registrar answer alone never starts a paid purchase return.
        if ($staffRequired && !$review && !$existing) { return null; }
        $approved = $op->funding['refund_authorization'] ?? null;
        if (array_key_exists('refund_authorization', $op->funding ?? []) && (!is_array($approved)
            || array_keys($approved) !== ['actor_id', 'reason', 'at', 'operation_key', 'generation']
            || !is_int($approved['actor_id']) || $approved['actor_id'] < 1 || !is_string($approved['at'])
            || !is_string($approved['reason']) || !preg_match('/^[a-z][a-z0-9_]{4,63}$/D', $approved['reason'])
            || $approved['operation_key'] !== $op->operation_key || $approved['generation'] !== $op->authority_generation)) {
            throw new \DomainException('Refund authorization identity changed.');
        }
        $timeout = RefundProof::transferTimeout($op, $l['domain']);
        $terminal = !$timeout && OperationTerminalProof::safe($op, $l['domain']);
        if ($op->action === 'transfer' && $sentReason !== TransferRejections::CODE && !$timeout && !$terminal) {
            throw new \DomainException('Transfer timeout proof required.');
        }
        $approvedReturn = $approved && ($op->action !== 'register' || $sentReason !== null || $terminal);
        if (!$approvedReturn && !$staffRequired && !$timeout && !$terminal
            && !RefundProof::retired($op, $l['domain']) && !PrivacyRetirement::safe($op, $l['domain'])) {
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
        $money = InvoiceMoney::load($l, (int)$op->invoice_id);$overdrawn=$money['overdrawn'];
        InvoiceMoney::requireDebt($money);
        $left = min(ReceiptReturns::remainingLine($op,$money), $money['returnable']);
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
        if (!$chosen && ReceiptReturns::reserve($op, $l, $payment, $money, $this->clock->now(), $prepared)) { $review?->record($l); return null; }
        $credit = $l['credit'] ?? new Credit(['user_id' => $l['user']->id, 'currency_code' => 'USD', 'amount' => '0.00']);
        $credit->amount = PricingRule::decimal(PricingRule::minor((string) $credit->amount) + PricingRule::minor($payment['amount']));
        $credit->save();
        InvoiceMoney::transfer($op,$l,ReceiptReturns::increment($op),-PricingRule::minor($payment['amount']),$credit,array_column($payment['payments'],'amount_minor','id'));
        $refund = [...$payment, 'to' => 'account_credit', 'bridge_reason' => $chosen ? 'account_credit_chosen' : 'gateway_return_unavailable', 'credit_id' => (int) $credit->id,
            'at' => $this->clock->now()->format(DATE_ATOM), 'actor_id' => $staffRequired ? ($review?->actorId??$op->funding['refund']['actor_id']??null) : ($approved['actor_id'] ?? null),
            'reason' => $approved['reason'] ?? $sentReason ?? (RefundProof::transferTimeout($op, $l['domain']) ? 'transfer_code_timeout' : (RefundProof::retired($op, $l['domain']) || PrivacyRetirement::safe($op, $l['domain']) ? 'late_retired_payment' : 'terminal_unsent'))];
        ReceiptReturns::retain($op,$refund);
        $review?->record($l);
        return ['amount' => $payment['amount'], 'currency' => 'USD'];
    }
}
