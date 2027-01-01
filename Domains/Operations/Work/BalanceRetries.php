<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Work;
use Paymenter\Extensions\Servers\Domains\Data\{Action, Disposition, DriverResult, Money, RequestContext};
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, BalanceReads, WriteMoney};
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\DailyLimit, Contract\ReadDeferred, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactProfileHold;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\{ObligationAlerts, StaffAlert};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAdmission, AcquisitionLane, AcquisitionResult, AcquisitionRetryProof, OperationEvent, Operations};
/** Scheduling and the cheap first read. Readmission itself belongs to OperationClaims' ordered financial locks. */
final class BalanceRetries
{
    public const BALANCE_CODES=['registrar_balance_insufficient','usd_balance_required','enom_test_transfer_usd_balance_required'];
    /** A failed read or missing price proves nothing about the order, so it retries here before anyone is asked. */
    public const READ_CODES=['registrar_read_failed','registrar_price_missing'];
    public const READ_LIMIT=6;
    /** Then a paid registration whose check got no reply keeps checking at the six-hour cap for two more days. */
    public const READ_RECOVERY_LIMIT=self::READ_LIMIT+8;
    /** Past those, a failed read keeps trying daily: reading changes nothing at the registrar, so code heals it, not staff.
     * Each try runs the full fresh preflight, so a price or name that really changed still meets its own refusal. */
    public const DAILY_WAIT=86400;
    public const DAILY_LIMITS=[DailyLimit::Calls->value, DailyLimit::Spend->value];
    private const DAILY_LIMIT_RECHECK = 900;
    public const INITIAL_CODES=[...self::BALANCE_CODES,...self::READ_CODES,...self::DAILY_LIMITS];
    /** The account stopped accepting orders after a worker claimed this one and before anything was sent. That says nothing
     * about the order, so it gets one fresh look. */
    public const ACCEPTANCE_CODE='write_acceptance_required';
    public const REVIEW_CODES=['balance_retry_funding_changed','balance_retry_authority_changed','balance_retry_setup_changed'];
    public const CODES=[...self::INITIAL_CODES,...self::REVIEW_CODES,'write_rate_limited','processing'];
    public const MESSAGE='The registrar balance is too low to send this order, so add funds.';
    /** The account's bell for an order that waits for funds, and the page it opens. */
    public const BELL='Registrar balance is too low';
    public const ACCOUNT_PAGE='filament.admin.pages.registrar-account';
    /** Work needing locked admission or diagnosis, even if its current proof can no longer authorize sending. */
    public static function pending(Operation $op): bool
    {
        return $op->state === 'held' && AcquisitionResult::continuation($op)?->lane === AcquisitionLane::BalanceWait;
    }
    public static function acceptanceHold(Operation $op): bool
    {
        return $op->state==='held'&&$op->safe_code===self::ACCEPTANCE_CODE&&!isset($op->policy['balance_retry']['window_at'])
            &&($prior=$op->acquisitionAttemptFacts())!==null&&!$prior->sealed()&&AcquisitionRetryProof::releasedForReadmission($op,$prior)
            &&($op->action!=='register'||!AcquisitionRetryProof::catalogueRetry($op));
    }
    /** The probe belongs to the admitted automatic lane. */
    public static function active(Operation $op): bool
    {
        return AcquisitionResult::continuation($op)?->lane === AcquisitionLane::BalancePurchase;
    }
    public static function owns(Operation $op): bool
    {
        return AcquisitionResult::continuation($op)?->lane?->ownsBalance() === true;
    }
    public static function dailyLimit(Operation $op): bool
    { return in_array($op->safe_code, self::DAILY_LIMITS, true); }

    /** Only a scheduled daily wait is queued. A limit code alone does not rule out a manual hold, and neither does a schedule that can't be read. */
    public static function waitingForDailyLimit(Operation $op): bool
    { try { return self::dailyLimit($op) && self::pending($op); } catch (\Illuminate\Contracts\Encryption\DecryptException) { return false; } }

    private static function reads(Operation $op): int {return (int)($op->policy['read_retries']??0);}
    /** Only a check with no reply at all shows a passing outage, and only the automatic chain continues: a staff retry or a final stop stays manual. */
    private static function slowReads(Operation $op,int $reads): bool
    {
        return $reads<self::READ_RECOVERY_LIMIT&&$op->action==='register'&&$op->funding_basis==='paid_invoice'
            &&$op->safe_code==='registrar_read_failed'&&($op->policy['read_failure']['cause']??null)==='no_reply'
            &&AcquisitionResult::window($op)?->origin===AcquisitionAdmission::Balance->value;
    }
    public static function candidate(Operation $op): bool
    { return self::pending($op)&&AcquisitionRetryProof::balanceAdmissionReason($op)===null; }
    /** A local pause keeps a failed read on its automatic retry, including for transfers. */
    private static function readHold(Operation $op): bool
    { return in_array($op->safe_code,self::READ_CODES,true)||self::reads($op)>0&&$op->safe_code==='write_rate_limited'; }
    /** Transfers retry failed reads and local daily limits, except Enom TEST transfers, which also wait for TEST funds. */
    private static function supported(Operation $op): bool
    {
        return $op->action==='register'||$op->action==='transfer'&&(self::readHold($op)||in_array($op->safe_code,self::DAILY_LIMITS,true)
            ||$op->safe_code==='write_rate_limited'&&self::active($op)
            ||Profiles::of($op->registrar_key)?->testTransfersWaitForFunds
            &&Account::where('server_id',$op->server_id)->value('environment')==='test');
    }
    /** Called with the domain and operation locked, after a definitely-unsent finish. */
    public static function held(Operation $op,\DateTimeImmutable $now,?Money $cost=null,bool $confirmedShortfall=false): bool
    {
        if ((!in_array($op->safe_code, [...self::INITIAL_CODES, ...self::REVIEW_CODES, 'write_rate_limited'], true)
                && !self::acceptanceHold($op))
            || !self::supported($op) || !AcquisitionRetryProof::balanceRefusalRetryable($op)) { return false; }
        $retry=BalanceRetry::held($op,$now,$cost);
        // A local pause preserves the streak (Operations::apply) and uses the normal backoff.
        // Only a failed registrar check can advance the count or schedule a daily retry.
        $policy=[...$op->policy,'balance_retry'=>$retry->record];
        $delay=$retry->delay();
        if(in_array($op->safe_code,self::READ_CODES,true)){
            $reads=$policy['read_retries']=self::reads($op)+1;
            if($reads===1){$policy['read_since']=$now->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);}
            if($reads>=self::READ_LIMIT&&!self::slowReads($op,$reads)){$delay=self::DAILY_WAIT;}
        }
        Operations::apply($op, OperationEvent::Note, ['policy'=>$policy]);
        $due = $now->getTimestamp() + $delay;
        if (self::dailyLimit($op)) {
            $reset = $now->setTimezone(new \DateTimeZone('UTC'))->modify('tomorrow')->getTimestamp();
            $due = min($now->getTimestamp() + self::DAILY_LIMIT_RECHECK, $reset);
        }
        AcquisitionResult::schedule($op, AcquisitionLane::BalanceWait, $due, $confirmedShortfall ? $now : null);
        // A read that keeps retrying asks nothing of staff; the request page shows what failed, its tries and the next try.
        if(self::dailyLimit($op)||self::readHold($op)||$retry->cost===null&&$op->safe_code!=='registrar_balance_insufficient'){return true;} // A stored check alone proves no shortfall.
        // One durable alert for this hold, regardless of retry count.
        ObligationAlerts::record($op->domain,'operation_review',$now->getTimestamp(),(int)$op->id);
        // One bell for the account, once for this order: when it starts to wait for funds and no other order of the account does.
        [$id,$server]=[(int)$op->id,(int)$op->server_id];
        if(!in_array($op->safe_code,self::BALANCE_CODES,true)||self::waiting($server,$id)){return true;}
        $key='balance-hold:'.$op->operation_key.':'.$op->authority_generation.':'.$retry->record['held_at'];
        $line='An order on '.(\App\Models\Server::whereKey($server)->value('name')?:'the registrar account').' needs funds.';
        StaffAlert::afterCommit(static fn()=>StaffAlert::send(self::BELL,$line,self::ACCOUNT_PAGE,deliveryKey:$key,parameters:['account'=>$server]),['operation_id'=>$id]);
        return true;
    }
    /** Whether an order on this account, other than $except, is held for registrar funds. */
    public static function waiting(int $server,?int $except=null): bool
    { return Operation::where('server_id',$server)->where('state','held')->whereIn('safe_code',self::BALANCE_CODES)->when($except!==null,static fn($q)=>$q->whereKeyNot($except))->exists(); }
    /** Our own rate guard proves nothing was sent, so nobody needs to act: it waits on the same timed retry as a balance hold. Called locked. */
    public static function rateHeld(Operation $op,\DateTimeImmutable $now): void
    {
        if ($op->safe_code !== 'write_rate_limited' || !self::supported($op) || BalanceRetry::from($op) !== null
            || !AcquisitionRetryProof::capacityRetry($op) || !($window = AcquisitionResult::window($op))
            || in_array($window->origin, [AcquisitionAdmission::TestCapacity->value, AcquisitionAdmission::StaffRelease->value], true)) { return; }
        // A contact step that sent nothing has no balance question; its bounded retries own it (ContactStepRetries).
        if(ContactProfileHold::unsent($op,retry:true)){return;}
        Operations::apply($op, OperationEvent::Note, ['policy'=>[...$op->policy,'balance_retry'=>BalanceRetry::held($op,$now,null)->admitted($op,$now)->record]]);
        self::held($op,$now);
    }
    /** Retry windows may advance only on locked held-to-queued admission; sent authority is retained. */
    public static function guard(Operation $op): void
    {
        $old=$op->getOriginal('policy')['balance_retry']??null;$next=BalanceRetry::from($op);
        if($old===null){return;}
        if(!$next){throw new \DomainException('System retry authority is retained.');}
        $firstClaim=$old['claim_key']===null&&$old['request_fingerprint']===null&&$op->getOriginal('state')==='queued'&&$op->state==='queued'&&$op->isDirty('transition_revision')
            && $op->acquisitionWorker !== null && $next->record['claim_key'] !== null;
        foreach(['type','operation_key','generation','claim_key','request_fingerprint','held_at'] as $key){
            if($firstClaim&&in_array($key,['claim_key','request_fingerprint'],true)){continue;}
            if($old[$key]!==$next->record[$key]){throw new \DomainException('Original system retry identity is frozen.');}
        }
        if($old['tries']!==$next->record['tries']||$old['window_at']!==$next->record['window_at']){
            if($op->getOriginal('state')!=='held'||$op->state!=='queued'||$next->record['tries']!==min(1000000,$old['tries']+1)
                ||$next->window===null||$old['window_at']!==null&&$next->window<new \DateTimeImmutable($old['window_at'])){
                throw new \DomainException('System retry window requires readmission.');
            }
        }
        if ($old['cap_refusal'] !== $next->record['cap_refusal']
            || $op->acquisitionAttempt()?->sealed() && $old !== $next->record) {
            throw new \DomainException('Sealed system retry authority is frozen.');
        }
    }
    /** Use the last fresh quote only to stop early. A positive result still needs the full fresh preflight. */
    public static function probe(Operation $op, AccountBindings $bindings, RequestContext $context, Action $action): ?DriverResult
    {
        if (!self::active($op)) { return null; }
        $reader = $bindings->acquisitionPreflightReader($context->binding, $action);
        $retry=BalanceRetry::from($op);if(!$retry){return null;}
        $balance=BalanceReads::read($reader,$context,'preflight');$funds=$balance->evidence()->balance;
        $context->binding->requireMatch($balance->binding);
        if($balance->disposition!==Disposition::Accepted||$funds?->currency!=='USD'){
            if(self::reads($op)>0){throw WriteHeld::readFailed('balance',$balance,$funds&&$balance->disposition===Disposition::Accepted?'not_usd':null);}
            throw new ReadDeferred('Balance retry read unavailable.');
        }
        // Reprice when backoff reaches its six-hour cap; an old high quote must not starve an affordable order.
        // Even an empty account reprices at the cap. Fresh preflight reads retain their normal budgets.
        $cost=$retry->cost??new Money('0.000001','USD');
        if($retry->delay()<21600&&!WriteMoney::sufficient($funds,$cost)){throw new WriteHeld('registrar_balance_insufficient',$retry->cost);}
        return $balance;
    }
}
