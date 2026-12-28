<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;

use App\Enums\InvoiceTransactionStatus;
use App\Models\{Invoice, InvoiceTransaction, User};
use Illuminate\Support\{Collection, Str};
use Illuminate\Support\Facades\{Auth, Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\ResultReason;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\InvoiceBalance;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDecisions, StripeGateway};
use Paymenter\Extensions\Servers\Domains\Money\Native\{HoldingNativeLocks, MoneyOutcome, MoneyRequest};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, OperationEvent, Operations, OperationWriter, StepKey, Transition};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{OwnerAutoRenew, RenewalCycles, RenewalStop};
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffFinancialRights};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, StaffOperationReview, StaffReason, StaffReviewRefused};
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;

/** One reviewed payment, including non-domain lines. Only the gateway owns the outcome. */
final class StaffRefund
{
    private const CHANGED = 'The refund review expired or the invoice or request changed. Refresh Transactions and reopen Refund.';
    private const FUNDS = 'The available payment could not be verified. Reconcile the invoice, account credit and pending refunds before retrying.';
    private const WAIT = 'The registrar may still process this request. Check the registrar request, then reopen Refund after the answer.';
    private const RECOVERY = 'This request has its own refund process. Check the request and any pending payment in Transactions.';
    private const SPLIT = 'The refund split is invalid. Enter positive amounts within each selected line and the payment limit.';

    public static function quote(User $actor, int $invoiceId, int $paymentId, string $key): array
    {
        self::authorize($actor->fresh('role'), $actor->id);
        if (!str_starts_with($key,'staff:') || strtolower($key)!==$key || !Str::isUuid(substr($key,6))) {
            throw new StaffReviewRefused(self::CHANGED);
        }
        try {
            $peers = InvoiceMoney::peers([$invoiceId]);
            $anchor = self::anchor($peers);
            $l = HoldingLocks::take($anchor->domain??throw new StaffReviewRefused(self::CHANGED), $actor->id, advisory:true, completeInvoices:true);
            [$invoice,$payment] = self::payment($l,$invoiceId,$paymentId);
            $invoice->setRelation('items',$l['items']->where('invoice_id',$invoiceId));
            $money = InvoiceMoney::project($invoice,$l['transactions']->where('invoice_id',$invoiceId),$peers);
            [$quote,$stamp] = self::review($l,$peers,$invoice,$payment,$money);
            $ticket = Crypt::encryptString(json_encode([
                'purpose'=>OperationWriter::STAFF_REFUND, 'actor'=>$actor->id, 'owner'=>$invoice->user_id,
                'invoice'=>$invoiceId, 'payment'=>$paymentId, 'key'=>$key, 'stamp'=>$stamp,
                'until'=>app(Clock::class)->now()->getTimestamp()+900,
            ],JSON_THROW_ON_ERROR));
            return $quote+['ticket'=>$ticket];
        } catch (StaffReviewRefused $e) { throw $e; }
        catch (\Exception $e) { throw new StaffReviewRefused(self::FUNDS,0,$e); }
    }

    /** @param array<int,int> $lines Selected native item ids mapped to positive minor amounts. */
    public static function decide(User $actor, int $invoiceId, int $paymentId, string $ticket, array $lines, string $reason): array
    {
        StaffReason::require($reason);
        $t = StaffHoldingReview::open($ticket,['purpose'=>OperationWriter::STAFF_REFUND,'actor'=>$actor->id,'invoice'=>$invoiceId,'payment'=>$paymentId],
            app(Clock::class)->now()->getTimestamp());
        if (!$t || DB::transactionLevel()!==0) { throw new StaffReviewRefused(self::CHANGED); }
        ksort($lines,SORT_NUMERIC);
        $anchor = self::anchor(InvoiceMoney::peers([$invoiceId]));
        $request = new MoneyRequest($anchor->domain??throw new StaffReviewRefused(self::CHANGED),$actor->id); $off = [];
        $result = ReceiptReturns::close($anchor,$request,static function(array $l,array $prepared) use ($t,$lines,$reason,$anchor,&$off): array {
            self::authorize($l['staff'],$t['actor']);
            StaffFinancialRights::require($l,OperationWriter::STAFF_REFUND);
            [$invoice,$payment] = self::payment($l,$t['invoice'],$t['payment']);
            if ($invoice->user_id!==$t['owner']) { throw new StaffReviewRefused(self::CHANGED); }
            $gateway = $prepared[$payment->transaction_id]??throw new ReceiptUnprepared(self::CHANGED);
            if (!$gateway instanceof StripeGateway) { throw new StaffReviewRefused(StripeGateway::REFUND_UNAVAILABLE); }
            $key = $t['key'];
            // Replay is a read even if a dispute now needs recovery. The anchor owns the original split.
            $replay = collect(OperationAttempts::moneyDecisions([$anchor->id]))->contains('key',$key);
            if ($replay) {
                $peers = HoldingNativeLocks::rows(Operation::where('invoice_id',$invoice->id));
                $money = InvoiceMoney::lockedRecord($l,$invoice->id,$peers);
            } else { $money = InvoiceMoney::load($l,$invoice->id,$peers); }
            if ($prior = $money['staffRefunds'][$key]??null) {
                if ($prior['actor']!==$t['actor'] || $prior['payment']!==$t['payment'] || $prior['lines']!==$lines) {
                    throw new StaffReviewRefused('This refund already has a different split or owner. Check the first request in Transactions and reopen Refund.');
                }
                return self::result($prior);
            }
            $receipt = $money['receipts'][$payment->id]??throw new StaffReviewRefused(self::FUNDS);
            if ($replay || self::anchor($peers)->id!==$anchor->id || InvoiceMoney::ledgerAllocation($money,$receipt,$key)) {
                throw new StaffReviewRefused(self::CHANGED);
            }
            [$quote,$stamp,$bound] = self::review($l,$peers,$invoice,$payment,$money);
            $total = self::total($quote,$lines);
            if (!hash_equals($t['stamp'],$stamp)) { throw new StaffReviewRefused(self::CHANGED); }

            $decision = ['actor'=>$t['actor'],'payment'=>$payment->id,'key'=>$key,'lines'=>$lines,
                'operations'=>[],'bases'=>[],'closed'=>[],'auto_renew_off'=>[]];
            $now = app(Clock::class)->now();
            foreach (array_keys($lines) as $id) {
                $line = $quote['lines'][$id];
                $decision['bases'][$id] = $line['basis_minor'];
                $decision['operations'][$id] = $line['operation_id'];
                if (!isset($bound[$id])) { continue; }
                [$op,$holding] = $bound[$id];
                app(OwnerAutoRenew::class)->offForStaffLocked($holding); $off[$op->domain_id] = $op->domain_id;
                $decision['auto_renew_off'][] = $id;
                if ($line['effect']==='close_unsent') {
                    Refunds::closeUnsentLocked($holding,$op,OperationWriter::STAFF_REFUND,$now);
                    $decision['closed'][] = $id;
                }
            }
            $gateway->refundPayment($invoice,$payment->id,$key,$total,$reason);
            if (OperationWriter::at($now)->recordMoneyDecision($anchor->id,OperationWriter::STAFF_REFUND,$key,$decision)!==Transition::Applied) {
                throw new StaffReviewRefused(self::CHANGED);
            }
            $fresh = InvoiceMoney::lockedRecord($l,$invoice->id,$peers);
            $allocation = InvoiceMoney::ledgerAllocation($fresh,$fresh['receipts'][$payment->id],$key);
            if (($allocation['state']??null)!=='reserved' || (int)$allocation['amount_minor']!==$total
                || ($fresh['staffRefunds'][$key]['lines']??null)!==$lines) { throw new StaffReviewRefused(self::FUNDS); }
            return self::result($decision);
        });
        if ($result->outcome===MoneyOutcome::Deferred) { throw new StaffReviewRefused(MoneyDecisions::BUSY); }
        if ($result->error instanceof StaffReviewRefused || $result->error instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            throw $result->error;
        }
        if ($result->error) { throw new StaffReviewRefused(self::FUNDS,0,$result->error); }
        // The refund stands. A renewal invoice that can't close now closes in the daily run.
        foreach ($off as $domain) { rescue(static fn () => app(RenewalCycles::class)->closeOffUnpaid($domain), static fn (\Throwable $e) => UnexpectedError::log($e,'renewal invoice cancellation',$domain), false); }
        return $result->value;
    }

    private static function total(array $quote,array $lines): int
    {
        if ($quote['refusal']) { throw new StaffReviewRefused($quote['refusal']); }
        foreach ($lines as $id=>$minor) {
            $line = $quote['lines'][$id]??throw new StaffReviewRefused(self::SPLIT);
            if ($line['refusal']) { throw new StaffReviewRefused($line['refusal']); }
            if (!is_int($minor) || $minor<1 || $minor>$line['remaining_minor']) { throw new StaffReviewRefused(self::SPLIT); }
        }
        $total = array_sum($lines);
        if (!$lines || $total>$quote['refundable_minor']) { throw new StaffReviewRefused(self::SPLIT); }
        return $total;
    }

    private static function result(array $d): array
    {
        return ['key'=>$d['key'],'payment_id'=>$d['payment'],'amount_minor'=>array_sum($d['lines']),'lines'=>$d['lines'],
            'closed_item_ids'=>$d['closed'],'auto_renew_off_item_ids'=>$d['auto_renew_off']];
    }

    private static function authorize(?User $staff,int $id): void
    {
        if ($staff?->id!==$id || Auth::id()!==$id || !$staff->hasPermission('admin.invoices.view')
            || !$staff->hasPermission('admin.invoice_transactions.update')) {
            throw new StaffReviewRefused('You cannot refund this payment. Ask billing staff who can view and update invoices and update payments.');
        }
        try { StaffOperationReview::requirePermission($staff,'refund',null); }
        catch (StaffReviewRefused) {
            throw new StaffReviewRefused('You cannot refund domain requests. Ask staff who can manage and refund domain requests and update invoices.');
        }
        if (!$staff->hasPermission(Staff::COSTS)) {
            throw new StaffReviewRefused('You cannot view registrar costs. Ask domain staff with permission to view costs to review this refund.');
        }
    }

    private static function anchor(Collection $peers): Operation
    {
        return $peers->sortBy(['domain_id','id'])->first()??throw new StaffReviewRefused(self::CHANGED);
    }

    private static function payment(array $l,int $invoiceId,int $paymentId): array
    {
        $invoice = $l['invoices']->firstWhere('id',$invoiceId);
        if ($invoice?->status!==Invoice::STATUS_PAID) {
            throw new StaffReviewRefused('Only paid invoices qualify for a refund. Refresh the invoice and check its status.');
        }
        $payment = $l['transactions']->firstWhere('id',$paymentId);
        if ($payment?->invoice_id!==$invoiceId || $payment->status!==InvoiceTransactionStatus::Succeeded
            || $payment->is_credit_transaction || $payment->amount<=0 || !StripeGateway::known($payment->gateway)
            || $invoice->currency_code!=='USD') { throw new StaffReviewRefused(self::FUNDS); }
        return [$invoice,$payment];
    }

    /** The same projection under advisory reads and writer locks. Only native ids and display facts leave this class. */
    private static function review(array $l,Collection $peers,Invoice $invoice,InvoiceTransaction $payment,array $money): array
    {
        $receipt = $money['receipts'][$payment->id]??throw new StaffReviewRefused(self::FUNDS);
        $limit = InvoiceMoney::staffCardLimit($money,$payment->id);
        $refusal = match (true) {
            $receipt['refundable_minor']===null => StripeGateway::REFUND_UNAVAILABLE,
            $limit===0 => $receipt['refund_refusal']??self::FUNDS,
            default => null,
        };
        $bindings = $stamps = $prior = [];
        $holdings = [$l['domain']->id=>$l];
        foreach ($peers->sortBy(['domain_id','id']) as $peer) {
            if ($peer->funding_basis!=='paid_invoice') { throw new StaffReviewRefused(self::CHANGED); }
            if (!isset($holdings[$peer->domain_id])) {
                $seed = $peer->domain;
                if ($seed?->user_id!==$invoice->user_id) { throw new StaffReviewRefused(self::CHANGED); }
                $holdings[$peer->domain_id] = HoldingLocks::take($seed,$l['staff']?->id,$l['advisory'],completeInvoices:true);
            }
            $holding = $holdings[$peer->domain_id];
            $op = $holding['operations']->firstWhere('id',$peer->id);
            if (!$op || $holding['user']->id!==$invoice->user_id || $op->invoice_id!==$invoice->id) {
                throw new StaffReviewRefused(self::CHANGED);
            }
            try { [, $item] = RefundPayment::requireLine($op,$holding); }
            catch (\DomainException $e) { throw new StaffReviewRefused(self::CHANGED,0,$e); }
            $stamps[] = StaffOperationReview::stamp($op,$holding['domain']);
            $prior[$item->id] = ($prior[$item->id]??0)+ReturnOutcome::of($op,$money)->amount();
            $previous = $bindings[$item->id][0]??null;
            if ($previous && ($previous->state!=='rejected' || $previous->domain_id!==$op->domain_id || $previous->action!==$op->action)) {
                throw new StaffReviewRefused(self::CHANGED);
            }
            $bindings[$item->id] = [$op,$holding];
        }
        $lines = [];
        $left = $limit;
        foreach ($invoice->items->sortBy('id') as $item) {
            $id = $item->id;
            [$op,$holding] = $bindings[$id]??[null,null];
            $amounts = InvoiceBalance::refundLine($money, $id, $prior[$id] ?? 0);
            [$effect,$blocked] = $op ? self::effect($op,$holding) : ['none',null];
            if ($op && !$blocked && ($blocked = OwnerAutoRenew::staffOffRefusal($holding))) { $effect = 'wait'; }
            $suggested = $blocked ? 0 : min($left,$amounts['remaining_minor']);
            $left -= $suggested;
            $cost = $op?->cost['actual']??null;
            $lines[$id] = ['item_id'=>$id,'operation_id'=>$op?->id,'action'=>$op?->action,'domain'=>$holding['domain']->domain??null,
                'cost'=>isset($cost['amount'],$cost['currency']) ? ['amount'=>$cost['amount'],'currency'=>$cost['currency']] : null,
                'auto_renew_off'=>$op ? RenewalStop::ownerOff($holding) : null,'effect'=>$effect,'refusal'=>$blocked,
                ...$amounts,'suggested_minor'=>$suggested];
        }
        $quote = ['currency'=>$invoice->currency_code,'refundable_minor'=>$limit,'refusal'=>$refusal,'lines'=>$lines,
            'delete_refusal'=>'A refund can’t delete a domain at the registrar.'];
        $stamp = hash('sha256',json_encode([$quote,$stamps,$money['receipts'],$money['T'],$payment->fee,
            $invoice->adjustmentNotes->map(fn($note)=>$note->getRawOriginal())->values(),
            $invoice->items->map(fn($item)=>$item->getRawOriginal())->values()],JSON_THROW_ON_ERROR));
        return [$quote,$stamp,$bindings];
    }

    private static function effect(Operation $op,array $l): array
    {
        if ($op->return_to!==null || ($op->state==='rejected' && !RefundCandidates::staffClosed($op))) {
            return ['wait',self::RECOVERY];
        }
        foreach ($l['operations'] as $other) {
            if ($other->id===$op->id || $other->action!=='renew' || in_array($other->state,['succeeded','rejected'],true)) { continue; }
            if (!self::unsent($other,$l)) { return ['wait','The registrar may still process a separate renewal request for this domain. Check that renewal request, then reopen Refund after the answer.']; }
            // Renewal execution cannot admit an unpaid request. Its invoice and term remain separate.
            if ($other->funding_basis==='paid_invoice' && $l['invoices']->firstWhere('id',$other->invoice_id)?->status===Invoice::STATUS_PENDING) { continue; }
            return ['wait','A separate renewal request for this domain is still open. Complete or cancel that request, then reopen Refund.'];
        }
        if ($op->state==='succeeded') { return ['keep',null]; }
        if (RefundCandidates::staffClosed($op)) { return ['closed',null]; }
        if (!self::unsent($op,$l)) { return ['wait',self::WAIT]; }
        if (($refused = self::refused($op)) || $op->action==='renew') {
            return ['wait',($refused ? Labels::reason($op->safe_code).'. ' : '').'Open the request and choose Put on hold if needed, then Cancel and refund. This closes the request and returns the remaining payment.'];
        }
        return ['close_unsent',null];
    }

    /** The registrar answered that it did not take the order. The proof in unsent() still checks that answer. */
    private static function refused(Operation $op): bool
    { return $op->state==='held' && in_array($op->safe_code,ResultReason::REFUSED_HOLDS,true); }

    private static function unsent(Operation $op,array $l): bool
    {
        if (!in_array($op->state,OperationEvent::UNSENT,true) || Operations::worker($op)) { return false; }
        $attempt = match ($op->action) {
            'renew'=>OperationAttempts::current($op->id,StepKey::renew(),!$l['advisory']),
            'register','transfer'=>$op->acquisitionAttemptFacts(),
            default=>$op->managementAttemptFacts(),
        };
        // The proof below reads a sealed renewal's answer and any order's refusal, so only another current claim waits here.
        if ($attempt?->current && !$attempt->released && !self::refused($op) && ($op->action!=='renew' || !$attempt->sealed())) { return false; }
        try {
            if (in_array($op->action,['register','transfer'],true)) {
                OperationTerminalProof::requireClosable($op,$l['domain'],$l['operations'],app(Clock::class)->now());
            } else { RefundProof::requireUnsent($op,$l['domain']); }
        } catch (\DomainException) { return false; }
        return true;
    }
}
