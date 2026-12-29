<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
final class ManagementEvidence
{
    /** An unconfirmed free change closed as failed: by staff, or by itself for an auth code email (emailOver). */
    public const STAFF_FAILED='management_staff_failed';
    /** An auth code email the registrar's own reply never confirmed. No later read can confirm it. */
    public static function emailUnproven(Operation $op): bool
    { return $op->action==='auth_code_email'&&$op->state==='uncertain'&&($m=$op->managementAttempt())?->sealed()&&($m->ack['email_accepted']??null)!==true; }
    /** It closes as not confirmed once another email may be requested, so nothing else keeps waiting for it. */
    public static function emailOver(Operation $op, \DateTimeImmutable $now): bool
    { return self::emailUnproven($op)&&ManagementProgress::emailAgain($op)<=$now; }
    /** Unsent preparation tries before a held change is exhausted, resolved debt. */
    public const DEFERRAL_LIMIT=5;
    public static function staffFailed(Operation $op): bool
    {
        return $op->state==='rejected'&&$op->safe_code===self::STAFF_FAILED&&$op->funding_basis==='non_billable_management'&&$op->invoice_id===null
            &&$op->completed_at!==null&&($m=$op->managementAttempt())?->sealed()&&$m->staffOutcome!==null;
    }
    public static function resolved(Operation $op,Domain $d): bool
    {
        return $op->names($d) && self::recorded($op, $d);
    }
    /** Only the historical result of an unbilled change. It confers no authority over the current holding. */
    public static function historical(Operation $op): bool
    {
        return $op->funding_basis === 'non_billable_management' && self::recorded($op, null);
    }
    private static function recorded(Operation $op, ?Domain $d): bool
    {
        if (!($op->policy['management'] ?? null)) { return false; }
        $r=ManagementReadRecovery::latest($op);$m=$op->managementAttempt();
        if(self::idle($op)||self::staffFailed($op)){return true;}
        if($op->state==='rejected'&&$op->funding_basis==='non_billable_management'&&$op->completed_at!==null&&$m?->sealed()&&$m->refusal===['operation_key'=>$op->operation_key,'generation'=>$op->authority_generation,'action'=>$op->action]){return true;}
        if($d&&$op->state==='rejected'&&$op->returnDecided()){try{RefundProof::requireUnsent($op,$d);return true;}catch(\Exception){return false;}}
        return $op->state==='succeeded'&&$op->completed_at!==null&&$m?->sealed()
            &&($r['operation_key']??null)===$op->operation_key&&($r['generation']??null)===$op->authority_generation&&($r['action']??null)===$op->action
            &&(($r['confirmed']??null)===true||$op->action==='auth_code_email'&&($r['email_accepted']??null)===true)
            &&($op->action!=='auth_code_email'||($m->ack['email_accepted']??null)===true)
            &&($op->action!=='contact_profile'||isset($m->ack['profile_id']));
    }
    /** No dispatch authority: unsent management debt never blocks the domain's renewal. */
    public static function idle(Operation $op): bool
    {
        $m=$op->managementAttempt();
        if(count($m?->deferrals??[])>self::DEFERRAL_LIMIT){return false;}
        $closed=in_array($op->state,['held','rejected'],true)&&$op->provider_order_id===null;
        if ($m?->unsent) {
            return Profiles::of($op->registrar_key)?->reservesSends && ChangeRequest::is($op) && $op->funding_basis === 'non_billable_management'
                && $closed && $m->sealed() && $m->sendState() === SendState::DefinitelyUnsent && $m->reads === [] && $m->ack === [];
        }
        if($m?->testUnsent){return ChangeRequest::is($op)&&$op->funding_basis==='non_billable_management'
            &&$closed&&$m->sealed()&&$m->sendState()===SendState::DefinitelyUnsent&&$m->reads===[]&&$m->ack===[];}
        if($m?->claimed()&&$m->facts->claimedAt===null){return false;}
        // A worker's live claim is not idle: it may still prepare and send.
        return ChangeRequest::is($op)&&in_array($op->state,['queued','waiting','held','rejected'],true)&&Operations::worker($op)===null
            &&$op->provider_order_id===null&&$op->confirmed_expires_at===null
            &&(!$m?->recorded()||($m->unsealed()&&$m->sendState()===SendState::DefinitelyUnsent&&$m->preparationOnly()));
    }
    /** What a stopped or ended change did at the registrar, the one line staff and customers read. Null when the result really is unknown. */
    public static function outcome(Operation $op): ?string
    {
        if($op->safe_code==='management_provider_refused'){return $op->action==='nameservers'?RequestStatus::NAMESERVERS_REFUSED:RequestStatus::REFUSED;}
        if(!in_array($op->state,['held','rejected'],true)){return null;}
        if(self::staffFailed($op)){return RequestStatus::NOT_CONFIRMED;}
        try{$unsent=self::idle($op)||$op->state==='rejected'&&$op->managementAttempt()?->sendState()===SendState::DefinitelyUnsent;}catch(\Throwable){$unsent=false;}
        return $unsent?RequestStatus::UNSENT:($op->state==='rejected'?RequestStatus::NOT_MADE:null);
    }
    /** outcome() proves that nothing changed: the registrar refused it, or it was never sent. */
    public static function unchanged(?string $outcome): bool
    {return in_array($outcome,[RequestStatus::NAMESERVERS_REFUSED,RequestStatus::REFUSED,RequestStatus::UNSENT],true);}
    public static function recoverable(Operation $op): bool
    {return $op->state==='held'&&$op->safe_code==='management_unconfirmed'&&self::idle($op)
        &&self::preparing($op)&&count($op->managementAttempt()->deferrals)<self::DEFERRAL_LIMIT&&!$op->returnDecided();}
    /** Only exhausted, definitely-unsent, nonbillable preparation can close without a registrar result. */
    public static function finishExhausted(Operation $op, \DateTimeImmutable $now): void
    {
        if($op->state==='held' && $op->safe_code==='management_unconfirmed' && $op->funding_basis==='non_billable_management'
            && self::idle($op) && self::preparing($op) && count($op->managementAttempt()->deferrals)===self::DEFERRAL_LIMIT){
            Operations::apply($op, OperationEvent::Close, ['safe_code'=>'management_preparation_failed','completed_at'=>$now]);
        }
    }
    /** The exact closed result of finishExhausted(): five unsent preparation tries, never sealed or sent. */
    public static function exhausted(Operation $op): bool
    {
        return $op->state==='rejected' && $op->safe_code==='management_preparation_failed' && $op->funding_basis==='non_billable_management'
            && self::idle($op) && self::preparing($op) && count($op->managementAttempt()->deferrals)===self::DEFERRAL_LIMIT
            && $op->managementAttempt()->terminal===null;
    }
    public static function retryable(Operation $op): bool
    { return $op->state==='queued'&&$op->safe_code==='management_deferred'&&self::idle($op)&&self::preparing($op); }
    /** A claimed, unsealed preparation try. */
    private static function preparing(Operation $op): bool
    { $m=$op->managementAttempt();return $m!==null&&$m->claimed()&&$m->unsealed(); }
    public static function guard(Operation $op): void
    {
        if ($op->getRawOriginal('state') === 'succeeded' && $op->isDirty(['state', 'completed_at']) && $op->managementAttempt()) {
            throw new \DomainException('Management completion frozen.');
        }
    }
}
