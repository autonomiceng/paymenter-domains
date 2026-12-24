<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\HistoryAcceptance, Dispatch\Profiles};
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AttemptEvidence;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** One click on a TEST Enom renewal held by a lost reply: the system can't prove from a lost reply whether Enom finished, so a person
 * lets it read Enom's order history. The saved values then cover this account's later renewals too. Enom registrations can't use it:
 * registration history needs its own accepted contract. */
final class HistoryRecovery
{
    public const NAME='history_recovery';
    public const CAUSE='Enom’s reply was lost.';
    public const TOO_OLD='Ask Enom whether the renewal went through because its reply was lost and its order history no longer covers it.';
    private const REASON='Turned on from the held request.';
    /** The registrar's synthetic TEST renewal values, never measured, so Live never gets this action. */
    private static function values(Operation $op): ?array { return Profiles::of($op->registrar_key)?->testRenewalHistory; }
    public static function action(Operation $op): Action
    {
        return Action::make(self::NAME)->label('Check Enom order history')->visible(fn()=>self::offered($op))
            ->action(function()use($op):void {
                try{
                    $server=(int)$op->server_id;
                    app(StaffSettingsWrites::class)->run(new Review((int)Auth::id(),$server,null,'history',Review::ticket((int)Auth::id(),$server,null,'history',Review::stamp($server,null)),self::REASON),
                        ['history_action'=>'renew','accept'=>true,'verified'=>true,...self::values($op)]);
                    Notification::make()->success()->title('Saved')->body('Enom’s order history gets checked within a few minutes.')->send();
                }catch(\Throwable $error){Notification::make()->danger()->title("Couldn't save")->body(UnexpectedError::explain($error,'order history check',$op->id,'Reload this page, then try again.'))->send();}
            });
    }
    /** Only when this hold is the reason: a lost reply, no saved history, and these values can read this attempt now. */
    public static function offered(Operation $op): bool
    { return Staff::can(Staff::POLICY)&&Staff::can(Review::permission('history'))&&self::available($op); }
    public static function available(Operation $op): bool
    {
        $attempt=self::lost($op);$values=self::values($op);
        return $attempt!==null&&$attempt->historyAcceptance===null
            &&(new HistoryAcceptance($attempt->binding,$values['timezone'],$values['lag'],$values['retention'],$attempt->binding->registrarKey.'_renewal_v1'))->covers($attempt,app(Clock::class)->now());
    }
    /** Past the read window, with or without saved history, no read can settle this hold, so Check status has nothing to do. */
    public static function tooOld(Operation $op): bool
    {
        $attempt=self::lost($op);
        return $attempt!==null&&app(Clock::class)->now()->getTimestamp()-$attempt->windowStart->getTimestamp()>=($attempt->historyAcceptance?->retentionSeconds??self::values($op)['retention']);
    }
    private static function lost(Operation $op): ?AttemptEvidence
    {
        // A sealed renewal its worker still holds has no reply yet; that is not a lost one.
        if($op->action!=='renew'||self::values($op)===null||!in_array($op->state,OperationEvent::UNCONFIRMED,true)||Operations::worker($op)!==null){return null;}
        try{
            $a=Account::where('server_id',$op->server_id)->sole();
            if($a->environment!=='test'){return null;}
            $attempt=ReconciliationEvidence::attempt($op,$op->domain,AccountBindings::binding($a));
            return $attempt->replyLost()?$attempt:null;
        }catch(\Exception){return null;}
    }
}
