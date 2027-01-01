<?php
// Adapted from Enom 444f31c staff activity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{ListNote, RequestRows};
use Paymenter\Extensions\Servers\Domains\Operations\{ExecutionRecord, Work\BalanceRetries, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\RegistrarReply, SendFailure};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{ContactProfileHold, ContactRecovery, ContactStepRetries, RegistrationDns};
use Paymenter\Extensions\Servers\Domains\Staff\{Access\StaffGrants, Holdings\DomainDecisions};
use Paymenter\Extensions\Servers\Domains\Staff\Release\{HeldRelease,ReleaseDecision};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\{Native\InvoiceFunding, Returns\RefundCandidates};
use Paymenter\Extensions\Servers\Domains\{Staff\Access\Staff, Holding\Identity\HoldingIdentitySource, Holding\Identity\HoldingNativeIdentity, Money\MoneyDisplay, Presentation\RequestStatus, Presentation\State, Registrars\Dispatch\RegistrarFactories};
use Paymenter\Extensions\Servers\Domains\Data\ResultReason;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, AcquisitionLane, AcquisitionResult, AcquisitionRetryProof, Operations};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{RegistrarCheck, SavedReconciliation};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt, RenewalDecision, RenewalRetries};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementEvidence, ManagementProgress};
/** Request page facts. RequestMoney adds the money rows and RequestNotice picks the one notice. A null fact value is
 * Missing and its "_sub" key names the cause. A page that lists several requests passes each renewal's facts from one RenewalAttempt::loaded() read. */
final class RequestFacts
{
    public const RETRY='The unsent request is waiting for a retry.';
    public const ORDERS_OFF='Registrar requests are off.';
    public const NOT_SENT='Not sent. '.self::ORDERS_OFF;
    public const CHECK_FAILED='Couldn’t check whether the hold can be released. Try again later.';
    public static function orders(bool $allowed): string
    { return $allowed?'Turn Registrar requests back on.':'Ask staff who manage this registrar account to turn Registrar requests back on.'; }
    /** The step after a queued request's reason while Orders are off. A reason that already says so needs only the step. */
    public static function ordersStep(string $reason): string
    { return str_contains($reason,self::ORDERS_OFF)?' Turn them on in Registrars.':' Turn Registrar requests on in Registrars.'; }
    public const ORDERS_SWITCH='Registrar requests';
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
            'release'=>$grants->releases($op)];
        try {
            ['facts'=>$contact,'blockedCode'=>$blockedCode]=self::contactHold($op); $out=[...$out,...$contact];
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
            $paid=$op->invoice_id||in_array($op->action,self::PAID_ACTIONS,true);
            $read=$paid?RequestMoney::invoice($op,$out):[[],null];
            if (self::pastCutoff($op,$blockedCode)) { $out['cutoff']='Auth code deadline passed.'; }
            elseif ($op->state==='held' && $r && $op->safe_code!==ResultReason::RestorationRefused->value && ($r->unsealed()||$r->sealedRefusal()) && RenewalRetries::refusedTooLate($op,app(Clock::class)->now())) { $out['cutoff']='Too late to send this renewal.'; }
            $admissionHold=$op->state==='held'&&RenewalCycles::registrarVirgin($op)&&ReleaseDecision::renewalAdmission((string)$op->action,$op->safe_code);
            if ($op->action==='renew' && ($admissionHold || !$r->untouched())
                && (($p['renewal_execution']['reason']??null)==='provider_auto_renew_unconfirmed'
                    || $op->safe_code==='provider_auto_renew_unconfirmed')) {
                // The hold means no reply proved auto-renew off, not that it is on. Every notice names it in these words.
                $out['auto_renew']='auto-renew is off at '.PaidUncertainty::registrar($op);
            }
            RequestMoney::refund($op,$out,$p,$paid,$grants->costs,...$read);
            if ($op->action==='transfer' && $op->state==='rejected'
                && ($op->safe_code==='transfer_provider_rejected' || SavedReconciliation::transferStatus($op)==='rejected')) {
                $out['registrar_refund']='If '.($who=PaidUncertainty::registrar($op)).' charged for this transfer, ask '.$who.' support for a refund.';
            }
            // Completed, Failed and Cancelled requests are final, so a lost send response no longer leaves the result unconfirmed.
            $unsent=$op->state==='held'&&($r?->sealedRefusal()||in_array($op->safe_code,['acquisition_definitely_unsent','renewal_definitely_unsent',...ResultReason::REFUSED_HOLDS],true));
            $unknown=!$unsent&&!in_array($op->state,RequestStatus::FINISHED,true) && ($op->state==='uncertain' || ($r ? $r->replyRecord()===ExecutionRecord::RecordedNull || $r->sealed()
                : ($purchase ? $acquisition?->sealed() && $acquisition->hasOriginalClaim()
                    : $op->managementAttempt()?->sealed())));
            $out['outcome']=$unknown ? PaidUncertainty::title($op) : null;
            if ($grants->costs) { RequestMoney::cost($op,$out,$r,$p,$paid,$untouched,$purchase,$unknown); }
            if ($grants->metadata && $op->action==='transfer') {
                $payload=$op->payload??[];
                $out['auth_code']=is_string($payload['epp']??null)&&$payload['epp']!=='' ? 'Saved' : null;
                $out['auth_code_sub']=$out['auth_code'] ? null : 'Customer has not entered it';
            }
        } catch (\Throwable $error) { $out['unreadable']=DomainDecisions::unreadable($error,(int)$op->id); }
        return $out;
    }
    /** A contact hold's state: ready with the updated details, details still missing, or its recovery step. */
    private static function contactHold(Operation $op): array
    {
        $out=[]; $blockedCode=false;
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
        return ['facts'=>$out,'blockedCode'=>$blockedCode];
    }
    /** Nothing retries while Orders are off, so that is the one line to show, on every page. A send in doubt still comes first. */
    public static function heldByOrders(?string $reason, Operation $op, ?Account $account, ?array $accounts=null): bool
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
            if (TransferChecks::delayedTransfer($op)) { return 'Transfer not finished.'; }
            if(TransferChecks::automaticTransfer($op)){return TransferChecks::AUTO_TRANSFER;}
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
    public const STATUSES = [...RequestStatus::SET, 'on_hold'=>RequestStatus::SET['under_review'], 'delayed'=>['Delayed','warning'], 'queued'=>['Queued','info']];
    /** A transfer reads as held only when staff held it; a transfer waiting on its old registrar keeps its own word. */
    public const HELD_TRANSFER_CODE = 'staff_review_required';
    public static function heldAcquisition(Operation $op, bool $ordersOff=false): bool
    {
        // Orders off hold only work nobody has picked up; a worker's claim keeps its own word.
        return RequestStatus::readsAs($op->state,$op->safe_code,$ordersOff&&Operations::unclaimed($op))==='held'
            && ($op->action==='register' || ($op->action==='transfer' && $op->state==='held' && $op->safe_code===self::HELD_TRANSFER_CODE));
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
        if (TransferChecks::delayedTransfer($op)) { return ['label'=>'Delayed','tone'=>'warning','reason'=>'Transfer not finished.']; }
        if(TransferChecks::automaticTransfer($op)){return ['label'=>'In progress','tone'=>'info','reason'=>TransferChecks::AUTO_TRANSFER];}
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
        if (BalanceRetries::waitingForDailyLimit($op)) {
            [$status['label'],$status['tone']]=self::STATUSES['queued'];
            return $status;
        }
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
        try { if (ContactStepFacts::scheduled($op)?->lane===AcquisitionLane::ContactWait) { return State::Checking; } }
        catch (\Illuminate\Contracts\Encryption\DecryptException | \DomainException) { return null; } // No check is proved, so the request keeps its own word.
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
    public const PAID_PAUSED='Paid. '.self::NOT_SENT;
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

    public static function readReadyMessage(Operation $op, ?array $accounts=null, ?array $release=null, ?bool $balancePending=null, ?string $balanceReason=null): ?string
    {
        if ($release!==null && $op->state==='held') { return 'Not sent.'; }
        $read=fn():?Account=>$release!==null&&array_key_exists($key=OperationQueries::accountKey($op->server_id,$op->registrar_key,$op->account_fingerprint),$release['accounts'])
            ?$release['accounts'][$key]:RequestReads::account($op)['account'];
        if (ManagementEvidence::recoverable($op)) {
            return match(true){($found=$read())===null=>'Not sent. No matching registrar account.',!self::ordersOn($op,$found,$accounts)=>self::NOT_SENT,default=>self::RETRY};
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
            if (ContactStepRetries::waitsForOrders($op,$on)) { return self::NOT_SENT; }
            if ($on&&$op->safe_code==='processing'&&ContactStepRetries::candidate($op)) { return self::RETRY; }
        }
        if ($balancePending ?? BalanceRetries::pending($op)) {
            $reason=$balancePending === null ? AcquisitionRetryProof::balanceAdmissionReason($op) : $balanceReason;
            if(self::heldByOrders($reason,$op,$read(),$accounts)){return self::NOT_SENT;}
            if($reason){return rtrim(Labels::reason($reason,$op->funding_basis==='complimentary'),'.').'.';}
            if(BalanceRetries::acceptanceHold($op)){return Labels::ACCEPTANCE_RECHECK.'.';}
            if($op->safe_code==='registrar_balance_insufficient'){return BalanceRetries::MESSAGE;}
            $reason=in_array($op->safe_code,[...BalanceRetries::READ_CODES,...BalanceRetries::DAILY_LIMITS],true)?(self::readLine($op)??Labels::reason($op->safe_code,$op->funding_basis==='complimentary'))
                :($op->safe_code==='write_rate_limited'?'Not sent: our request limit reached':'Not sent');
            // One sentence, so the list's one-clause cell (ListNote::clause) keeps the next try.
            return rtrim($reason,'.').(($next=self::nextTry($op))===null?'':', next try '.StaffTime::at($next)).'.';
        }
        if ($op->state!=='queued' && !($op->state==='held' && in_array($op->safe_code,['processing','usd_balance_required','enom_test_transfer_usd_balance_required'],true))) { return null; }
        $account=$read();$on=self::ordersOn($op,$account,$accounts);
        if ($account && !$on && $op->safe_code === 'processing'
            && AcquisitionResult::window($op) !== null && AcquisitionRetryProof::ordersOffHold($op)) {
            return self::NOT_SENT;
        }
        // Orders off held this and they are on now, so that is no longer the reason.
        $ordersBack=$op->state==='held'&&$op->safe_code==='processing'&&$on;
        // Lists pass their Orders snapshot and preload each invoice's status. A page reads it now.
        $owes=RequestOffers::customerOwes($op,$release['invoices']??($accounts!==null&&$op->relationLoaded('invoice')?[(int)$op->invoice_id=>$op->invoice?->status]:null));
        if (!$account || $owes!==null) { return $ordersBack?($owes==='payment'?'Not sent. Customer has not paid the invoice.':'Not sent. Customer has not added the auth code.'):null; }
        if ($ordersBack && AcquisitionRetryProof::ordersOffReturns($op,static fn():array=>HeldRelease::readFacts($op))) { return self::RETRY; }
        // Orders off stops all queued work (RuntimeWork), for any request and whether or not it could send once they are on.
        $stopped=$op->state==='queued'&&!$on?self::NOT_SENT:($ordersBack?'Not sent. This hold can’t be released. Cancel and refund it.':null);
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
    public static function readLine(Operation $op): ?string
    {
        if($op->safe_code==='registrar_price_missing'){return 'Price read failed: no price returned';}
        $failure=$op->policy['read_failure']??null;
        $read=$op->safe_code==='registrar_read_failed'&&is_array($failure)?match($failure['step']??null){
            'availability'=>'Availability read','price'=>'Price read','balance'=>'Balance read','contact'=>'Contact read',default=>null}:null;
        if($read===null){return null;}
        $cause=RequestRows::failedCause($failure);
        return $read.' failed'.($cause===null?'':': '.lcfirst($cause));
    }
    /** When a timed retry runs next, in the viewer's time zone like every other time here. Nothing once it is due (the next
     * tick takes it), or once a deadline ends it first: OperationClaims::readmitBalance runs no try at or past the transfer
     * auth code deadline, and FundsWaits closes the order at its funds deadline. The hold's own notices speak then. */
    public static function nextTry(Operation $op): ?int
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
            return SavedReconciliation::alertCleared($op) && SavedReconciliation::reason($op)==='correction_required'
                && RegistrationDns::corrections($op,SavedReconciliation::observedCorrections($op))===['nameservers'] && $op->domain!==null;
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
            $op->safe_code==='management_provider_refused'=>Labels::refused($op->action),
            $op->safe_code==='management_preparation_failed'=>'Setup failed before sending, so the customer can try again.',
            $op->safe_code==='registration_correction_required'=>null,
            in_array($op->safe_code,WriteHeld::FINAL_REFUSALS,true)=>Labels::reason($op->safe_code,refundAction:true),
            default=>ListNote::clause($reason).'.',
        };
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
}
