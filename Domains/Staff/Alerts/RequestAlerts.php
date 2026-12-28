<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Alerts;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ChangeRequest, ManagementEvidence, ManagementSequence};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionResult;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
/** Staff bell notice when a domain change request starts to need staff: Failed, or Under review once its first registrar
 * reads have not confirmed it, or held with no automatic retry left. The receipt key is the request and its status word, so later
 * reads of the same request never notify again. A paid order held with no automatic retry notifies once per hold. A notice
 * that asks for a check is marked read once the answer is known: the change is confirmed, or it was refused or never sent.
 * Staff who close an unconfirmed change as failed leave it unread for the others, since the setting still needs that check. */
final class RequestAlerts
{
    private const WORDS=['under_review'=>' needs a check','failed'=>' failed'];
    /** The title of a check before notices named the work. */
    private const EARLIER='Registrar request needs a check';
    private const ROUTE='filament.admin.resources.registrar-requests.view';
    public static function changed(Operation $op): void
    {
        self::fundsBell($op);
        if (self::paidOrder($op)) { self::order($op); }
        elseif ($op->wasChanged('state')) { self::notify($op); }
    }
    /** An order leaves the funds wait by its state or, while held, by its reason, however it was paid. The account's bell is read once none waits; a queued order is on its way to an answer. */
    private static function fundsBell(Operation $op): void
    {
        try{
            if(isset($op->policy['balance_retry'])&&$op->state!=='queued'&&!BalanceRetries::waiting((int)$op->server_id)){StaffAlert::clear(BalanceRetries::BELL,BalanceRetries::ACCOUNT_PAGE,['account'=>(int)$op->server_id]);}
        }catch(\Throwable){Log::warning('Registrar funds notice could not be cleared.',['operation_id'=>$op->id]);}
    }

    /** A committed ledger readback can leave the operation state unchanged. */
    public static function readback(Operation $op): void
    {
        if (!$op->wasChanged('state')) { self::notify($op); }
    }

    private static function notify(Operation $op): void
    {
        try{
            if(!ChangeRequest::is($op)){return;}
            if($op->state==='succeeded'||ManagementEvidence::unchanged(ManagementEvidence::outcome($op))){self::checked($op);}
            // Staff who mark a change as failed already know; History says who and why.
            if(ManagementEvidence::staffFailed($op)){return;}
            $status=RequestStatus::key(RequestStatus::readsAs($op->state,$op->safe_code));
            if(!isset(self::WORDS[$status])){return;}
            // Automatic checks and retries are still working on these, so staff have nothing to do yet.
            if($status==='under_review'&&($op->state==='uncertain'?RegistrarCheck::ahead($op,app(Clock::class)->now()->getTimestamp()):ManagementEvidence::recoverable($op))){return;}
            // A change that ended with another step's refusal sent nothing itself: that step's notice tells it.
            if($status==='failed'&&ManagementSequence::linked($op->policy['management'])&&!$op->managementAttempt()?->recorded()){return;}
            $id=(int)$op->id;
            StaffAlert::afterCommit(static fn()=>self::send($op,$status,'request:'.$id.':'.$status),['operation_id'=>$id]);
        }catch(\Throwable){Log::warning('Registrar request notice could not be prepared.',['operation_id'=>$op->id]);}
    }

    private static function paidOrder(Operation $op): bool
    { return in_array($op->action,['register','transfer'],true)&&$op->funding_basis==='paid_invoice'; }

    /** The hold's retry is saved after the hold, so the decision reads the committed request. Orders off and a staff hold are staff choices. */
    private static function order(Operation $op): void
    {
        try{
            $id=(int)$op->id;
            if(($op->getPrevious()['state']??null)==='held'){self::checked($op);}
            if(!$op->wasChanged('state')||$op->state!=='held'){return;}
            StaffAlert::afterCommit(static function()use($id):void{
                $op=Operation::find($id);
                if($op?->state!=='held'||in_array($op->safe_code,['processing','staff_review_required'],true)||AcquisitionResult::continuation($op)?->lane!==null){return;}
                self::send($op,'under_review','request:'.$id.':held:'.$op->transition_revision);
            },['operation_id'=>$id]);
        }catch(\Throwable){Log::warning('Registrar request notice could not be prepared.',['operation_id'=>$op->id]);}
    }

    private static function send(Operation $op,string $status,string $key): void
    {
        StaffAlert::send(self::title($op,$status),$op->domain()->value('domain')??'A domain',self::ROUTE,Staff::VIEW,$key,['record'=>(int)$op->id]);
    }
    /** What the request was for leads, so a list of notices tells them apart. */
    private static function title(Operation $op,string $status): string { return Labels::action($op->action).self::WORDS[$status]; }
    /** The request got its answer, so the notice that asked for a check has nothing left to ask. A failure stays unread. */
    private static function checked(Operation $op): void
    { StaffAlert::clear([self::title($op,'under_review'),self::EARLIER],self::ROUTE,['record'=>(int)$op->id]); }
}
