<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, OperationAttempts, Operations, StepKey};
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactProfileHold;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt, RenewalReplacements};
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffGrants};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffDomainStatus;
/** Plain text only. Policy is already loaded and its append-only history is capped at 100 entries. A renewal's send facts
 * come from its RenewalAttempt, read once per page and passed in. */
final class StaffReviewHistory
{
    public const CREATED = 'Request created';
    public const SENT = 'Sent to registrar';
    /** History rows in recorded order: time (an ISO 8601 instant the page shows in the viewer's zone, or null for Missing), event, reason sub-line and who.
     * Null when the saved history can't be read. A check's request and result phases show as one row; its row carries the read's time as 'read'. */
    public static function rows(Operation $op, ?StaffGrants $grants = null): ?array
    {
        $grants ??= Staff::requireView();
        try { $history=$op->policy['staff_actions']??[]; } catch (\Throwable) { return null; }
        if (!is_array($history)||!array_is_list($history)||count($history)>100) { return null; }
        $done=array_flip(array_filter(array_map(fn($e)=>is_array($e)&&in_array($e['phase']??null,['read_finished','read_failed'],true)&&is_string($e['key']??null)?$e['key']:null,$history)));
        $rows=[];$lastCheck=null;
        foreach ($history as $entry) {
            if (!is_array($entry)) { $rows[]=['time'=>null,'event'=>'Staff action','sub'=>null,'by'=>'Staff']; continue; }
            $phase=$entry['phase']??null;
            if ($phase==='read_requested'&&isset($done[$entry['key']??''])) { continue; }
            $row=self::row($op,$entry); $action=$entry['action']??null; $date=$row['time'];
            $sameCheck=$action==='recheck'&&$phase==='read_finished'&&isset($entry['check']);
            $check=$sameCheck?array_diff_key($entry['check'],array_flip(['at','read_at','next_at'])):null;
            $signature=$sameCheck?[$check,$row['event'],$row['sub'],$row['by']]:null;
            if($sameCheck&&$signature===$lastCheck){continue;}
            $lastCheck=$signature;
            $rows[]=$sameCheck||isset($entry['management_check'])?[...$row,'read'=>$entry['check']['at']??($date===null?null:strtotime($date))]:$row;
        }
        return $rows;
    }
    /** One saved staff action as both rails, its toast and its bell say it: time, event, the reason it adds and who. */
    public static function row(Operation $op, array $entry): array
    {
        $action=$entry['action']??null;
        $contactUpdate=$action==='release'&&($entry['before']['reason']??null)==='contact_details_required';
        $confirmDomain=$action==='release'&&($entry['before']['reason']??null)==='new_account_review_required';
        $event=self::event($op,$entry);
        $date=null; $at=$entry['at']??null;
        if (is_string($at)) {
            try { $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP',$at); }
            catch (\ValueError) { $date=null; }
            if (!$date||$date->format(DATE_ATOM)!==$at) { $date=null; }
        }
        // Only stored display names are shown; actor_id is never resolved for display.
        $by=$action==='engine_hold' ? 'System' : (is_string($entry['actor_name']??null)&&$entry['actor_name']!=='' ? $entry['actor_name'] : 'Staff');
        // Actions without a reason field record their own name; that repeats the event, so it is not shown.
        $reason=$action==='engine_hold' ? ContactProfileHold::holdWords($entry)??Labels::reason($entry['reason']??null,$op->funding_basis==='complimentary') : ($entry['reason']??null);
        $actionName=$contactUpdate?'Use updated account details':($confirmDomain?'Confirm '.$op->domain->domain:(StaffOperationReview::ACTIONS[$action]??null));
        $sub=is_string($reason)&&$reason!==''&&$reason!==$actionName&&(!$confirmDomain||$reason!=='Confirm order') ? $reason : null;
        if ($action==='engine_hold'&&$op->safe_code===ContactProfileHold::CODE&&($entry['reason']??null)===$op->safe_code) { $sub=null; }
        // A queued retry records only its button's name.
        if (str_ends_with($event,' queued')) { $sub=null; }
        if ($next=RenewalReplacements::next($entry['auto_renew_off']??null)) { $sub=($sub===null?'':StaffDomainStatus::sentence($sub).' ').$next; }
        return ['time'=>self::time($date?:null),'event'=>$event,'sub'=>$sub,'by'=>$by];
    }
    /** Each staff action's word, the same on both rails, its toast and its bell notice. */
    public const EVENTS=['hold'=>'Put on hold','release'=>'Hold released','resume_reads'=>'Status checks restarted','resume_observation'=>'Sync resumed','approve_charge'=>'Captured charge approved',
        'disposition'=>'Request closed','mark_failed'=>'Marked as failed','refund'=>'Request cancelled','credit'=>'Refund checked','replacement'=>RenewalReplacements::ALLOWED,'engine_hold'=>'Back on hold'];
    /** One saved staff action's word, from EVENTS or the release or check it records. */
    public static function event(Operation $op, array $entry): string
    {
        $action=$entry['action']??null; $phase=$entry['phase']??null; $before=$entry['before']['reason']??null;
        return match(true) {
            $action==='release'&&$before===ContactProfileHold::CODE&&($entry['automatic']??false)=>'Contact retry queued',
            $action==='release'&&$before==='contact_details_required'=>'Contact details updated',
            $action==='release'&&$before==='new_account_review_required'=>'Domain confirmed',
            $action==='release'&&($entry['before']['state']??null)==='held'&&isset(RequestOffers::KIND[$op->action])&&in_array($before,\Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::READ_CODES,true)=>ucfirst(RequestOffers::KIND[$op->action]).' queued',
            $action==='credit'&&$op->funding_basis==='complimentary'=>'Order closed',
            // A transfer resume is one manual check (OperationReconciliation::resume); automatic checks stay stopped.
            $action==='resume_reads'&&$op->action==='transfer'=>'Status check requested',
            $action==='recheck'=>$phase==='read_failed'?'Status check failed':($phase==='read_requested'?'Status check requested':(isset($entry['check'])?\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::words($entry['check'])['title']
                :(isset($entry['management_check'])?match($entry['management_check']['outcome']??null){'confirmed'=>'Status check: change confirmed','failed'=>'Status check: failed',default=>'Status check: still unconfirmed'}:'Status check finished'))),
            default=>self::EVENTS[$action]??'Staff action',
        };
    }
    /** The whole story: created, sent and finished, in time order with the rows() above. A row with no time stays after the one before it. */
    public static function timeline(Operation $op, array $rows, ?RenewalAttempt $renewal = null): array
    {
        $system=fn(?\DateTimeInterface $at,string $event,?string $sub=null)=>['time'=>self::time($at),'event'=>$event,'sub'=>$sub,'by'=>'System'];
        $status=Labels::requestStatus($op);
        // A staff cancel or Marked as failed already says how this request ended.
        $ended=$op->completed_at&&in_array($op->state,['succeeded','rejected'],true)&&!array_intersect([$status['label'],self::EVENTS['refund'],self::EVENTS['mark_failed']],array_column($rows,'event'));
        $all=[[...$system($op->created_at,self::CREATED),'by'=>self::creator($op)],...(($hold=self::firstHold($op))?[$hold]:[]),...(($at=self::leftAt($op,$renewal))?[$system($at,self::sendEvent($op,$renewal))]:[]),...$rows,...($ended?[$system($op->completed_at,$status['label'],$status['reason'])]:[])];
        $at=PHP_INT_MIN;
        $keyed=array_map(function(array $row)use(&$at){$at=$row['time']===null?$at:(int)strtotime($row['time']);return [$at,$row];},$all);
        usort($keyed,fn(array $a,array $b)=>$a[0]<=>$b[0]);
        return array_column($keyed,1);
    }
    /** Who started the request, as DomainHistory names them. Null when nothing saved proves it: billing and the owner's Renew form leave the same record. */
    private static function creator(Operation $op): ?string
    {
        if (isset($op->policy['account_complimentary'])) { return null; }
        $payer=$op->policy['renewal']['user_id']??null; $issue=$op->policy['calendar']['issue']??null; $id=$op->authorized_by;
        // Billing waits for the issue day in the shop's zone. Before it has begun in any zone (UTC+14 is first), only the owner can have ordered.
        if ($id===null&&$op->funding_basis==='paid_invoice'&&$issue!==null&&$op->created_at&&!BillingCalendar::reached($issue,$op->created_at->toImmutable()->utc()->addHours(14))) { $id=$payer; }
        if ($id===null) { return null; }
        $id=(int)$id;
        $owner=$op->funding_basis==='paid_invoice'?$payer===$id:($op->policy['management']['reason']??null)==='owner_request';
        if ($owner&&!Staff::canViewCustomers()) { return Staff::customerNumber($id); }
        $user=User::find($id,['id','first_name','last_name']);
        return trim($user?->first_name.' '.$user?->last_name)?:($owner?Staff::customerNumber($id):'Staff #'.$id);
    }
    /** An order's first system hold, saved apart from staff_actions (StaffOperationReview::noteReturn), as a History row. */
    public static function firstHold(Operation $op): ?array
    {
        try { $hold=$op->policy['first_hold']??null; } catch (\Throwable) { $hold=null; }
        if (!is_array($hold)||!is_string($hold['at']??null)) { return null; }
        try { $at=new \DateTimeImmutable($hold['at']); } catch (\DateMalformedStringException) { return null; }
        $current=$op->safe_code===ContactProfileHold::CODE&&($hold['reason']??null)===$op->safe_code;
        return ['time'=>self::time($at),'event'=>self::EVENTS['hold'],'sub'=>$current?null:ContactProfileHold::holdWords($hold)??Labels::reason($hold['reason']??null,$op->funding_basis==='complimentary'),'by'=>'System'];
    }
    /** What the saved attempt proves about the send, or null when it never left here. A claim starts before the seal, so that alone proves nothing.
     * A result recorded after the seal outranks the possibly_sent written at it. */
    public static function sendEvent(Operation $op, ?RenewalAttempt $renewal = null): ?string
    {
        if ($op->action==='renew') {
            try { $r=$renewal??RenewalAttempt::of($op); } catch (\Throwable) { $r=null; }
            if ($r?->provedUnsent()) { return null; }
            $sent=$r?->sendState()===SendState::Sent;
        } elseif (AcquisitionAttempt::key($op->action)) {
            try {
                $attempt=$op->acquisitionAttempt();
                $terminal=$op->state==='rejected' ? $op->acquisitionTerminalProof() : [];
                if (in_array($terminal['outcome']??null,['definitely_unsent','unpaid_closed'],true)
                    || $attempt?->hasOriginalClaim() && (!$attempt->sealed() || $attempt->facts->sendState===SendState::DefinitelyUnsent)) { return null; }
                $sent=$attempt?->facts->sendState===SendState::Sent;
            } catch (\Throwable) { $sent=false; }
        } else {
            try { $send=$op->managementAttempt()?->sendState(); } catch (\Throwable) { $send=null; }
            if($send===SendState::DefinitelyUnsent){return null;}
            $sent=$send===SendState::Sent;
        }
        // A seal makes the request pending before its worker sends, so pending proves a send only once no worker holds it.
        return $sent||$op->state==='succeeded'||$op->state==='pending'&&Operations::worker($op)===null?self::SENT:RequestStatus::STATES['uncertain'][1];
    }
    /** When the request left for the registrar, or null while the saved attempt proves that it never did. */
    public static function leftAt(Operation $op, ?RenewalAttempt $renewal = null): ?\DateTimeImmutable
    { $at=self::sentAt($op,$renewal); return $at!==null&&self::sendEvent($op,$renewal)!==null?$at:null; }
    /** When the request left for the registrar, else when it was sealed to go, else when its attempt started (startedAt). */
    public static function sentAt(Operation $op, ?RenewalAttempt $renewal = null): ?\DateTimeImmutable
    {
        $purchase=AcquisitionAttempt::key($op->action)!==null;
        try {
            $sent=$op->action==='renew'?($renewal??RenewalAttempt::of($op))->attempt():($purchase?$op->acquisitionAttemptFacts():$op->managementAttemptFacts());
            if ($sent?->sealedAt && !($purchase && $sent->released)) { return $sent->grantConsumedAt??$sent->sealedAt; }
        } catch (\Throwable) {}
        return self::startedAt($op,$renewal);
    }
    /** When the request's attempt started, read from the ledger: a purchase or change claim (a retry keeps the first claim's
     * time, which can be days before the send) or a renewal's seal. Null before any. */
    public static function startedAt(Operation $op, ?RenewalAttempt $renewal = null): ?\DateTimeImmutable
    {
        return match (true) {
            AcquisitionAttempt::key((string) $op->action) !== null => $op->acquisitionStart(),
            $op->action === 'renew' => $renewal ? $renewal->windowStart()
                : ($op->exists ? OperationAttempts::sealed((int) $op->id, StepKey::renew())?->sealedAt : null),
            default => $op->managementAttemptFacts()?->claimedAt,
        };
    }
    public static function time(?\DateTimeInterface $at): ?string
    { return $at?gmdate(DATE_ATOM,$at->getTimestamp()):null; }
}
