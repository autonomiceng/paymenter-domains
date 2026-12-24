<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Money};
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
        $uid=strtolower($uid);
        // A login the site's list doesn't name keeps the identity-only read of a deployment with no Live action on.
        if(!array_key_exists($uid,(array)config('domains.enom_live.accounts',[]))){if(EnomLive::requested()){EnomTestCalls::refuse();}return '';}
        // A listed login is held to its entry whatever is turned on: through its account, or by itself before an account holds it.
        $holder=Account::where('registrar_key','enom')->where('environment','live')->get()->first(static fn(Account $a):bool=>$a->stable_identity===$uid);
        return self::refusing(static fn():string=>$holder!==null?self::reservations()->reserve(AccountBindings::binding($holder))
            :LiveReservations::reserveLogin('enom',$uid,EnomLive::entry($uid)));
    }
}
