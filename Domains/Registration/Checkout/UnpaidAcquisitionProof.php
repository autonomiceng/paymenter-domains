<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Invoice,InvoiceTransaction};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, PurchaseSendState};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Services\{InvoiceBinding, InvoiceMoney, OperationFailure, OperationRefused, RefundProof};
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceScope;
final class UnpaidAcquisitionProof
{
    public const CODE='acquisition_cancelled_unpaid';
    /** Caller owns HoldingLocks. No transaction, status or absence of provider reads proves a send failed. */
    public static function require(array $l,bool $terminal=false): Operation
    {
        InvoiceScope::requireFull($l);
        $d=$l['domain'];$s=$l['service'];$ops=$l['operations'];$op=$ops->first();
        if($ops->count()!==1||!$op||!in_array($op->action,['register','transfer'],true)||$op->funding_basis!=='paid_invoice'
            ||$d->provider_expires_at!==null||$d->provider_domain_id!==null||$d->provider_order_id!==null
            ||!in_array($d->status,$terminal?['cancelled']:['registration_pending','transfer_pending'],true)
            ||!in_array($s->status,['pending','cancelled'],true)){
            throw new OperationRefused(OperationFailure::ProviderEvidence,'Only an unpaid order with no other requests or registrar evidence can be retired. Review the request and service before retrying.');
        }
        $invoice=$l['invoices']->firstWhere('id',$op->invoice_id);$item=$l['items']->firstWhere('id',$op->invoice_item_id);
        if(!$invoice||!$item||!in_array($invoice->status,['pending','cancelled'],true)
            ||!self::depositsOnly($l,$invoice)||($op->funding??[])!==[]){
            throw new OperationRefused(OperationFailure::PaymentReview,'The payment evidence does not allow this order to close. Check the invoice and pending returns before retrying. The name stays reserved.');
        }
        // Retained billing can tie other invoices to this service, and closing it would strand their money.
        $billed=$l['items']->where('reference_type',$s->getMorphClass())->where('reference_id',$s->id)->pluck('invoice_id')->reject(fn($id)=>$id===$invoice->id);
        if($l['invoices']->whereIn('id',$billed)->contains('status','paid')||self::money($l,$billed)){
            throw new OperationRefused(OperationFailure::PaymentReview,'Another invoice for this service has payment activity. Check its payments before retrying. The name stays reserved.');
        }
        InvoiceBinding::requireIdentity($op,$d,$s,$invoice,$item,$l['product']);
        if(OperationAttempts::purchaseSend($op)->state!==PurchaseSendState::NeverClaimed
            ||$op->provider_order_id!==null||$op->confirmed_expires_at!==null
            ||array_diff(array_keys($op->cost??[]),['estimated','currency','unit'])
            ||array_key_exists('dispatch_attempted_at',$op->policy??[])){
            throw new OperationRefused(OperationFailure::ProviderEvidence,'A registrar request may have started. Review its outcome; the name stays reserved.');
        }
        if($terminal){
            if(!self::terminal($op,$d)){throw new OperationRefused(OperationFailure::ProviderEvidence,'Order closure proof is unavailable. Review the request before retrying.');}
        }else{
            // 'cancelled' is an old cleanup state that left the order open; nothing was sent, which the rest of this proof checks.
            if(!in_array($op->state,['awaiting_payment','awaiting_code','queued','held','cancelled'],true)){
                throw new OperationRefused(OperationFailure::ProviderEvidence,'A registrar request may have started. Review its outcome; the name stays reserved.');
            }
            RefundProof::requireUnsent($op,$d);
        }
        return $op;
    }
    private static function depositsOnly(array $l,Invoice $invoice): bool
    {
        $moving=$l['transactions']->where('invoice_id',$invoice->id)->whereInStrict('status',InvoiceMoney::MOVING);
        if($moving->isEmpty()){return true;}
        if($invoice->status!=='cancelled'){return false;}
        if($moving->contains('status',InvoiceTransactionStatus::Processing)){
            throw new OperationRefused(OperationFailure::PaymentReview,'A payment is still processing. Wait until it finishes, then retry closing the order.');
        }
        if(!$moving->contains(self::deposit(...))||$moving->contains(fn($t)=>$t->amount==0)){return false;}
        if($moving->every(self::deposit(...))){return true;}
        // A gateway or peer may return payment before this closure. Reconcile all other movements with their owner.
        $peers=Operation::where('invoice_id',$invoice->id)->orderBy('id')->lockForUpdate()->get();
        $money=InvoiceMoney::lockedRecord($l,$invoice->id,$peers);
        // Native bulk cancellation skips the exact offset and its note fence. The closure repairs that debt, not the postings.
        $bulk=$money['T']>0&&!$invoice->properties()->where('key','domains_pre_cancel_note_id')->exists();
        return (!$money['invalidDebt']||$bulk)&&!$money['overdrawn']&&$money['F']===0;
    }
    public static function deposit(InvoiceTransaction $t): bool
    {return $t->status===InvoiceTransactionStatus::Succeeded&&$t->amount>0&&!str_starts_with($t->transaction_id??'','domains-credit:');}

    /** Staff unpaid retirement is offered only before any money or moving payment activity. */
    public static function paid(array $l): bool
    {
        InvoiceScope::requireFull($l);
        $invoices=$l['operations']->pluck('invoice_id')->filter();
        return $l['invoices']->whereIn('id',$invoices)->contains('status','paid')||self::money($l,$invoices);
    }
    /** A declined card is not money, so it never keeps a name. */
    private static function money(array $l,iterable $invoices): bool
    {return $l['transactions']->whereIn('invoice_id',$invoices)->whereInStrict('status',InvoiceMoney::MOVING)->isNotEmpty();}
    /** A closed unpaid order: no payment arrived, before or after it closed. */
    public static function neverPaid(Operation $op): bool
    {
        return $op->state==='rejected'&&$op->safe_code===self::CODE&&!InvoiceMoney::succeeded($op->invoice_id)
            &&InvoiceMoney::status($op->invoice_id)!=='paid';
    }
    public static function terminal(Operation $op,\Paymenter\Extensions\Servers\Domains\Models\Domain $d): bool
    {
        $bound = $op->safe_code===self::CODE&&$op->state==='rejected'&&$op->completed_at!==null
            &&$d->status==='cancelled'&&in_array($op->action,['register','transfer'],true)&&$op->funding_basis==='paid_invoice'
            &&OperationAttempts::purchaseSend($op)->state===PurchaseSendState::NeverClaimed
            &&$op->provider_order_id===null&&$op->confirmed_expires_at===null&&!array_diff(array_keys($op->funding??[]),['late_credits','released'])
            &&!array_diff(array_keys($op->cost??[]),['estimated','currency','unit'])&&!array_key_exists('dispatch_attempted_at',$op->policy??[])
            &&$d->provider_expires_at===null&&$d->provider_domain_id===null&&$d->provider_order_id===null
            &&$op->domain_id===$d->id&&$op->service_id===$d->service_id
            &&$op->server_id===$d->server_id&&$op->registrar_key===$d->registrar_key
            &&$op->account_fingerprint===$d->account_fingerprint&&$op->authority_generation>0
            &&$op->authority_generation===$d->authority_generation;
        if (!$bound) { return false; }
        return OperationTerminalProof::acquisitionAuditMatches($op, 'unpaid_closed', self::terminalEvidence($op)) === true;
    }
    public static function terminalEvidence(Operation $op): array
    {
        return ['operation_key'=>$op->operation_key,'generation'=>$op->authority_generation,'invoice_id'=>$op->invoice_id,'transactions'=>$op->policy['unpaid_retirement']['prior_payments']??[],'unfunded'=>true];
    }
}
