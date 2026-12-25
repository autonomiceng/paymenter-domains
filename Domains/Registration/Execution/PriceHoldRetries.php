<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffActions;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionAdmissionOutcome, AcquisitionLane, AcquisitionResult, AcquisitionRetryProof, OperationClaims,
    OperationEvent, Operations,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
/** Retry a paid, unsent acquisition through Release. The normal preflight still enforces both frozen price limits. */
final class PriceHoldRetries
{
    private const MAX_AUTOMATIC_TRIES=3;
    public static function candidate(Operation $op): bool
    {
        return $op->state==='held'&&$op->safe_code==='registrar_price_increased'&&$op->funding_basis==='paid_invoice'
            &&in_array($op->action,['register','transfer'],true)&&AcquisitionRetryProof::unsentHoldRetryable($op);
    }
    public static function schedule(Operation $op, \DateTimeImmutable $now): bool
    {
        if (!self::candidate($op)) { return false; }
        // Retained History also needs room for staff Release, its return hold, and Cancel and refund.
        if(!StaffActions::readable($op)||StaffActions::count($op)>=95){return false;}
        $tries=StaffActions::releasedFrom($op, 'registrar_price_increased');
        $automaticTries=StaffActions::releasedFrom($op, 'registrar_price_increased',automatic:true);
        $delay = $tries === 0 ? 900 : ($tries === 1 ? 3600 : 21600);
        $retry = $automaticTries < self::MAX_AUTOMATIC_TRIES;
        AcquisitionResult::schedule($op, $retry ? AcquisitionLane::PriceWait : null, $retry ? $now->getTimestamp() + $delay : null);
        return true;
    }
    public static function readmit(int $id,Clock $clock): bool
    {
        OperationClaims::outside();$seed=Operation::find($id);
        if (!$seed || !self::candidate($seed)) { return false; }
        return FreshTransaction::run(static function()use($seed,$clock):bool {
            $l=HoldingLocks::take($seed->domain);$op=$l['operations']->firstWhere('id',$seed->id);$now=$clock->now();
            if (!$op || !self::candidate($op)) { return false; }
            $retry = AcquisitionResult::continuation($op, true);
            if ($retry?->lane !== AcquisitionLane::PriceWait || !$retry->due($now)) { return false; }
            $policy=ContactStepRetries::released($op,'registrar_price_increased',$now);
            if($policy===null){return false;}
            try{
                app(AccountBindings::class)->requireProcessingLocked($l['server'],$l['account']);
                HeldRelease::require($op,$l,$now);
            }catch(\Exception){return false;}
            if (HeldRelease::release($op, $l, $clock) !== AcquisitionAdmissionOutcome::Applied) { return false; }
            Operations::apply($op, OperationEvent::Note, ['policy'=>$policy]);
            return true;
        });
    }
}
