<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\DailyLimit;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, CallConsumer};
/**
 * The single-request Purchase scope and the typed "refused before sending" path.
 * TestReservationPolicy counts TEST sends; EnomLiveCalls reserves LIVE days.
 */
final class EnomPurchaseSend
{
    private static ?object $purchase=null;
    private static int $refusalGeneration=0;
    private static string $refusalReason='send_check';
    public static function day(): string
    { return app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'); }
    /** Lets the registry restore a typed refusal across the verifier's deliberate error redaction. */
    public static function refusalGeneration(): int { return self::$refusalGeneration; }
    public static function refuse(string $reason='send_check', ?int $dailyCap=null, ?DailyLimit $limit=null): never
    {
        ++self::$refusalGeneration;
        self::$refusalReason = $reason;
        throw new EnomSendRefused($reason, $dailyCap, $limit);
    }
    public static function refusalReason(): string { return self::$refusalReason; }
    public static function refusedSince(int $generation): bool { return self::$refusalGeneration!==$generation; }
    /** The error or one of its causes is the typed refusal. */
    public static function refusedBy(\Throwable $error): bool
    { for($cause=$error;$cause!==null;$cause=$cause->getPrevious()){if($cause instanceof EnomSendRefused){return true;}} return false; }
    /** A LIVE reservation is valid only on its UTC day. TEST scopes are armed with '' and have no day. */
    public static function assertReservedDay(string $day): void
    { if ($day!==''&&$day!==self::day()) { self::refuse(); } }
    /** Open a single-request Purchase scope; it is armed after preflight and before seal. */
    public static function withPurchase(AccountBinding $binding, \Closure $work, ?int $operationId=null,string $action='registration'): mixed
    {
        if ($binding->registrarKey!=='enom' || !in_array($action,['registration','transfer'],true) || ($binding->environment!==Environment::Test&&!($action==='transfer'?(new Accounts($binding))->featureAccepted('transfer'):EnomLive::enabled($binding,'registration'))) || ($operationId!==null&&$operationId<1)) { throw new EnomSendRefused; }
        if (self::$purchase!==null) { throw new EnomSendRefused; }
        self::$purchase=(object)['fingerprint'=>$binding->fingerprint,'operationId'=>$operationId,'reservedDay'=>null,'consumed'=>false];
        try { return $work(); } finally { self::$purchase=null; }
    }
    private static function current(?string $day): bool { return $day===null||$day===''||$day===self::day(); }
    public static function assertPurchaseCurrent(AccountBinding $binding): void
    {
        if (self::$purchase===null || self::$purchase->fingerprint!==$binding->fingerprint || self::$purchase->consumed
            || !self::current(self::$purchase->reservedDay)) { throw new EnomSendRefused; }
    }
    /** The unsent proof: armed for this operation and not yet handed to cURL. */
    public static function purchaseUnconsumed(string $fingerprint, ?int $operationId=null): bool
    { return self::$purchase!==null&&self::$purchase->fingerprint===$fingerprint&&($operationId===null||self::$purchase->operationId===$operationId)&&self::$purchase->reservedDay!==null&&!self::$purchase->consumed; }
    /** Arm the Purchase immediately before sealing the paid operation. LIVE also reserves its call and spend. */
    public static function reservePurchase(AccountBinding $binding,CallConsumer $consumer,?\Paymenter\Extensions\Servers\Domains\Data\Money $cost=null): void
    {
        self::assertPurchaseCurrent($binding);
        if (self::$purchase->reservedDay!==null) { throw new EnomSendRefused; }
        $day=$binding->environment===Environment::Live?EnomLiveCalls::reserve($binding,$consumer,$cost??throw new EnomSendRefused):'';
        self::assertReservedDay($day);
        self::$purchase->reservedDay=$day;
    }
    public static function prepareSend(AccountBinding $binding, bool $purchase): string
    {
        if (!$purchase) { return $binding->environment===Environment::Live?EnomLiveCalls::reserve($binding,CallReservations::consumer()):''; }
        if (self::$purchase===null || self::$purchase->fingerprint!==$binding->fingerprint || self::$purchase->consumed
            || self::$purchase->reservedDay===null || !self::current(self::$purchase->reservedDay)) {
            throw new EnomSendRefused;
        }
        return self::$purchase->reservedDay;
    }
    /** Called after TestReservationPolicy admits the send; only curl_exec follows. */
    public static function authorizeSend(AccountBinding $binding, bool $purchase, string $day): void
    {
        if ($binding->registrarKey!=='enom') { throw new EnomSendRefused; }
        self::assertReservedDay($day);
        if ($purchase) {
            if (!self::purchaseUnconsumed($binding->fingerprint)||self::$purchase->reservedDay!==$day) { throw new EnomSendRefused; }
            self::$purchase->consumed=true;
        }
    }
}
