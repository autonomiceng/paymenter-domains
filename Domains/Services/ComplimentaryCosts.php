<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAdmission, AcquisitionAttempt, AcquisitionResult, AcquisitionRetryProof, OperationWriter, StepKey};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
/** A price increase never expands an issued account grant without an audited staff approval. */
final class ComplimentaryCosts
{
    public static function cap(Operation $op,string $usual):string
    {
        $approved=DB::table('domains_complimentary_approvals')->where('operation_id',$op->id)->orderByDesc('id')->value('amount');
        if($approved===null||WriteMoney::compare($approved,$usual)<=0){return $usual;}
        [$whole,$fraction]=explode('.',$approved);return $whole.'.'.(rtrim($fraction,'0')?:'0');
    }
    public static function require(Operation $op,Money $cost,string $usual):void
    {
        if(!isset($op->policy['account_complimentary'])||WriteMoney::compare($cost->amount,self::cap($op,$usual))<=0){return;}
        $save=static function()use($op,$cost,$usual):void {
            $row=Operation::whereKey($op->id)->lockForUpdate()->firstOrFail();
            $row->update(['policy'=>[...$row->policy,'complimentary_cost_review'=>['amount'=>$cost->amount,'usual'=>$usual]]]);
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
        $need=self::need($op,$canApprove);
        return $need===null?null:$need.' Nothing is charged until approval.';
    }
    /** Release hold only retries a held cost: without an approval the same registrar cost holds it again. */
    public static function awaitingApproval(Operation $op):bool
    {
        try {
            return isset($op->policy['account_complimentary']) && self::unapproved($op)
                && AcquisitionResult::admissionOpen($op, app(Clock::class)->now());
        }
        catch (\Throwable) { return false; }
    }
    /** What is wrong and the one next step, for a held complimentary request whose registrar cost is above the usual. */
    public static function need(Operation $op,bool $canApprove=false):?string
    {
        $review=$op->policy['complimentary_cost_review']??null;
        $next=$canApprove?'Use Approve registrar cost to continue.':'Ask staff with domain cost, management and funding permissions to approve this cost.';
        return self::awaitingApproval($op)?'Needs approval: registrar cost $'.$review['amount'].' is above the usual $'.$review['usual'].'. '.$next:null;
    }
    /** A held cost review whose amount is still above the effective cap: an earlier approval of at least this amount already
     * lets release send. An unreadable comparison still needs approval. */
    private static function unapproved(Operation $op):bool
    {
        $review=$op->policy['complimentary_cost_review']??null;
        if($op->state!=='held'||$op->safe_code!=='registrar_price_increased'||!$review){return false;}
        try{return WriteMoney::compare((string)$review['amount'],self::cap($op,(string)$review['usual']))>0;}catch(\Throwable){return true;}
    }
    private static function unsealed(Operation $op): bool
    {
        return match (true) {
            $op->action === 'renew' => RenewalAttempt::of($op)->unsealed(),
            AcquisitionAttempt::key($op->action) !== null => AcquisitionRetryProof::unsealed($op),
            default => ($op->attempt['seal'] ?? 'absent') === 'absent' && !isset($op->attempt['execution']),
        };
    }
    public static function approve(int $id,User $actor,string $amount,string $reason,Clock $clock):void
    {
        OperationClaims::outside();$seed=Operation::findOrFail($id)->domain;$reason=trim($reason);
        FreshTransaction::run(static function()use($seed,$id,$actor,$amount,$reason,$clock):void {
            $l=HoldingLocks::take($seed,(int)$actor->id);$op=$l['operations']->firstWhere('id',$id);
            $staff=$l['staff'];$review=$op?->policy['complimentary_cost_review']??null;
            if(!$staff?->hasPermission('admin.domains.fund')||!$staff->hasPermission('admin.domains.manage')||!$staff->hasPermission('admin.domains.costs')||$reason===''||strlen($reason)>500
                ||!$review||$review['amount']!==$amount||!self::unapproved($op)||!isset($op->policy['account_complimentary'])
                ||!self::unsealed($op)||isset($op->cost['actual'])){throw new \DomainException('Current unsent registrar cost approval required.');}
            ComplimentaryAccounts::require($op->policy['account_complimentary'],(int)$l['domain']->user_id);
            $approve = static fn (\DateTimeImmutable $at): int => (int) DB::table('domains_complimentary_approvals')->insertGetId([
                'operation_id'=>$id, 'actor_id'=>$staff->id, 'amount'=>$amount, 'reason'=>$reason,
                'created_at'=>ComplimentaryAccounts::stamp($at), 'time_zone'=>ComplimentaryAccounts::ZONE,
            ]);
            $queue = static function (\DateTimeImmutable $at) use ($op, $staff, $reason): bool {
                $policy = $op->policy;
                $policy['staff_actions']=[...($policy['staff_actions']??[]),['action'=>'release','phase'=>'completed','operation_key'=>$op->operation_key,
                    'generation'=>$op->authority_generation,'actor_id'=>$staff->id,'reason'=>$reason,'at'=>$at->format(DATE_ATOM),
                    'before'=>['state'=>'held','reason'=>'registrar_price_increased'],'after'=>['state'=>'queued','reason'=>null]]];
                return $op->update(['state'=>'queued','safe_code'=>null,'lease_expires_at'=>null,'policy'=>$policy]);
            };
            if (AcquisitionAttempt::key($op->action)) {
                AcquisitionResult::admit($op, AcquisitionAdmission::CostApproval, AcquisitionResult::revision($op),
                    $op->acquisitionAttemptFacts()?->token, $clock, $queue, approve: $approve)->requireApplied();
            } else {
                $now = $clock->now();
                $approve($now);
                OperationWriter::at($now)->releaseCurrent($id, StepKey::renew());
                $queue($now);
            }
        });
    }
}
