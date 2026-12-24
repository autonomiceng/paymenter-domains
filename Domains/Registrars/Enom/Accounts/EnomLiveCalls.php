<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment,Money};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\EnomLiveReservationPolicy;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LiveReservations};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LiveReservationLimit;

/** Enom transport compatibility, including the existing typed definitely-unsent refusal. */
final class EnomLiveCalls
{
    private static function reservations(): LiveReservations {return new LiveReservations(new EnomLiveReservationPolicy);}
    public static function reserve(AccountBinding $b,?Money $cost=null): string
    {OperationClaims::outside();return self::refusing(static fn():string=>self::reservations()->reserve($b,$cost));}
    /** A reservation that can't be made is the typed refusal of a call that was never sent. */
    private static function refusing(\Closure $reserve): string
    {
        try{return $reserve();}catch(\PDOException $error){throw $error;}
        catch(LiveReservationLimit $limit){EnomTestCalls::refuse($limit->dailyCap===null?'send_check':'over_limit');}catch(\Throwable){EnomTestCalls::refuse();}
    }
    public static function read(string $uid): string
    {
        // Identity-only deployments retain their existing read-only behavior.
        if(!EnomLive::requested()){return '';}
        $uid=strtolower($uid);$held=false;
        foreach(Account::where('registrar_key','enom')->where('environment','live')->get() as $a){
            try{$binding=AccountBindings::binding($a);$held=$held||$a->stable_identity===$uid;if($a->stable_identity===$uid&&EnomLive::enabled($binding,'catalogue')){return self::reserve($binding);}}catch(\PDOException|EnomTestCallLimit $error){throw $error;}catch(\Throwable){continue;}
        }
        // A login no account holds yet gets its first check when the site's list names it: on this Live site and from
        // the daily limit the list sets for it, like every later read.
        if(!$held&&array_key_exists($uid,(array)config('domains.enom_live.accounts',[]))){
            return self::refusing(static function()use($uid):string {EnomLive::site();return LiveReservations::reserveUnheld('enom',$uid,ApiCallLimits::read(Environment::Live,$uid)['day']);});
        }
        EnomTestCalls::refuse();
    }
}
