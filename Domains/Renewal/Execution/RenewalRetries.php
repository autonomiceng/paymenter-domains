<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Execution;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    OperationAttempts, OperationClaims, OperationEvent, Operations, OperationWriter, StepKey, Transition,
};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\{FundsWaits, RenewalFunding};
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
/** A new attempt on the SAME renewal line and paid debt, only after the sealed attempt's retained local refusal. */
final class RenewalRetries
{
    /** Registrar retries after the first sealed attempt. */
    public const LIMIT = 3;
    public static function candidate(Operation $op): bool
    {return $op->action==='renew'&&$op->state==='held'&&$op->safe_code==='renewal_definitely_unsent';}
    /** Releases the refused attempt and returns the renewal to the queue; the next worker claims a fresh attempt. */
    public static function recover(int $id,Clock $clock): Operation
    {
        OperationClaims::outside();$seed=Operation::findOrFail($id)->domain()->firstOrFail();
        return FreshTransaction::run(function()use($seed,$id,$clock):Operation{
            $l=HoldingLocks::take($seed);$op=$l['operations']->firstWhere('id',$id);
            if(!self::candidate($op)||$op->funding_basis!=='paid_invoice'||$op->base_expires_at<=$clock->now()||FundsWaits::elapsed($op,$clock->now())
                ||$op->returnDecided()||isset($op->policy['enom_answer'])||OperationAttempts::sealedCount($id,StepKey::renew(),true)>self::LIMIT){return $op;}
            try{
                $attempt=RenewalAttempt::of($op);$sealed=$attempt->attempt();
                if(!$sealed||!$attempt->locallyRefused()||$attempt->sentAt()>$clock->now()->modify('-15 minutes')){return $op;}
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
