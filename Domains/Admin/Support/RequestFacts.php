<?php
// Adapted from Enom 444f31c staff activity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Paymenter\Extensions\Servers\Domains\Staff\Release\{HeldRelease,ReleaseDecision};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestReads;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, TransferPolling};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundCandidates;
use Paymenter\Extensions\Servers\Domains\Presentation\{RequestStatus,State};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, AcquisitionLane, AcquisitionResult, AcquisitionRetryProof};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Services\{BalanceRetries, ComplimentaryCosts, ContactProfileHold, ContactStepRetries, EnomTestManagement, EnomTestRegistration, ManagementEvidence, RegistrarCheck, RegistrationDns, RenewalCycles, RenewalReplacements, StaffOperationWrites, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress;
use Paymenter\Extensions\Servers\Domains\Data\{ExecutionRecord, RegistrarReply, SendFailure};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
/** Request page facts and its one notice. A null fact value is Missing and its "_sub" key names the cause. A page that lists
 * several requests passes each renewal's facts from one RenewalAttempt::loaded() read. */
final class RequestFacts
{
    public const NO_TIME='No time recorded. No action needed.';
    private const CHECK_STATUS='Use Check status to ask the registrar for the result.';
    private const ORDERS_OFF='Orders are off for this account.';
    /** Staff words for a credit record that cannot be read or is still blocked; customers see ReceiptReturns::REVIEW. */
    private const CREDIT_CHECK=['Refund needs a check','Check the invoice payment and the customer\'s account credit. Do not return it again.'];
    /** The step after a queued request's reason while Orders are off. A reason that already says so needs only the step. */
    public static function ordersStep(string $reason): string
    { return str_contains($reason,self::ORDERS_OFF)?' Turn them on in Registrars.':' Turn Orders on in Registrars.'; }
    private const ORDERS_SWITCH='Go to Orders switch';
    private const DNS_SWITCH='Turn them on';
    /** Link words that promise a switch, and the switch they land on (RegistrarFacts::SWITCHES). */
    public const SWITCH_LINKS=[self::ORDERS_SWITCH=>'orders',self::DNS_SWITCH=>'dns'];
    /** Only these requests cost anything at the registrar. */
    private const PAID_ACTIONS=['register','transfer','renew','privacy_purchase','privacy_renew'];
    /** Why "Use updated account details" can't run, by service refusal. */
    private const CONTACT_RECOVERY=['Contact ownership changed.'=>'The customer on this order changed. Check the order.',
        'Contact recovery unavailable.'=>"The customer can't update details on this request. Contact them.",
        'Saved transfer inputs require review.'=>'Saved transfer details need a check. Open Details below.',
        'Contact recovery limit reached.'=>'The customer tried too many times. Contact them.',
        'Holding native authority changed.'=>'The order or product changed after purchase. Check the order.',
        'Holding checkout identity changed.'=>'The order or product changed after purchase. Check the order.',
        'Holding checkout route changed.'=>'The order or product changed after purchase. Check the order.',
        'Holding product markers changed.'=>'The order or product changed after purchase. Check the order.',
        'Domain invoice binding is not funded.'=>'Invoice not fully paid. Check the invoice.',
        'The full invoice must remain paid.'=>'Invoice is no longer fully paid. Check the invoice.',
        'Acquisition lifecycle changed.'=>'This order changed. Check its status.',
        'This request is not proven unsent.'=>'This may already have been sent. Check at the registrar.',
        'Registry details are not supported for this ending.'=>"This TLD needs details we can't collect yet."];
    public static function for(Operation $op, ?StaffGrants $grants = null, ?Domain $domain = null, ?RenewalAttempt $renewal = null): array
    {
        $grants ??= Staff::requireView();
        $out=['reason'=>self::reason($op)];
        try {
            if($op->state==='held'&&$op->safe_code==='contact_details_required'){
                try{
                    $l=HeldRelease::readFacts($op);
                    \Paymenter\Extensions\Servers\Domains\Services\ContactRecovery::requireReplacement($op,$l,
                        \Paymenter\Extensions\Servers\Domains\Services\ContactDetails::collect($l['user']),app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now());
                    $out['contact_ready']=self::contactReady($op);
                }catch(\Paymenter\Extensions\Servers\Domains\Services\ContactValidation $error){$out['contact_missing']=$error->missingMessage();}
                catch(\DomainException $error){
                    if($error->getMessage()==='Adoption evidence unavailable; staff review required.'){throw $error;}
                    $out['contact_recovery']=self::CONTACT_RECOVERY[$error->getMessage()]??'Customer details need a check before this can go on.';
                }
            }
            $purchase=AcquisitionAttempt::key($op->action)!==null;
            $acquisition=$purchase?$op->acquisitionAttempt():null;
            if ($acquisition?->sealed() && $acquisition->hasOriginalClaim() && $acquisition->sealFunding()===null) {
                throw new \DomainException('Acquisition seal funding unavailable.');
            }
            $a=$purchase?[]:$op->attempt??[];
            $p=$op->policy??[]; $f=$op->funding??[]; $r=$op->action==='renew'?$renewal??RenewalAttempt::of($op):null;
            $untouched=match (true) {
                $r!==null => $r->untouched(),
                $purchase => ($acquisition?->untouched()??true)&&!$op->hasInlineAttempt(),
                default => $a===[],
            };
            if($op->state==='held'&&$op->safe_code===ContactProfileHold::CODE
                &&($blocked=ContactProfileHold::releaseBlocked($op))!==null){
                $out['contact_recovery']=$blocked;
            }
            if ($grants->metadata) {
                $failure=$r?$r->sendFailure():($purchase?$acquisition?->sendFailure():$a['send_failure']??null);
                if ($words=SendFailure::words($failure)) { $out['send_failure']=$words; }
                if ($reply=RegistrarReply::fromArray($purchase?$acquisition?->registrarReply():$a['evidence']['registrarReply']??null)) {
                    $out['registrar_reply']=$reply->words();
                }
            }
            $paid=$op->invoice_id||in_array($op->action,self::PAID_ACTIONS,true);$reversals=[];
            if ($paid) {
                $out['invoice']=$op->invoice_id ? Facts::invoiceName((int)$op->invoice_id) : null;
                if ($op->invoice_id) { $out['payment_reversed']=self::paymentReversed($op,$reversals);$out['invoice_state']=self::invoiceState($op,$reversals); }
                $out['invoice_sub']=$op->invoice_id ? (array_key_exists('auto_pay',$f) ? Labels::autoPay($f['auto_pay_result']??$f['auto_pay']) : null) : 'No invoice linked. No action needed.';
            }
            if (array_key_exists('auto_pay',$f)) { $out['auto_pay']=Labels::autoPay($f['auto_pay_result']??$f['auto_pay']); }
            $codeMissing=$op->safe_code==='staff_review_required'&&OperationActions::customerOwes($op)==='code';
            if ($op->state==='held' && ($op->safe_code==='transfer_setup_review_required'||$codeMissing) && AcquisitionRetryProof::virgin($op) && OperationActions::transferCutoff($op)) {
                try {
                    \Paymenter\Extensions\Servers\Domains\Services\RefundProof::requireUnsent($op,$op->domain);
                    $out['cutoff']='Auth code deadline passed.';
                } catch (\DomainException) { /* Sent or unknown outcomes keep the unconfirmed notice. */ }
            }
            $admissionHold=$op->state==='held'&&RenewalCycles::registrarVirgin($op)&&ReleaseDecision::renewalAdmission((string)$op->action,$op->safe_code);
            if ($admissionHold&&OperationActions::relevant('release',$op)) { $out['admission']='Fix the cause, then release the hold.'; }
            if ($op->registrar_key==='namesilo' && $op->action==='renew' && ($admissionHold || !$r->untouched())
                && (($p['renewal_execution']['reason']??null)==='provider_auto_renew_unconfirmed'
                    || $op->safe_code==='provider_auto_renew_unconfirmed')) {
                $out['auto_renew']='Turn off auto-renew at NameSilo, then '.($admissionHold ? 'release the hold.' : 'check status.');
                unset($out['admission']);
            }
            // The refund row appears once money is in question: a refund was recorded, one is possible, or a paid request ended.
            $closed=in_array($op->state,['rejected','disposed'],true); $neverPaid=self::neverPaid($op); $waits=false;
            if ($neverPaid) { /* No money moved, so no refund row. */ }
            elseif ($returned=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::summary($op)) {
                // A return to the card is a refund, not credit, so the row is named for what happened.
                $out['refund']=$returned[0]; $out['refund_label']=$returned[0]==='Credit added'?'Credit':'Refund';
                $out['refund_sub']=match($returned[0]) {
                    'Refund needs a check'=>'Check the refund alert and gateway outcome. Do not return it again.',
                    'Refund processing'=>'Gateway return in progress. Automatic checks continue.',
                    'Refunded'=>'Returned to the original payment method. The refund shows on the invoice.',
                    'Money returned'=>'Part returned to the original payment method, the rest added as account credit.',
                    default=>'The original payment could not be refunded, so it went to account credit.',
                };
            }
            elseif (array_key_exists('refund',$f)||array_key_exists('late_credits',$f)) {
                try{$money=\Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project((int)$op->invoice_id);
                    [$out['refund'],$out['refund_sub']]=!\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::malformed($op)
                        &&\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::outstanding($op)===0
                        &&!\Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::returnBlocked($money)
                        ?self::creditWords($f):self::CREDIT_CHECK;
                }catch(\Throwable){[$out['refund'],$out['refund_sub']]=self::CREDIT_CHECK;}
            }
            elseif (RefundCandidates::matches($op,$f) || ($p['renewal_execution']['refundable_later']??false)===true) {
                $out['refund']='No credit added'; $out['refund_fix']=$op->state==='held' ? 'refund' : 'credit'; $waits=true;
            }
            elseif ($paid && $op->state==='rejected' && $op->funding_basis!=='paid_invoice') { [$out['refund'],$out['refund_sub']]=[null,'No paid invoice recorded. No action needed.']; }
            elseif ($closed && $op->funding_basis==='paid_invoice') {
                // Only the closed unpaid order sweep returns these; a rejected transfer or a disposed request gets no refund.
                $out['refund']='No credit added'; $waits=$op->state==='rejected'&&$op->safe_code===\Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof::CODE;
            }
            $none=($out['refund']??null)==='No credit added';
            if(!$neverPaid&&(!$none||$waits)&&($limit=self::refundLimit($op,$none))!==null){$out['refund_sub']=trim(($out['refund_sub']??'').' '.$limit);}
            if($grants->costs&&(array_key_exists('refund',$f)||array_key_exists('late_credits',$f))){
                try{if($reversals===null){throw new \DomainException('Invoice reversals unavailable.');}$context=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReversals::summary($op,$reversals);if($context!==null){$out['refund_sub']=trim(($out['refund_sub']??'').' '.$context);}}
                catch(\Throwable){$out['refund_sub']=trim(($out['refund_sub']??'').' Missing. Check the invoice payment reversal and credit history.');}
            }
            // A closed request whose payment a lost dispute already took back: nothing was left to credit, and that is no staff step.
            // Only when the disputes took the whole payment and the invoice money holds nothing more for it: no money left on any
            // receipt, no return still on its way, no open dispute or refund (the reads refundLimit uses). Otherwise the refund row
            // keeps its next step. The amount is this request's own line, not the invoice's.
            if ($op->state==='rejected'&&($out['refund']??null)==='No credit added'&&is_array($reversals)
                &&($invoice=\App\Models\Invoice::find($op->invoice_id))!==null
                &&($total=\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)$invoice->total))>0
                &&array_sum(array_map(fn($r)=>[$r['kind']??null,$r['status']??null]===['dispute','lost']&&is_int($r['amount_minor']??null)?$r['amount_minor']:0,$reversals))>=$total
                &&self::nothingLeft((int)$op->invoice_id)) {
                $out['refund_sub']='The lost dispute already returned '.\Paymenter\Extensions\Servers\Domains\Services\Storefront::money(\Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal(self::ownLineMinor($op,$invoice))).' to the customer’s bank.';
            }
            if ($op->registrar_key==='namesilo' && $op->action==='transfer' && $closed
                && ($op->safe_code==='transfer_provider_rejected' || ($p['reconciliation']['transfer_status']??null)==='rejected')) {
                $out['registrar_refund']='Ask NameSilo support for a refund';
            }
            // Completed, Failed and Cancelled requests are final, so a lost send response no longer leaves the result unconfirmed.
            $unsent=$op->state==='held'&&in_array($op->safe_code,['acquisition_definitely_unsent','management_definitely_unsent','renewal_definitely_unsent'],true);
            $unknown=!$unsent&&!in_array($op->state,RequestStatus::FINISHED,true) && ($op->state==='uncertain' || ($r ? $r->replyRecord()===ExecutionRecord::RecordedNull || $r->sealed()
                : ($purchase ? $acquisition?->sealed() && $acquisition->hasOriginalClaim()
                    : (array_key_exists('execution',$a) && $a['execution']===null) || ($a['seal']??null)==='sealed')));
            $out['outcome']=$unknown ? PaidUncertainty::title($op) : null;
            if ($grants->costs) {
                $c=$op->cost??[];
                $usd=fn(mixed $amount, mixed $currency)=>$currency==='USD'&&($m=Labels::money($amount))!=='Unknown' ? $m : null;
                $actual=$usd($c['actual']['amount']??null,$c['actual']['currency']??null);
                // Renewals authorize a fresh registrar cost at the seal; checkout estimates stay a separate quote.
                $quote=$op->action==='renew'
                    ? (($cost=$r->authorizedCost())&&($m=$usd($cost->amount,$cost->currency)) ? 'Authorized '.$m : null)
                    : (($m=$usd($c['estimated']??null,$c['currency']??null)) ? 'Estimated '.$m : null);
                // Credit needs proof the request was never sent, so neither has a cost to miss.
                if ($actual===null&&$op->state==='rejected'&&(array_key_exists('refund',$f)||array_key_exists('late_credits',$f))) { [$actual,$quote]=['Not charged',null]; }
                // A request never sent has no cost to miss. A renewal's saved cap is a spending limit, not a cost.
                $unsent=$actual===null&&($untouched&&$op->started_at===null&&$op->provider_order_id===null&&!array_key_exists('dispatch_attempted_at',$p)
                    &&in_array($op->state,['awaiting_payment','awaiting_code','queued','held'],true)
                    ||($op->state==='queued'||$op->state==='held'&&in_array($op->safe_code,ContactProfileHold::HOLDS,true))&&ContactProfileHold::unsent($op));
                if ($unsent) {
                    $actual='Not charged yet';
                    if ($op->action==='renew'&&($m=$usd($p['renewal']['cost_cap']['amount']??null,$p['renewal']['cost_cap']['currency']??null))) { $quote='Spending limit '.$m; }
                    elseif($quote!==null){
                        $cap=isset($p['account_complimentary'])&&isset($c['estimated'])?ComplimentaryCosts::cap($op,(string)$c['estimated']):null;
                        $quote.=$cap!==null&&\Paymenter\Extensions\Servers\Domains\Services\WriteMoney::compare($cap,(string)$c['estimated'])>0
                            ?'; the registrar price is checked again before sending and cannot exceed the approved limit of '.$usd($cap,'USD').'.'
                            :'; the registrar price is checked again before sending and cannot exceed this estimate.';
                    }
                }
                // An unpaid request closed with its unsent proof never cost anything.
                $closedUnsent=$op->state==='rejected'&&in_array($op->safe_code,['renewal_cancelled_unpaid',UnpaidAcquisitionProof::CODE],true)&&($r?$r->closedUnsent():$purchase
                    && OperationTerminalProof::acquisitionAuditMatches($op,'unpaid_closed',UnpaidAcquisitionProof::terminalEvidence($op))===true)&&!array_key_exists('dispatch_attempted_at',$p);
                if ($actual===null&&($closedUnsent||($op->state==='cancelled'&&$untouched&&$op->started_at===null))) { [$actual,$quote]=['Not charged',null]; }
                if ($paid||isset($c['actual'])) {
                    $out['cost']=$actual??($unknown&&$quote!==null?'Not confirmed':null);
                    $out['cost_sub']=$out['registrar_refund'] ?? $quote ?? ($actual===null ? 'No cost recorded. Check at the registrar.' : null);
                    if ($unknown&&$quote!==null&&$actual===null&&($stand=self::answerState($op))!==null) {
                        $out['cost_sub']=$quote.'. '.sprintf(self::COST_NEXT[$stand],PaidUncertainty::registrar($op),$op->action==='renew'?'renewal':'registration');
                    }
                    // This request's own margin alert: another renewal's loss on the same domain is not this request's cost.
                    if(\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::open([$op->domain_id])->where('operation_id',$op->id)->where('code','below_cost')->exists()
                        &&\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::price($op,$op->domain,'below_cost')!==\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::CLEAR){
                        $out['cost_sub']=trim(($out['cost_sub']??'').' '.\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::LABELS['below_cost']);
                    }
                    if(\Paymenter\Extensions\Servers\Domains\Services\TransferRejections::proved($op,$op->domain)
                        && ($attempt = \Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer::attempt($op))
                        && ($answer = \Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer::latest($attempt)?->answer)) {
                        $out['cost_sub']='Registrar charge '.Labels::money($answer['charge']).'; registrar refund '.Labels::money($answer['registrar_refund']).'. We cover the failed fee.';
                    }
                }
            }
            if($grants->costs&&\Paymenter\Extensions\Servers\Domains\Services\CapturedChargeReview::hasProof($op)){
                $observations=$p['captured_charge_observations']??[];$last=$observations?end($observations):null;
                if($last){$latest=$usd($last['proof']['charge']['amount']??null,$last['proof']['charge']['currency']??null);$out['cost_sub']=trim(($out['cost_sub']??'').' Latest reviewed read: '.($latest??'unavailable').'. Original captured expense retained.');}
            }
            if ($grants->metadata && $op->action==='transfer') {
                $payload=$op->payload??[];
                $out['auth_code']=is_string($payload['epp']??null)&&$payload['epp']!=='' ? 'Saved' : null;
                $out['auth_code_sub']=$out['auth_code'] ? null : 'Customer has not entered it';
            }
        } catch (\Throwable) { $out['unreadable']=true; }
        return $out;
    }
    /** Nothing retries while Orders are off, so that is the one line to show, on every page. A send in doubt still comes first. */
    private static function heldByOrders(?string $reason, Operation $op, ?Account $account, ?array $accounts=null): bool
    { return $account&&!self::ordersOn($op,$account,$accounts)&&$reason!=='pre_send_interrupted'; }
    /** Orders are on for the request's account. A list passes its OperationQueries::ordersOffAccounts() snapshot, so the note
     * and step it builds agree with the word and Status filter that read the same snapshot. */
    private static function ordersOn(Operation $op, ?Account $account, ?array $accounts): bool
    { return $account!==null&&(OperationQueries::snapshot($accounts)?!OperationQueries::ordersOff($op,$accounts):(bool)$account->processing_enabled); }
    /** The one reason for a request, on every page: for a request stopped here what is true now, else the saved reason.
     * Lists call this per row, so they pass $ordersOff: a queued row is only stopped while Orders are off, and held rows are rare. */
    public static function reason(Operation $op, bool $ordersOff=true, ?StaffGrants $grants=null, ?array $accounts=null, ?array $release=null): ?string
    {
        try {
            if (self::delayedTransfer($op)) { return 'Transfer is taking too long.'; }
            if(self::automaticTransfer($op)){return self::AUTO_TRANSFER;}
            return ($op->state==='held'||$op->state==='queued'&&$ordersOff?self::readyMessage($op,$accounts,$release):null)
                ??self::paidWaiting($op,$accounts)??Labels::requestStatus($op,grants:$grants)['reason']??self::paidMoving($op);
        }
        catch (\Throwable) { return Labels::requestStatus($op,grants:$grants)['reason']; }
    }
    /** A request's status, in the customer's words. Orders off stop all queued work, so a queued request whose account has them off is held
     * for staff: it reads as held (RequestStatus::READS_AS), the same word as its domain and the Status filter. With its domain (passed, or loaded with the row) a change reads as
     * customer History does (ManagementProgress::statusKey), on the rail, the list and the request page. Lists pass $ordersOff as for reason(),
     * and $accounts, the OperationQueries::ordersOffAccounts() snapshot their Status filter reads. */
    /** A registration stopped here, or a transfer staff held, waits for a staff check, so it reads Under review (P-STA-8):
     * one word for one hold. Its own key keeps it apart in the Status filter. Setup still waits on the customer. */
    public const STATUSES = [...RequestStatus::SET, 'on_hold'=>RequestStatus::SET['under_review'], 'delayed'=>['Delayed','warning']];
    /** A transfer reads as held only when staff held it; a transfer waiting on its old registrar keeps its own word. */
    public const HELD_TRANSFER_CODE = 'staff_review_required';
    public static function heldAcquisition(Operation $op, bool $ordersOff=false): bool
    {
        return RequestStatus::readsAs($op->state,$op->safe_code,$ordersOff)==='held'
            && ($op->action==='register' || ($op->action==='transfer' && $op->state==='held' && $op->safe_code===self::HELD_TRANSFER_CODE));
    }
    public const AUTO_TRANSFER='Transfer pending. We keep checking. There is nothing you need to do.';
    /** An overdue registrar wait, including a check still running when further reads are no longer scheduled. */
    public static function delayedTransfer(Operation $op): bool
    {
        if ($op->action !== 'transfer') { return false; }
        try {
            $now = app(Clock::class)->now()->getTimestamp();
            if (!TransferPolling::expired($op, $now)) { return false; }
            $r = $op->policy['reconciliation'] ?? [];
            if (TransferPolling::reading($op, $now) || TransferPolling::retryingFailedRead($op, $now)) { return true; }
            return in_array($r['transfer_status'] ?? null, [null, 'pending', 'needs_action'], true)
                && in_array($r['reason'] ?? null, [null, 'transfer_deadline_passed', 'transfer_pending', 'transfer_read_deferred', 'original_attempt_unresolved', 'poll_limit_reached', 'resumed'], true);
        } catch (\Throwable) { return false; }
    }
    public static function automaticTransfer(Operation $op): bool
    {
        $now=app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimestamp();
        // The sweep's first-poll wait (ObligationAlerts::review) is the same automatic wait, so staff have no task before the first read.
        try{return (\Paymenter\Extensions\Servers\Domains\Services\TransferPolling::expected($op)
            &&($op->policy['reconciliation']['transfer_status']??null)==='pending'
            &&($op->policy['reconciliation']['staff_alert']??true)===false||\Paymenter\Extensions\Servers\Domains\Services\TransferPolling::firstPoll($op))
            &&!\Paymenter\Extensions\Servers\Domains\Services\TransferPolling::expired($op,$now)
            &&($op->policy['reconciliation']['read_at']??\Paymenter\Extensions\Servers\Domains\Services\TransferPolling::start($op))>$now-86400;
        }catch(\Throwable){return false;}
    }
    /** The closed state word for a request's status. In progress is work waiting on the registrar, so it reads Checking. @param array{label:string} $status */
    public static function state(array $status): \Paymenter\Extensions\Servers\Domains\Presentation\State
    {
        return match($status['label']){
            'In progress'=>State::Checking,
            default=>State::tryFrom(strtolower(str_replace(' ','_',$status['label'])))??State::NeedsReview,
        };
    }
    public static function status(Operation $op, bool $ordersOff=true, ?Domain $d=null, ?StaffGrants $grants=null, ?array $accounts=null): array
    {
        if (self::delayedTransfer($op)) { return ['label'=>'Delayed','tone'=>'warning','reason'=>'Transfer is taking too long.']; }
        if(self::automaticTransfer($op)){return ['label'=>'In progress','tone'=>'info','reason'=>self::AUTO_TRANSFER];}
        $d??=$op->relationLoaded('domain')?$op->domain:null;
        $off=$ordersOff&&$op->state==='queued'&&OperationQueries::ordersOff($op,$accounts);
        $status=[...Labels::requestStatus($op,$off,$grants),'reason'=>self::reason($op,$ordersOff,$grants,$accounts)];
        try { $key=$d?ManagementProgress::statusKey($op,$d,$off):null; } catch (\Throwable) { $key=null; }
        if (RefundCandidates::waitsForStaff($op)) { $key='under_review'; }
        if ($key!==null) { [$status['label'],$status['tone']]=RequestStatus::SET[$key]; }
        if ($paid=self::paidWaiting($op,$accounts)) { [$status['label'],$status['tone']]=RequestStatus::SET['in_progress'];$status['reason']=$paid; }
        // A scheduled check still settles the result by itself: Checking inside the normal time, Delayed after it (P-STA-8).
        if (($check=self::checkState($op))!==null) { [$status['label'],$status['tone']]=[$check->label(),$check===State::Delayed?'warning':'info']; }
        // A renewal with Enom's order number has stopped checking: it waits for staff to record Enom's answer.
        try { if (\Paymenter\Extensions\Servers\Domains\Services\RegistrarAnswers::stoppedOrder($op)&&RegistrarCheck::stopped($op)) { [$status['label'],$status['tone']]=['Needs review','warning']; } } catch (\Throwable) {}
        if (!self::heldAcquisition($op,$off)) { return $status; }
        [$status['label'],$status['tone']]=self::STATUSES['on_hold'];
        return $status;
    }
    /** The request still reads awaiting_payment until the paid invoice is picked up, as customers see it (OwnedDomains).
     * Staff read that it is paid, and whether it goes out on its own or waits on Orders. Null when the invoice is not paid. */
    public static function paidWaiting(Operation $op, ?array $accounts=null): ?string
    {
        if ($op->state!=='awaiting_payment' || !$op->invoice_id) { return null; }
        if (self::invoiceStatus($op)!=='paid') { return null; }
        return OperationQueries::ordersOff($op,$accounts)?'Paid. Not sent. '.self::ORDERS_OFF:self::PAID_GOES;
    }
    /** A registration or renewal whose result the next scheduled check reads, so staff have nothing to record yet. */
    public static function checking(Operation $op): bool
    { try { return $op->state==='uncertain'&&RegistrarCheck::scheduled($op); } catch (\Throwable) { return false; } }
    public static function checkState(Operation $op): ?State
    { return self::checking($op) ? PaidUncertainty::waitState($op) : null; }
    /** Where an unconfirmed registration or renewal stands for staff: 'checking' while a check is scheduled, then, once checks
     * stop and the answer can be recorded, 'unclear'. Null otherwise. */
    public static function answerState(Operation $op): ?string
    {
        try {
            if (self::checking($op)) { return 'checking'; }
            // A renewal with Enom's order number stays pending, but its checks have stopped the same way.
            if (!RegistrarCheck::stopped($op)||$op->state!=='uncertain'&&!\Paymenter\Extensions\Servers\Domains\Services\RegistrarAnswers::stoppedOrder($op)) { return null; }
            return \Paymenter\Extensions\Servers\Domains\Services\RegistrarAnswers::ready($op,app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now())?'unclear':null;
        } catch (\Throwable) { return null; }
    }
    /** What the authorized cost becomes, by answerState(). */
    private const COST_NEXT=['checking'=>'Final when %s confirms the %s.','unclear'=>'Final when %s support answers.'];
    /** Lists and history preload invoices once; detail callers may read their single invoice directly. */
    private static function invoiceStatus(Operation $op): ?string
    { return $op->relationLoaded('invoice')?$op->invoice?->status:\App\Models\Invoice::whereKey($op->invoice_id)->value('status'); }
    public const PAID_GOES='Paid. It goes to the registrar automatically. Nothing to do yet.';
    /** A paid request on its way, for the moments its saved state has no words: picked up, then sent, until the registrar answers. */
    private const PAID_MOVING=['queued'=>self::PAID_GOES,'running'=>'Paid. Sending to the registrar now. Nothing to do yet.',
        'pending'=>'Paid. Sent to the registrar. Waiting for it to confirm. Nothing to do yet.'];
    private static function paidMoving(Operation $op): ?string
    {
        if (!isset(self::PAID_MOVING[$op->state]) || $op->funding_basis!=='paid_invoice' || !$op->invoice_id) { return null; }
        // A queued transfer without a valid auth code waits on the customer (OperationActions::customerOwes), so it is not on its way.
        if ($op->state==='queued' && $op->action==='transfer' && !\Paymenter\Extensions\Servers\Domains\Services\TransferInputs::validCode($op->payload['epp']??null)) { return null; }
        return self::invoiceStatus($op)==='paid'?self::PAID_MOVING[$op->state]:null;
    }
    /** Local readiness shared by request pages and domain lists. It never releases a hold.
     * $accounts: a list's OperationQueries::ordersOffAccounts() snapshot, read for the Orders switch instead of the account now.
     * $release: the alert count's page inputs (StaffDomainInputs). It needs only whether staff must act, so it reads nothing per request:
     * accounts and invoice statuses come from the page, a held request (a balance hold included) always asks staff to act whatever its
     * words, and the release check only chooses the wording of an Orders-off request. The words it returns are never shown. */
    public static function readyMessage(Operation $op, ?array $accounts=null, ?array $release=null): ?string
    {
        return self::readReadyMessage($op, $accounts, $release);
    }

    /** @param (\Closure(): ?string)|null $readBalanceReason */
    private static function readReadyMessage(Operation $op, ?array $accounts=null, ?array $release=null, ?\Closure $readBalanceReason=null): ?string
    {
        if ($release!==null && $op->state==='held') { return 'Not sent.'; }
        $read=fn():?Account=>$release!==null&&array_key_exists($key=OperationQueries::accountKey($op->server_id,$op->registrar_key,$op->account_fingerprint),$release['accounts'])
            ?$release['accounts'][$key]:RequestReads::account($op)['account'];
        if (ManagementEvidence::recoverable($op)) {
            return self::ordersOn($op,$read(),$accounts)?'Not sent. It will retry automatically.':'Not sent. '.self::ORDERS_OFF;
        }
        // Nothing reached the registrar at the contact step: while Orders are off that is the only wait, whatever cause was saved.
        if ($op->state==='held'&&in_array($op->safe_code,ContactProfileHold::HOLDS,true)&&($held=$read())!==null) {
            $on=self::ordersOn($op,$held,$accounts);
            if (ContactStepRetries::candidate($op)) {
                $now=app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now();
                try { HeldRelease::require($op,HeldRelease::readFacts($op),$now); }
                catch (\Throwable) {
                    if($op->action==='transfer'&&(!($deadline=\Paymenter\Extensions\Servers\Domains\Services\TransferInputs::deadline($op,$now))||$now>=$deadline)){
                        return 'Not sent. This hold can’t be released. Cancel and refund it.';
                    }
                    return null;
                }
            }
            if (ContactStepRetries::waitsForOrders($op,$on)) { return self::ordersPaused($op); }
            if ($on&&$op->safe_code==='processing'&&ContactStepRetries::candidate($op)) { return 'Not sent. It retries by itself, so Release hold is optional.'; }
        }
        if (BalanceRetries::pending($op)) {
            $reason=$readBalanceReason === null ? AcquisitionRetryProof::balanceAdmissionReason($op) : $readBalanceReason();
            if(self::heldByOrders($reason,$op,$read(),$accounts)){return 'Not sent. '.self::ORDERS_OFF;}
            if($reason){return rtrim(Labels::reason($reason,$op->funding_basis==='complimentary'),'.').'.';}
            if(in_array($op->safe_code,BalanceRetries::READ_CODES,true)){return Labels::reason($op->safe_code).'. It will retry automatically.';}
            if(BalanceRetries::legacyHold($op)){return Labels::operationReason($op).'.';}
            if($op->safe_code==='write_rate_limited'){return 'Not sent: our request limit reached. It will retry automatically.';}
            return $op->safe_code==='registrar_balance_insufficient'
                ?BalanceRetries::MESSAGE:'Not sent. It will retry automatically.';
        }
        if ($op->state!=='queued' && !($op->state==='held' && in_array($op->safe_code,['processing','usd_balance_required','enom_test_transfer_usd_balance_required'],true))) { return null; }
        $account=$read();$on=self::ordersOn($op,$account,$accounts);
        if ($account && !$on && $op->safe_code === 'processing'
            && AcquisitionResult::window($op) !== null && AcquisitionRetryProof::ordersOffHold($op)) {
            return 'Not sent. '.self::ORDERS_OFF;
        }
        // Orders off held this and they are on now, so that is no longer the reason.
        $ordersBack=$op->state==='held'&&$op->safe_code==='processing'&&$on;
        $owes=OperationActions::customerOwes($op,$release['invoices']??null);
        if (!$account || $owes!==null) { return $ordersBack?($owes==='payment'?'Not sent. Customer has not paid the invoice.':'Not sent. Customer has not added the auth code.'):null; }
        if ($ordersBack && AcquisitionRetryProof::ordersOffReturns($op)) { return 'Not sent. It will retry automatically.'; }
        // Orders off stops all queued work (RuntimeWork), for any request and whether or not it could send once they are on.
        $stopped=$op->state==='queued'&&!$on?'Not sent. '.self::ORDERS_OFF:($ordersBack?'Not sent. This hold can’t be released. Cancel and refund it.':null);
        if(ManagementEvidence::retryable($op)){return $stopped??'This change has already started and cannot be put on hold. It will retry automatically.';}
        if ($release!==null) { return $stopped; }
        $review=clone $op;
        if ($review->state==='queued') { $review->state='held';$review->safe_code=AcquisitionRetryProof::balanceRefusalRetryable($op)?'registrar_balance_insufficient':'staff_review_required'; }
        try {
            HeldRelease::require($review,HeldRelease::readFacts($op),app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now());
            if (($op->registrar_key==='enom'&&EnomTestRegistration::localHoldReason(\Paymenter\Extensions\Servers\Domains\Services\AccountBindings::binding($account),$op)!==null)
                || !\Paymenter\Extensions\Servers\Domains\Services\AcquisitionSetup::ready($op)) { return $stopped; }
        } catch (\Throwable) { return $stopped; }
        if (!$on) { return 'Ready to send. '.self::ORDERS_OFF; }
        return $op->state==='held' ? 'Ready to send. Release the hold.' : null;
    }
    /** A held order that goes out by itself once Orders are on, named by its registrar account. */
    private static function ordersPaused(Operation $op): string
    {
        $name=trim((string)RequestReads::account($op)['value']);
        return 'Not sent: Orders paused for '.($name!==''?$name:'this registrar account').'. This order goes out when Orders are turned on.';
    }
    /** When a timed retry runs next, in the viewer's time zone like every other time here. Nothing once it is due: the next tick takes it. */
    private static function nextTry(Operation $op): ?int
    {
        $continuation = AcquisitionResult::continuation($op);
        if ($continuation?->lane !== AcquisitionLane::BalanceWait) { return null; }
        $due = $continuation->dueAt;
        return $due>app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimestamp()?$due:null;
    }
    /** Only a financially confirmed, nameserver-only registration fallback needs no staff task. */
    public static function quietRegistrationDns(Operation $op): bool
    {
        if($op->action!=='register' || $op->state!=='succeeded' || $op->safe_code!=='registration_correction_required'){return false;}
        try{
            $reconciliation=$op->policy['reconciliation']??[];
            return ($reconciliation['staff_alert']??null)===false && ($reconciliation['reason']??null)==='correction_required'
                && RegistrationDns::corrections($op,$reconciliation['observed_corrections']??[])===['nameservers'] && $op->domain!==null;
        }catch(\Throwable){return false;}
    }
    /** The one request notice: the most urgent cause, a short next step and the action that fixes it, or null. */
    public static function notice(Operation $op, ?array $facts = null): ?array
    {
        $facts ??= self::for($op);
        if ($facts['unreadable']??false) { return ['title'=>DomainFacts::UNREADABLE,'tone'=>'danger']; }
        $savedCheck = $op->policy['status_check'] ?? [];
        if ((($savedCheck['reason'] ?? null) === RegistrarCheck::ADOPTION_REFUSED
                || (($savedCheck['outcome'] ?? null) === 'awaiting_answer' && in_array($op->action, ['register', 'transfer'], true)))
            && (($check = RegistrarCheck::status($op))['reason'] ?? null) === RegistrarCheck::ADOPTION_REFUSED) {
            return ['title' => RegistrarCheck::words($check)['title'].'.', 'tone' => 'warning'];
        }
        $domain=$op->domain;
        if($op->state==='uncertain'&&\Paymenter\Extensions\Servers\Domains\Services\CapturedChargeReview::hasProof($op)){
            $approve=OperationActions::relevant('approve_charge',$op);
            // After an audited restart the one read is still to come, so Check status reads it now instead of restarting again.
            $queued=!$approve&&!OperationActions::readLimit($op);
            // A lost reply that order history no longer covers cannot be read again: offer history or ask Enom instead.
            $recover=!$approve&&HistoryRecovery::offered($op);$tooOld=!$approve&&!$recover&&HistoryRecovery::tooOld($op);
            return ['title'=>'The registrar already charged this order.','body'=>'The system cannot approve a charge above the original quote itself. '.($approve?'Review and approve the same captured charge to complete this renewal.'
                :($recover?HistoryRecovery::CAUSE:($tooOld?HistoryRecovery::TOO_OLD:($queued?'Check status reads the original order once now, or the system reads it on its next turn.':'Check status to read the original order once.').' A different or unavailable charge remains under review.'))).' Future spending stays paused.',
                'tone'=>'warning','action'=>$tooOld?null:($approve?'approve_charge':($recover?HistoryRecovery::NAME:($queued?'recheck':'resume_reads')))];
        }
        if (\Paymenter\Extensions\Servers\Domains\Services\RegistrarAnswers::correction($op)) {
            return ['title'=>'The registrar’s answer needs another review.',
                'body'=>'Ask support to confirm the final result using the latest registrar details.', 'tone'=>'warning','primary'=>'enom_answer'];
        }
        if(OperationActions::complimentaryCloseBlocked($op)){return ['title'=>'Close order is unavailable.','body'=>'Retained refusal evidence does not prove this order can be closed. Ask staff to review the original registrar outcome; nothing is charged or credited.','tone'=>'warning'];}
        if ($domain && in_array((int)$op->id,RenewalReplacements::activityIds($domain),true)) {
            return ['title'=>'Payment received after credit. Check the invoice.','tone'=>'warning','link'=>'invoice'];
        }
        if ($op->state==='cancelled' && in_array($domain?->status,['registration_pending','transfer_pending'],true)) {
            return ['title'=>'This order is still open.','body'=>'The request was cancelled but the order was not. Cancel the order on the domain page to release the name.','tone'=>'warning','link'=>'domain'];
        }
        if ($domain && $op->safe_code===UnpaidAcquisitionProof::CODE && AcquisitionPaymentReview::count($domain)>0) {
            return ['title'=>$facts['reason'].'.','body'=>'Open the domain and press Record payment review.','tone'=>'warning','link'=>'domain'];
        }
        if ($op->state==='succeeded' && $op->safe_code==='registration_correction_required') {
            if(self::quietRegistrationDns($op)){
                return RegistrationDns::pending($op,$domain)
                    ? ['title'=>$facts['reason'].'.','body'=>'The customer can set up DNS with their provider, then change nameservers.','tone'=>'info']:null;
            }
            return ['title'=>$facts['reason'].'.','body'=>'The registrar accepted the order. Check these on the domain page.','tone'=>'warning','link'=>'domain'];
        }
        if (isset($facts['cutoff'])) { return ['title'=>$facts['cutoff'],'tone'=>'danger','action'=>'refund']; }
        if($op->action==='transfer'&&($op->state==='rejected'&&$op->safe_code==='transfer_provider_rejected'||($op->policy['reconciliation']['reason']??null)==='transfer_rejection_unreconciled')){
            $registrar=$op->registrar_key==='enom'?'Enom':'NameSilo';
            return ['title'=>'Registrar rejected the transfer.','body'=>'Final result and fee need a check. Ask '.$registrar.' to confirm the final result and charge or refund.'
                .(\Paymenter\Extensions\Servers\Domains\Services\TransferRejections::eligible($op)?' Use '.EnomAnswerAction::label($op).'.':' Don’t start another transfer.'),'tone'=>'warning','link'=>'registrars'];
        }
        if (self::delayedTransfer($op)) {
            return ['title'=>'Transfer is taking too long.','tone'=>'warning','action'=>OperationActions::readLimit($op)?'resume_reads':'recheck',
                'transfer_checks'=>true];
        }
        if(\Paymenter\Extensions\Servers\Domains\Services\TransferPolling::applies($op)&&$notice=\Paymenter\Extensions\Servers\Domains\Presentation\TransferNotice::for($op,app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimestamp())){
            if(($op->policy['reconciliation']['staff_alert']??false)&&!\Paymenter\Extensions\Servers\Domains\Services\TransferPolling::expected($op)){
                $notice['action']=OperationActions::readLimit($op)?'resume_reads':'recheck';
            }
            return $notice;
        }
        if (isset($facts['outcome'])&&($stand=self::answerState($op))!==null) { return self::answerNotice($op,$stand,$facts); }
        if (isset($facts['outcome'])) {
            $recover=HistoryRecovery::offered($op);$tooOld=HistoryRecovery::tooOld($op);
            $step=RegistrarCheck::step($op)??(($check=ManagementCheck::words($op))?['title'=>$check['title'].'. '.$check['at'],'body'=>$check['detail']]:null);
            // History already says the result is unconfirmed, so then the notice leads with what to do. The answer step says why itself.
            $said=$op->started_at&&StaffReviewHistory::sendEvent($op)===RequestStatus::UNCONFIRMED;
            // Ask Enom comes after the first read, so a pending check doesn't say it yet.
            $cause=$recover?HistoryRecovery::CAUSE:($tooOld&&!in_array(RegistrarCheck::status($op)['outcome']??null,['awaiting_answer','not_checked'],true)?HistoryRecovery::TOO_OLD:null);
            $parts=array_values(array_filter([$said||($step['answer']??false)?null:$facts['outcome'],$step['title']??null,$step['body']??null,$cause,$facts['auto_renew']??PaidUncertainty::holdSummary($op)]));
            if($said&&$step===null&&$cause===null){array_unshift($parts,self::CHECK_STATUS);}
            return ['title'=>array_shift($parts),'body'=>$parts===[]?null:implode(' ',$parts),'tone'=>'warning',...(($step['answer']??false)?['primary'=>'enom_answer']:[]),
                // Check status stays on every unconfirmed request: a read past the history window still reports what the registrar shows.
                'action'=>$recover?HistoryRecovery::NAME:(OperationActions::readLimit($op)&&in_array($op->action,['register','transfer','renew'],true)?'resume_reads':'recheck')];
        }
        if ($op->state==='queued' && ($ready=self::readyMessage($op))!==null) {
            $ordersLink=!ManagementEvidence::retryable($op)||!RequestReads::account($op)['account']?->processing_enabled;
            return ['title'=>$ready,'tone'=>'warning',...($ordersLink?['link'=>'registrars','link_label'=>self::ORDERS_SWITCH]:[])];
        }
        if (($until=\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRepeatWait::until($op))!==null) { return self::repeatWait($op,$until); }
        if ($op->state==='held'&&$op->safe_code==='management_unconfirmed'&&ManagementEvidence::idle($op)) { return self::unsent($op); }
        $balancePending=BalanceRetries::pending($op);
        $balanceReason=$balancePending ? AcquisitionRetryProof::balanceAdmissionReason($op) : null;
        $review=$balancePending ? $balanceReason : (in_array($op->safe_code,BalanceRetries::REVIEW_CODES,true)?$op->safe_code:null);
        if(BalanceRetries::pending($op)&&self::heldByOrders($review,$op,RequestReads::account($op)['account'])){$review=null;}
        if($op->state==='held'&&$review==='pre_send_interrupted'){return ['title'=>rtrim(Labels::reason($review),'.').'.','body'=>'Check status before retrying or cancelling this request.','tone'=>'warning','action'=>'recheck'];}
        if($op->state==='held'&&$review!==null){
            $payment=$review==='balance_retry_funding_changed';
            return ['title'=>rtrim(Labels::reason($review),'.').'.','tone'=>'warning',
                'body'=>$payment?'Review the invoice. The system will check it again. If this order cannot go ahead, cancel and refund it.':'Restore the original order details. The system will check them again. If this order cannot go ahead, review its cancellation.',
                'link'=>$payment?'invoice':'domain','action'=>$payment?'refund':null];
        }
        if ($op->state==='held') {
            $reason=$facts['reason']??null;
            // One release check serves every sentence and the button below.
            $releasable=OperationActions::relevant('release',$op);
            $recovery=RequestHoldReasons::for($op);$fix=$recovery['link_label'];
            $body=$facts['contact_missing']??$facts['contact_recovery']??$facts['contact_ready']??$facts['auto_renew']??$facts['admission']??null;
            $owes=OperationActions::customerOwes($op); $account=RequestReads::account($op)['account'];
            // A contact hold has its own recovery, and only the customer can clear what they owe.
            $open=$owes===null&&$op->safe_code!=='contact_details_required';
            $sends=$open&&EnomTestRegistration::releaseSends($op,$account)&&$releasable;
            if ($owes!==null) { $body??=$owes==='payment' ? 'Customer has not paid the invoice. You can release it once it is paid.' : 'Customer has not added the auth code. You can release it once they add it.'; }
            if (($ready=self::readReadyMessage($op, readBalanceReason: $balancePending ? static fn () => $balanceReason : null))!==null) {
                $reason=$ready;$fix=$account->processing_enabled?($op->safe_code==='registrar_balance_insufficient'?'Go to balance':null):self::ORDERS_SWITCH;
                if(!$account->processing_enabled){$recovery['link']='registrars';}
            }
            if(in_array($op->safe_code,BalanceRetries::READ_CODES,true)&&!BalanceRetries::pending($op)&&$releasable){$body??=BalanceRetries::READ_STOPPED;}
            if(BalanceRetries::legacyHold($op)){$fix=null;$recovery['link']=null;if($releasable){$body??='Release to check this order again.';}}
            // Release hold puts paid work back in the queue, so the button says what it starts before staff press it.
            $queues=!$sends&&$open&&$account?->processing_enabled&&in_array($op->action,['register','transfer','renew'],true)&&$releasable;
            $next=$sends ? 'Release hold sends the '.self::sendWords($op,$account).' to Enom.' : ($queues ? 'Release hold queues the '.self::queueWords($op,$account).' to send to '.PaidUncertainty::registrar($op).'.' : null);
            // Release does not approve a higher complimentary cost, so it is only a retry and approval is the way forward.
            $approval=$open&&ComplimentaryCosts::awaitingApproval($op);
            if ($approval) { $next=($releasable?'Release hold only retries the price check. ':'').'The '.($account?self::queueWords($op,$account):'request').' holds again while the registrar cost is above the usual. It goes ahead at this cost once the registrar cost is approved on the domain page.'; }
            if($recovery['blocked']!==null&&!BalanceRetries::pending($op)){$body=$recovery['blocked'];}
            elseif ($next!==null) {
                // The title already says it retries by itself (readyMessage), so no staff step follows the optional release.
                $automatic=$op->safe_code==='processing'&&$account?->processing_enabled&&(AcquisitionRetryProof::ordersOffReturns($op)||ContactStepRetries::candidate($op));
                $body=$body===null?$next.($automatic?'':' '.$recovery['body']):$next.' '.$body;
            }
            elseif(!BalanceRetries::pending($op)){$body??=$recovery['body'];}
            return ['title'=>rtrim($reason??Labels::reason(null),'.').'.','body'=>$body,'tone'=>'warning','action'=>in_array($op->safe_code,WriteHeld::FINAL_REFUSALS,true)&&OperationActions::relevant('refund',$op)?'refund':($releasable?'release':null),
                'link'=>$approval?'domain':$recovery['link'],'link_label'=>$fix,'next_try'=>self::nextTry($op)];
        }
        return null;
    }
    /**
     * Staff display of recorded transfer checks. The scheduler owns the next timestamp and when checks stop.
     * @return array{last_at:?int,last_result:?string,next_at:?int,next_reason:?string,due:bool,manual_queued:bool,checking:bool,customer_action:?string}
     */
    public static function transferChecks(Operation $op): array
    {
        $r = $op->policy['reconciliation'] ?? [];
        $now = app(Clock::class)->now()->getTimestamp();
        $schedule = TransferPolling::schedule($op, $now);
        $result = match ($schedule['last_result']) {
            'pending' => 'Transfer pending.',
            'needs_action' => 'Old registrar needs an update.',
            'completed' => 'Transfer reported complete.',
            'rejected' => 'Transfer reported rejected.',
            'unknown', 'unavailable', 'incomplete' => 'Transfer status could not be confirmed.',
            default => null,
        };
        $customerAction = $schedule['last_result'] === 'needs_action'
            ? 'Ask the customer to check approval, the domain lock and the auth code with their old registrar.'
            : null;
        if ($customerAction !== null && ($r['transfer_privacy_blocked'] ?? false) === true) {
            $customerAction .= ' Ask them to turn off WHOIS privacy there.';
        }
        $reason = match ($schedule['stop_reason']) {
            null => null,
            'transfer_followup_expired', 'transfer_followup_window_complete', 'transfer_followup_unproven'
                => RequestRows::sentence(Labels::reason($schedule['stop_reason'])),
            'transfer_status_unavailable' => 'The last check could not confirm the transfer status.',
            'transfer_needs_action' => 'The old registrar needs an update.',
            'transfer_authority_changed' => 'The saved transfer details changed.',
            default => 'The registrar did not confirm that automatic checks could continue.',
        };
        return ['last_at'=>$schedule['last_read_at'], 'last_result'=>$result, 'next_at'=>$schedule['next_read_at'],
            'next_reason'=>$reason, 'due'=>$schedule['next_read_at'] !== null && $schedule['next_read_at'] <= $now,
            'manual_queued'=>($r['manual_check'] ?? false) === true,
            'checking'=>TransferPolling::reading($op, $now), 'customer_action'=>$customerAction];
    }
    /** An unconfirmed registration or renewal by answerState(): while a check is scheduled, Check status is the one step; once
     * checks stop, recording the answer is. */
    private static function answerNotice(Operation $op, string $stand, array $facts): array
    {
        $who=PaidUncertainty::registrar($op); $kind=$op->action==='renew'?'renewal':'registration';
        $history=$op->registrar_key==='enom'?'Enom’s order history':'the registrar';
        $check=RegistrarCheck::status($op)??[]; $hold=$facts['auto_renew']??PaidUncertainty::holdSummary($op);
        if ($stand==='checking') {
            // The reason stays in the sentence; its times and the Check status step go on the staff line under it (mock).
            $times=array_filter(['Sent'=>StaffReviewHistory::sentAt($op)?->getTimestamp(),'Next automatic check'=>(int)$check['next_at']],fn($t)=>$t!==null);
            return ['title'=>'Waiting for '.$who.' to confirm the '.$kind.'.','body'=>$hold,'times'=>$times,'note'=>'Check status reads '.$history.' now instead of waiting.','tone'=>PaidUncertainty::waitState($op)===State::Delayed?'warning':'info',
                'action'=>OperationActions::readLimit($op)?'resume_reads':'recheck'];
        }
        return ['title'=>ucfirst($history).' gave no clear answer, so checks have stopped.','tone'=>'warning','primary'=>'enom_answer',
            'body'=>implode(' ',array_filter(['Ask '.$who.' support whether they made the '.$kind.'. Use Copy details on Registrar reply, then record their answer.',$hold]))];
    }
    /** A paid renewal waiting out Enom's 24-hour repeat refusal: why, the fixed time it goes and that nothing is needed. Blue: it is not a problem. */
    private static function repeatWait(Operation $op, \DateTimeImmutable $until): array
    {
        $wait=\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRepeatWait::class;
        $paid=$op->funding_basis==='paid_invoice'?'Paid. ':'';
        return ['title'=>$wait::STAFF.'.','tone'=>'info','body'=>new \Illuminate\Support\HtmlString(e($paid.$wait::NOTHING.' '.$wait::GOES).' '
            .Sheet::moment($until->getTimestamp())->toHtml().e(', after fresh checks.'))];
    }
    /** What release sends, in the words staff see. */
    public static function sendWords(Operation $op, Account $account): string
    { return ($account->environment==='live'?'':'test ').($op->action==='transfer'?'transfer':'purchase'); }
    /** The Release hold dialog: heading, button and what release starts. $sends: sendWords() when release sends to Enom at once. */
    /** Refunds and disputes the gateway recorded on the request's own invoice, so staff see money we no longer hold.
     * Null when there are none; ['words'=>null] when they could not be read. */
    /** The invoice's current state in a word. A refund or dispute after payment has its own Payment row. */
    private static function invoiceState(Operation $op, ?array $reversals): ?string
    {
        if(self::invoiceStatus($op)==='paid'&&($invoice=\App\Models\Invoice::find($op->invoice_id))){
            try{
                $refund=$op->funding['refund']??null;$original=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::originalRefund($op);
                // What actually went back: a share released after a lost dispute no longer counts as refunded.
                $sent=($refund['to']??null)==='original_payment'?\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::amount(\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::effective($original)[0]??null):null;
                if((\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::summary($original)[0]??null)==='Refunded'
                    &&$sent!==null&&$sent>0&&$sent>=self::ownLineMinor($op,$invoice)){return 'Refunded';}
                $minor=0;foreach($reversals??[] as $row){
                if(($row['kind']??null)==='refund'&&($row['status']??null)==='refunded'&&is_int($row['amount_minor']??null)&&$row['amount_minor']>0){$minor+=$row['amount_minor'];}
            }if($minor>0&&$minor>=\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)$invoice->total)){return 'Refunded';}}catch(\Throwable){}
        }
        return match(self::invoiceStatus($op)){'paid'=>'Paid','pending'=>'Not paid','cancelled'=>'Cancelled',default=>null};
    }
    /** Why staff see less returned than this request paid, from the money still held on its invoice. $none: nothing was
     * returned yet. Null when nothing limits the return or the invoice money cannot be read; other rows cover a read failure. */
    public static function refundLimit(Operation $op, bool $none): ?string
    {
        if(!$op->invoice_id||$op->funding_basis!=='paid_invoice'){return null;}
        try{
            if(!$none){
                // What actually went back: a share released after a lost dispute is not part of the return, and money
                // returned later, such as account credit after a won dispute, is.
                // A closed return can be kept only as a late credit, with no refund record, so every retained return counts.
                $plans=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::effective($op);
                $minor=$plans?array_sum(array_map(fn($p)=>(int)\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::amount($p),$plans)):null;
                // The request's price, but never more than its own invoice line: a refund of all the request paid is not capped.
                $invoice=\App\Models\Invoice::find($op->invoice_id);
                $line=$invoice?min(\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)$op->amount),self::ownLineMinor($op,$invoice)):0;
                return $minor!==null&&$minor>0&&$minor<$line
                    ?'Only '.\Paymenter\Extensions\Servers\Domains\Services\Storefront::money(\Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal($minor)).' was still held. The rest was lost to a dispute or already returned.':null;
            }
            $money=\Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project((int)$op->invoice_id);
        }catch(\Throwable){return null;}
        if($money['ownerHold']){return 'Account on hold: a payment was lost to a bank dispute. The refund waits until the hold is released.';}
        if(array_filter($money['receipts'],fn($r)=>$r['hold'])){return 'A dispute or refund on this payment is still open. The refund waits until it settles. Automatic checks continue.';}
        // A return still reserved, sending or pending, or a payment still processing, is not yet lost or returned.
        if($money['pending']||array_filter($money['receipts'],fn($r)=>$r['reserved']>0)){return null;}
        return $money['held']===0?'Nothing left to return. The payment was lost to a dispute or already returned.':null;
    }
    /** True when the invoice money holds nothing more to return: no money left on any receipt, nothing pending or reserved,
     * no open dispute or refund. False when the money cannot be read. */
    private static function nothingLeft(int $invoiceId): bool
    {
        try{$money=\Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project($invoiceId);}catch(\Throwable){return false;}
        return $money['pool']<=0&&!$money['pending']&&!array_filter($money['receipts'],fn($r)=>$r['reserved']>0||$r['hold']);
    }
    /** What this request paid on its invoice: its own line, so one domain refunded in a cart reads as refunded. A line that
     * cannot be read falls back to the invoice total, which never claims a refund that did not happen. */
    private static function ownLineMinor(Operation $op, \App\Models\Invoice $invoice): int
    {
        $total=\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)$invoice->total);
        $item=$op->invoice_item_id?\App\Models\InvoiceItem::whereKey($op->invoice_item_id)->where('invoice_id',$invoice->id)->first():null;
        if(!$item||!ctype_digit((string)$item->quantity)||(int)$item->quantity<1){return $total;}
        $own=\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)$item->price)*(int)$item->quantity;
        return $own>0?min($own,$total):$total;
    }
    private static function paymentReversed(Operation $op, ?array &$rows): ?array
    {
        $invoice=\App\Models\Invoice::find($op->invoice_id); if (!$invoice) { return null; }
        try { $rows=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReversals::forInvoice($invoice); }
        catch (\Throwable) { $rows=null;return ['words'=>null,'act'=>true]; }
        $lines=[];$act=false;$hold=null;
        foreach ($rows as $r) {
            // Missing or invalid money is a payment read problem: never show it as zero.
            if (!is_int($r['amount_minor']??null) || $r['amount_minor']<0) { return ['words'=>null,'act'=>true]; }
            $amount=\Paymenter\Extensions\Servers\Domains\Services\Storefront::money(\Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal($r['amount_minor']));
            // A lost dispute holds the customer's account; staff releasing that hold is the one step, so it settles this row too.
            $lost=[$r['kind']??null,$r['status']??null]===['dispute','lost'];
            $held=$lost?self::disputeHold((string)($r['id']??'')):null;
            if ($held!==null) { $hold=$hold===null||$hold['state']==='released'?$held:$hold; }
            $line=match ([$r['kind']??null,$r['status']??null]) {
                ['dispute','lost']=>$amount.' lost to a dispute',
                ['dispute','open'],['dispute','inquiry']=>$amount.' under dispute. Submit evidence in Stripe before the deadline',
                ['refund','refunded']=>$amount.' refunded to the original payment',
                ['refund','open']=>'Refund of '.$amount.' in progress',
                ['refund','failed']=>'Refund of '.$amount.' failed',
                default=>null,
            };
            if ($line===null) { continue; }
            $lines[]=$line.'.';
            $act=$act||($lost?($held['state']??null)!=='released':(($r['needs_review']??false)||$r['kind']==='dispute'||$r['status']==='failed'));
        }
        // The hold is added only when a lost dispute opened one, so a row with no hold keeps its words and act alone.
        return $lines?['words'=>implode(' ',array_unique($lines)),'act'=>$act,...($hold!==null?['hold'=>$hold]:[])]:null;
    }
    /** The account hold a lost dispute opened: open, or released with when and by whom. Null when none was opened yet. */
    private static function disputeHold(string $dispute): ?array
    {
        if ($dispute==='') { return null; }
        $alert=\Illuminate\Support\Facades\DB::table('domains_obligation_alerts')->where('code','account_money_hold')
            ->where('alert_key',\Paymenter\Extensions\Servers\Domains\Money\Returns\DisputeRecoveries::key('account_money_hold',$dispute))->first();
        if (!$alert) { return null; }
        if ($alert->resolved_at===null) { return ['state'=>'open','domain_id'=>(int)$alert->domain_id]; }
        $audit=\App\Models\Audit::where('event','account_money_hold_released')->where('new_values->alert_id',(int)$alert->id)->latest('id')->first();
        $by=$audit?->user_id?\App\Models\User::whereKey($audit->user_id)->first()?->name:null;
        return ['state'=>'released','domain_id'=>(int)$alert->domain_id,'at'=>(int)$alert->resolved_at,'by'=>is_string($by)&&trim($by)!==''?trim($by):null];
    }
    /** Money returned as account credit: the amount, and why it is credit and not a refund to the payment. */
    private static function creditWords(array $f): array
    {
        $minor=0;
        foreach ([...(isset($f['refund'])?[$f['refund']]:[]),...($f['late_credits']??[])] as $p) { if (($p['to']??null)==='account_credit'&&is_numeric($p['amount']??null)) { $minor+=\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)$p['amount']); } }
        $value=$minor>0?'Credit added: '.\Paymenter\Extensions\Servers\Domains\Presentation\Fact::money(\Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal($minor))?->text:'Credit added';
        $why=($f['refund']['bridge_reason']??null)==='gateway_return_unavailable'?'The original payment could not be refunded. ':'';
        return [$value,$why.'Check the customer\'s account credit.'];
    }
    public static function releaseConfirmation(Operation $op, ?Account $account, ?string $sends, bool $contactRecovery): array
    {
        if ($sends!==null) { return ['Send to Enom now?','Release and send',"Sends the {$sends} to Enom within a few minutes. This can't be taken back."]; }
        $registrar=PaidUncertainty::registrar($op);
        $kind=$account&&in_array($op->action,['register','transfer','renew'],true)?self::queueWords($op,$account):'request';
        // Contact recovery queues a registration, but a transfer stays held for its own release review (ContactRecovery).
        if ($contactRecovery) { return ['Use updated account details?','Use updated account details',$op->action==='transfer'
            ?"Copies the customer's current account details into this request. The transfer stays on hold for a separate release review. If the auth code deadline has passed, it cannot be released."
            :"Copies the customer's current account details into this request and releases the hold. The {$kind} then goes to {$registrar}."]; }
        if ($account&&ComplimentaryCosts::awaitingApproval($op)) { return ['Release hold?','Release hold','Retries the price check. The '.$kind.' holds again while the registrar cost is above the usual.']; }
        // A paid order held at its contact step goes as the customer's order; say what the registrar charges.
        $cost=$op->safe_code===\Paymenter\Extensions\Servers\Domains\Services\ContactProfileHold::CODE&&StaffGrants::current()->costs&&is_numeric($op->cost['estimated']??null)
            ?' '.$registrar.' charges about '.($op->cost['currency']??'USD').' '.number_format((float)$op->cost['estimated'],2,'.','').' from the registrar balance.':'';
        if ($account?->processing_enabled) { return ['Send to '.$registrar.' now?','Release and send',"Queues the {$kind} to send to {$registrar}, usually within a few minutes.{$cost} Once sent, it can't be taken back."]; }
        return ['Release hold?','Release hold','The '.$kind.' waits in the queue and goes to '.$registrar.' once Orders is on for this registrar account.'];
    }
    /** What release queues: the request type, marked test on a test account. */
    private static function queueWords(Operation $op, Account $account): string
    { return ($account->environment==='live'?'':'test ').['register'=>'registration','transfer'=>'transfer','renew'=>'renewal'][$op->action]; }
    /** A closed unpaid order: no payment arrived, before or after it closed. */
    public static function neverPaid(Operation $op): bool
    {
        return $op->state==='rejected'&&$op->safe_code===UnpaidAcquisitionProof::CODE&&!\App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('status',\App\Enums\InvoiceTransactionStatus::Succeeded)->exists()
            &&\App\Models\Invoice::whereKey($op->invoice_id)->value('status')!=='paid';
    }
    /** What the saved request lacks, now that the account has it, and what "Use updated account details" does. */
    private static function contactReady(Operation $op): string
    {
        $saved='';
        try { \Paymenter\Extensions\Servers\Domains\Services\ContactDetails::validate($op->registrar_key,$op->payload['contacts']??null); }
        catch (\Paymenter\Extensions\Servers\Domains\Services\ContactValidation $error) {
            $roles=$error->roles(); $names=['registrant'=>'owner','admin'=>'admin','tech'=>'tech','auxbilling'=>'billing'];
            $who=count($roles)===count(\Paymenter\Extensions\Servers\Domains\Services\ContactDetails::ROLES) ? 'all four contacts' : 'the '.implode(', ',array_map(fn($role)=>$names[$role]??$role,$roles)).' contact'.(count($roles)>1?'s':'');
            $saved='This request is missing: '.implode(', ',$error->labels()).($roles?', for '.$who:'').'. The customer account is complete now. ';
        }
        $registrar=['enom'=>'Enom','namesilo'=>'NameSilo'][$op->registrar_key]??'the registrar';
        return $saved.($op->action==='transfer'
            ? '"Use updated account details" copies the account details into this request. The transfer stays on hold for a separate release review. If the auth code deadline has passed, it cannot be released.'
            : '"Use updated account details" copies the account details into this request and puts it back in the queue. It may then be sent to '.$registrar.'.');
    }
    /** A change that never reached the registrar. The system tries it again itself, so staff only have a step when the switch stops it or the tries run out. */
    private static function unsent(Operation $op): array
    {
        $again=ManagementEvidence::recoverable($op); $account=RequestReads::account($op)['account'];
        try { $off=$op->registrar_key==='enom'&&$account&&!EnomTestManagement::accepted(AccountBindings::binding($account)); } catch (\Throwable) { $off=false; }
        if ($off) {
            return ['title'=>RequestStatus::UNSENT,'body'=>'DNS, nameservers and contacts are Off for this registrar account. Turn them on'.($again?' and we try again by ourselves.':', then make the change again on the domain page.'),
                'tone'=>'warning','link'=>'registrars','link_label'=>self::DNS_SWITCH];
        }
        return $again?['title'=>RequestStatus::UNSENT,'body'=>'We try again by ourselves. There is nothing to do yet.','tone'=>'info']
            :['title'=>RequestStatus::UNSENT,'body'=>'We won\'t try again. If the change is still needed, make it again on the domain page.','tone'=>'warning','link'=>'domain'];
    }
}
