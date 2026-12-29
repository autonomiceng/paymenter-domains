<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Execution;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    OperationAttempts, OperationClaims, OperationEvent, Operations, OperationWriter, StepKey, Transition,
};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\{FundsWaits, RenewalFunding};
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Profiles, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\LateRenewalQuote;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetry;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
/** A new attempt on the SAME renewal line and paid debt, only after the sealed attempt's retained local refusal. */
final class RenewalRetries
{
    /** Registrar retries after the first sealed attempt. */
    public const LIMIT = 3;
    /** The failed try that alerts staff, 25 hours 45 minutes after the first: our daily limits have reset by then, so waiting alone did not help. */
    public const ALERT_TRY = 9;
    /** The registrar could not be read, or our own limit stopped us before sending: the renewal is tried again on the balance schedule.
     * In the last 3 days it can be sent every try stays 15 minutes apart, and no wait runs past the start or the end of
     * those days. Null once it can no longer be sent. */
    public static function readWait(Operation $op,Domain $d,\DateTimeImmutable $now): ?array
    {
        $until=self::sendUntil($op,$d);$near=$until->modify('-3 days');
        if($now>=$until){return null;}
        $tries=$op->policy['renewal_execution']['read_tries']??0;
        $next=$now->modify('+'.BalanceRetry::wait($now<$near?$tries:0).' seconds');
        return ['read_tries'=>$tries+1,'eligible_at'=>min($next,$now<$near?$near:$until)->format(DATE_ATOM)];
    }
    /** Leave two days for the registrar after the last possible card attempt. */
    public static function autoPayUntil(\DateTimeImmutable $sendUntil): \DateTimeImmutable
    { return $sendUntil->modify('-48 hours'); }

    /** A late renewal has its own frozen cutoff. Enom's last read may have saved the exact expiry time beside the date. */
    public static function sendUntil(Operation $op,Domain $d): \DateTimeImmutable
    { return LateRenewalQuote::deadline($op) ?? self::ordinaryUntil($d, $op->registrar_key); }

    /** The ordinary cutoff is already known before the invoice exists. */
    public static function ordinaryUntil(Domain $d, string $registrar): \DateTimeImmutable
    {
        $day=$d->provider_expires_at->format('Y-m-d');$seen=$d->observation['facts']['expiry']??'';
        return str_starts_with($seen,$day.'T')?new \DateTimeImmutable($seen):RegistrarRegistry::renewalUntil($registrar,$day);
    }
    public static function staffReturnAtCutoff(Operation $op): bool
    {
        return $op->funding_basis === 'paid_invoice' && isset($op->policy['renewal']['late'])
            && Profiles::of($op->registrar_key)?->staffReturnAtCutoff;
    }
    /** An unsent paid renewal needs staff at its cutoff. A refused order also needs enough time to resend. */
    public static function refusedTooLate(Operation $op,\DateTimeImmutable $now): bool
    {
        return $op->action === 'renew' && (self::staffReturnAtCutoff($op) && LateRenewalQuote::deadline($op) <= $now
            || OperationAttempts::registrarRefusal((int)$op->id) !== null && self::tooLate($op,$op->domain,$now));
    }
    private static function tooLate(Operation $op,Domain $d,\DateTimeImmutable $now): bool
    { $send=$now->modify('+25 seconds');return self::sendUntil($op,$d)<=$send||FundsWaits::elapsed($op,$send); }
    public static function readDue(Operation $op,\DateTimeImmutable $now): bool
    {
        return !in_array($op->safe_code,[RenewalCode::Reads->value,RenewalCode::Rate->value],true)||new \DateTimeImmutable($op->policy['renewal_execution']['eligible_at']??'@0')<=$now;
    }
    public static function candidate(Operation $op): bool
    {return $op->action==='renew'&&$op->state==='held'&&$op->safe_code==='renewal_definitely_unsent';}
    /** Releases the refused attempt and returns the renewal to the queue; the next worker claims a fresh attempt. */
    public static function recover(int $id,Clock $clock): Operation
    {
        OperationClaims::outside();$seed=Operation::findOrFail($id)->domain()->firstOrFail();
        return FreshTransaction::run(function()use($seed,$id,$clock):Operation{
            $l=HoldingLocks::take($seed);$op=$l['operations']->firstWhere('id',$id);
            if(!self::candidate($op)||$op->funding_basis!=='paid_invoice'||self::tooLate($op,$l['domain'],$clock->now())
                ||$op->returnDecided()||isset($op->policy['enom_answer'])||OperationAttempts::sealedCount($id,StepKey::renew(),true)>self::LIMIT){return $op;}
            try{
                $attempt=RenewalAttempt::of($op);$sealed=$attempt->attempt();
                if(!$sealed||!$attempt->sealedRefusal()||$attempt->sentAt()>$clock->now()->modify('-15 minutes')){return $op;}
                app(AccountBindings::class)->requireProcessingLocked($l['server'],$l['account']);
                RefundProof::requireUnsent($op,$l['domain']);RenewalFunding::requireCurrent($op,$l);
            }catch(\PDOException $e){throw $e;}catch(\Throwable){return $op;}
            // The refused attempt keeps its seal, frozen funding and reply; a stopped old worker cannot use its grant again.
            if(OperationWriter::at($clock->now())->releaseUnsent($sealed->token)!==Transition::Applied){return $op;}
            $policy=$op->policy;unset($policy['renewal_execution']);
            Operations::apply($op,OperationEvent::Release,['safe_code'=>null,'policy'=>$policy]);
            return $op;
        });
    }
}
