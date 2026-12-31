<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Money};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\EnomLiveReservationPolicy;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, CallReservations};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, ReadDeferred};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;

/** Enom transport compatibility, including the existing typed definitely-unsent refusal. */
final class EnomLiveCalls
{
    private static function reservations(): CallReservations {return new CallReservations(new EnomLiveReservationPolicy);}
    public static function reserve(AccountBinding $b,CallConsumer $consumer,?Money $cost=null): string
    {OperationClaims::outside();return self::refusing(static fn():string=>self::reservations()->reserve($b,$consumer,$cost),$consumer);}
    /** A reservation that can't be made is the typed refusal of a call that was never sent. A used-up share stays the caller's deferral. */
    private static function refusing(\Closure $reserve,CallConsumer $consumer): string
    {
        try{return $reserve();}catch(ReadDeferred|\PDOException $error){throw $error;}
        catch (CallRefused $refusal) {
            // A registration, transfer or renewal keeps the same cause from preflight through reservation.
            if ($refusal->limit !== null && in_array($consumer, [CallConsumer::Registration, CallConsumer::Transfer, CallConsumer::Renewal], true)) {
                throw $refusal;
            }
            EnomPurchaseSend::refuse($refusal->dailyCap !== null ? 'over_limit' : ($refusal->limit ? 'over_spend' : 'send_check'), $refusal->dailyCap);
        } catch (\Throwable) { EnomPurchaseSend::refuse(); }
    }
    public static function read(string $uid, ReadCommand $command, CallConsumer $consumer): string
    {
        $uid=strtolower($uid);
        // A login the site's list doesn't name keeps only the balance read that checks its key: staff connect it first, then the site admin lists it.
        if(!array_key_exists($uid,(array)config('domains.enom_live.accounts',[]))){return $command===ReadCommand::Balance?'':EnomPurchaseSend::refuse();}
        // A listed login is held to its entry: through its account, or by itself before an account holds it.
        $holder=Account::where('identity_fingerprint',Account::identity('enom','live',$uid))->first();
        return self::refusing(static fn():string=>$holder!==null?self::reservations()->reserve(AccountBindings::binding($holder),$consumer)
            :CallReservations::reserveLogin('enom',$uid,EnomLive::entry($uid),$consumer),$consumer);
    }
}
