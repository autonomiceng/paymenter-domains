<?php
// Enom444f31c operation action layout; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementEvidence};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns, RefundProof};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
/** Which staff actions a request offers and what it still waits on. Presentation only: each writer checks again under its locks. */
final class RequestOffers
{
    public const KIND=['register'=>'registration','transfer'=>'transfer','renew'=>'renewal'];
    /** Held before sending because registrar reads failed: releasing it retries the reads and sends the order. */
    public static function readRetry(Operation $op): bool
    { return $op->state==='held'&&isset(self::KIND[$op->action])&&in_array($op->safe_code,\Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::READ_CODES,true); }
    /** What only the customer can give, whatever the state: 'payment', 'code' or null.
     * $statuses: invoice statuses by id that a list read for its page (null for a missing invoice). Without the request's invoice there, it is read now. */
    public static function customerOwes(Operation $op, ?array $statuses=null): ?string
    {
        if($op->invoice_id!==null&&($statuses!==null&&array_key_exists((int)$op->invoice_id,$statuses)?$statuses[(int)$op->invoice_id]:\App\Models\Invoice::whereKey($op->invoice_id)->value('status'))!=='paid'){return 'payment';}
        return $op->action==='transfer'&&!TransferInputs::validCode($op->payload['epp']??null)?'code':null;
    }
    public static function relevant(string $action,Operation $op): bool
    {
        if(!StaffOperationReview::historyAvailable($op,$action)||StaffOperationReview::liveLease($op,app(Clock::class))){return false;}
        if($op->state==='succeeded'){return false;}
        if($action==='resume_observation'){return !DomainDecisions::ended($op->domain)&&ObservationRecords::stopped($op->domain);}
        if(PaidUncertainty::summary($op)!==null&&!in_array($action,['recheck','resume_reads','resume_observation','approve_charge'],true)){return false;}
        if($action==='approve_charge'){try{StaffOperationReview::requirePermission(\App\Models\User::with('role')->find(Auth::id()),$action,$op);return \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\CapturedChargeReview::approvable($op);}catch(\Exception){return false;}}
        return match($action){
            // Release needs what the customer still owes, so a hold here would have no way back.
            'hold'=>StaffOperationWrites::canHold($op)&&self::customerOwes($op)===null,
            'release'=>HeldRelease::offered($op,app(Clock::class)->now()),
            'refund'=>$op->state==='held'&&$op->funding_basis==='paid_invoice'
                && self::refundOffered($op),
            // A closed unpaid order released its name, so Refunds can never credit it. Late money goes through the payment review.
            // Complimentary orders have no payment for the refund sweep; retry only their unfinished closure.
            'credit'=>$op->state==='rejected'&&ReceiptReturns::retryableLine($op)&&(($op->funding_basis==='paid_invoice'&&$op->safe_code!==UnpaidAcquisitionProof::CODE
                    &&(!\Paymenter\Extensions\Servers\Domains\Money\Returns\RefundCandidates::waitsForStaff($op)
                        || \Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof::purchaseReturn($op, $op->domain) !== null))
                ||($op->funding_basis==='complimentary'&&in_array($op->action,['register','transfer'],true)&&($d=$op->domain)
                    &&!self::complimentaryCloseBlocked($op)&&($d->status!==($op->action==='register'?'registration_rejected':'transfer_rejected')||$d->service?->status!==\App\Models\Service::STATUS_CANCELLED))),
            'replacement'=>$op->action==='renew'&&$op->state==='rejected',
            'disposition'=>self::closable($op),
            'mark_failed'=>StaffOperationWrites::failable($op),
            'resume_reads'=>in_array($op->action,['register','transfer','renew'],true)&&self::unanswered($op)&&self::readLimit($op)
                &&($op->action!=='renew'||\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalCompletion::resumeRefusal($op,app(Clock::class))===null),
            'recheck'=>in_array($op->action,['register','transfer','renew'],true)
                ?self::unanswered($op)&&!self::readLimit($op)
                :DomainManagement::canReconcile($op,app(Clock::class)->now()),
            default=>false};
    }
    /** Sent or held without a final answer, or still with its worker. */
    private static function unanswered(Operation $op): bool
    { return in_array($op->state,OperationEvent::SENT,true)||Operations::worker($op)!==null; }
    private static function refundOffered(Operation $op): bool
    {
        try {
            if ($op->action === 'transfer' && !RefundProof::transferDispositionAvailable($op)) { return false; }
            RefundProof::requireUnsent($op, $op->domain);
            return true;
        } catch (\Exception) { return false; }
    }

    /** Presentation only: the writer repeats returnability under HoldingLocks. */
    public static function complimentaryCloseBlocked(Operation $op):bool
    {
        if($op->funding_basis!=='complimentary'||$op->state!=='rejected'||!in_array($op->action,['register','transfer'],true)){return false;}
        try {
            RefundProof::requireReturnable($op, $op->domain, $sentReason);
            return $sentReason === null && !RefundProof::transferTimeout($op, $op->domain) && !OperationTerminalProof::safe($op, $op->domain);
        } catch (\Throwable) { return true; }
    }
    /** A failed request with proof it ended, no end date and no earlier close. Closing records the review and changes nothing else. */
    private static function closable(Operation $op): bool
    {
        if($op->state!=='rejected'||$op->completed_at!==null||\Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus::closed($op->state,$op->safe_code)||!($d=$op->domain)){return false;}
        try {
            return (OperationTerminalProof::safe($op,$d)||ManagementEvidence::resolved($op,$d))
                &&!collect($op->policy['staff_actions']??[])->contains(fn($row)=>($row['action']??null)==='disposition'&&($row['phase']??null)==='completed');
        } catch (\Exception) { return false; }
    }
    public static function transferCutoff(Operation $op): bool
    {
        $now=app(Clock::class)->now();
        $deadline=$op->action==='transfer'?TransferInputs::deadline($op,$now):null;
        return $deadline!==null && $now>=$deadline;
    }
    public static function statusAction(Operation $op): ?string
    {
        if (\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::nothingToRead($op)) { return null; }
        $action=(!self::readLimit($op)||!in_array($op->action,['register','transfer','renew'],true))?'recheck':'resume_reads';
        return ($action==='recheck'||$op->action!=='renew'||self::relevant($action,$op))&&StaffOperationReview::historyAvailable($op,$action)?$action:null;
    }
    /** Status reads stopped by a limit or a captured financial hold; Check status uses the audited resume. */
    public static function readLimit(Operation $op): bool
    {
        try {
            $p=$op->policy??[];
            if($op->action==='renew'
                &&\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalCompletion::capturedChargeHeld($op)){return true;}
        } catch (\Exception) { return false; }
        $now = app(Clock::class)->now()->getTimestamp();
        if (TransferPolling::followupScheduled($op, $now)) { return false; }
        if(($p['reconciliation']['reason']??null)==='transfer_deadline_passed'||($p['reconciliation']['final_check']??null)==='done'){return true;}
        if (TransferPolling::applies($op) && (($cutoff = TransferPolling::cutoff($op)) === null || $now >= $cutoff)) { return true; }
        if(TransferPolling::expected($op)){return false;}
        return ($p['renewal_polls']??0)>=\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation::POLL_LIMIT||($p['reconciliation']['polls']??0)>=\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation::POLL_LIMIT;
    }
}
