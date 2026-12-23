<?php
// Enom 444f31c Refunds::refundablePayment; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use App\Enums\InvoiceTransactionStatus;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\{Models\Operation, Catalogue\TermSupport};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalCycles};
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceScope;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{InvoiceBinding, UnpaidAcquisitionProof};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementPrivacy, PrivacyRetirement};
/** Exact issued line and complete signed native funding, under HoldingLocks. No lifecycle/price inference. */
final class RefundPayment
{
    public static function requireLine(Operation $op, array $l): array
    {
        $d = $l['domain']; $s = $l['service']; InvoiceScope::cover($l, (int) $op->invoice_id);
        $invoice = $l['invoices']->firstWhere('id', $op->invoice_id); $item = $l['items']->firstWhere('id', $op->invoice_item_id);
        if (!in_array($op->action, ['register', 'renew', 'transfer', 'privacy_purchase', 'privacy_renew'], true) || $op->domain_id !== $d->id || $op->service_id !== $d->service_id
            || $op->server_id !== $d->server_id || $op->registrar_key !== $d->registrar_key || $op->account_fingerprint !== $d->account_fingerprint
            || $op->authority_generation < 1 || $op->authority_generation !== $d->authority_generation || $op->term < TermSupport::MIN_YEARS || $op->term > TermSupport::MAX_YEARS
            || $op->funding_basis !== 'paid_invoice' || !$invoice || !$item || (int) $invoice->user_id !== (int) $s->user_id || $invoice->currency_code !== 'USD'
            || (int) $item->invoice_id !== (int) $invoice->id || (string) $item->quantity !== '1'
            || PricingRule::minor($item->price) <= 0 || ($op->action === 'renew' && !DomainBilling::issuedLine($op, $item))) {
            throw new OperationRefused(OperationFailure::NoPaidLine);
        }
        if (in_array($op->action, ['register', 'transfer'], true)) { InvoiceBinding::requireIdentity($op, $d, $s, $invoice, $item, $l['product']); }
        elseif ($op->action === 'renew') {
            $r = $op->policy['renewal'] ?? [];
            foreach (['user_id', 'order_id', 'product_id'] as $key) {
                if (($r[$key] ?? null) !== (int) $s->$key) { throw new \DomainException('Renewal route changed.'); }
            }
            if (($r['annual_plan_id'] ?? null) !== (int) $s->plan_id || ($r['term'] ?? null) !== (int) $op->term
                || !$op->base_expires_at || !$op->expected_expires_at
                || $op->expected_expires_at->format('Y-m-d') !== TermSupport::extend($op->base_expires_at, (int) $op->term)->format('Y-m-d')
                || $invoice->due_at?->format('Y-m-d') !== ($op->policy['calendar']['due'] ?? null)
                || $item->reference_type !== null || $item->reference_id !== null || $l['items']->where('invoice_id', $invoice->id)->count() !== 1) {
                throw new \DomainException('Renewal line changed.');
            }
        } elseif (in_array($op->action, ['privacy_purchase','privacy_renew'],true)) { ManagementPrivacy::requireLine($op,$l,$invoice,$item); } else { throw new \DomainException('This action has no refund authority.'); }
        return [$invoice, $item];
    }
    /** Retired debt can stop blocking a replacement only while its exact full credit still covers all activity. */
    public static function retiredSettled(Operation $op, array $l): bool
    {
        InvoiceScope::cover($l, (int) $op->invoice_id); // Outside the catch: missing coverage is never "not settled".
        try {
            if (!RefundProof::retired($op, $l['domain'])) { return false; }
            RefundProof::requireUnsent($op, $l['domain']);
            self::requireLine($op, $l);
            // Incremental returns do not grant replacement authority or resolve an unseen Auto Pay attempt.
            // Owner choices read the plain ledger; billing rechecks it under locks.
            $money=($l['advisory'] ?? false) ? InvoiceMoney::project((int)$op->invoice_id) : InvoiceMoney::load($l, (int)$op->invoice_id);
            return self::whole($money)
                && (RenewalCycles::closedEarly($op)||array_sum(array_column($money['receipts'],'gross'))===PricingRule::minor($op->amount))
                && InvoiceMoney::settledWithoutHold($money);
        } catch (\PDOException $e) { throw $e; } catch (\Exception) { return false; }
    }
    /** Every payment went back in full. A lost payment is not a returned payment, even after staff release the account hold. */
    private static function whole(array $money): bool
    {
        foreach ($money['receipts'] as $r) {
            if ($r['gross']!==$r['cashRefunded']+$r['gatewayCredit']+$r['credit']-$r['recovered']) { return false; }
        }
        return $money['N']+$money['recoveredElsewhere']===0 && $money['F']===0 && $money['U']===0;
    }
    /** The order's own share went back in full with nothing pending or held. Money kept for other lines doesn't matter. An
     * invoice cancelled whole keeps no line share, so every payment on it must be back. */
    public static function returned(Operation $op, ?\Closure $moneyFor = null): bool
    {
        if (!$op->returnDecided()) { return false; }
        try {
            $money = ($moneyFor ?? InvoiceMoney::project(...))((int) $op->invoice_id); $outcome = ReturnOutcome::of($op, $money);
            if ($outcome->pending() > 0 || $money['ownerHold'] || $money['invalidDebt'] || InvoiceMoney::returnBlocked($money)) { return false; }
            $share = ReceiptReturns::lineDebt($op, $money);
            return $share > 0 ? $outcome->returned() >= $share : self::whole($money);
        } catch (\PDOException $e) { throw $e; } catch (\Exception) { return false; }
    }
    /** A closed new order shares its invoice's payments with other orders, maybe on another account, so it reads what any of them credited.
     * @return array<int,int> Payment id => minor amount already credited from a closed order. */
    public static function lateCredited(Operation $op, array $money, ?\Illuminate\Support\Collection $observedPeers = null): array
    {
        if ($observedPeers !== null && DB::transactionLevel() > 0) { throw new \LogicException('Observed credits are only for unlocked inspection.'); }
        $ops = $op->safe_code === UnpaidAcquisitionProof::CODE
            ? ($observedPeers ?? Operation::where('invoice_id', $op->invoice_id)->orderBy('id')->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get()) : [$op];
        return self::creditedShares($ops, $money);
    }
    /** Payment id => minor share the operations' returns recorded in the invoice money record. */
    public static function creditedShares(iterable $ops, array $money): array
    {
        $done = [];
        foreach ($ops as $row) {
            foreach (ReturnOutcome::of($row, $money)->covered() as $id => $minor) { $done[$id] = ($done[$id] ?? 0) + $minor; }
        }
        return $done;
    }
    /** Succeeded payments not credited yet. A failed row is not money; a processing row counts once it succeeds. */
    public static function uncreditedShares(array $money): array
    {
        $new = [];
        InvoiceMoney::requireDebt($money);
        if ($money['overdrawn']) { throw new OperationRefused(OperationFailure::PaymentReview,'Returned credit exceeds current settled funds. Review the reversal.'); }
        foreach ($money['receipts'] as $id=>$receipt) {
            $minor = array_sum(InvoiceMoney::heldFor($money, $id));
            if ($minor > 0) { $new[] = ['id'=>$id, 'amount_minor'=>$minor]; }
        }
        return $new;
    }
    public static function requireSent(Operation $op,array $l): array
    {
        [$invoice,$item]=self::requireLine($op,$l);
        $rows=$l['transactions']->where('invoice_id',$invoice->id);
        if($op->action==='renew'){
            $reservation=\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($op)->reservation($op);
            $payments=$reservation?->postings(\Paymenter\Extensions\Servers\Domains\Money\Allocations\PostingSource::Payment)??[];$ids=array_keys($payments);$originalNet=array_sum($payments);
            $valid=$reservation?->covers(PricingRule::minor($op->amount));
        }else{
            $attempt=$op->acquisitionAttempt();$saved=$attempt?->sealFunding();$ids=$saved['transaction_ids']??[];$originalNet=$saved['succeeded_net_minor']??0;
            $valid=$saved!==null&&$attempt->facts->current&&$saved===$attempt->claimFunding()&&($saved['invoice_id']??null)===$invoice->id&&($saved['invoice_item_id']??null)===$item->id
                &&($saved['currency']??null)===$invoice->currency_code&&is_int($saved['invoice_total_minor']??null)&&$saved['invoice_total_minor']>0
                &&is_int($originalNet)&&$originalNet>=$saved['invoice_total_minor'];
        }
        if(!$valid||!is_array($ids)||!$ids||array_filter($ids,fn($id)=>!is_int($id))||count(array_unique($ids))!==count($ids)||array_diff($ids,$rows->where('status',InvoiceTransactionStatus::Succeeded)->pluck('id')->all())){
            throw new OperationRefused(OperationFailure::PaymentReview,'The original payment or registrar attempt cannot be verified. Review the invoice and saved registrar request before recording the answer.');
        }
        $invoice->setRelation('items',$l['items']->where('invoice_id',$invoice->id));
        return ['invoice_id'=>$invoice->id,'invoice_item_id'=>$item->id,'amount'=>$op->amount,'currency'=>$invoice->currency_code,
            'invoice_total_minor'=>PricingRule::minor($invoice->total),'succeeded_net_minor'=>$originalNet,'payments'=>[]];
    }

    public static function requireCurrent(Operation $op, array $l, bool $closing = false,bool $spending=false): array
    {
        [$invoice, $item] = self::requireLine($op, $l);
        if ($invoice->status !== 'paid' && !($invoice->status === 'cancelled' && ($closing || RefundProof::retired($op, $l['domain']) || FundsWaits::closedRenewal($op,$l['domain']) || PrivacyRetirement::safe($op, $l['domain'])))) {
            throw new OperationRefused(OperationFailure::PaymentReview,'The invoice is not paid or proven closed. Check the invoice and request before returning payment.');
        }
        $payments = [];
        foreach ($l['items']->where('invoice_id', $invoice->id) as $row) {
            if (!ctype_digit((string) $row->quantity) || (int) $row->quantity < 1) { throw new OperationRefused(OperationFailure::PaymentReview,'Invoice line is invalid. Review the invoice before retrying.'); }
        }
        foreach ($l['transactions']->where('invoice_id', $invoice->id) as $row) {
            if ($row->status === InvoiceTransactionStatus::Succeeded) {
                $payments[] = ['id' => (int) $row->id, 'amount_minor' => InvoiceMoney::net($row)];
            }
        }
        $advisory=$l['advisory']??false;
        if(!$advisory){$invoice->setRelation('items',$l['items']->where('invoice_id',$invoice->id));}
        $read=fn()=> $advisory?InvoiceMoney::project((int)$invoice->id):
            InvoiceMoney::lockedRecord($l,(int)$invoice->id,Operation::where('invoice_id',$invoice->id)->orderBy('id')->lockForUpdate()->get());
        // Approval and sent evidence need native facts even if the gateway ledger is unreadable.
        $money=$spending?$read():InvoiceMoney::nativeEvidence($invoice,$l['transactions']->where('invoice_id',$invoice->id));
        $net=$money['N'];$total=$money['T'];
        if($spending){InvoiceMoney::requireCoverage($money);}
        elseif ($net <= 0 || $net < $total) {
            // Gross proves previous funding, never a new return. Proved unsent acquisitions can waive later debit notes.
            $debt=$total;
            if($closing&&in_array($op->action,['register','transfer'],true)){
                InvoiceMoney::requireDebt($money);
                $debt-=$invoice->adjustmentNotes->where('status',\App\Enums\AdjustmentNoteStatus::Active)->where('type','debit')->sum(fn($note)=>PricingRule::minor($note->amount));
            }
            if (!$closing || $invoice->status !== 'cancelled' && array_sum(array_column(($full=$read())['receipts'],'gross'))-$full['F'] < $debt) {
                throw new OperationRefused(OperationFailure::PaymentReview,'The invoice is not fully funded. Review its payments and adjustment notes before returning money.');
            }
        }
        return ['invoice_id' => (int) $invoice->id, 'invoice_item_id' => (int) $item->id, 'amount' => $op->amount, 'currency' => 'USD',
            'invoice_total_minor' => $total, 'succeeded_net_minor' => $net, 'payments' => $payments];
    }
}
