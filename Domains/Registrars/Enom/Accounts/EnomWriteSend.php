<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations;
/** Worker-local scope for exactly one named mutation, armed before the durable seal. */
final class EnomWriteSend
{
    private static ?object $scope=null;
    public static function run(AccountBinding $b,string $action,int $id,\Closure $work): mixed
    {
        if(self::$scope!==null&&self::$scope->fingerprint===$b->fingerprint&&self::$scope->action===$action&&self::$scope->id===$id){return $work();}
        if(self::$scope!==null||$b->registrarKey!=='enom'||($b->environment!==Environment::Test&&!EnomLive::enabled($b,$action))||$id<1||!in_array($action,['renewal','management'],true)){throw new EnomSendRefused;}
        self::$scope=(object)['fingerprint'=>$b->fingerprint,'action'=>$action,'id'=>$id,'day'=>null,'consumed'=>false];
        try{return $work();}finally{self::$scope=null;}
    }
    public static function active(AccountBinding $b,string $action): bool
    { return self::$scope!==null&&self::$scope->fingerprint===$b->fingerprint&&self::$scope->action===$action; }
    /** The unsent proof for one operation: armed and not yet handed to cURL. */
    public static function unconsumed(AccountBinding $b,string $action,int $id): bool
    { return self::active($b,$action)&&self::$scope->id===$id&&self::$scope->day!==null&&!self::$scope->consumed; }
    /** Arm the scope. TEST arms with '' (TestReservationPolicy counts the send); LIVE reserves its UTC day. */
    public static function reserve(AccountBinding $b,string $action,?\Paymenter\Extensions\Servers\Domains\Data\Money $cost=null): void
    {
        if(self::$scope===null){return;}
        self::requireScope($b,$action);
        if(self::$scope->day!==null){throw new EnomSendRefused;}
        self::$scope->day=$b->environment===Environment::Live?EnomLiveCalls::reserve($b,CallReservations::consumer(),$cost):'';
        EnomPurchaseSend::assertReservedDay(self::$scope->day);
    }
    private static function requireScope(AccountBinding $b,string $action): void
    {
        if(self::$scope===null||self::$scope->fingerprint!==$b->fingerprint||self::$scope->action!==$action||self::$scope->consumed){throw new EnomSendRefused;}
    }
    public static function prepare(AccountBinding $b,string $action): ?string
    {
        if(self::$scope===null){return null;}
        self::requireScope($b,$action);
        if(self::$scope->day===null){throw new EnomSendRefused;}
        EnomPurchaseSend::assertReservedDay(self::$scope->day);return self::$scope->day;
    }
    /** Called after TestReservationPolicy admits the send; only curl_exec follows. */
    public static function consume(AccountBinding $b,string $action,string $day): void
    {
        if(self::prepare($b,$action)!==$day){throw new EnomSendRefused;}
        self::$scope->consumed=true;
    }
}
