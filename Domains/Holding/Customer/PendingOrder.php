<?php
// Enom 444f31c DomainController/DomainManager owner projection; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionRetryProof, OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use App\Models\Invoice;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\{Money\Returns\ReturnOutcome, Presentation\RequestStatus};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{RegistrarCheck, SavedCheck};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\NewDomainDns;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{DisputeRecoveries, ReceiptReturns};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\{TransferInputs, TransferNameservers};
/** Where a domain's order stands for its owner, from its request, invoice and payments: the order part of the status
 * the Domains list, the domain page and the staff pages show. */
final class PendingOrder
{
    /** Holds only the owner can clear. */
    private const OWNER_HOLDS = ['contact_details_required','nameservers_required'];
    public static function readsOrderMoney(Operation $op): bool
    {
        return $op->moneyRecorded() && ($op->state === 'rejected' || $op->safe_code === UnpaidAcquisitionProof::CODE);
    }
    /** Where a pending order stands for its owner: unpaid with the invoice link, paid, cancelled (money: where the payment went, as ReceiptReturns::status, and what is still on its way), or failed. Empty otherwise. Paid says what's still the owner's in next: setup_required, awaiting_code, or null for nothing.
     * $closed: the service is cancelled, so payment can no longer start an order that hasn't been sent (InvoiceFunding::requireInitialFacts). */
    public static function order(Domain $d, ?Operation $op, ?Invoice $invoice, bool $closed=false, ?array $paying=null, ?\Closure $moneyFor=null, ?\DateTimeImmutable $now=null): array
    {
        if (!$op) { return []; }
        $kind=$op->action==='transfer'?'transfer':'registration';
        $moneyFor ??= static fn (int $id): array => InvoiceMoney::project($id);
        if($op->state==='rejected' && self::readsOrderMoney($op)){
            try{$money=$moneyFor((int)$op->invoice_id);$returned=ReceiptReturns::status($op,$money);$open=($returned[0]??'review')==='review'?0:ReturnOutcome::of($op,$money)->pending();}
            catch(\Throwable){[$returned,$open]=[['review',0,0],0];}
            if(($returned[0]??'zero')!=='zero'){return ['state'=>'cancelled','kind'=>$kind,'money'=>[...$returned,$open]];} // A zero return has no customer words.
        }
        $approved=$op->state==='rejected'&&($op->safe_code==='refund_approved'||$op->returnDecided()&&in_array($op->safe_code,[...WriteHeld::FINAL_REFUSALS,TransferRejections::CODE],true))&&in_array($d->status,['registration_pending','transfer_pending',$kind.'_rejected'],true);
        $late=$op->safe_code===UnpaidAcquisitionProof::CODE&&$op->moneyRecorded();
        // Account credit has no return status, so its recorded amount is read here. Unreadable or blocked invoice money still keeps it in review.
        $credit=null;
        if($approved&&$op->returnDecided()||$late){
            try{$money??=$moneyFor((int)$op->invoice_id);$credit=self::creditUnsafe($op,$money)?null:ReturnOutcome::of($op,$money)->amount();}catch(\Throwable){}
            if($credit===null){return ['state'=>'cancelled','kind'=>$kind,'money'=>['review',0,0,0]];}
        }
        $added=$credit?['money'=>['credited',0,$credit,0]]:[];
        // Applying the credit closes the domain row too. The order still reads Cancelled, as its request does. Approval alone adds no money: the credit can fail and retry. A paid order's close authority comes only from staff Cancel and refund.
        if ($approved) {
            $pending=$op->funding_basis==='paid_invoice'&&!$op->returnDecided()&&$op->closeAuthority()!==null;
            return ['state'=>'cancelled','kind'=>$kind,...($pending?['money'=>['pending',0,0,PricingRule::minor($op->amount)]]:$added)];
        }
        if ($late) { return ['state'=>'cancelled','kind'=>$kind,...$added]; }
        if (!in_array($d->status,Domain::PENDING,true)) { return []; }
        if ($op->state==='rejected') { return RequestStatus::closed($op->state,$op->safe_code)?[]:['state'=>'failed','kind'=>$kind]; }
        // A closed service cancels work nobody has picked up; a worker's claim is still being finished.
        if ($closed && Operations::unclaimed($op)) { return ['state'=>'cancelled','kind'=>$kind,...self::unpaidCancel($op,$invoice,$paying)]; }
        if (Operations::waitsForPayment($op) && $invoice?->status==='pending') { return ['state'=>'unpaid','kind'=>$kind,'invoice'=>route('invoices.show',$invoice)]; }
        if (Operations::waitsForPayment($op) && $invoice?->status==='cancelled') { return ['state'=>'cancelled','kind'=>$kind,...self::unpaidCancel($op,$invoice,$paying)]; }
        if ($invoice?->status !== 'paid' || !in_array($op->state, OperationEvent::OPEN, true)) { return []; }
        $order = ['state'=>'paid', 'kind'=>$kind];
        if ($op->funding_basis === 'complimentary') { $order['complimentary'] = true; }
        if (BalanceRetries::waitingForDailyLimit($op)) {
            return $order + ['next'=>null, 'progress'=>'queued', 'waiting'=>true];
        }
        // A lost reply keeps its answer deadline on the page even while another read is scheduled.
        $retrying=RegistrarCheck::nextAt($op)!==null&&SavedCheck::outcome($op)!=='awaiting_answer';
        $next=match (true) {
            $op->state==='held'&&in_array($op->safe_code,self::OWNER_HOLDS,true) => 'setup_required',
            $op->action==='transfer'&&!TransferInputs::validCode($op->payload['epp']??null) => 'awaiting_code',
            $op->action==='transfer' => TransferNameservers::setup($op,$now)==='required' ? 'setup_required' : null,
            // With default nameservers the registration goes ahead without the owner: choosing them is optional, never Action required.
            !Profiles::of($d->registrar_key)?->implicitNameservers&&!isset($op->policy['owner_setup'])&&in_array($op->state,OperationEvent::CLAIMABLE,true)&&AcquisitionRetryProof::virgin($op) => self::defaultNameservers($op) ? 'setup_optional' : 'setup_required',
            default => null,
        };
        return $order + ['next'=>$next, 'progress'=>$op->state, 'retrying'=>$retrying,
            ...($next==='setup_required'&&$op->state!=='held'&&$op->action==='transfer'?['nameservers'=>true]:[]),
            ...($op->safe_code==='new_account_review_required'?['confirmation'=>true]:[]),
            ...(SavedCheck::exists($op)&&!$retrying?['check'=>RegistrarCheck::forCustomer($op)]:[])];
    }
    /** Credit a lost dispute removed from this order's receipt cannot be spent, even when another order recorded the removal. */
    private static function creditUnsafe(Operation $op, array $money): bool
    { return DisputeRecoveries::creditRemoved($op,$money)||$money['N']+$money['recoveredElsewhere']<0; }
    private static function defaultNameservers(Operation $op): bool
    { try { return NewDomainDns::forOperation($op) !== []; } catch (\Exception) { return false; } }
    /** A cancelled order nobody paid or is paying: a normal cancel with nothing to review.
     * $paying: invoice ids with a payment that succeeded or is processing, from the caller's batch (DomainStateInputs::paying). Null reads this invoice. */
    private static function unpaidCancel(Operation $op, ?Invoice $invoice, ?array $paying): array
    {
        if (!Operations::waitsForPayment($op) || $invoice?->status==='paid') { return []; }
        $id=$op->invoice_id===null?null:(int)$op->invoice_id;
        $moving=$id!==null&&($paying===null?InvoiceMoney::moving($id):in_array($id,$paying,true));
        return $moving ? [] : ['unpaid'=>true];
    }
    /** The service is gone, or a cancellation or native intent stops it. */
    public static function closed(?string $serviceStatus, bool $stopped): bool
    { return !in_array($serviceStatus,['pending','active'],true)||$stopped; }
    /** The status from current payment and saved inputs: the request can still await payment or a code until it is picked up. */
    public static function orderStatus(array $state, Domain $d, array $order): array
    {
        return match (true) {
            ($order['state']??null)==='cancelled' => ($order['unpaid']??false)||in_array($order['money'][0]??null,['refunded','credited','returned'],true)?['cancelled',null]:['needs_review','Order cancelled'],
            $order['waiting']??false => [$d->status,null],
            ($order['state']??null)==='failed' => [$order['kind']==='transfer'?'transfer_rejected':'registration_rejected',null],
            $order['nameservers']??false => ['setup_required','Enter nameservers'],
            ($order['state']??null)==='paid'&&in_array($state[0],['awaiting_payment','awaiting_code'],true) => [in_array($order['next']??null,['setup_required','awaiting_code'],true)?$order['next']:$d->status,null],
            default => $state,
        };
    }
}
