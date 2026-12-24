<?php
// Adapted from Enom 444f31c staff activity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{NewAccountLimits, RegistryInputs};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{AcquisitionPaymentReview, HistoryRecovery};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{Facts, ListNote, RequestRows};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryCosts;
use Paymenter\Extensions\Servers\Domains\Operations\{ExecutionRecord, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registrars\SendFailure;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RegistrarReply;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    ContactProfileHold, ContactRecovery, ContactStepRetries, RegistrationDns,
};
use Paymenter\Extensions\Servers\Domains\Staff\Access\StaffGrants;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist;
use Paymenter\Extensions\Servers\Domains\Staff\Release\{HeldRelease,ReleaseDecision};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\{TransferPolling,TransferRejections};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns, RefundCandidates};
use Paymenter\Extensions\Servers\Domains\{Staff\Access\Staff, Holding\Identity\HoldingIdentitySource, Holding\Identity\HoldingNativeIdentity, Money\MoneyDisplay, Money\Returns\ReturnOutcome, Presentation\Missing, Presentation\RequestStatus, Presentation\State, Registrars\Dispatch\RegistrarFactories};
use Paymenter\Extensions\Servers\Domains\Data\ResultReason;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, AcquisitionLane, AcquisitionResult, AcquisitionRetryProof, Operations, PurchaseFinalAnswer};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{
    CapturedChargeReview, OperationTerminalProof, RegistrarAnswers, RegistrarCheck,
};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt, RenewalDecision, RenewalRepeatWait, RenewalReplacements, RenewalRetries};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementEvidence, ManagementProgress};
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding;
/** Request page facts and its one notice. A null fact value is Missing and its "_sub" key names the cause. A page that lists
 * several requests passes each renewal's facts from one RenewalAttempt::loaded() read. */
final class RequestFacts
{
    private const RETRY='The unsent request is waiting for a retry.';
    private const ORDERS_OFF='Orders are off for this account.';
    public const CHECK_FAILED='Couldn’t check whether the hold can be released. Try again later.';
    private static function orders(bool $allowed): string
    { return $allowed?'Turn Orders back on for this registrar account.':'Ask staff who manage this registrar account to turn Orders back on.'; }
    /** Staff words for a credit record that cannot be read or is still blocked; customers see ReceiptReturns::REVIEW. */
    private const CREDIT_CHECK=['Refund needs review','Check the invoice payment and the customer\'s account credit. Do not return it again.'];
    /** The step after a queued request's reason while Orders are off. A reason that already says so needs only the step. */
    public static function ordersStep(string $reason): string
    { return str_contains($reason,self::ORDERS_OFF)?' Turn them on in Registrars.':' Turn Orders on in Registrars.'; }
    private const ORDERS_SWITCH='Go to Orders switch';
    /** Link words that promise a switch, and the switch they land on (RegistrarFacts::SWITCHES). */
    public const SWITCH_LINKS=[self::ORDERS_SWITCH=>'orders'];
    /** Only these requests cost anything at the registrar. */
    private const PAID_ACTIONS=['register','transfer','renew'];
    /** Why "Use updated account details" can't run, by service refusal. */
    private static function contactRecovery(string $cause): string
    { return match($cause){ContactRecovery::OWNER_CHANGED=>'Check the order because the customer changed.',
        ContactRecovery::UNAVAILABLE=>"Contact the customer because they can't update this request.",
        ContactRecovery::INPUTS_REVIEW=>'Check the order because the auth code deadline could not be verified.',
        ContactRecovery::LIMIT_REACHED=>'Contact the customer because they reached the limit for updating details.',
        HoldingNativeIdentity::AUTHORITY_CHANGED, HoldingIdentitySource::CHECKOUT_CHANGED, HoldingIdentitySource::ROUTE_CHANGED, HoldingNativeIdentity::MARKERS_CHANGED=>'Check what changed on the order or product after purchase.',
        InvoiceFunding::NOT_FUNDED=>'Check the outstanding payment on the invoice.',
        RenewalDecision::INVOICE_UNPAID=>'Check why the invoice is no longer fully paid.',
        InvoiceFunding::LIFECYCLE_CHANGED=>'Check the status of the changed order.',
        ContactRecovery::MAYBE_SENT=>'Check with the registrar because the order may already have been sent.',
        RegistryInputs::UNSUPPORTED=>'Ask domain staff about the extra details this TLD requires.',
        default=>'Check the customer details before sending this order.'}; }
    public static function for(Operation $op, ?StaffGrants $grants = null, ?Domain $domain = null, ?RenewalAttempt $renewal = null): array
    {
        $grants ??= Staff::requireView();
        $out=['reason'=>self::reason($op),'review_payment'=>$grants->reviewPayment,'orders'=>$grants->orders,'manage'=>$grants->manage,
            'release'=>$grants->release&&($op->funding_basis!=='complimentary'||$grants->fund)];
        try {
            $blockedCode=false;
            if($op->state==='held'&&$op->safe_code==='contact_details_required'){
                try{
                    $l=HeldRelease::readFacts($op);
                    \Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery::requireReplacement($op,$l,
                        \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::collect($l['user']),app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now());
                    $out['contact_ready']=self::contactReady($op);
                }catch(\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation $error){$out['contact_missing']='Ask the customer to add the missing '.implode(', ',str_replace('phone','phone number',$error->labels())).' on the order page.';}
                catch(\DomainException $error){
                    if($error->getMessage()===\Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingIdentitySource::EVIDENCE_UNAVAILABLE){throw $error;}
                    $blockedCode=$error->getMessage()===ContactRecovery::INPUTS_REVIEW;
                    $out['contact_recovery']=self::contactRecovery($error->getMessage());
                }
            }
            $purchase=AcquisitionAttempt::key($op->action)!==null;
            $acquisition=$purchase?$op->acquisitionAttempt():null;
            if ($acquisition?->sealed() && $acquisition->hasOriginalClaim() && $acquisition->sealFunding()===null) {
                throw new \DomainException('Acquisition seal funding unavailable.');
            }
            $p=$op->policy??[]; $r=$op->action==='renew'?$renewal??RenewalAttempt::of($op):null;
            if ($r?->acceptance() !== null) { $out['renewal_acknowledged'] = true; }
            $untouched=match (true) {
                $r!==null => $r->untouched(),
                $purchase => $acquisition?->untouched()??true,
                default => !$op->managementAttempt()?->recorded(),
            };
            $out=[...$out,...ContactStepFacts::recovery($op)];
            if (($grants->manage || $grants->metadata) && $op->state === 'held' && $op->safe_code === 'registrar_read_failed'
                && is_array($p['read_failure'] ?? null)) {
                $out['read_failure'] = $p['read_failure'];
                if (!$grants->metadata) { unset($out['read_failure']['registrar_code']); }
            }
            if ($grants->metadata) {
                $failure=$r?$r->sendFailure():$acquisition?->sendFailure();
                if ($words=SendFailure::words($failure)) { $out['send_failure']=$words; }
                if ($reply=RegistrarReply::fromArray($acquisition?->registrarReply())) {
                    $out['registrar_reply']=$reply->words();
                }
            }
            if ($grants->costs && $op->safe_code==='registrar_price_increased' && ($review=$p['complimentary_cost_review']??null) && isset($review['amount'],$review['usual'])) {
                $increase=MoneyDisplay::exact((string)$review['amount']).' instead of the usual '.MoneyDisplay::exact((string)$review['usual']);
                $out['approval']=($grants->approveCosts?'Approve the registrar cost':'Ask staff with domain cost, management and funding access to approve the registrar cost').' of '.$increase.' on the domain page.';
            }
            $paid=$op->invoice_id||in_array($op->action,self::PAID_ACTIONS,true);$reversals=[];$invoice=null;$projected=null;
            if ($paid) {
                $out['invoice']=$op->invoice_id ? Facts::invoiceName((int)$op->invoice_id) : null;
                if ($op->invoice_id) {
                    // The preloaded invoice has only id and status. Amount and reversal reads need the full row.
                    $invoice = \App\Models\Invoice::find($op->invoice_id);
                    $out['payment_reversed'] = self::paymentReversed($invoice, $reversals);
                    try{if($invoice){$projected=\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project($invoice);}}catch(\Throwable){}
                    $out['invoice_state'] = self::invoiceState($op, $invoice, $reversals, $projected);
                }
                $out['invoice_sub']=$op->invoice_id ? null : Missing::NO_INVOICE;
            }
            if (self::pastCutoff($op,$blockedCode)) { $out['cutoff']='Auth code deadline passed.'; }
            elseif ($op->state==='held' && $r && $op->safe_code!==ResultReason::RestorationRefused->value && ($r->unsealed()||$r->sealedRefusal()) && RenewalRetries::refusedTooLate($op,app(Clock::class)->now())) { $out['cutoff']='Too late to send this renewal.'; }
            $admissionHold=$op->state==='held'&&RenewalCycles::registrarVirgin($op)&&ReleaseDecision::renewalAdmission((string)$op->action,$op->safe_code);
            if ($op->action==='renew' && ($admissionHold || !$r->untouched())
                && (($p['renewal_execution']['reason']??null)==='provider_auto_renew_unconfirmed'
                    || $op->safe_code==='provider_auto_renew_unconfirmed')) {
                // The hold means no reply proved auto-renew off, not that it is on. Every notice names it in these words.
                $out['auto_renew']='auto-renew is off at '.PaidUncertainty::registrar($op);
            }
            // The refund row appears once money is in question: a refund was recorded, one is possible, or a paid request ended.
            $closed=$op->state==='rejected'; $neverPaid=UnpaidAcquisitionProof::neverPaid($op); $waits=false;
            if ($neverPaid) { /* No money moved, so no refund row. */ }
            elseif ($status=ReceiptReturns::status($op)) {
                // A return to the card is a refund, not credit, so the row is named for what happened.
                $returned=ReceiptReturns::words($status); $out['refund_label']=in_array($status[0],['credited','zero'],true)?'Credit':'Refund';
                // The customer's words, with the recorded amounts. A finished card refund only says where the money went: its row is named Refund. A return under review gets the staff step.
                [$out['refund'],$out['refund_sub']]=match($status[0]){'refunded'=>[MoneyDisplay::charge($status[1]).' to the original payment method',null],
                    'review'=>[$returned[0],'Check the refund alert. Don’t refund it again.'],default=>$returned};
            }
            elseif ($op->moneyRecorded()) {
                try{$money=\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$op->invoice_id);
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
            if ($op->action==='transfer' && $closed
                && ($op->safe_code==='transfer_provider_rejected' || ($p['reconciliation']['transfer_status']??null)==='rejected')) {
                $out['registrar_refund']='If '.($who=PaidUncertainty::registrar($op)).' charged for this transfer, ask '.$who.' support for a refund.';
            }
            // Completed, Failed and Cancelled requests are final, so a lost send response no longer leaves the result unconfirmed.
            $unsent=$op->state==='held'&&($r?->sealedRefusal()||in_array($op->safe_code,['acquisition_definitely_unsent','renewal_definitely_unsent',...ResultReason::REFUSED_HOLDS],true));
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
                    ? (($cost=$r->authorizedCost())&&$cost->currency==='USD'&&($m=MoneyDisplay::exact($cost->amount)) ? 'Maximum cost: '.$m : null)
                    : (($m=$exact($c['estimated']??null,$c['currency']??null)) && ($op->state!=='succeeded'||$m!==$actual) ? 'Estimated '.$m : null);
                // Credit needs proof the request was never sent, so neither has a cost to miss.
                if ($actual===null&&$op->state==='rejected'&&$op->moneyRecorded()) { [$actual,$quote]=['Not charged',null]; }
                // A request never sent has no cost to miss. A renewal's saved cap is a spending limit, not a cost.
                $unsent=$actual===null&&($untouched&&StaffReviewHistory::startedAt($op)===null&&$op->provider_order_id===null&&!array_key_exists('dispatch_attempted_at',$p)
                    &&in_array($op->state,['waiting','queued','held'],true)
                    ||($op->state==='queued'||$op->state==='held'&&in_array($op->safe_code,ContactProfileHold::HOLDS,true))&&(ContactProfileHold::unsent($op)||ContactProfileHold::awaitingReadback($op)||ContactProfileHold::unanswered($op)));
                if ($unsent) {
                    $actual='Not charged yet';
                    if ($op->action==='renew'&&($p['renewal']['cost_cap']['currency']??null)==='USD'&&($m=$exact($p['renewal']['cost_cap']['amount']??null,'USD'))) { $quote='Spending limit '.$m; }
                    elseif($quote!==null){
                        $cap=isset($p['account_complimentary'])&&isset($c['estimated'])?ComplimentaryCosts::cap($op,(string)$c['estimated']):null;
                        $quote.=$cap!==null&&\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney::compare($cap,(string)$c['estimated'])>0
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
                    // This request's own margin alert: another renewal's loss on the same domain is not this request's cost.
                    if(\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::open([$op->domain_id])->where('operation_id',$op->id)->where('code','below_cost')->exists()
                        &&\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::price($op,$op->domain,'below_cost')!==\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::CLEAR){
                        $out['cost_sub']=trim(($out['cost_sub']??'').' '.\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::LABELS['below_cost']);
                    }
                    if(\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections::proved($op,$op->domain)
                        && ($attempt = \Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer::attempt($op))
                        && ($answer = \Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer::latest($attempt)?->answer)) {
                        $out['cost_sub']='Registrar charge '.($exact($answer['charge'],'USD')??'Unknown').'; registrar refund '.($exact($answer['registrar_refund'],'USD')??'Unknown').'. We cover the failed fee.';
                    }
                }
            }
            if ($grants->costs&&CapturedChargeReview::hasProof($op)&&($observations=$p['captured_charge_observations']??[])) {
                $last=end($observations);
                $latest=$exact($last['proof']['charge']['amount']??null,$last['proof']['charge']['currency']??null);
                $read=$latest===null?'Latest check inconclusive':($latest===$out['cost']?'Same amount on recheck':'Latest check '.$latest);
                $out['cost_sub']=isset($out['cost_sub'])?$out['cost_sub'].(str_ends_with($out['cost_sub'],'.')?' '.$read:', '.lcfirst($read)).'.':$read.'.';
            }
            if ($grants->metadata && $op->action==='transfer') {
                $payload=$op->payload??[];
                $out['auth_code']=is_string($payload['epp']??null)&&$payload['epp']!=='' ? 'Saved' : null;
                $out['auth_code_sub']=$out['auth_code'] ? null : 'Customer has not entered it';
            }
        } catch (\Throwable $error) { $out['unreadable']=DomainDecisions::unreadable($error,(int)$op->id); }
        return $out;
    }
    /** Nothing retries while Orders are off, so that is the one line to show, on every page. A send in doubt still comes first. */
    private static function heldByOrders(?string $reason, Operation $op, ?Account $account, ?array $accounts=null): bool
    { return $account&&!self::ordersOn($op,$account,$accounts)&&$reason!=='pre_send_interrupted'; }
    /** Orders are on for the request's account. A list passes its OperationQueries::ordersOffAccounts() snapshot, so the note
     * and step it builds agree with the word and Status filter that read the same snapshot. */
    private static function ordersOn(Operation $op, ?Account $account, ?array $accounts): bool
    { return $account!==null&&($accounts!==null?!OperationQueries::ordersOff($op,$accounts):(bool)$account->processing_enabled); }
    /** The one reason for a request, on every page: for a request stopped here what is true now, else the saved reason.
     * Lists call this per row, so they pass $ordersOff: a queued row is only stopped while Orders are off, and held rows are rare. */
    public static function reason(Operation $op, bool $ordersOff=true, ?StaffGrants $grants=null, ?array $accounts=null, ?array $release=null): ?string
    {
        try {
            if (self::delayedTransfer($op)) { return 'Transfer is taking too long.'; }
            if(self::automaticTransfer($op)){return self::AUTO_TRANSFER;}
            if(self::pastCutoff($op,invoices:$release['invoices']??null)){return 'Auth code deadline passed'.($op->funding_basis==='complimentary'?'. Closes automatically.':'');}
            return ($op->state==='held'||$op->state==='queued'&&$ordersOff?self::readyMessage($op,$accounts,$release):null)
                ??self::paidWaiting($op,$accounts)??Labels::requestStatus($op,grants:$grants)['reason']??self::paidMoving($op);
        }
        catch (\Throwable) { return Labels::requestStatus($op,grants:$grants)['reason']; }
    }
    /** A held transfer its auth code deadline ended, claimed or not, with nothing sent: staff cancel it. Sent or unknown
     * outcomes keep the unconfirmed notice. The deadline is checked first, so list rows that are not late transfers read
     * nothing more, and a list passes its invoice statuses ($invoices, as StaffDomainInputs::invoiceStatuses). */
    private static function pastCutoff(Operation $op, bool $blockedCode=false, ?array $invoices=null): bool
    {
        if ($op->state!=='held' || !RequestOffers::transferCutoff($op) || !(in_array($op->safe_code,['transfer_setup_review_required',...ResultReason::REFUSED_HOLDS],true)||$blockedCode
            ||$op->safe_code==='staff_review_required'&&RequestOffers::customerOwes($op,$invoices)==='code')) { return false; }
        try { \Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof::requireUnsent($op,$op->domain); return true; } catch (\DomainException) { return false; }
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
        if ($status['label']==='In progress') { return State::Checking; }
        return State::tryFrom(strtolower(str_replace(' ','_',$status['label']))) ?? State::NeedsReview;
    }
    /** Why an unsent order waits on the registrar, one sentence the request Review and the domain notice both say; null when its reason says it. */
    public static function heldCause(Operation $op): ?string
    {
        if (($cause=ContactStepFacts::cause($op))!==null) { return $cause; }
        if ($op->state!=='held'||!in_array($op->safe_code,BalanceRetries::READ_CODES,true)||BalanceRetries::pending($op)
            ||!RequestOffers::relevant('release',$op)&&($op->policy['read_retries']??0)<BalanceRetries::READ_LIMIT) { return null; }
        return ($op->safe_code==='registrar_price_missing'?'A missing registrar price':'A failed registrar check').' stopped automatic retries before the order was sent.';
    }
    public static function status(Operation $op, bool $ordersOff=true, ?Domain $d=null, ?StaffGrants $grants=null, ?array $accounts=null): array
    {
        if (self::delayedTransfer($op)) { return ['label'=>'Delayed','tone'=>'warning','reason'=>'Transfer is taking too long.']; }
        if(self::automaticTransfer($op)){return ['label'=>'In progress','tone'=>'info','reason'=>self::AUTO_TRANSFER];}
        $check=self::checkState($op);
        if ($op->state==='held' && $check===State::Checking) { return ['label'=>$check->label(),'tone'=>'info','reason'=>ContactStepFacts::WAIT]; }
        $d??=$op->relationLoaded('domain')?$op->domain:null;
        $off=$ordersOff&&$op->state==='queued'&&Operations::unclaimed($op)&&OperationQueries::ordersOff($op,$accounts);
        $status=[...Labels::requestStatus($op,$off,$grants),'reason'=>self::reason($op,$ordersOff,$grants,$accounts)];
        try { $key=$d?ManagementProgress::statusKey($op,$d,$off):null; } catch (\Throwable) { $key=null; }
        if (RefundCandidates::waitsForStaff($op)) { $key='under_review'; }
        if ($key!==null) { [$status['label'],$status['tone']]=RequestStatus::SET[$key]; }
        if ($paid=self::paidWaiting($op,$accounts)) { [$status['label'],$status['tone']]=RequestStatus::SET['in_progress'];$status['reason']=$paid; }
        // A scheduled check still settles the result by itself: Checking inside the normal time, Delayed after it.
        if ($check!==null) { [$status['label'],$status['tone']]=[$check->label(),$check===State::Delayed?'warning':'info']; }
        try {
            if (($op->safe_code==='provider_auto_renew_unconfirmed'||\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::stoppedOrder($op))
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
    public static function checkState(Operation $op, ?array $known = null, ?RenewalAttempt $renewal = null): ?State
    {
        if (ContactStepFacts::scheduled($op)?->lane===AcquisitionLane::ContactWait) { return State::Checking; }
        try { return $op->state==='uncertain'&&RegistrarCheck::scheduled($op,$known,$renewal) ? PaidUncertainty::waitState($op,$renewal) : null; }
        catch (\Exception) { return null; }
    }
    public static function answerState(Operation $op): ?string
    {
        try {
            if (RegistrarCheck::scheduled($op)) { return 'checking'; }
            // A renewal with Enom's order number stays pending, but its checks have stopped the same way.
            if (!RegistrarCheck::stopped($op)||$op->state!=='uncertain'&&!\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::stoppedOrder($op)) { return null; }
            return \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::ready($op,app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now())?'unclear':null;
        } catch (\Exception) { return null; }
    }
    /** Lists and history preload invoices once; detail callers may read their single invoice directly. */
    private static function invoiceStatus(Operation $op): ?string
    { return $op->relationLoaded('invoice')?$op->invoice?->status:\App\Models\Invoice::whereKey($op->invoice_id)->value('status'); }
    private const PAID_PAUSED='Paid. Not sent. '.self::ORDERS_OFF;
    public const PAID_QUEUED='Paid and queued.';
    /** Payment alone does not imply a worker has claimed or sent the request. */
    private const PAID_MOVING=['queued'=>self::PAID_QUEUED,'sending'=>'Paid. Sending now.',
        'pending'=>'Sent to the registrar.'];
    private static function paidMoving(Operation $op): ?string
    {
        if (!isset(self::PAID_MOVING[$op->state]) || $op->funding_basis!=='paid_invoice' || !$op->invoice_id) { return null; }
        $moment = Operations::worker($op) !== null ? 'sending' : $op->state;
        // A queued transfer without a valid auth code waits on the customer (RequestOffers::customerOwes), so it is not on its way.
        if ($moment==='queued' && $op->action==='transfer' &&!\Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs::validCode($op->payload['epp']??null)) { return null; }
        return self::invoiceStatus($op)==='paid'?self::PAID_MOVING[$moment]:null;
    }
    /** Lists pass their Orders snapshot. The alert count passes $release to skip per-request reads and needs only whether staff must act. */
    public static function readyMessage(Operation $op, ?array $accounts=null, ?array $release=null): ?string
    {
        // A request its worker holds is on its way, not ready.
        return Operations::worker($op) !== null ? null : self::readReadyMessage($op, $accounts, $release);
    }

    private static function readReadyMessage(Operation $op, ?array $accounts=null, ?array $release=null, ?bool $balancePending=null, ?string $balanceReason=null): ?string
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
                try { HeldRelease::require($op,HeldRelease::readFacts($op),$now,automatic:true); }
                catch (\Throwable) {
                    if($op->action==='transfer'&&!\Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs::beforeDeadline($op,$now)){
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
            $reason=in_array($op->safe_code,BalanceRetries::READ_CODES,true)?(self::readLine($op)??Labels::reason($op->safe_code))
                :($op->safe_code==='write_rate_limited'?'Not sent: our request limit reached':'Not sent');
            // One sentence, so the list's one-clause cell (ListNote::clause) keeps the next try.
            return rtrim($reason,'.').(($next=self::nextTry($op))===null?'':', next try '.StaffTime::at($next)).'.';
        }
        if ($op->state!=='queued' && !($op->state==='held' && in_array($op->safe_code,['processing','usd_balance_required','enom_test_transfer_usd_balance_required'],true))) { return null; }
        $account=$read();$on=self::ordersOn($op,$account,$accounts);
        if ($account && !$on && $op->safe_code === 'processing'
            && AcquisitionResult::window($op) !== null && AcquisitionRetryProof::ordersOffHold($op)) {
            return 'Not sent. '.self::ORDERS_OFF;
        }
        // Orders off held this and they are on now, so that is no longer the reason.
        $ordersBack=$op->state==='held'&&$op->safe_code==='processing'&&$on;
        $owes=RequestOffers::customerOwes($op,$release['invoices']??null);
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
            if (RegistrarFactories::locallyHeld($op,static fn()=>\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account))
                || !\Paymenter\Extensions\Servers\Domains\Registration\Execution\AcquisitionSetup::ready($op)) { return $stopped; }
        } catch (\Throwable $error) {
            // Only a refusal says the hold can't be released. A check that failed says so, and the paid order stays.
            return !$ordersBack||$error instanceof \DomainException&&$error->getPrevious()===null ? $stopped : 'Not sent. '.DomainDecisions::unreadable($error,(int)$op->id,self::CHECK_FAILED);
        }
        if (!$on) { return 'Ready to send. '.self::ORDERS_OFF; }
        return $op->state==='held' ? 'Ready to send.' : null;
    }
    /** A failed registrar read, said as staff notes say a failed read: which read and its saved cause. The next try is its own fact. */
    private static function readLine(Operation $op): ?string
    {
        if($op->safe_code==='registrar_price_missing'){return 'Price read failed: no price returned';}
        $failure=$op->policy['read_failure']??null;
        $read=$op->safe_code==='registrar_read_failed'&&is_array($failure)?match($failure['step']??null){
            'availability'=>'Availability read','price'=>'Price read','balance'=>'Balance read','contact'=>'Contact read',default=>null}:null;
        if($read===null){return null;}
        $cause=RequestRows::failedCause($failure);
        return $read.' failed'.($cause===null?'':': '.lcfirst($cause));
    }
    /** How long reads have kept failing: the streak's tries and its first failure (BalanceRetries::held). Older rows have no start. */
    private static function readRetry(Operation $op): array
    {
        $p=$op->policy??[];$since=$p['read_since']??null;
        if(!in_array($op->safe_code,BalanceRetries::READ_CODES,true)||!is_int($p['read_retries']??null)){return [];}
        try{$since=is_string($since)?(new \DateTimeImmutable($since))->getTimestamp():null;}catch(\Exception){$since=null;}
        return ['read_tries'=>$p['read_retries'],'failing_since'=>$since];
    }
    /** When a timed retry runs next, in the viewer's time zone like every other time here. Nothing once it is due (the next
     * tick takes it), or once a deadline ends it first: OperationClaims::readmitBalance runs no try at or past the transfer
     * auth code deadline, and FundsWaits closes the order at its funds deadline. The hold's own notices speak then. */
    private static function nextTry(Operation $op): ?int
    {
        $retry=AcquisitionResult::continuation($op);$now=app(Clock::class)->now();
        $code=$op->action==='transfer'?\Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs::deadline($op,$now)?->getTimestamp():null;
        return $retry?->lane===AcquisitionLane::BalanceWait&&$retry->dueAt>$now->getTimestamp()
            &&$retry->dueAt<min($code??PHP_INT_MAX,$retry->deadlineAt??PHP_INT_MAX)?$retry->dueAt:null;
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
    /** History records the final result. The head and the invoice already show a payment wait. */
    public static function detailReason(Operation $op, ?string $reason, bool $history): ?string
    {
        if ($reason===null || $history && $op->completed_at && in_array($op->state,RequestStatus::FINISHED,true)) { return null; }
        return match(true){
            $reason===self::PAID_PAUSED=>self::orders(Staff::requireView()->orders), $reason===self::PAID_MOVING['sending']=>'Sending now.',
            $op->state==='waiting' && $op->safe_code===Operations::CODE_WAIT=>'Ask the customer to enter the auth code on the order page.',
            $op->state==='waiting' || $reason===self::PAID_QUEUED || $reason===self::PAID_MOVING['pending']=>null,
            $op->safe_code==='registration_evidence_required'=>'Waiting for the registrar charge.',
            $op->safe_code==='management_provider_refused'=>$op->action==='nameservers'?RequestStatus::NAMESERVERS_REFUSED:'The registrar refused the change, so the customer can try again.',
            $op->safe_code==='management_preparation_failed'=>'Setup failed before sending, so the customer can try again.',
            $op->safe_code==='registration_correction_required'=>null,
            in_array($op->safe_code,WriteHeld::FINAL_REFUSALS,true)=>Labels::reason($op->safe_code,refundAction:true),
            default=>ListNote::clause($reason).'.',
        };
    }
    /** Candidate facts and actions for Review and More. The page resolves the line for this reader. */
    public static function notice(Operation $op, ?array $facts = null): ?array
    {
        $facts ??= self::for($op);
        if ($facts['unreadable']??false) { return ['title'=>$facts['unreadable'],'tone'=>'warning']; }
        if ($op->state==='held' && $op->safe_code==='new_account_review_required') {
            $decision=NewAccountLimits::decision($op->policy);
            $usd=fn(int $minor)=>MoneyDisplay::exact(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::decimal($minor),'USD');
            $total=$usd($decision['total_minor']);
            $cause=$decision['limit_minor']===null?'The new account limit was unavailable when '.$total.' was paid'
                :'The '.$total.' paid total exceeds the '.$usd($decision['limit_minor']).' new account limit';
            $fix=NewAccountLimits::read()===null?'ask an administrator to correct the unreadable account age or limit before confirmation':null;
            return ['title'=>$cause.', so '.($fix??'review payments').'.','tone'=>'warning',
                'fallback'=>$cause.', so '.($fix??'ask billing staff to review payments and confirm the domain or cancel and refund the order').'.',
                'action'=>RequestOffers::relevant('release',$op)?'release':null];
        }
        $savedCheck = $op->policy['status_check'] ?? [];
        if ((($savedCheck['reason'] ?? null) === RegistrarCheck::ADOPTION_REFUSED
                || (($savedCheck['outcome'] ?? null) === 'awaiting_answer' && in_array($op->action, ['register', 'transfer'], true)))
            && (($check = RegistrarCheck::status($op))['reason'] ?? null) === RegistrarCheck::ADOPTION_REFUSED) {
            return ['title' => 'Paymenter could not verify the saved attempt, so check the original order with the registrar.', 'tone' => 'warning'];
        }
        $domain=$op->domain;
        if($op->state==='uncertain'&&CapturedChargeReview::hasProof($op)){
            $approve=CapturedChargeReview::approvable($op);
            $recover=!$approve&&HistoryRecovery::available($op);
            $step=$approve?'approve the confirmed higher charge':($recover?'check the higher charge in Enom’s order history':'recheck the higher charge');
            if (!$approve&&!$recover&&HistoryRecovery::tooOld($op)) {
                return ['tone'=>'warning','title'=>'Spending is paused, so ask Enom to verify the higher renewal charge now that the order is outside its history window.'];
            }
            return ['tone'=>'warning','title'=>'Spending is paused because the registrar charged more than quoted'.($recover?' and Enom’s reply was lost.':'.'),
                'action'=>$approve?'approve_charge':($recover?HistoryRecovery::NAME:RequestOffers::statusAction($op)),
                'fallback'=>'Spending is paused, so ask '.($approve?'billing':'domain').' staff to '.$step.'.'];
        }
        if ($op->action==='transfer' && ($op->state==='rejected' || RegistrarAnswers::eligible($op,app(Clock::class)->now()))
            && ($completed=RegistrarAnswers::completedTransfer($op,PurchaseFinalAnswer::attempt($op)))!==null) {
            return ['title'=>$completed,'tone'=>'warning',...($op->state==='rejected'?[]:['action'=>RequestOffers::statusAction($op),
                'fallback'=>'Enom shows this transfer completed, so ask domain staff to check its status.'])];
        }
        $correction=RegistrarAnswers::correction($op);
        if ($op->action==='transfer' && ($correction || $op->safe_code==='transfer_provider_rejected' && $op->state==='rejected'
            || ($op->policy['reconciliation']['reason']??null)==='transfer_rejection_unreconciled')) {
            $who=PaidUncertainty::registrar($op);
            return ['primary'=>'enom_answer','title'=>'Ask '.$who.' to confirm its reported rejection is final and give the '.($correction?'updated ':'').'charge and refund.','tone'=>'warning','link'=>'registrars',
                'fallback'=>TransferRejections::eligible($op)
                    ? 'Ask staff to resolve the reported rejection with '.$who.' support'.($correction?' using the latest details':'').'.'
                    : 'Without starting another transfer, ask '.$who.' to confirm final rejection, the '.implode(' and ',TransferRejections::references($op->registrar_key))
                        .', and the '.implode(' and ',TransferRejections::AMOUNTS).' in USD, including zeros.'];
        }
        if ($correction) {
            return ['title'=>'Ask the registrar to confirm the result against the latest details.','tone'=>'warning','primary'=>'enom_answer',
                'fallback'=>'Ask staff to record the registrar’s answer again using the latest details.'];
        }
        if(RequestOffers::complimentaryCloseBlocked($op)){return ['title'=>'Confirm the registrar’s refusal before closing this order.','tone'=>'warning'];}
        if ($domain && in_array((int)$op->id,RenewalReplacements::activityIds($domain),true)) {
            return ['title'=>'Check the invoice for a payment received after credit was added.','invoice_fallback'=>'Ask billing staff to check the payment received after credit was added.','tone'=>'warning','link'=>'invoice'];
        }
        if ($domain && $op->safe_code===UnpaidAcquisitionProof::CODE && AcquisitionPaymentReview::count($domain)>0) {
            return ['title'=>($facts['review_payment']??false)?'Record payment review on the domain page for the payment received after cancellation.':'A payment arrived after cancellation, so ask billing staff to record the payment review.','tone'=>'warning','link'=>'domain'];
        }
        if ($op->state==='succeeded' && $op->safe_code==='registration_correction_required') {
            if (self::quietRegistrationDns($op)) { return null; }
            return ['title'=>(($facts['manage']??false)?'Correct':'Ask domain staff to correct').' the remaining '.Labels::corrections($op).' on the domain page.','tone'=>'warning','link'=>'domain'];
        }
        // TransferInputs::expireMissingCode closes a complimentary one by itself: it has nothing to return.
        if (isset($facts['cutoff'])) { return $op->funding_basis==='complimentary'?['title'=>$op->action==='renew'?'It’s too late to send this renewal, so it closes automatically.':'The auth code deadline passed, so the order closes automatically.','tone'=>'warning']
            :['title'=>$facts['cutoff'],'tone'=>'warning','action'=>'refund','fallback'=>$op->action==='renew'?'It’s too late to send this renewal, so ask billing staff to cancel and refund.':'The auth code deadline passed, so ask billing staff to cancel and refund the order.']; }
        if ($op->action==='transfer' && TransferPolling::applies($op)) {
            $r=$op->policy['reconciliation']??[]; $delayed=self::delayedTransfer($op);
            $expected=TransferPolling::expected($op); $alert=($r['staff_alert']??false)&&!$expected;
            if ($delayed || $alert || $expected || ($r['manual_check']??false) || ($r['reason']??null)==='transfer_read_deferred') {
                return ['transfer'=>true,'action'=>$delayed||$alert?(RequestOffers::readLimit($op)?'resume_reads':'recheck'):null,
                    'title'=>$alert&&!$delayed&&($r['reason']??null)!=='transfer_deadline_passed'?\Paymenter\Extensions\Servers\Domains\Presentation\TransferNotice::title($r['reason']??null):null];
            }
        }
        if (isset($facts['outcome']) || isset($facts['auto_renew'])) { return PaidUncertainty::notice($op,$facts); }
        if ($op->state==='queued' && ($ready=self::readyMessage($op))!==null) {
            $ordersLink=!ManagementEvidence::retryable($op)||!RequestReads::account($op)['account']?->processing_enabled;
            $line=$ready===self::RETRY?null:(str_contains($ready,self::ORDERS_OFF)?self::orders($facts['orders']??false):'Ask the site administrator to check the missing registrar account.');
            return ['title'=>$line,'tone'=>'warning',...($ordersLink?['link'=>'registrars','link_label'=>self::ORDERS_SWITCH]:[])];
        }
        if ($op->state==='queued'&&$op->safe_code==='renewal_binding_changed') { return ['title'=>Labels::reason($op->safe_code).'.','tone'=>'info']; }
        if (RenewalRepeatWait::until($op)!==null) { return ['title'=>RenewalRepeatWait::STAFF.'.','tone'=>'info']; }
        if ($op->state==='held'&&$op->safe_code==='management_unconfirmed'&&ManagementEvidence::idle($op)) { return self::unsent($op,$facts['orders']??false,$facts['manage']??false); }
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
            return ['title'=>(($facts['manage']??false)?'Restore':'Ask domain staff to restore').' the original '.$changed.' or review cancellation on the domain page before sending.','tone'=>'warning','link'=>'domain'];
        }
        if (($wait=ContactStepFacts::notice($op))!==null) { return $wait; }
        if ($op->state==='held') {
            $reason=$facts['reason']??null; $nextTry=self::nextTry($op);
            $releasable=RequestOffers::relevant('release',$op);
            $recovery=RequestHoldReasons::for($op);$fix=$recovery['link_label'];
            if (isset($facts['contact_ready'])) {
                return ['tone'=>'warning','action'=>$releasable?'release':null,'title'=>$facts['contact_ready'].'.',
                    'fallback'=>$facts['contact_ready'].', so ask staff to use the updated account details.'];
            }
            $contact=$facts['contact_missing']??$facts['contact_recovery']??null;
            $owes=RequestOffers::customerOwes($op); $account=RequestReads::account($op)['account'];
            // A contact hold has its own recovery, and only the customer can clear what they owe.
            if (($ready=self::readReadyMessage($op, balancePending: $balancePending, balanceReason: $balanceReason))!==null) {
                $reason=$ready;$fix=$account->processing_enabled?($op->safe_code==='registrar_balance_insufficient'?'Go to balance':null):self::ORDERS_SWITCH;
                if(!$account->processing_enabled){$recovery['link']='registrars';}
            }
            if ($legacy=BalanceRetries::legacyHold($op)) { $fix=null; $recovery['link']=null; }
            $approval=$owes===null&&ComplimentaryCosts::awaitingApproval($op);
            $final=($facts['contact_refund']??false)||in_array($op->safe_code,[...WriteHeld::FINAL_REFUSALS,ResultReason::RestorationRefused->value],true);
            $notice=['tone'=>'warning','action'=>$final&&RequestOffers::relevant('refund',$op)?'refund':($releasable?'release':null),
                'link'=>$approval?'domain':$recovery['link'],'link_label'=>$fix,'next_try'=>$nextTry];
            if (($message=self::heldCause($op))!==null&&$contact===null&&$owes===null&&$recovery['blocked']===null) {
                $kind=RequestOffers::KIND[$op->action]??'order';
                $manual=$op->funding_basis==='complimentary'?'domain staff to retry the '.$kind:'billing staff to retry the '.$kind.' or cancel and refund the order';
                return $notice+['title'=>$message,'fallback'=>rtrim($message,'.').', so ask '.$manual.'.'];
            }
            if ($final) {
                $cause=$contact??Labels::reason($op->safe_code, refundAction:true);
                return $notice+['title'=>$cause,'fallback'=>rtrim($cause,'.').', so ask '.($op->funding_basis==='complimentary'?'domain staff to cancel':'billing staff to cancel and refund').' the order.'];
            }
            if ($approval) { return $notice+['title'=>$facts['approval']??'Ask domain staff with spending approval to review the price increase.']; }
            if ($fix===self::ORDERS_SWITCH) { return $notice+(ContactStepFacts::ordersPaused($op)??['title'=>self::orders($facts['orders']??false)]); }
            if ($contact!==null) { return $notice+['title'=>$contact]; }
            if ($owes!==null) { return $notice+['title'=>$owes==='payment'?'Ask the customer to pay the invoice before the hold can be released.':'Ask the customer to enter the auth code on the order page.']; }
            if ($legacy) { return $notice+['title'=>rtrim($reason,'.').'.','fallback'=>$balancePending?null:'Ask domain staff to review the hold because the reason was not saved.']; }
            if ($balancePending) { return $notice+self::readRetry($op)+['title'=>$op->safe_code==='registrar_balance_insufficient'?BalanceRetries::MESSAGE
                :(self::readLine($op)??ListNote::clause(Labels::reason($op->safe_code))).'.']; }
            // A release check that failed is the whole answer: there is nothing in the order to review.
            if (in_array($failed=substr((string)$reason,strlen('Not sent. ')),[DomainDecisions::UNREADABLE,self::CHECK_FAILED],true)) { return $notice+['title'=>$failed]; }
            if ($reason===self::RETRY && $op->safe_code==='processing') { return $notice+['title'=>'Orders are back on for this account.',
                'fallback'=>'Orders are back on, so ask domain staff to release the hold.']; }
            return $notice+RequestHoldReasons::notice($recovery,$reason,!($facts['release']??false)&&$recovery['blocked']===null);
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
            'needs_action' => null,
            'completed' => 'Transfer reported complete.',
            'rejected' => 'Transfer reported rejected.',
            'unknown', 'unavailable', 'incomplete' => $last!==null&&$schedule['stop_reason']==='transfer_status_unavailable'
                ? null : 'Transfer status could not be confirmed.',
            default => null,
        };
        $reason = match ($schedule['stop_reason']) {
            null => null,
            'transfer_followup_expired', 'transfer_followup_window_complete', 'transfer_followup_unproven' => Labels::reason($schedule['stop_reason']).'.',
            'transfer_status_unavailable' => 'Transfer status unconfirmed.',
            'transfer_needs_action' => 'The old registrar needs an update.',
            'transfer_authority_changed' => 'The saved transfer details changed.',
            default => 'Registrar didn’t confirm further checks.',
        };
        return ['last_at'=>is_int($last)?$last:null, 'last_result'=>$result, 'next_at'=>$schedule['next_read_at'],
            'next_reason'=>$reason, 'due'=>$schedule['next_read_at'] !== null && $schedule['next_read_at'] <= $now,
            'manual_queued'=>($r['manual_check'] ?? false) === true,
            'checking'=>TransferPolling::reading($op, $now), 'customer_action'=>(isset($r['last_transfer_read'])?$schedule['last_result']:($r['transfer_status']??null))==='needs_action'?self::transferFix($r):null];
    }
    private static function transferFix(array $read): string
    { return ($read['transfer_privacy_blocked']??false)===true ? rtrim(self::OLD_REGISTRAR_FIX,'.').' and turn off WHOIS privacy there.' : self::OLD_REGISTRAR_FIX; }
    /** The invoice's own state in a word: Refunded only once everything paid on it went back. This request's own return
     * has its own Refund row, so refunding one domain of a shared invoice leaves the invoice Paid. */
    private static function invoiceState(Operation $op, ?\App\Models\Invoice $invoice, ?array $reversals, ?array $money): ?string
    {
        if($invoice?->status==='paid'&&$money!==null){
            try{
                $paid=array_sum(array_column($money['receipts'],'gross'));
                $original=ReceiptReturns::firstOnly($op,$money);
                // What actually went back: a share released after a lost dispute no longer counts as refunded.
                $sent=$op->returnTo()==='original_payment'?ReturnOutcome::of($op,$original)->completed():null;
                if((ReceiptReturns::status($op,$original)[0]??null)==='refunded'&&$sent!==null&&$sent>0&&$sent>=$paid){return 'Refunded';}
                $minor=0;foreach($reversals??[] as $row){
                if(($row['kind']??null)==='refund'&&($row['status']??null)==='refunded'&&is_int($row['actual_minor']??null)&&$row['actual_minor']>0){$minor+=$row['actual_minor'];}
            }if($minor>0&&$minor>=$paid){return 'Refunded';}}catch(\Throwable){}
        }
        return match($invoice?->status){'paid'=>'Paid','pending'=>'Unpaid','cancelled'=>'Cancelled',default=>null};
    }
    /** Why staff see less returned than this request paid, from the money still held on its invoice. $none: nothing was
     * returned yet. Null when nothing limits the return or the invoice money cannot be read; other rows cover a read failure. */
    public static function refundLimit(Operation $op, bool $none, ?array $money=null): ?string
    {
        if(!$op->invoice_id||$op->funding_basis!=='paid_invoice'){return null;}
        try{
            $money??=\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$op->invoice_id);
            if(!$none){
                // What actually went back: a share released after a lost dispute is not part of the return, and money
                // returned later, such as account credit after a won dispute, is.
                // A closed return can be kept only as a late credit, with no refund record, so every retained return counts.
                $outcome=ReturnOutcome::of($op,$money);if($outcome->pending()>0){return null;}
                $minor=$outcome->returned();
                return $minor>0&&$minor<ReceiptReturns::lineDebt($op,$money)?'Only '.MoneyDisplay::charge($minor).' was returned for this charge.':null;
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
        try{$open=$owner?\Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds::open($owner):[];}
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
                    :\Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds::released($owner,'stripe:dispute:'.$id);
            }
            if ($held!==null) { $hold=$hold===null||$hold['state']==='released'?$held:$hold; }
            $line=match ([$r['kind']??null,$r['status']??null]) {
                ['dispute','lost']=>$amount.' lost to a dispute',
                ['dispute','open'],['dispute','inquiry']=>$amount.' under dispute. Submit evidence in Stripe before the deadline',
                ['refund','refunded']=>$amount.' refunded to the original payment method',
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
        foreach (ReceiptReturns::returns($op,$money) as $p) { if ($p['to']==='account_credit') { $minor+=\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($p['amount']); } }
        $value=$minor>0?'Added to account credit: '.MoneyDisplay::charge($minor):'Added to account credit';
        $why=$op->returnTo()==='account_credit'&&!\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::creditOnly($op)?'Original payment couldn’t be refunded.':null;
        return [$value,$why];
    }
    /** What the saved request lacks, now that the account has it. */
    private static function contactReady(Operation $op): string
    {
        try { \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::validate($op->registrar_key,$op->payload['contacts']??null); }
        catch (\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation $error) {
            $roles=$error->roles(); $names=['registrant'=>'owner','admin'=>'admin','tech'=>'tech','auxbilling'=>'billing'];
            $who=count($roles)===count(\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::ROLES) ? 'all four contacts' : 'the '.implode(', ',array_map(fn($role)=>$names[$role]??$role,$roles)).' contact'.(count($roles)>1?'s':'');
            return 'The customer’s account now has the missing '.implode(', ',str_replace('phone','phone number',$error->labels())).($roles?' for '.$who:'');
        }
        return 'The customer’s contact details are ready';
    }
    private static function unsent(Operation $op,bool $orders,bool $manage): array
    {
        $again=ManagementEvidence::recoverable($op); $account=RequestReads::account($op)['account']; $lead=$again?'Nothing was sent':'Retries ended without sending the change';
        $delegateOrders=$account&&!$account->processing_enabled&&!$orders; $paused=$account?->processing_enabled?AccountChecklist::managementPause($account):null;
        if ($paused==='off') { return ['title'=>$lead.'. This account has ‘'.\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::SWITCHES['dns'].'’ turned off.','tone'=>'warning','link'=>'registrars']; }
        $pause=match(true){$account===null=>['no registrar account matches','ask your site admin to check the account and domain'],
            !$account->processing_enabled||$paused==='requests'=>['Orders are off',$delegateOrders?'ask domain staff to turn them on in Registrars':'turn them on in Registrars'],$paused!==null=>AccountChecklist::SITE_PAUSES[$paused],default=>null};
        if (!$pause) { return $again?['tone'=>'info']:['title'=>$lead.', so '.($manage?'make':'ask domain staff to make').' it again on the domain page if needed.','tone'=>'warning','link'=>'domain']; }
        return ['title'=>$lead.' because '.$pause[0].', so '.$pause[1].($again?'.':' and '.($manage||$delegateOrders?'redo':'ask domain staff to redo').' the change on the domain page if needed.'),
            'tone'=>'warning','link'=>$account?'registrars':null];
    }
}
