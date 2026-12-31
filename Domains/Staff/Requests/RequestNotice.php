<?php
// Adapted from Enom 444f31c staff activity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Admin\{Actions\AcquisitionPaymentReview, Actions\HistoryRecovery, Support\ListNote};
use Paymenter\Extensions\Servers\Domains\{Data\ResultReason, Management\Changes\ManagementEvidence, Models\Operation, Money\Complimentary\ComplimentaryCosts, Money\MoneyDisplay, Presentation\RequestStatus};
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns;
use Paymenter\Extensions\Servers\Domains\Operations\{Authority\AcquisitionRetryProof, Authority\PurchaseFinalAnswer, Work\BalanceRetries, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{CapturedChargeReview, RegistrarAnswers, RegistrarCheck, SavedCheck, SavedReconciliation};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{NewAccountLimits, UnpaidAcquisitionProof};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalRepeatWait, RenewalReplacements};
use Paymenter\Extensions\Servers\Domains\Staff\{Holdings\DomainDecisions, Settings\AccountChecklist};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\{TransferPolling, TransferRejections};
/** The one notice on a request page: what holds the request and who can clear it. */
final class RequestNotice
{
    /** Candidate facts and actions for Review and More. The page resolves the line for this reader. */
    public static function for(Operation $op, ?array $facts = null): ?array
    {
        $facts ??= RequestFacts::for($op);
        if ($facts['unreadable']??false) { return ['title'=>$facts['unreadable'],'tone'=>'warning']; }
        if (($found=self::newAccountReview($op))!==null) { return $found; }
        if ((SavedCheck::adoptionRefused($op)
                || (SavedCheck::outcome($op) === 'awaiting_answer' && in_array($op->action, ['register', 'transfer'], true)))
            && (($check = RegistrarCheck::status($op))['reason'] ?? null) === RegistrarCheck::ADOPTION_REFUSED) {
            return ['title' => 'Paymenter could not verify the saved attempt, so check the original order with the registrar.', 'tone' => 'warning'];
        }
        $domain=$op->domain;
        if (($found=self::higherCharge($op))!==null) { return $found; }
        if (($found=self::registrarAnswer($op))!==null) { return $found; }
        if (RequestOffers::firstTransferRefund($op)) {
            return ['title'=>ReceiptReturns::REVIEW[0],'tone'=>'warning','action'=>'credit',
                'fallback'=>'Ask billing staff to review the refund for this rejected transfer.'];
        }
        if(RequestOffers::complimentaryCloseBlocked($op)){return ['title'=>'Confirm the registrar’s refusal before closing this order.','tone'=>'warning'];}
        if ($domain && in_array((int)$op->id,RenewalReplacements::activityIds($domain),true)) {
            return ['title'=>'Check the invoice for a payment received after credit was added.','invoice_fallback'=>'Ask billing staff to check the payment received after credit was added.','tone'=>'warning','link'=>'invoice'];
        }
        if ($domain && $op->safe_code===UnpaidAcquisitionProof::CODE && AcquisitionPaymentReview::count($domain)>0) {
            return ['title'=>($facts['review_payment']??false)?'Record payment review on the domain page for the payment received after cancellation.':'A payment arrived after cancellation, so ask billing staff to record the payment review.','tone'=>'warning','link'=>'domain'];
        }
        if ($op->state==='succeeded' && $op->safe_code==='registration_correction_required') {
            if (RequestFacts::quietRegistrationDns($op)) { return null; }
            return ['title'=>(($facts['manage']??false)?'Correct':'Ask domain staff to correct').' the remaining '.Labels::corrections($op).' on the domain page.','tone'=>'warning','link'=>'domain'];
        }
        // TransferInputs::expireMissingCode closes a complimentary one by itself: it has nothing to return.
        if (isset($facts['cutoff'])) { return $op->funding_basis==='complimentary'?['title'=>$op->action==='renew'?'It’s too late to send this renewal, so it closes automatically.':'The auth code deadline passed, so the order closes automatically.','tone'=>'warning']
            :['title'=>$facts['cutoff'],'tone'=>'warning','action'=>'refund','fallback'=>$op->action==='renew'?'It’s too late to send this renewal, so ask billing staff to cancel and refund.':'The auth code deadline passed, so ask billing staff to cancel and refund the order.']; }
        if (($found=self::transferPolling($op))!==null) { return $found; }
        if (isset($facts['outcome']) || isset($facts['auto_renew'])) { return PaidUncertainty::notice($op,$facts); }
        if ($op->state==='queued' && ($ready=RequestFacts::readyMessage($op))!==null) {
            $ordersLink=!ManagementEvidence::retryable($op)||!RequestReads::account($op)['account']?->processing_enabled;
            $line=$ready===RequestFacts::RETRY?null:(str_contains($ready,RequestFacts::ORDERS_OFF)?RequestFacts::orders($facts['orders']??false):'Ask the site administrator to check the missing registrar account.');
            return ['title'=>$line,'tone'=>'warning',...($ordersLink?['link'=>'registrars','link_label'=>RequestFacts::ORDERS_SWITCH]:[])];
        }
        if ($op->state==='queued'&&$op->safe_code==='renewal_binding_changed') { return ['title'=>Labels::reason($op->safe_code).'.','tone'=>'info']; }
        if (RenewalRepeatWait::until($op)!==null) { return ['title'=>RenewalRepeatWait::STAFF.'.','tone'=>'info']; }
        if ($op->state==='held'&&$op->safe_code==='management_unconfirmed'&&ManagementEvidence::idle($op)) { return self::unsent($op,$facts['orders']??false,$facts['manage']??false); }
        $balancePending=BalanceRetries::pending($op);
        $balanceReason=$balancePending ? AcquisitionRetryProof::balanceAdmissionReason($op) : null;
        $review=$balancePending ? $balanceReason : (in_array($op->safe_code,BalanceRetries::REVIEW_CODES,true)?$op->safe_code:null);
        if($balancePending&&RequestFacts::heldByOrders($review,$op,RequestReads::account($op)['account'])){$review=null;}
        if($op->state==='held'&&$review!==null){
            if ($review==='pre_send_interrupted') { return ['title'=>RequestStatus::UNCONFIRMED.'.','tone'=>'warning','action'=>'recheck',
                'fallback'=>'Ask staff to check status before retrying or cancelling this unconfirmed request.']; }
            if ($review==='balance_retry_funding_changed') { return ['title'=>'Review the changed payment before sending this order.','tone'=>'warning','link'=>'invoice','action'=>'refund',
                'fallback'=>'Ask billing staff to review the changed payment and decide whether to cancel and refund.']; }
            $changed=$review==='balance_retry_setup_changed'?'saved domain details':'order or registrar account';
            return ['title'=>(($facts['manage']??false)?'Restore':'Ask domain staff to restore').' the original '.$changed.' or review cancellation on the domain page before sending.','tone'=>'warning','link'=>'domain'];
        }
        if (($wait=ContactStepFacts::notice($op))!==null) { return $wait; }
        if ($op->state==='held') { return self::heldNotice($op,$facts,$balancePending,$balanceReason); }
        return null;
    }
    /** A request held by the new account limit: the paid total, the limit, and who reviews it. */
    private static function newAccountReview(Operation $op): ?array
    {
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
        return null;
    }
    /** A charge higher than quoted: approve it, check the order history, or recheck. */
    private static function higherCharge(Operation $op): ?array
    {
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
        return null;
    }
    /** A transfer the registrar shows completed or rejected, or an answer to confirm against the latest details. */
    private static function registrarAnswer(Operation $op): ?array
    {
        if (RegistrarAnswers::unprovedTransfer($op)) {
            $who=PaidUncertainty::registrar($op);
            return ['title'=>'We couldn’t match this transfer to an '.$who.' order.','tone'=>'warning','primary'=>'enom_answer','beside'=>true,'action'=>RequestOffers::statusAction($op),
                'fallback'=>'No matching '.$who.' order found. Ask domain staff to check status or record the order number.'];
        }
        if ($op->action==='transfer' && $op->state==='rejected' && ($completed=RegistrarAnswers::completedTransfer($op,PurchaseFinalAnswer::attempt($op)))!==null) {
            return ['title'=>$completed,'tone'=>'warning'];
        }
        $correction=RegistrarAnswers::correction($op);
        if ($op->action==='transfer' && ($correction || $op->safe_code==='transfer_provider_rejected' && $op->state==='rejected'
            || SavedReconciliation::reason($op)==='transfer_rejection_unreconciled')) {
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
        return null;
    }
    /** A transfer still being read: delayed, flagged for staff, or expected soon. */
    private static function transferPolling(Operation $op): ?array
    {
        if ($op->action==='transfer' && TransferPolling::applies($op)) {
            $delayed=TransferChecks::delayedTransfer($op);
            $expected=TransferPolling::expected($op); $alert=SavedReconciliation::alertsStaff($op)&&!$expected;
            if ($delayed || $alert || $expected || SavedReconciliation::manualCheck($op) || SavedReconciliation::reason($op)==='transfer_read_deferred') {
                return ['transfer'=>true,'action'=>$delayed||$alert?(RequestOffers::readLimit($op)?'resume_reads':'recheck'):null,
                    'title'=>$alert&&!$delayed&&SavedReconciliation::reason($op)!=='transfer_deadline_passed'?\Paymenter\Extensions\Servers\Domains\Presentation\TransferNotice::title(SavedReconciliation::reason($op)):null];
            }
        }
        return null;
    }
    /** A held request's notice: what holds it and who can clear it. */
    private static function heldNotice(Operation $op, array $facts, bool $balancePending, ?string $balanceReason): array
    {
        $reason=$facts['reason']??null; $nextTry=RequestFacts::nextTry($op);
        $releasable=RequestOffers::relevant('release',$op);
        $recovery=RequestHoldReasons::for($op);$fix=$recovery['link_label'];
        if (isset($facts['contact_ready'])) {
            return ['tone'=>'warning','action'=>$releasable?'release':null,'title'=>$facts['contact_ready'].'.',
                'fallback'=>$facts['contact_ready'].', so ask staff to use the updated account details.'];
        }
        $contact=$facts['contact_missing']??$facts['contact_recovery']??null;
        $owes=RequestOffers::customerOwes($op); $account=RequestReads::account($op)['account'];
        // A contact hold has its own recovery, and only the customer can clear what they owe.
        if (($ready=RequestFacts::readReadyMessage($op, balancePending: $balancePending, balanceReason: $balanceReason))!==null) {
            $reason=$ready;$fix=$account->processing_enabled?($op->safe_code==='registrar_balance_insufficient'?'Go to balance':null):RequestFacts::ORDERS_SWITCH;
            if(!$account->processing_enabled){$recovery['link']='registrars';}
        }
        if ($acceptance=$balancePending&&BalanceRetries::acceptanceHold($op)) { $fix=null; $recovery['link']=null; }
        $approval=$owes===null&&ComplimentaryCosts::awaitingApproval($op);
        $final=($facts['contact_refund']??false)||in_array($op->safe_code,[...WriteHeld::FINAL_REFUSALS,ResultReason::RestorationRefused->value],true);
        $notice=['tone'=>'warning','action'=>$final&&RequestOffers::relevant('refund',$op)?'refund':($releasable?'release':null),
            'link'=>$approval?'domain':$recovery['link'],'link_label'=>$fix,'next_try'=>$nextTry];
        if (($message=RequestFacts::heldCause($op))!==null&&$contact===null&&$owes===null&&$recovery['blocked']===null) {
            $kind=RequestOffers::KIND[$op->action]??'order';
            $manual=$op->funding_basis==='complimentary'?'domain staff to retry the '.$kind:'billing staff to retry the '.$kind.' or cancel and refund the order';
            return $notice+['title'=>$message,'fallback'=>rtrim($message,'.').', so ask '.$manual.'.'];
        }
        if ($final) {
            $cause=$contact??Labels::reason($op->safe_code, refundAction:true);
            return $notice+['title'=>$cause,'fallback'=>rtrim($cause,'.').', so ask '.($op->funding_basis==='complimentary'?'domain staff to cancel':'billing staff to cancel and refund').' the order.'];
        }
        if ($approval) { return $notice+['title'=>$facts['approval']??'Ask domain staff with spending approval to review the price increase.']; }
        if ($fix===RequestFacts::ORDERS_SWITCH) { return $notice+(ContactStepFacts::ordersPaused($op)??['title'=>RequestFacts::orders($facts['orders']??false)]); }
        if ($contact!==null) { return $notice+['title'=>$contact]; }
        if ($owes!==null) { return $notice+['title'=>$owes==='payment'?'Ask the customer to pay the invoice before the hold can be released.':'Ask the customer to enter the auth code on the order page.']; }
        if ($acceptance) { return $notice+['title'=>rtrim($reason,'.').'.','fallback'=>null]; }
        if ($balancePending) { return $notice+self::readRetry($op)+['title'=>$op->safe_code==='registrar_balance_insufficient'?BalanceRetries::MESSAGE
            :(RequestFacts::readLine($op)??ListNote::clause(Labels::reason($op->safe_code,$op->funding_basis==='complimentary'))).'.']; }
        // A release check that failed is the whole answer: there is nothing in the order to review.
        if (in_array($failed=substr((string)$reason,strlen('Not sent. ')),[DomainDecisions::UNREADABLE,RequestFacts::CHECK_FAILED],true)) { return $notice+['title'=>$failed]; }
        if ($reason===RequestFacts::RETRY && $op->safe_code==='processing') { return $notice+['title'=>'Registrar requests are back on.',
            'fallback'=>'Registrar requests are back on, so ask domain staff to release the hold.']; }
        return $notice+RequestHoldReasons::notice($recovery,$reason,!($facts['release']??false)&&$recovery['blocked']===null);
    }
    /** How long reads have kept failing: the streak's tries and its first failure (BalanceRetries::held). */
    private static function readRetry(Operation $op): array
    {
        $p=$op->policy??[];
        if(!in_array($op->safe_code,BalanceRetries::READ_CODES,true)||!isset($p['read_retries'],$p['read_since'])){return [];}
        return ['read_tries'=>$p['read_retries'],'failing_since'=>(new \DateTimeImmutable($p['read_since']))->getTimestamp()];
    }
    private static function unsent(Operation $op,bool $orders,bool $manage): array
    {
        $again=ManagementEvidence::recoverable($op); $account=RequestReads::account($op)['account']; $lead=$again?'Nothing was sent':'Retries ended without sending the change';
        $delegateOrders=$account&&!$account->processing_enabled&&!$orders; $paused=$account?->processing_enabled?AccountChecklist::managementPause($account):null;
        $pause=match(true){$account===null=>['no registrar account matches','ask your site admin to check the account and domain'],
            !$account->processing_enabled=>['Registrar requests are off',$delegateOrders?'ask domain staff to turn them on in Registrars':'turn them on in Registrars'],$paused!==null=>AccountChecklist::SITE_PAUSES[$paused],default=>null};
        if (!$pause) { return $again?['tone'=>'info']:['title'=>$lead.', so '.($manage?'make':'ask domain staff to make').' it again on the domain page if needed.','tone'=>'warning','link'=>'domain']; }
        return ['title'=>$lead.' because '.$pause[0].', so '.$pause[1].($again?'.':' and '.($manage||$delegateOrders?'redo':'ask domain staff to redo').' the change on the domain page if needed.'),
            'tone'=>'warning','link'=>$account?'registrars':null];
    }
}
