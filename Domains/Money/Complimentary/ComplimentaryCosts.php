<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Complimentary;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Operations\Authority\AcquisitionAdmission, Operations\Authority\AcquisitionAttempt, Operations\Authority\AcquisitionResult, Operations\Authority\AcquisitionRetryProof, Operations\Authority\OperationWriter, Operations\Authority\StepKey};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, OperationEvent};
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
/** A price increase never expands an issued account grant without an audited staff approval. */
final class ComplimentaryCosts
{
    public static function cap(Operation $op,string $usual):string
    {
        $approvals=array_column($op->policy['staff_actions']??[],'approved_cost');$approved=$approvals?end($approvals):null;
        if($approved===null||WriteMoney::compare($approved,$usual)<=0){return $usual;}
        [$whole,$fraction]=explode('.',$approved);return $whole.'.'.(rtrim($fraction,'0')?:'0');
    }
    public static function require(Operation $op,Money $cost,string $usual):void
    {
        if(!isset($op->policy['account_complimentary'])||WriteMoney::compare($cost->amount,self::cap($op,$usual))<=0){return;}
        $save=static function()use($op,$cost,$usual):void {
            $row=Operation::whereKey($op->id)->lockForUpdate()->firstOrFail();
            Operations::apply($row, OperationEvent::Note, ['policy'=>[...$row->policy,'complimentary_cost_review'=>['amount'=>$cost->amount,'usual'=>$usual]]]);
        };
        if(DB::transactionLevel()===0){DB::transaction($save);}else{$save();}
        throw new WriteHeld('registrar_price_increased',$cost);
    }
    /** Exact unsent acquisition claim retained by a completed cost approval, including NameSilo. */
    public static function readmitted(Operation $op):bool
    {
        return $op->state === 'queued' && $op->safe_code === null
            && AcquisitionResult::window($op)?->origin === AcquisitionAdmission::CostApproval->value;
    }
    /** The red notice on the domain page. need() is its first two sentences, the request reason everywhere else. */
    public static function message(Operation $op,bool $canApprove=false):?string
    {
        $need=self::need($op,$canApprove,onDomain:true);
        return $need===null?null:$need.' Nothing is charged until approval.';
    }
    /** Release hold only retries a held cost: without an approval the same registrar cost holds it again. */
    public static function awaitingApproval(Operation $op,?\DateTimeImmutable $now=null):bool
    {
        try {
            return isset($op->policy['account_complimentary']) && self::unapproved($op) && !isset($op->cost['actual'])
                && (AcquisitionAttempt::key($op->action) !== null ? AcquisitionRetryProof::unsealed($op) : $op->action === 'renew' && RenewalAttempt::of($op)->unsealed())
                && AcquisitionResult::admissionOpen($op, $now??app(Clock::class)->now());
        }
        catch (\Exception) { return false; }
    }
    /** What is wrong and the one next step, for a held complimentary request whose registrar cost is above the usual. */
    public static function need(Operation $op,bool $canApprove=false,bool $onDomain=false):?string
    {
        $review=$op->policy['complimentary_cost_review']??null;
        $next=$canApprove?($onDomain?'Use Approve registrar cost to continue.':'Approve it on the domain page.'):'Ask staff with domain cost, management and funding permissions to approve this cost.';
        return self::awaitingApproval($op)?'Needs approval: registrar cost '.MoneyDisplay::exact((string)$review['amount']).' is above the usual '.MoneyDisplay::exact((string)$review['usual']).'. '.$next:null;
    }
    /** A held cost review whose amount is still above the effective cap: an earlier approval of at least this amount already
     * lets release send. An unreadable comparison still needs approval. */
    private static function unapproved(Operation $op):bool
    {
        $review=$op->policy['complimentary_cost_review']??null;
        if($op->state!=='held'||$op->safe_code!=='registrar_price_increased'||!$review){return false;}
        try{return WriteMoney::compare((string)$review['amount'],self::cap($op,(string)$review['usual']))>0;}catch(\Throwable){return true;}
    }
    public static function approve(int $id,User $actor,string $amount,string $reason,Clock $clock):void
    {
        OperationClaims::outside();$seed=Operation::findOrFail($id)->domain;$reason=trim($reason);StaffReason::require($reason);
        FreshTransaction::run(static function()use($seed,$id,$actor,$amount,$reason,$clock):void {
            $l=HoldingLocks::take($seed,(int)$actor->id);$op=$l['operations']->firstWhere('id',$id);
            $staff=$l['staff'];$review=$op?->policy['complimentary_cost_review']??null;
            $purchase = $op && AcquisitionAttempt::key($op->action) !== null;
            if(!$staff?->hasPermission('admin.domains.fund')||!$staff->hasPermission('admin.domains.manage')||!$staff->hasPermission('admin.domains.costs')
                ||!$review||$review['amount']!==$amount||!self::awaitingApproval($op,$clock->now())){throw new \DomainException('Current unsent registrar cost approval required.');}
            ComplimentaryAccounts::require($op->policy['account_complimentary'],(int)$l['service']->user_id);
            $approve = static fn (\DateTimeImmutable $at): array => ['action'=>'release','phase'=>'completed','operation_key'=>$op->operation_key,
                'generation'=>$op->authority_generation,'actor_id'=>$staff->id,'reason'=>$reason,'at'=>$at->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM),'approved_cost'=>$amount,
                'before'=>['state'=>'held','reason'=>'registrar_price_increased'],'after'=>['state'=>'queued','reason'=>null]];
            $queue = static function (\DateTimeImmutable $at) use ($op, $approve): array {
                $policy = $op->policy;
                $policy['staff_actions']=[...($policy['staff_actions']??[]),$approve($at)];
                return ['safe_code'=>null,'policy'=>$policy];
            };
            if ($purchase) {
                AcquisitionResult::admit($op, AcquisitionAdmission::CostApproval, $op->acquisitionAttemptFacts()?->token, $clock, $queue, approve: $approve)->requireApplied();
            } else {
                $now = $clock->now();
                OperationWriter::at($now)->releaseCurrent($id, StepKey::renew());
                Operations::apply($op, OperationEvent::Release, $queue($now));
            }
        });
    }
}
