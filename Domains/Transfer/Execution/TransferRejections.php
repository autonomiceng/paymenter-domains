<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Transfer\Execution;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{
    OperationTerminalProof, ReconciliationEvidence, RegistrarAnswers,
};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Accounts\WriteMoney, Dispatch\Accounts, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundPayment, RefundProof};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{PurchaseEvidence, PurchaseFinalAnswer, OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\TransferState;
use Paymenter\Extensions\Servers\Domains\Data\TransferStatus;
/** One finally failed transfer, with an audited account-specific answer. Never a no-send proof or retry authority. */
final class TransferRejections
{
    public const FINAL='final_confirmed';
    public const AMOUNTS=['charge'=>'final charge','registrar_refund'=>'settled refund'];
    public const CODE='transfer_fee_absorbed';
    private static ?array $feeCorrection = null;
    /** What staff cite: the transfer's own number, or its billing order with the exact final status. */
    public static function references(string $registrar): array
    { return self::numbered($registrar)?['order_reference'=>'transfer number']:['order_reference'=>'order number','transfer_status'=>'exact final transfer status']; }
    public static function numbered(?string $registrar): bool { return Profiles::of($registrar)?->transferNumber === true; }
    public static function eligible(Operation $op, ?array $money = null): bool
    {
        if ($op->action !== 'transfer') { return false; }
        if (RegistrarAnswers::correction($op, money: $money)) { return true; }
        $attempt = $op->acquisitionAttempt();
        return Accounts::known($op->registrar_key)&&$op->term===1
            &&$attempt?->sealed()&&PurchaseFinalAnswer::reviewable($attempt->facts)&&Operations::worker($op)===null
            &&(!self::numbered($op->registrar_key)||is_string($attempt->reply()['evidence']['evidence']['transferReference']??null))
            &&($op->state==='rejected'&&$op->safe_code==='transfer_provider_rejected'||in_array($op->state,['pending','uncertain','held'],true)
                &&($op->policy['reconciliation']['transfer_status']??null)==='rejected'
                &&in_array($op->policy['reconciliation']['reason']??null,['transfer_rejection_unreconciled','transfer_status_unavailable','transfer_deadline_passed','transfer_rejection_contradiction'],true))
            &&$op->provider_order_id===null&&$op->confirmed_expires_at===null&&$attempt->facts->purchaseEvidence->ownership==='none'
            &&$attempt->reconciliation()===null&&$attempt->answer()===null
            &&!$op->returnDecided()&&$op->closeAuthority()===null&&!array_key_exists('actual',$op->cost??[]);
    }
    /** Caller holds the staff, account, holding and invoice locks used by RegistrarAnswers. */
    public static function evidence(Operation $op,array $l,array $input,array $required,?array $money=null): array
    {
        $d=$l['domain'];
        if(!self::eligible($op,$money)||!$l['staff']->hasPermission('admin.domains.manage')||!$l['staff']->hasPermission('admin.invoices.update')){
            throw new \DomainException('Current transfer and refund permissions required.');}
        if(!in_array($d->status,['transfer_pending','transfer_rejected'],true)||!$d->billing_managed||$d->reservation_name!==$d->domain
            ||$d->provider_expires_at!==null||$d->provider_domain_id!==null
            ||$l['operations']->contains(fn($other)=>$other->id!==$op->id&&!OperationTerminalProof::safe($other,$d))){
            throw new \DomainException('Transfer records disagree. Ask the registrar to check this request.');}
        $attempt=ReconciliationEvidence::attempt($op,$d,AccountBindings::binding($l['account']));
        if(($input[self::FINAL]??false)!==true
            ||(!isset($required['transfer_status'])?($attempt->transferReference===null||($input['order_reference']??null)!==$attempt->transferReference)
                :TransferState::read($input['transfer_status']??null)!==TransferStatus::Rejected)||($input['outcome']??null)!=='transfer_rejected'){
            throw new \DomainException('Ask the registrar to confirm '.$required[self::FINAL].'.');}
        // Explicit settled amounts only, including zero. Missing, pending or over-precise money stays with staff.
        $amounts=[];
        foreach(array_keys(self::AMOUNTS) as $key){
            if(!is_string($input[$key]??null)){throw new \DomainException('Record the registrar’s final USD charge and settled refund, including zero.');}
            try{$amounts[$key]=PricingRule::units($input[$key],2);}
            catch(\InvalidArgumentException){throw new \DomainException('Record final USD amounts in dollars and cents. If the registrar cannot confirm them, leave this request open.');}
        }
        if($amounts['registrar_refund']>$amounts['charge']){throw new \DomainException('Registrar refund exceeds the charge. Ask the registrar to check it.');}
        if($op->funding_basis==='complimentary'){ComplimentaryInvoices::require($op,$l);}else{RefundPayment::requireSent($op,$l);}
        return ['charge'=>PricingRule::decimal($amounts['charge']),'registrar_refund'=>PricingRule::decimal($amounts['registrar_refund']),
            'absorbed_fee'=>PricingRule::decimal($amounts['charge']-$amounts['registrar_refund']),'currency'=>'USD',self::FINAL=>true,...(isset($required['transfer_status'])?['transfer_status'=>$input['transfer_status']]:[])];
    }
    public static function reference(Operation $op, PurchaseEvidence $evidence): ?string
    {
        return self::numbered($op->registrar_key) ? $op->acquisitionAttempt()?->reply()['evidence']['evidence']['transferReference'] ?? null
            : $evidence->order['reference'] ?? null;
    }
    public static function matchesAccounting(Operation $op, PurchaseEvidence $evidence, array $answer): bool
    {
        $order = $evidence->order;
        $reference = $answer['order_reference'] ?? null;
        if (($answer['final_confirmed'] ?? null) !== true || ($answer['currency'] ?? null) !== 'USD'
            || !is_string($reference) || !preg_match('/^[1-9][0-9]{0,19}$/D', $reference)
            || ($answer['billing_reference'] ?? null) !== ($order['reference'] ?? null)
            || ((self::numbered($op->registrar_key) || $order) && $reference !== self::reference($op, $evidence))
            || (!self::numbered($op->registrar_key) && TransferState::read($answer['transfer_status'] ?? null) !== TransferStatus::Rejected)) { return false; }
        try {
            $charge = PricingRule::units($answer['charge'] ?? '', 2);
            $refund = PricingRule::units($answer['registrar_refund'] ?? '', 2);
            $totals = $evidence->creditTotals();
            return $refund <= $charge && ($answer['absorbed_fee'] ?? null) === PricingRule::decimal($charge - $refund)
                && (($order['charged_usd'] ?? null) === null || WriteMoney::compare($order['charged_usd'], $answer['charge']) === 0)
                && ($totals === [] || in_array(PricingRule::decimal($refund), $totals, true));
        } catch (\InvalidArgumentException|\TypeError) { return false; }
    }

    public static function proved(Operation $op,Domain $d): bool
    { return (RefundProof::purchaseReturn($op, $d)['reason'] ?? null) === self::CODE; }

    private static function fee(array $answer): array
    { return ['amount' => $answer['absorbed_fee'], 'currency' => 'USD']; }

    /** Closes the rejected transfer with its absorbed fee. */
    public static function saveFee(Operation $op, array $changes, array $answer, ?PurchaseFinalAnswer $prior): void
    {
        $current = $op->cost ?? [];
        $fee = self::fee($answer);
        if ($prior && isset($prior->answer['absorbed_fee']) && ($current['actual'] ?? null) === self::fee($prior->answer)) {
            self::$feeCorrection = [$op, $current['actual'], $fee];
        }
        try { Operations::apply($op, OperationEvent::Close, [...$changes, 'cost' => [...$current, 'actual' => $fee]]); }
        finally { self::$feeCorrection = null; }
    }

    public static function correctsFee(Operation $op, mixed $old, mixed $new): bool
    { return self::$feeCorrection === [$op, $old, $new]; }
}
