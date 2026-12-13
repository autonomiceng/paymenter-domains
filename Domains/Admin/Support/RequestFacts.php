<?php
// Adapted from Enom 444f31c staff activity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits;
use Paymenter\Extensions\Servers\Domains\Staff\Release\{HeldRelease,ReleaseDecision};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestReads;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Services\{ContactRecovery, RegistryInputs};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\{TransferPolling,TransferRejections};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns, RefundCandidates};
use Paymenter\Extensions\Servers\Domains\{Staff\Access\Staff, Staff\Requests\StaffOperationReview, Holding\Identity\HoldingIdentitySource, Holding\Identity\HoldingNativeIdentity, Money\MoneyDisplay, Money\Returns\ReturnOutcome, Presentation\Missing, Presentation\RequestStatus, Presentation\State, Registrars\Enom\Accounts\EnomTestRegistration};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, AcquisitionContinuation, AcquisitionLane, AcquisitionResult, AcquisitionRetryProof, Operations};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Services\{BalanceRetries, ComplimentaryCosts, ContactProfileHold, ContactStepRetries, ManagementEvidence, RegistrarCheck, RegistrationDns, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalRepeatWait, RenewalReplacements};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress;
use Paymenter\Extensions\Servers\Domains\Data\{ExecutionRecord, RegistrarReply, SendFailure};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalDecision;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
/** Request page facts and its one notice. A null fact value is Missing and its "_sub" key names the cause. A page that lists
 * several requests passes each renewal's facts from one RenewalAttempt::loaded() read. */
final class RequestFacts
{
    private const RETRY='The unsent request is waiting for a retry.';
    private const ORDERS_OFF='Orders are off for this account.';
    /** Staff words for a credit record that cannot be read or is still blocked; customers see ReceiptReturns::REVIEW. */
    private const CREDIT_CHECK=['Refund needs a check','Check the invoice payment and the customer\'s account credit. Do not return it again.'];
    /** The step after a queued request's reason while Orders are off. A reason that already says so needs only the step. */
    public static function ordersStep(string $reason): string
    { return str_contains($reason,self::ORDERS_OFF)?' Turn them on in Registrars.':' Turn Orders on in Registrars.'; }
    private const ORDERS_SWITCH='Go to Orders switch';
    /** Link words that promise a switch, and the switch they land on (RegistrarFacts::SWITCHES). */
    public const SWITCH_LINKS=[self::ORDERS_SWITCH=>'orders'];
    /** Only these requests cost anything at the registrar. */
    private const PAID_ACTIONS=['register','transfer','renew','privacy_purchase','privacy_renew'];
    /** Why "Use updated account details" can't run, by service refusal. */
    private const CONTACT_RECOVERY=[ContactRecovery::OWNER_CHANGED=>'The customer on this order changed. Check the order.',
        ContactRecovery::UNAVAILABLE=>"The customer can't update details on this request. Contact them.",
        ContactRecovery::INPUTS_REVIEW=>'Can’t verify the auth code deadline. Check the order.',
        ContactRecovery::LIMIT_REACHED=>'The customer tried too many times. Contact them.',
        HoldingNativeIdentity::AUTHORITY_CHANGED=>'The order or product changed after purchase. Check the order.',
        HoldingIdentitySource::CHECKOUT_CHANGED=>'The order or product changed after purchase. Check the order.',
        HoldingIdentitySource::ROUTE_CHANGED=>'The order or product changed after purchase. Check the order.',
        HoldingNativeIdentity::MARKERS_CHANGED=>'The order or product changed after purchase. Check the order.',
        InvoiceFunding::NOT_FUNDED=>'Invoice not fully paid. Check the invoice.',
        RenewalDecision::INVOICE_UNPAID=>'Invoice is no longer fully paid. Check the invoice.',
        InvoiceFunding::LIFECYCLE_CHANGED=>'This order changed. Check its status.',
        ContactRecovery::MAYBE_SENT=>'This may already have been sent. Check at the registrar.',
        RegistryInputs::UNSUPPORTED=>"This TLD needs details we can't collect yet."];
    public static function for(Operation $op, ?StaffGrants $grants = null, ?Domain $domain = null, ?RenewalAttempt $renewal = null): array
    {
        $grants ??= Staff::requireView();
        $out=['reason'=>self::reason($op)];
        try {
            $blockedCode=false;
            if($op->state==='held'&&$op->safe_code==='contact_details_required'){
                try{
                    $l=HeldRelease::readFacts($op);
                    \Paymenter\Extensions\Servers\Domains\Services\ContactRecovery::requireReplacement($op,$l,
                        \Paymenter\Extensions\Servers\Domains\Services\ContactDetails::collect($l['user']),app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now());
                    $out['contact_ready']=self::contactReady($op);
                }catch(\Paymenter\Extensions\Servers\Domains\Services\ContactValidation $error){$out['contact_missing']=$error->missingMessage();}
                catch(\DomainException $error){
                    if($error->getMessage()===\Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingIdentitySource::EVIDENCE_UNAVAILABLE){throw $error;}
                    $blockedCode=$error->getMessage()===ContactRecovery::INPUTS_REVIEW;
                    $out['contact_recovery']=self::CONTACT_RECOVERY[$error->getMessage()]??'Customer details need a check before this can go on.';
                }
            }
            $purchase=AcquisitionAttempt::key($op->action)!==null;
            $acquisition=$purchase?$op->acquisitionAttempt():null;
            if ($acquisition?->sealed() && $acquisition->hasOriginalClaim() && $acquisition->sealFunding()===null) {
                throw new \DomainException('Acquisition seal funding unavailable.');
            }
            $p=$op->policy??[]; $r=$op->action==='renew'?$renewal??RenewalAttempt::of($op):null;
            $untouched=match (true) {
                $r!==null => $r->untouched(),
                $purchase => $acquisition?->untouched()??true,
                default => !$op->managementAttempt()?->recorded(),
            };
            if($op->state==='held'&&$op->safe_code===ContactProfileHold::CODE
                &&($blocked=ContactProfileHold::releaseBlocked($op))!==null){
                $out['contact_recovery']=$blocked;
            }
            if ($grants->metadata) {
                $failure=$r?$r->sendFailure():$acquisition?->sendFailure();
                if ($words=SendFailure::words($failure)) { $out['send_failure']=$words; }
                if ($reply=RegistrarReply::fromArray($acquisition?->registrarReply())) {
                    $out['registrar_reply']=$reply->words();
                }
            }
            $paid=$op->invoice_id||in_array($op->action,self::PAID_ACTIONS,true);$reversals=[];$invoice=null;$projected=null;
            if ($paid) {
                $out['invoice']=$op->invoice_id ? Facts::invoiceName((int)$op->invoice_id) : null;
                if ($op->invoice_id) {
                    // The preloaded invoice has only id and status. Amount and reversal reads need the full row.
                    $invoice = \App\Models\Invoice::find($op->invoice_id);
                    $out['payment_reversed'] = self::paymentReversed($invoice, $reversals);
                    try{if($invoice){$projected=\Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project($invoice);}}catch(\Throwable){}
                    $out['invoice_state'] = self::invoiceState($op, $invoice, $reversals, $projected);
                }
                $out['invoice_sub']=$op->invoice_id ? null : Missing::NO_INVOICE;
            }
            $codeMissing=$op->safe_code==='staff_review_required'&&OperationActions::customerOwes($op)==='code';
            if ($op->state==='held' && ($op->safe_code==='transfer_setup_review_required'||$codeMissing||$blockedCode) && AcquisitionRetryProof::virgin($op) && OperationActions::transferCutoff($op)) {
                try {
                    \Paymenter\Extensions\Servers\Domains\Services\RefundProof::requireUnsent($op,$op->domain);
                    $out['cutoff']='Auth code deadline passed.';
                } catch (\DomainException) { /* Sent or unknown outcomes keep the unconfirmed notice. */ }
            }
            $admissionHold=$op->state==='held'&&RenewalCycles::registrarVirgin($op)&&ReleaseDecision::renewalAdmission((string)$op->action,$op->safe_code);
            if ($op->registrar_key==='namesilo' && $op->action==='renew' && ($admissionHold || !$r->untouched())
                && (($p['renewal_execution']['reason']??null)==='provider_auto_renew_unconfirmed'
                    || $op->safe_code==='provider_auto_renew_unconfirmed')) {
                $out['auto_renew']='Turn off auto-renew at NameSilo.';
            }
            // The refund row appears once money is in question: a refund was recorded, one is possible, or a paid request ended.
            $closed=$op->state==='rejected'; $neverPaid=UnpaidAcquisitionProof::neverPaid($op); $waits=false;
            if ($neverPaid) { /* No money moved, so no refund row. */ }
            elseif ($status=ReceiptReturns::status($op)) {
                // A return to the card is a refund, not credit, so the row is named for what happened.
                $returned=ReceiptReturns::words($status); $out['refund']=$returned[0]; $out['refund_label']=in_array($status[0],['credited','zero'],true)?'Credit':'Refund';
                // The customer's words, with the recorded amounts; a return under review gets the staff step instead.
                $out['refund_sub']=$status[0]==='review'?'Check the refund alert. Don’t refund it again.':$returned[1];
            }
            elseif ($op->moneyRecorded()) {
                try{$money=\Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project((int)$op->invoice_id);
                    [$out['refund'],$out['refund_sub']]=ReturnOutcome::of($op,$money)->pending()===0?self::creditWords($op,$money):self::CREDIT_CHECK;
                }catch(\Throwable){[$out['refund'],$out['refund_sub']]=self::CREDIT_CHECK;}
            }
            elseif (RefundCandidates::matches($op) || ($p['renewal_execution']['refundable_later']??false)===true) {
                $out['refund']='No credit added'; $out['refund_fix']=$op->state==='held' ? 'refund' : 'credit'; $waits=true;
            }
            elseif ($paid && $op->state==='rejected' && $op->funding_basis!=='paid_invoice') { [$out['refund'],$out['refund_sub']]=[null,Missing::NO_PAID_INVOICE]; }
            elseif ($closed && $op->funding_basis==='paid_invoice') {
                // Only the closed unpaid order sweep returns these; a rejected transfer gets no refund.
                $out['refund']='No credit added'; $waits=$op->safe_code===\Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof::CODE;
            }
            if($closed&&$op->returnDecided()&&RefundCandidates::matches($op)){$out['refund_fix']='credit';}
            $none=($out['refund']??null)==='No credit added';
            if(!$neverPaid&&(!$none||$waits)&&($limit=self::refundLimit($op,$none))!==null){$out['refund_sub']=trim(($out['refund_sub']??'').' '.$limit);}
            if($grants->costs&&$op->moneyRecorded()){
                try{if($reversals===null){throw new \DomainException('Invoice reversals unavailable.');}$context=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReversals::summary($op,$reversals);if($context!==null){$out['refund_sub']=trim(($out['refund_sub']??'').' '.$context);}}
                catch(\Throwable){$out['refund_sub']=trim(($out['refund_sub']??'').' Couldn’t read refunds. Check the invoice payments.');}
            }
            // A closed request whose payment a lost dispute already took back: nothing was left to credit, and that is no staff step.
            // Only when the disputes took the whole payment and the invoice money holds nothing more for it: no money left on any
            // receipt, no return still on its way, no open dispute or refund (the reads refundLimit uses). Otherwise the refund row
            // keeps its next step. The Payment row already shows the invoice loss.
            if ($op->state==='rejected'&&($out['refund']??null)==='No credit added'&&is_array($reversals)
                &&$invoice!==null
                &&$projected!==null&&($total=array_sum(array_column($projected['receipts'],'gross')))>0
                &&array_sum(array_map(fn($r)=>[$r['kind']??null,$r['status']??null]===['dispute','lost']&&is_int($r['amount_minor']??null)?($r['actual_minor']??0):0,$reversals))>=$total
                &&self::nothingLeft($projected)) {
                $out['refund_sub']='Nothing left to return.';
            }
            if ($op->registrar_key==='namesilo' && $op->action==='transfer' && $closed
                && ($op->safe_code==='transfer_provider_rejected' || ($p['reconciliation']['transfer_status']??null)==='rejected')) {
                $out['registrar_refund']='Ask NameSilo support for a refund';
            }
            // Completed, Failed and Cancelled requests are final, so a lost send response no longer leaves the result unconfirmed.
            $unsent=$op->state==='held'&&in_array($op->safe_code,['acquisition_definitely_unsent','management_definitely_unsent','renewal_definitely_unsent'],true);
            $unknown=!$unsent&&!in_array($op->state,RequestStatus::FINISHED,true) && ($op->state==='uncertain' || ($r ? $r->replyRecord()===ExecutionRecord::RecordedNull || $r->sealed()
                : ($purchase ? $acquisition?->sealed() && $acquisition->hasOriginalClaim()
                    : $op->managementAttempt()?->sealed())));
            $out['outcome']=$unknown ? PaidUncertainty::title($op) : null;
            if ($grants->costs) {
                $c=$op->cost??[];
                $exact=static fn(mixed $amount, mixed $currency)=>is_string($amount)&&is_string($currency)&&ctype_digit($amount[0]??'') ? MoneyDisplay::exact($amount,$currency) : null;
                $actual=$exact($c['actual']['amount']??null,$c['actual']['currency']??null);
                // Renewals authorize a fresh registrar cost at the seal; checkout estimates stay a separate quote.
                $quote=$op->action==='renew'
                    ? (($cost=$r->authorizedCost())&&$cost->currency==='USD'&&($m=MoneyDisplay::exact($cost->amount)) ? 'Authorized '.$m : null)
                    : (($m=$exact($c['estimated']??null,$c['currency']??null)) && ($op->state!=='succeeded'||$m!==$actual) ? 'Estimated '.$m : null);
                // Credit needs proof the request was never sent, so neither has a cost to miss.
                if ($actual===null&&$op->state==='rejected'&&$op->moneyRecorded()) { [$actual,$quote]=['Not charged',null]; }
                // A request never sent has no cost to miss. A renewal's saved cap is a spending limit, not a cost.
                $unsent=$actual===null&&($untouched&&StaffReviewHistory::startedAt($op)===null&&$op->provider_order_id===null&&!array_key_exists('dispatch_attempted_at',$p)
                    &&in_array($op->state,['waiting','queued','held'],true)
                    ||($op->state==='queued'||$op->state==='held'&&in_array($op->safe_code,ContactProfileHold::HOLDS,true))&&(ContactProfileHold::unsent($op)||ContactProfileHold::awaitingReadback($op)));
                if ($unsent) {
                    $actual='Not charged yet';
                    if ($op->action==='renew'&&($p['renewal']['cost_cap']['currency']??null)==='USD'&&($m=$exact($p['renewal']['cost_cap']['amount']??null,'USD'))) { $quote='Spending limit '.$m; }
                    elseif($quote!==null){
                        $cap=isset($p['account_complimentary'])&&isset($c['estimated'])?ComplimentaryCosts::cap($op,(string)$c['estimated']):null;
                        $quote.=$cap!==null&&\Paymenter\Extensions\Servers\Domains\Services\WriteMoney::compare($cap,(string)$c['estimated'])>0
                            ?', up to '.$exact($cap,'USD').' approved.'
                            :', the most it can cost.';
                    }
                }
                // An unpaid request closed with its unsent proof never cost anything.
                $closedUnsent=$op->state==='rejected'&&in_array($op->safe_code,['renewal_cancelled_unpaid',UnpaidAcquisitionProof::CODE],true)&&($r?$r->closedUnsent():$purchase
                    && OperationTerminalProof::acquisitionAuditMatches($op,'unpaid_closed',UnpaidAcquisitionProof::terminalEvidence($op))===true)&&!array_key_exists('dispatch_attempted_at',$p);
                if ($actual===null&&$closedUnsent) { [$actual,$quote]=['Not charged',null]; }
                if ($paid||isset($c['actual'])) {
                    $out['cost']=$actual??($unknown&&$quote!==null?'Not confirmed':null);
                    $out['cost_sub']=$out['registrar_refund'] ?? $quote ?? ($actual===null ? 'No cost recorded. Check at the registrar.' : null);
                    if ($unknown&&$quote!==null&&$actual===null&&self::answerState($op)==='unclear') {
                        $out['cost_sub']=$quote.'. Final when '.PaidUncertainty::registrar($op).' support answers.';
                    }
                    // This request's own margin alert: another renewal's loss on the same domain is not this request's cost.
                    if(\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::open([$op->domain_id])->where('operation_id',$op->id)->where('code','below_cost')->exists()
                        &&\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::price($op,$op->domain,'below_cost')!==\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::CLEAR){
                        $out['cost_sub']=trim(($out['cost_sub']??'').' '.\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::LABELS['below_cost']);
                    }
                    if(\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections::proved($op,$op->domain)
                        && ($attempt = \Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer::attempt($op))
                        && ($answer = \Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer::latest($attempt)?->answer)) {
                        $out['cost_sub']='Registrar charge '.($exact($answer['charge'],'USD')??'Unknown').'; registrar refund '.($exact($answer['registrar_refund'],'USD')??'Unknown').'. We cover the failed fee.';
                    }
                }
            }
            if($grants->costs&&\Paymenter\Extensions\Servers\Domains\Services\CapturedChargeReview::hasProof($op)){
                $observations=$p['captured_charge_observations']??[];$last=$observations?end($observations):null;
                if($last){$latest=$exact($last['proof']['charge']['amount']??null,$last['proof']['charge']['currency']??null);$out['cost_sub']=trim(($out['cost_sub']??'').' '.($latest?'Registrar now shows '.$latest.'.':'Couldn’t read the latest charge. Check at the registrar.').' The original charge stands.');}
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
    /** Staff holds on purchases use Under review on the rail, list and request page. */
    public const STATUSES = [...RequestStatus::SET, 'on_hold'=>RequestStatus::SET['under_review'], 'delayed'=>['Delayed','warning']];
    /** A transfer reads as held only when staff held it; a transfer waiting on its old registrar keeps its own word. */
    public const HELD_TRANSFER_CODE = 'staff_review_required';
    public static function heldAcquisition(Operation $op, bool $ordersOff=false): bool
    {
        // Orders off hold only work nobody has picked up; a worker's claim keeps its own word.
        return RequestStatus::readsAs($op->state,$op->safe_code,$ordersOff&&Operations::unclaimed($op))==='held'
            && ($op->action==='register' || ($op->action==='transfer' && $op->state==='held' && $op->safe_code===self::HELD_TRANSFER_CODE));
    }
    /** What staff ask of the customer when the old registrar has not approved a sent transfer. */
    public const OLD_REGISTRAR_FIX='Ask the customer to check approval, the domain lock and the auth code with their old registrar.';
    public const AUTO_TRANSFER='Transfer pending.';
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
        } catch (\Exception) { return false; }
    }
    public static function automaticTransfer(Operation $op): bool
    {
        $now=app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimestamp();
        // The sweep's first-poll wait (ObligationAlerts::review) is the same automatic wait, so staff have no task before the first read.
        try{return (\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::expected($op)
            &&($op->policy['reconciliation']['transfer_status']??null)==='pending'
            &&($op->policy['reconciliation']['staff_alert']??true)===false||\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::firstPoll($op))
            &&!\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::expired($op,$now)
            &&($op->policy['reconciliation']['read_at']??\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::start($op))>$now-86400;
        }catch(\Exception){return false;}
    }
    /** The closed state word for a request's status. In progress is work waiting on the registrar, so it reads Checking. @param array{label:string} $status */
    public static function state(array $status): \Paymenter\Extensions\Servers\Domains\Presentation\State
    {
        return match($status['label']){
            'In progress'=>State::Checking,
            default=>State::tryFrom(strtolower(str_replace(' ','_',$status['label'])))??State::NeedsReview,
        };
    }
    private const CONTACT_WAIT='Registration waits for NameSilo to confirm the contact.';
    private static function contactReadback(Operation $op): ?AcquisitionContinuation
    {
        return ContactProfileHold::awaitingReadback($op) && RequestReads::account($op)['account']?->processing_enabled
            ? AcquisitionResult::continuation($op) : null;
    }
    public static function status(Operation $op, bool $ordersOff=true, ?Domain $d=null, ?StaffGrants $grants=null, ?array $accounts=null, bool $paidShown=false): array
    {
        if (self::delayedTransfer($op)) { return ['label'=>'Delayed','tone'=>'warning','reason'=>'Transfer is taking too long.']; }
        if(self::automaticTransfer($op)){return ['label'=>'In progress','tone'=>'info','reason'=>self::AUTO_TRANSFER];}
        $check=self::checkState($op);
        if ($op->state==='held' && $check===State::Checking) { return ['label'=>$check->label(),'tone'=>'info','reason'=>self::CONTACT_WAIT]; }
        $d??=$op->relationLoaded('domain')?$op->domain:null;
        $off=$ordersOff&&$op->state==='queued'&&Operations::unclaimed($op)&&OperationQueries::ordersOff($op,$accounts);
        $status=[...Labels::requestStatus($op,$off,$grants),'reason'=>self::reason($op,$ordersOff,$grants,$accounts)];
        try { $key=$d?ManagementProgress::statusKey($op,$d,$off):null; } catch (\Throwable) { $key=null; }
        if (RefundCandidates::waitsForStaff($op)) { $key='under_review'; }
        if ($key!==null) { [$status['label'],$status['tone']]=RequestStatus::SET[$key]; }
        if ($paid=self::paidWaiting($op,$accounts)) { [$status['label'],$status['tone']]=RequestStatus::SET['in_progress'];$status['reason']=$paid; }
        if ($paidShown) {
            $status['reason']=match($status['reason']){
                self::PAID_QUEUED=>null, self::PAID_MOVING['sending']=>'Sending now.',
                self::PAID_PAUSED=>self::UNSENT_PAUSED, default=>$status['reason'],
            };
        }
        // A scheduled check still settles the result by itself: Checking inside the normal time, Delayed after it (P-STA-8).
        if ($check!==null) { [$status['label'],$status['tone']]=[$check->label(),$check===State::Delayed?'warning':'info']; }
        try {
            if (($op->safe_code==='provider_auto_renew_unconfirmed'||\Paymenter\Extensions\Servers\Domains\Services\RegistrarAnswers::stoppedOrder($op))
                && RegistrarCheck::stopped($op)) { [$status['label'],$status['tone']]=[State::NeedsReview->label(),'warning']; }
        } catch (\Throwable) {}
        if (!self::heldAcquisition($op,$off)) { return $status; }
        [$status['label'],$status['tone']]=self::STATUSES['on_hold'];
        return $status;
    }
    /** Paid before pickup. Staff see the queue or the Orders hold even while the saved state awaits payment. */
    public static function paidWaiting(Operation $op, ?array $accounts=null): ?string
    {
        if (!Operations::waitsForPayment($op) || !$op->invoice_id) { return null; }
        if (self::invoiceStatus($op)!=='paid') { return null; }
        return OperationQueries::ordersOff($op,$accounts)?self::PAID_PAUSED:self::PAID_QUEUED;
    }
    /** A scheduled contact check keeps a hold in Checking. Uncertain requests with automatic checks can become Delayed. */
    public static function checkState(Operation $op): ?State
    {
        if (self::contactReadback($op)?->lane===AcquisitionLane::ContactWait) { return State::Checking; }
        try { return $op->state==='uncertain'&&RegistrarCheck::scheduled($op) ? PaidUncertainty::waitState($op) : null; }
        catch (\Exception) { return null; }
    }
    public static function answerState(Operation $op): ?string
    {
        try {
            if (RegistrarCheck::scheduled($op)) { return 'checking'; }
            // A renewal with Enom's order number stays pending, but its checks have stopped the same way.
            if (!RegistrarCheck::stopped($op)||$op->state!=='uncertain'&&!\Paymenter\Extensions\Servers\Domains\Services\RegistrarAnswers::stoppedOrder($op)) { return null; }
            return \Paymenter\Extensions\Servers\Domains\Services\RegistrarAnswers::ready($op,app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now())?'unclear':null;
        } catch (\Exception) { return null; }
    }
    /** Lists and history preload invoices once; detail callers may read their single invoice directly. */
    private static function invoiceStatus(Operation $op): ?string
    { return $op->relationLoaded('invoice')?$op->invoice?->status:\App\Models\Invoice::whereKey($op->invoice_id)->value('status'); }
    private const UNSENT_PAUSED='This request is waiting for staff to turn Orders back on for this account.';
    private const PAID_PAUSED='Paid. Not sent. '.self::ORDERS_OFF;
    public const PAID_QUEUED='Paid and queued.';
    /** Payment alone does not imply a worker has claimed or sent the request. */
    private const PAID_MOVING=['queued'=>self::PAID_QUEUED,'sending'=>'Paid. Sending now.',
        'pending'=>'Sent to the registrar.'];
    private static function paidMoving(Operation $op): ?string
    {
        if (!isset(self::PAID_MOVING[$op->state]) || $op->funding_basis!=='paid_invoice' || !$op->invoice_id) { return null; }
        $moment = Operations::worker($op) !== null ? 'sending' : $op->state;
        // A queued transfer without a valid auth code waits on the customer (OperationActions::customerOwes), so it is not on its way.
        if ($moment==='queued' && $op->action==='transfer' &&!\Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs::validCode($op->payload['epp']??null)) { return null; }
        return self::invoiceStatus($op)==='paid'?self::PAID_MOVING[$moment]:null;
    }
    /** Lists pass their Orders snapshot. The alert count passes $release to skip per-request reads and needs only whether staff must act. */
    public static function readyMessage(Operation $op, ?array $accounts=null, ?array $release=null): ?string
    {
        // A request its worker holds is on its way, not ready.
        return Operations::worker($op) !== null ? null : self::readReadyMessage($op, $accounts, $release);
    }

    private static function readReadyMessage(Operation $op, ?array $accounts=null, ?array $release=null, ?bool $balancePending=null, ?string $balanceReason=null, ?int $nextTry=null): ?string
    {
        if ($release!==null && $op->state==='held') { return 'Not sent.'; }
        $read=fn():?Account=>$release!==null&&array_key_exists($key=OperationQueries::accountKey($op->server_id,$op->registrar_key,$op->account_fingerprint),$release['accounts'])
            ?$release['accounts'][$key]:RequestReads::account($op)['account'];
        if (ManagementEvidence::recoverable($op)) {
            return match(true){($found=$read())===null=>'Not sent. No matching registrar account.',!self::ordersOn($op,$found,$accounts)=>'Not sent. '.self::ORDERS_OFF,default=>self::RETRY};
        }
        // Nothing reached the registrar at the contact step: while Orders are off that is the only wait, whatever cause was saved.
        if ($op->state==='held'&&in_array($op->safe_code,ContactProfileHold::HOLDS,true)&&($held=$read())!==null) {
            $on=self::ordersOn($op,$held,$accounts);
            if (ContactStepRetries::candidate($op)) {
                $now=app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now();
                try { HeldRelease::require($op,HeldRelease::readFacts($op),$now); }
                catch (\Throwable) {
                    if($op->action==='transfer'&&(!($deadline=\Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs::deadline($op,$now))||$now>=$deadline)){
                        return 'Not sent. This hold can’t be released. Cancel and refund it.';
                    }
                    return null;
                }
            }
            if (ContactStepRetries::waitsForOrders($op,$on)) { return 'Not sent. '.self::ORDERS_OFF; }
            if ($on&&$op->safe_code==='processing'&&ContactStepRetries::candidate($op)) { return self::RETRY; }
        }
        if ($balancePending ?? BalanceRetries::pending($op)) {
            $reason=$balancePending === null ? AcquisitionRetryProof::balanceAdmissionReason($op) : $balanceReason;
            if(self::heldByOrders($reason,$op,$read(),$accounts)){return 'Not sent. '.self::ORDERS_OFF;}
            if($reason){return rtrim(Labels::reason($reason,$op->funding_basis==='complimentary'),'.').'.';}
            if(BalanceRetries::legacyHold($op)){return Labels::LEGACY_BALANCE_RECHECK.'.';}
            if($op->safe_code==='registrar_balance_insufficient'){return BalanceRetries::MESSAGE;}
            $reason=in_array($op->safe_code,BalanceRetries::READ_CODES,true)?Labels::reason($op->safe_code)
                :($op->safe_code==='write_rate_limited'?'Not sent: our request limit reached':'Not sent');
            return $reason.($nextTry===null?', automatic retry pending.':'.');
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
        if ($ordersBack && AcquisitionRetryProof::ordersOffReturns($op)) { return self::RETRY; }
        // Orders off stops all queued work (RuntimeWork), for any request and whether or not it could send once they are on.
        $stopped=$op->state==='queued'&&!$on?'Not sent. '.self::ORDERS_OFF:($ordersBack?'Not sent. This hold can’t be released. Cancel and refund it.':null);
        if(ManagementEvidence::retryable($op)){return $stopped??self::RETRY;}
        if ($release!==null) { return $stopped; }
        $review=clone $op;
        if ($review->state==='queued') { $review->state='held';$review->safe_code=AcquisitionRetryProof::balanceRefusalRetryable($op)?'registrar_balance_insufficient':'staff_review_required'; }
        try {
            HeldRelease::require($review,HeldRelease::readFacts($op),app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now());
            if (($op->registrar_key==='enom'&&EnomTestRegistration::localHoldReason(\Paymenter\Extensions\Servers\Domains\Services\AccountBindings::binding($account),$op)!==null)
                || !\Paymenter\Extensions\Servers\Domains\Services\AcquisitionSetup::ready($op)) { return $stopped; }
        } catch (\Throwable) { return $stopped; }
        if (!$on) { return 'Ready to send. '.self::ORDERS_OFF; }
        return $op->state==='held' ? 'Ready to send.' : null;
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
        }catch(\Exception){return false;}
    }
    private static function statusAction(Operation $op): ?string
    {
        $action=(!OperationActions::readLimit($op)||!in_array($op->action,['register','transfer','renew'],true))?'recheck':'resume_reads';
        return ($action==='recheck'||$op->action!=='renew'||OperationActions::relevant($action,$op))&&StaffOperationReview::historyAvailable($op,$action)?$action:null;
    }
    /** The one request notice: the most urgent cause, a short next step and the action that fixes it, or null. */
    public static function notice(Operation $op, ?array $facts = null): ?array
    {
        $facts ??= self::for($op);
        if ($facts['unreadable']??false) { return ['title'=>DomainDecisions::UNREADABLE,'tone'=>'danger']; }
        if ($op->state==='held' && $op->safe_code==='new_account_review_required') {
            $decision=NewAccountLimits::decision($op->policy);
            $usd=fn(int $minor)=>MoneyDisplay::exact(\Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal($minor),'USD');
            $total=$usd($decision['total_minor']);
            $cause=$decision['limit_minor']===null?'The new account limit was unavailable when '.$total.' was paid'
                :'The '.$total.' paid total exceeds the '.$usd($decision['limit_minor']).' new account limit';
            $fix=NewAccountLimits::read()===null?'ask an administrator to correct the unreadable account age or limit before confirmation':null;
            return ['title'=>$cause.', so '.($fix??'review payments').'.','tone'=>'warning',
                'fallback'=>$cause.', so '.($fix??'ask staff to review payments and confirm the domain or cancel and refund the order').'.',
                'action'=>OperationActions::relevant('release',$op)?'release':null];
        }
        $savedCheck = $op->policy['status_check'] ?? [];
        if ((($savedCheck['reason'] ?? null) === RegistrarCheck::ADOPTION_REFUSED
                || (($savedCheck['outcome'] ?? null) === 'awaiting_answer' && in_array($op->action, ['register', 'transfer'], true)))
            && (($check = RegistrarCheck::status($op))['reason'] ?? null) === RegistrarCheck::ADOPTION_REFUSED) {
            return ['title' => RegistrarCheck::words($check)['title'].'.', 'tone' => 'warning'];
        }
        $domain=$op->domain;
        if($op->state==='uncertain'&&\Paymenter\Extensions\Servers\Domains\Services\CapturedChargeReview::hasProof($op)){
            $approve=OperationActions::relevant('approve_charge',$op);
            $recover=!$approve&&HistoryRecovery::offered($op);
            $cause='the registrar charged more than quoted';
            if (!$approve&&!$recover&&HistoryRecovery::tooOld($op)) {
                return ['tone'=>'warning','title'=>'Spending is paused, so ask Enom to verify the higher renewal charge now that the order is outside its history window.'];
            }
            return ['tone'=>'warning','title'=>'Spending is paused because '.$cause.($recover?' and Enom’s reply was lost.':'.'),
                'action'=>$approve?'approve_charge':($recover?HistoryRecovery::NAME:self::statusAction($op)),
                'fallback'=>'Ask the registrar to check the order because '.$cause.' and spending is paused.'];
        }
        $correction=\Paymenter\Extensions\Servers\Domains\Services\RegistrarAnswers::correction($op);
        if ($op->action==='transfer' && ($correction || $op->safe_code==='transfer_provider_rejected' && $op->state==='rejected'
            || ($op->policy['reconciliation']['reason']??null)==='transfer_rejection_unreconciled')) {
            $who=PaidUncertainty::registrar($op);
            return ['title'=>'Ask '.$who.' to confirm its reported rejection is final and give the '.($correction?'updated ':'').'charge and refund.','tone'=>'warning','link'=>'registrars',
                'fallback'=>TransferRejections::eligible($op)
                    ? 'Ask staff to resolve the reported rejection with '.$who.' support'.($correction?' using the latest details':'').'.'
                    : 'Without starting another transfer, ask '.$who.' to confirm final rejection, the '.implode(' and ',TransferRejections::REFERENCES[$op->registrar_key])
                        .', and the '.implode(' and ',TransferRejections::AMOUNTS).' in USD, including zeros.'];
        }
        if ($correction) {
            return ['title'=>'Ask the registrar to confirm the result against the latest details.','tone'=>'warning','primary'=>'enom_answer',
                'fallback'=>'Ask staff to record the registrar’s answer again using the latest details.'];
        }
        if(OperationActions::complimentaryCloseBlocked($op)){return ['title'=>'Can’t close this order yet.','body'=>'The registrar’s refusal isn’t confirmed. Check the original result at the registrar.','tone'=>'warning'];}
        if ($domain && in_array((int)$op->id,RenewalReplacements::activityIds($domain),true)) {
            return ['title'=>'Payment received after credit. Check the invoice.','tone'=>'warning','link'=>'invoice'];
        }
        if ($domain && $op->safe_code===UnpaidAcquisitionProof::CODE && AcquisitionPaymentReview::count($domain)>0) {
            return ['title'=>$facts['reason'].'.','body'=>'Open the domain and press Record payment review.','tone'=>'warning','link'=>'domain'];
        }
        if ($op->state==='succeeded' && $op->safe_code==='registration_correction_required') {
            if(self::quietRegistrationDns($op)){
                return RegistrationDns::pending($op,$domain)
                    ? ['title'=>$facts['reason'].'.','tone'=>'info']:null;
            }
            return ['title'=>$facts['reason'].'.','body'=>'Check these on the domain page.','tone'=>'warning','link'=>'domain'];
        }
        if (isset($facts['cutoff'])) { return ['title'=>$facts['cutoff'],'tone'=>'danger','action'=>'refund','fallback'=>'The auth code deadline passed, so ask billing staff to cancel and refund the order.']; }
        if (self::delayedTransfer($op)) {
            return ['title'=>'Transfer is taking too long.','tone'=>'warning','action'=>OperationActions::readLimit($op)?'resume_reads':'recheck'];
        }
        if ($op->action==='transfer' && $notice=\Paymenter\Extensions\Servers\Domains\Presentation\TransferNotice::for($op,app(Clock::class)->now()->getTimestamp())) {
            $r=$op->policy['reconciliation']??[];
            $alert=($r['staff_alert']??false)&&!TransferPolling::expected($op);
            if ($alert) { $notice['action']=OperationActions::readLimit($op)?'resume_reads':'recheck'; }
            $notice['body']=($r['transfer_status']??null)==='needs_action'?self::transferFix($r):null;
            if (!$notice['body'] && $notice['tone']==='warning' && ($notice['contact']??true)) { $notice['fallback']=rtrim($notice['title'],'.').', so contact '.PaidUncertainty::registrar($op).' support.'; }
            return $notice;
        }
        $stand=isset($facts['outcome'])?self::answerState($op):null;
        if ($stand==='checking') {
            $check=$op->policy['status_check'];
            return ['title'=>'Next check with '.PaidUncertainty::registrar($op),'next_check'=>$check['next_at'],'last_check'=>$check['read_at']??null,
                'instruction'=>$facts['auto_renew']??PaidUncertainty::holdSummary($op),'tone'=>'info','action'=>self::statusAction($op)];
        }
        if (isset($facts['auto_renew']) && (!isset($facts['outcome']) || RegistrarCheck::stopped($op))) {
            $sent=isset($facts['outcome']);
            return ['title'=>$sent?'Checks stopped, so turn off auto-renew at NameSilo.':$facts['auto_renew'],'tone'=>'warning','link'=>'domain',
                'action'=>$sent?self::statusAction($op):(OperationActions::relevant('release',$op)?'release':null),
                'fallback'=>$sent?'Checks stopped, so ask staff to check status once auto-renew is off at NameSilo.':'Ask staff to release the hold once auto-renew is off at NameSilo.'];
        }
        if ($stand==='unclear') {
            $who=PaidUncertainty::registrar($op); $kind=$op->action==='renew'?'renewal':'registration';
            return ['title'=>'Checks stopped without a result, so ask '.$who.' whether it processed this '.$kind.'.','tone'=>'warning','primary'=>'enom_answer',
                'fallback'=>'Checks stopped without a result, so ask staff to record '.$who.'’s answer about this '.$kind.'.'];
        }
        if (isset($facts['outcome'])) {
            $step=RegistrarCheck::step($op);
            $recover=HistoryRecovery::offered($op);
            $notice=['tone'=>'warning','action'=>$recover?HistoryRecovery::NAME:self::statusAction($op)];
            if (!$step && $recover) { return $notice+['title'=>HistoryRecovery::CAUSE]; }
            if (HistoryRecovery::tooOld($op)&&!in_array(RegistrarCheck::status($op)['outcome']??null,['awaiting_answer','not_checked','deferred'],true)) {
                return $notice+['title'=>HistoryRecovery::TOO_OLD];
            }
            if ($step) { return $notice+$step; }
            if ($check=ManagementCheck::words($op)) { return $notice+['title'=>$check['detail'],'last_check'=>$check['at']]; }
            $said=StaffReviewHistory::startedAt($op)&&StaffReviewHistory::sendEvent($op)===RequestStatus::UNCONFIRMED;
            return $notice+['title'=>PaidUncertainty::holdSummary($op)??($said?'Registrar check pending.':$facts['outcome']),
                'fallback'=>'Ask staff to check status with '.PaidUncertainty::registrar($op).' for this unconfirmed request.'];
        }
        if ($op->state==='queued' && ($ready=self::readyMessage($op))!==null) {
            $ordersLink=!ManagementEvidence::retryable($op)||!RequestReads::account($op)['account']?->processing_enabled;
            return ['title'=>$ready,'tone'=>'warning',...($ordersLink?['link'=>'registrars','link_label'=>self::ORDERS_SWITCH]:[])];
        }
        if (RenewalRepeatWait::until($op)!==null) { return ['title'=>RenewalRepeatWait::STAFF.'.','tone'=>'info']; }
        if ($op->state==='held'&&$op->safe_code==='management_unconfirmed'&&ManagementEvidence::idle($op)) { return self::unsent($op); }
        $balancePending=BalanceRetries::pending($op);
        $balanceReason=$balancePending ? AcquisitionRetryProof::balanceAdmissionReason($op) : null;
        $review=$balancePending ? $balanceReason : (in_array($op->safe_code,BalanceRetries::REVIEW_CODES,true)?$op->safe_code:null);
        if($balancePending&&self::heldByOrders($review,$op,RequestReads::account($op)['account'])){$review=null;}
        if($op->state==='held'&&$review!==null){
            if ($review==='pre_send_interrupted') { return ['title'=>RequestStatus::UNCONFIRMED.'.','tone'=>'warning','action'=>'recheck',
                'fallback'=>'Ask staff to check status before retrying or cancelling this unconfirmed request.']; }
            if ($review==='balance_retry_funding_changed') { return ['title'=>'Review the changed payment before sending this order.','tone'=>'warning','link'=>'invoice','action'=>'refund',
                'fallback'=>'Ask billing staff to review the changed payment and decide whether to cancel and refund.']; }
            $changed=$review==='balance_retry_setup_changed'?'saved domain details':'order or registrar account';
            return ['title'=>'Restore the original '.$changed.' or review cancellation on the domain page before sending.','tone'=>'warning','link'=>'domain'];
        }
        if ($retry=self::contactReadback($op)) {
            $next=$retry->lane===AcquisitionLane::ContactWait?$retry->dueAt:null;
            $reason=match (true) {
                !ContactStepRetries::exhausted($op)=>self::CONTACT_WAIT,
                OperationActions::relevant('release',$op)=>'Automatic checks stopped without confirming the contact.',
                default=>'Ask domain staff to retry failed contact checks or cancel and refund.',
            };
            return ['title'=>$reason,'tone'=>$next?'info':'warning','action'=>'release','payment_action'=>'refund','next_check'=>$next,
                'check_label'=>'Next check','last_check'=>$op->acquisitionAttemptFacts()?->releasedAt?->getTimestamp()];
        }
        if ($op->state==='held') {
            $reason=$facts['reason']??null;$nextTry=self::nextTry($op);
            $releasable=OperationActions::relevant('release',$op);
            $recovery=RequestHoldReasons::for($op);$fix=$recovery['link_label'];
            if (isset($facts['contact_ready'])) {
                return ['tone'=>'warning','action'=>$releasable?'release':null,'title'=>$facts['contact_ready'].'.',
                    'fallback'=>$facts['contact_ready'].', so ask staff to use the updated account details.'];
            }
            $body=$facts['contact_missing']??$facts['contact_recovery']??null;
            $owes=OperationActions::customerOwes($op); $account=RequestReads::account($op)['account'];
            // A contact hold has its own recovery, and only the customer can clear what they owe.
            $open=$owes===null&&$op->safe_code!=='contact_details_required';
            if ($owes!==null) { $body??=$owes==='payment' ? 'Customer has not paid the invoice.' : 'Customer has not added the auth code.'; }
            if (($ready=self::readReadyMessage($op, balancePending: $balancePending, balanceReason: $balanceReason, nextTry: $nextTry))!==null) {
                $reason=$ready;$fix=$account->processing_enabled?($op->safe_code==='registrar_balance_insufficient'?'Go to balance':null):self::ORDERS_SWITCH;
                if(!$account->processing_enabled){$recovery['link']='registrars';}
            }
            $legacy=BalanceRetries::legacyHold($op);
            if($legacy){$fix=null;$recovery['link']=null;}
            $approval=$open&&ComplimentaryCosts::awaitingApproval($op);
            $final=in_array($op->safe_code,WriteHeld::FINAL_REFUSALS,true);
            $notice=['tone'=>'warning','action'=>$final&&OperationActions::relevant('refund',$op)?'refund':($releasable?'release':null),
                'link'=>$approval?'domain':$recovery['link'],'link_label'=>$fix,'next_try'=>$nextTry];
            if (!$balancePending&&in_array($op->safe_code,BalanceRetries::READ_CODES,true)&&$body===null&&$recovery['blocked']===null
                &&($releasable||($op->policy['read_retries']??0)>=BalanceRetries::READ_LIMIT)) {
                $cause=$op->safe_code==='registrar_price_missing'?'the registrar gave no price':'the registrar check failed';
                return $notice+['title'=>'Automatic retries stopped after '.$cause.'.',
                    'fallback'=>'Automatic retries stopped after '.$cause.', so ask staff to release the hold or cancel and refund the order.'];
            }
            if ($balancePending && $fix===self::ORDERS_SWITCH) { return $notice+['title'=>self::UNSENT_PAUSED]; }
            if ($op->safe_code==='renewal_binding_changed') { return $notice+['title'=>Labels::reason($op->safe_code)]; }
            if ($final) {
                $cause=Labels::reason($op->safe_code, refundAction:true);
                return $notice+['title'=>$cause,'fallback'=>rtrim($cause,'.').', so ask staff to cancel'.($op->funding_basis==='complimentary'?'':' and refund').' the order.'];
            }
            if ($open&&$op->safe_code==='processing'&&$account?->processing_enabled&&(AcquisitionRetryProof::ordersOffReturns($op)||ContactStepRetries::candidate($op))) {
                return $notice+['title'=>self::RETRY];
            }
            if (!$balancePending&&!$approval&&!$legacy&&$body===null&&$recovery['blocked']===null&&$recovery['link']===null
                &&in_array($recovery['kind'],['staff','read','profile','orders'],true)) {
                $cause=$recovery['kind']==='profile'?'NameSilo did not confirm the contact that passed our checks':rtrim($reason??Labels::reason(null),'.');
                return $notice+['title'=>$cause.', so '.$recovery['step'].'.','fallback'=>$cause.', so ask staff to '.$recovery['step'].' and release the hold.'];
            }
            if(!$balancePending&&!$approval){$body=$recovery['blocked']??$body??($legacy?null:$recovery['body']);}
            return $notice+['title'=>rtrim($reason??Labels::reason(null),'.').'.','body'=>$body];
        }
        return null;
    }
    /** Every active transfer shows the dispatcher's schedule, independently of any staff action. */
    public static function transferChecks(Operation $op): ?array
    {
        if (!TransferPolling::applies($op)) { return null; }
        $r = $op->policy['reconciliation'] ?? [];
        $now = app(Clock::class)->now()->getTimestamp();
        $schedule = TransferPolling::schedule($op, $now);
        // Legacy reads have only read_at. Never substitute it for another attempt's read.
        $last=isset($r['last_transfer_read'])?$schedule['last_read_at']:($r['read_at']??null);
        $result = match ($schedule['last_result']) {
            'pending' => self::AUTO_TRANSFER,
            'needs_action' => 'Old registrar needs an update.',
            'completed' => 'Transfer reported complete.',
            'rejected' => 'Transfer reported rejected.',
            'unknown', 'unavailable', 'incomplete' => 'Transfer status could not be confirmed.',
            default => null,
        };
        $customerAction = $schedule['last_result'] === 'needs_action' ? self::transferFix($r) : null;
        $reason = match ($schedule['stop_reason']) {
            null => null,
            'transfer_followup_expired', 'transfer_followup_window_complete', 'transfer_followup_unproven'
                => RequestRows::sentence(Labels::reason($schedule['stop_reason'])),
            'transfer_status_unavailable' => 'Transfer status unconfirmed.',
            'transfer_needs_action' => 'The old registrar needs an update.',
            'transfer_authority_changed' => 'The saved transfer details changed.',
            default => 'Registrar didn’t confirm further checks.',
        };
        return ['last_at'=>is_int($last)?$last:null, 'last_result'=>$result, 'next_at'=>$schedule['next_read_at'],
            'next_reason'=>$reason, 'due'=>$schedule['next_read_at'] !== null && $schedule['next_read_at'] <= $now,
            'manual_queued'=>($r['manual_check'] ?? false) === true,
            'checking'=>TransferPolling::reading($op, $now), 'customer_action'=>$customerAction];
    }
    private static function transferFix(array $read): string
    { return ($read['transfer_privacy_blocked']??false)===true ? rtrim(self::OLD_REGISTRAR_FIX,'.').' and turn off WHOIS privacy there.' : self::OLD_REGISTRAR_FIX; }
    /** What release sends, in the words staff see. */
    public static function sendWords(Operation $op, Account $account): string
    { return ($account->environment==='live'?'':'test ').($op->action==='transfer'?'transfer':'purchase'); }
    /** The invoice's current state in a word. A refund or dispute after payment has its own Payment row. */
    private static function invoiceState(Operation $op, ?\App\Models\Invoice $invoice, ?array $reversals, ?array $money): ?string
    {
        if($invoice?->status==='paid'&&$money!==null){
            try{
                $original=ReceiptReturns::firstOnly($op,$money);
                // What actually went back: a share released after a lost dispute no longer counts as refunded.
                $sent=$op->returnTo()==='original_payment'?ReturnOutcome::of($op,$original)->completed():null;
                if((ReceiptReturns::status($op,$original)[0]??null)==='refunded'
                    &&$sent!==null&&$sent>0&&$sent>=ReceiptReturns::lineDebt($op)){return 'Refunded';}
                $minor=0;foreach($reversals??[] as $row){
                if(($row['kind']??null)==='refund'&&($row['status']??null)==='refunded'&&is_int($row['actual_minor']??null)&&$row['actual_minor']>0){$minor+=$row['actual_minor'];}
            }if($minor>0&&$minor>=array_sum(array_column($money['receipts'],'gross'))){return 'Refunded';}}catch(\Throwable){}
        }
        return match($invoice?->status){'paid'=>'Paid','pending'=>'Not paid','cancelled'=>'Cancelled',default=>null};
    }
    /** Why staff see less returned than this request paid, from the money still held on its invoice. $none: nothing was
     * returned yet. Null when nothing limits the return or the invoice money cannot be read; other rows cover a read failure. */
    public static function refundLimit(Operation $op, bool $none): ?string
    {
        if(!$op->invoice_id||$op->funding_basis!=='paid_invoice'){return null;}
        try{
            $money=\Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project((int)$op->invoice_id);
            if(!$none){
                // What actually went back: a share released after a lost dispute is not part of the return, and money
                // returned later, such as account credit after a won dispute, is.
                // A closed return can be kept only as a late credit, with no refund record, so every retained return counts.
                $outcome=ReturnOutcome::of($op,$money);if($outcome->pending()>0){return null;}
                $minor=$outcome->returned();
                return $minor>0&&$minor<ReceiptReturns::lineDebt($op)?'Only '.MoneyDisplay::charge($minor).' was returned for this charge.':null;
            }
        }catch(\Exception){return null;}
        if(array_filter($money['receipts'],fn($r)=>$r['review'])){return 'Waits for the open dispute or refund to settle.';}
        if($money['ownerHold']){return 'Waits for the account hold to be released.';}
        // A return still reserved, sending or pending, or a payment still processing, is not yet lost or returned.
        if($money['pending']||array_filter($money['receipts'],fn($r)=>$r['reserved']>0)){return null;}
        return $money['held']===0?'Nothing left to return.':null;
    }
    /** True when the invoice money holds nothing more to return: no money left on any receipt, nothing pending or reserved,
     * no open dispute or refund. */
    private static function nothingLeft(array $money): bool
    {
        return $money['pool']<=0&&!$money['pending']&&!array_filter($money['receipts'],fn($r)=>$r['reserved']>0||$r['hold']||$r['review']);
    }
    private static function paymentReversed(?\App\Models\Invoice $invoice, ?array &$rows): ?array
    {
        if (!$invoice) { return null; }
        try { $rows=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReversals::forInvoice($invoice); }
        catch (\Throwable) { $rows=null;return ['words'=>null,'act'=>true]; }
        $lines=[];$act=false;$hold=null;
        $owner=$invoice->user;
        try{$open=$owner?\Paymenter\Extensions\Servers\Domains\Services\AccountMoneyHolds::open($owner):[];}
        catch(\Throwable){return ['words'=>null,'act'=>true];}
        foreach ($rows as $r) {
            // Missing or invalid money is a payment read problem: never show it as zero.
            if (!is_int($r['amount_minor']??null) || $r['amount_minor']<0) { return ['words'=>null,'act'=>true]; }
            $amount=MoneyDisplay::charge($r['actual_minor']??$r['amount_minor']);
            $lost=[$r['kind']??null,$r['status']??null]===['dispute','lost'];
            $held=null;
            if($r['kind']==='dispute'&&$owner&&($id=$r['id']??null)){
                $held=collect($open)->first(fn($h)=>$h['dispute']==='stripe:dispute:'.$id);
                $held=$held?['state'=>'open','bill_invoice_id'=>$held['bill_invoice_id']]
                    :\Paymenter\Extensions\Servers\Domains\Services\AccountMoneyHolds::released($owner,'stripe:dispute:'.$id);
            }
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
            $act=$act||($lost?($held['state']??null)==='open':(($r['needs_review']??false)||$r['kind']==='dispute'||$r['status']==='failed'));
        }
        // The hold is added only when a lost dispute opened one, so a row with no hold keeps its words and act alone.
        return $lines?['words'=>implode(' ',array_unique($lines)),'act'=>$act,...($hold!==null?['hold'=>$hold]:[])]:null;
    }
    /** Money returned as account credit: the amount, and why it is credit and not a refund to the payment. A first return
     * to account credit the registrar answer did not choose means the card return was unavailable. */
    private static function creditWords(Operation $op, array $money): array
    {
        $minor=0;
        foreach (ReceiptReturns::returns($op,$money) as $p) { if ($p['to']==='account_credit') { $minor+=\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor($p['amount']); } }
        $value=$minor>0?'Credit added: '.MoneyDisplay::charge($minor):'Credit added';
        $why=$op->returnTo()==='account_credit'&&!\Paymenter\Extensions\Servers\Domains\Services\RegistrarAnswers::creditOnly($op)?'Original payment couldn’t be refunded.':null;
        return [$value,$why];
    }
    public static function releaseConfirmation(Operation $op, ?Account $account, ?string $sends, bool $contactRecovery): array
    {
        if ($op->safe_code==='new_account_review_required') {
            $label='Confirm '.$op->domain->domain;
            return [$label.'?',$label,'Queues this domain to send to '.PaidUncertainty::registrar($op).' when ready.'];
        }
        if ($sends!==null) { return ['Send to Enom now?','Release and send',"Sends the {$sends} to Enom within a few minutes. This can't be taken back."]; }
        $registrar=PaidUncertainty::registrar($op);
        $kind=$account&&in_array($op->action,['register','transfer','renew'],true)?self::queueWords($op,$account):'request';
        // Contact recovery queues a registration, but a transfer stays held for its own release review (ContactRecovery).
        if ($contactRecovery) { return ['Use updated account details?','Use updated account details',$op->action==='transfer'
            ?"Copies the customer's current account details into this request. The transfer stays on hold for a separate release review. If the auth code deadline has passed, it cannot be released."
            :"Copies the customer's current account details into this request and releases the hold. The {$kind} then goes to {$registrar}."]; }
        if ($account&&ComplimentaryCosts::awaitingApproval($op)) { return ['Release hold?','Release hold','Retries the price check. The '.$kind.' holds again while the registrar cost is above the usual.']; }
        if (ContactProfileHold::awaitingReadback($op)) { return ['Check contact now?','Check now','A match resumes registration checks.']; }
        // A paid order held at its contact step goes as the customer's order; say what the registrar charges.
        $cost=$op->safe_code===\Paymenter\Extensions\Servers\Domains\Services\ContactProfileHold::CODE&&StaffGrants::current()->costs&&is_numeric($op->cost['estimated']??null)
            ?MoneyDisplay::exact((string)$op->cost['estimated'], (string)($op->cost['currency']??'USD')):null;
        $cost=$cost===null?'':' '.$registrar.' charges about '.$cost.' from the registrar balance.';
        if ($account?->processing_enabled) { return ['Send to '.$registrar.' now?','Release and send',"Queues the {$kind} to send to {$registrar}, usually within a few minutes.{$cost} Once sent, it can't be taken back."]; }
        return ['Release hold?','Release hold','The '.$kind.' waits in the queue and goes to '.$registrar.' once Orders is on for this registrar account.'];
    }
    /** What release queues: the request type, marked test on a test account. */
    private static function queueWords(Operation $op, Account $account): string
    { return ($account->environment==='live'?'':'test ').['register'=>'registration','transfer'=>'transfer','renew'=>'renewal'][$op->action]; }
    /** What the saved request lacks, now that the account has it. */
    private static function contactReady(Operation $op): string
    {
        try { \Paymenter\Extensions\Servers\Domains\Services\ContactDetails::validate($op->registrar_key,$op->payload['contacts']??null); }
        catch (\Paymenter\Extensions\Servers\Domains\Services\ContactValidation $error) {
            $roles=$error->roles(); $names=['registrant'=>'owner','admin'=>'admin','tech'=>'tech','auxbilling'=>'billing'];
            $who=count($roles)===count(\Paymenter\Extensions\Servers\Domains\Services\ContactDetails::ROLES) ? 'all four contacts' : 'the '.implode(', ',array_map(fn($role)=>$names[$role]??$role,$roles)).' contact'.(count($roles)>1?'s':'');
            return 'The customer’s account now has the missing '.implode(', ',str_replace('phone','phone number',$error->labels())).($roles?' for '.$who:'');
        }
        return 'The customer’s contact details are ready';
    }
    private static function unsent(Operation $op): array
    {
        $again=ManagementEvidence::recoverable($op); $account=RequestReads::account($op)['account'];
        $pause=match(true){$account===null=>['no registrar account matches','ask your site admin to check the account and domain'],
            !$account->processing_enabled=>['Orders are off','turn them on in Registrars'],default=>AccountChecklist::managementPause($account)};
        if (!$pause) { return $again?['title'=>self::RETRY,'tone'=>'info']
            :['title'=>'Retries ended without sending the change, so make it again on the domain page if needed.','tone'=>'warning','link'=>'domain']; }
        [$cause,$fix]=$pause;
        return ['title'=>($again?'Nothing was sent':'Retries ended without sending the change').' because '.$cause.', so '.$fix.($again?'.':' and redo the change on the domain page if needed.'),
            'tone'=>'warning','link'=>$account?'registrars':null];
    }
}
