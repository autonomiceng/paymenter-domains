<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceScope;
use App\Models\User;
use Illuminate\Support\Facades\{Crypt,DB};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionAttempt, OperationAttempts, OperationClaims, OperationEvent, Operations, ProfileAttempt,
    PurchaseFinalAnswer,
};
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Operations\OperationFailure;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{SavedCheck, SavedReconciliation};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactProfileHold;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalProof, RenewalReplacements};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns, RefundProof, ReturnOutcome};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ChangeRequest;
/** One-use, actor/action/domain-bound review. All mutation checks run under the writer's locks. */
final class StaffOperationReview
{
    /** Check status covers both a fresh read (recheck) and restarting reads after the read limit (resume_reads). */
    public const ACTIONS=['recheck'=>'Check status','resume_reads'=>'Check status','resume_observation'=>'Resume sync',
        'hold'=>'Put on hold','release'=>'Release hold','disposition'=>'Close request','mark_failed'=>'Mark as failed',
        'approve_charge'=>'Approve captured charge','refund'=>'Cancel and refund','credit'=>'Retry refund','replacement'=>RenewalReplacements::ALLOW];
    public const CHANGED='This request changed. Reload the page and try again.';
    private array $before=[];
    private array $verifiedTicket=[];
    public function __construct(public readonly int $actorId, public readonly int $domainId, public readonly int $operationId,
        public readonly string $action, private readonly string $ticket, public readonly string $reason, private readonly Clock $clock) {}
    public static function permission(string $action): string
    { if(!isset(self::ACTIONS[$action])){throw new StaffReviewRefused('Unknown review action.');} return 'admin.domains.operations.'.$action; }
    public static function stamp(Operation $op,Domain $d): string
    {
        $attempt = match (true) {
            $op->action === 'renew' => OperationAttempts::stamp([(int) $op->id]),
            AcquisitionAttempt::key($op->action) !== null && $op->exists => [$op->acquisitionAttemptFacts()?->token,
                ...((ProfileAttempt::applies($op) && ($profile = OperationAttempts::profileStamp([(int) $op->id]))) ? [$profile] : [])],
            default => null,
        };
        $snapshot = [RenewalProof::stampRow($op), $d->getRawOriginal()];
        if ($attempt !== null) { $snapshot[] = $attempt; }
        if ($op->state === 'rejected' && AcquisitionAttempt::key($op->action) !== null) {
            $lock = DB::transactionLevel() > 0;
            $facts = PurchaseFinalAnswer::attempt($op, $lock);
            $snapshot[] = [$facts?->token, $facts?->purchaseEvidence->revision, RefundProof::purchaseReturn($op, $d)];
        }
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }
    public static function ticket(int $actor,int $domain,int $op,string $action,string $stamp,Clock $clock): string
    {
        return Crypt::encryptString(json_encode(['actor'=>$actor,'domain'=>$domain,'operation'=>$op,'action'=>$action,'stamp'=>$stamp,
            'key'=>bin2hex(random_bytes(16)),'until'=>$clock->now()->getTimestamp()+900],JSON_THROW_ON_ERROR));
    }
    public function check(array $l): void
    {
        if(DB::transactionLevel()!==1){throw new \LogicException('Staff review requires the outer writer transaction.');}
        InvoiceScope::requireFull($l); // The review stamp covers the full holding scope.
        $staff=$l['staff']??null; $op=$l['operations']->firstWhere('id',$this->operationId); $d=$l['domain'];
        if((int)$staff?->id!==$this->actorId){throw new StaffReviewRefused("You don't have permission to do this.");}
        self::requirePermission($staff,$this->action,$op);
        if($op?->state==='succeeded' && ($this->action!=='resume_observation' || !ObservationRecords::stopped($d))){
            throw new StaffReviewRefused($this->action==='resume_observation' ? 'Sync is already running.' : 'This request is already completed.');
        }
        // Credit eligibility reads the locked ledger.
        if($this->action==='credit'&&$op&&$op->returnDecided()){
            $money=InvoiceMoney::load($l,(int)$op->invoice_id);
            if(ReturnOutcome::of($op,$money)->pending()>0){throw new StaffReviewRefused('A payment return is still processing. Check its progress before retrying.');}
            if(ReceiptReturns::remainingLine($op,$money)===0){throw new StaffReviewRefused('This payment has already been returned. No further action is needed.');}
        }
        StaffReason::require($this->reason);
        if($op){$this->requireIdle($op);}
        $t=StaffHoldingReview::open($this->ticket,['actor'=>$this->actorId,'domain'=>$this->domainId,'operation'=>$this->operationId,'action'=>$this->action],
            $this->clock->now()->getTimestamp())??throw new StaffReviewRefused(self::CHANGED);
        if(!$op || (int)$d->id!==$this->domainId || $op->domain_id!==$d->id || $op->service_id!==$d->service_id
            || $op->server_id!==$d->server_id || $op->registrar_key!==$d->registrar_key || $op->account_fingerprint!==$d->account_fingerprint
            || $op->authority_generation!==$d->authority_generation || $op->authority_generation<1
            || !hash_equals($t['stamp'],self::stamp($op,$d))) { throw new StaffReviewRefused(self::CHANGED); }
        $history=self::requireHistory($op,$this->action);
        if(array_filter($history,fn($a)=>($a['key']??null)===$t['key'])){throw new StaffReviewRefused(self::CHANGED);}
        $this->verifiedTicket=$t; $this->before=self::state($op,$d);
    }
    /** Current role authority shared by offers and locked review; tickets stay write-boundary checks. */
    public static function requirePermission(?User $staff,string $action,?Operation $op): void
    {
        if(!$staff instanceof User || !$staff->hasPermission('admin.domains.view')
            || !$staff->hasPermission(self::permission($action))
            || (!in_array($action,['recheck','resume_reads','resume_observation'],true)&&!$staff->hasPermission('admin.domains.manage'))
            || (in_array($action,['refund','credit','replacement','approve_charge'],true)&&!$staff->hasPermission('admin.invoices.update'))
            || ($action==='approve_charge'&&(!$staff->hasPermission('admin.domains.costs')||!$staff->hasPermission('admin.domains.fund')))
            || ($action==='release'&&$op?->funding_basis==='complimentary'&&!$staff->hasPermission('admin.domains.fund'))) {
            throw new StaffReviewRefused("You don't have permission to do this.");
        }
    }
    public static function historyAvailable(Operation $op,string $action): bool
    {
        // Unreadable history offers nothing; the page shows its own notice and the writer refuses too.
        try { $history=$op->policy['staff_actions']??[]; } catch (\Illuminate\Contracts\Encryption\DecryptException) { return false; }
        $limit=in_array($action,['recheck','resume_reads','resume_observation'],true)?($action==='recheck'?88:89):99;
        return is_array($history)&&array_is_list($history)&&count($history)<=$limit;
    }
    public static function requireHistory(Operation $op,string $action): array
    {
        if(!self::historyAvailable($op,$action)){throw new StaffReviewRefused(self::CHANGED);}
        return $op->policy['staff_actions']??[];
    }
    /** A release that did not stick: every path back to held lands here, so History can say why. An order's first system hold keeps only its time
     * and reason, apart from staff_actions: that history is for staff, and its cap must not fill with system rows. Later holds stay out. */
    public static function noteReturn(Operation $op): void
    {
        if(!$op->isDirty('state')||$op->state!=='held'||$op->safe_code==='staff_review_required'){return;}
        $history=$op->policy['staff_actions']??[];$last=is_array($history)&&$history!==[]?end($history):null;
        $evidence=ContactProfileHold::holdEvidence($op);
        if($history===[]&&in_array($op->action,['register','transfer','renew'],true)&&!isset($op->policy['first_hold'])){$op->policy=[...($op->policy??[]),'first_hold'=>['reason'=>$op->safe_code,'at'=>now()->format(DATE_ATOM)]+$evidence];return;}
        if(!is_array($last)||($last['action']??null)!=='release'||count($history)>=100){return;}
        $history[]=['action'=>'engine_hold','phase'=>'completed','reason'=>$op->safe_code,'at'=>now()->format(DATE_ATOM),
            'operation_key'=>$op->operation_key,'generation'=>$op->authority_generation]+$evidence;
        $op->policy=[...$op->policy,'staff_actions'=>$history];
    }
    public static function liveLease(Operation $op,Clock $clock): bool
    { return Operations::claimLive($op, $clock->now()); }
    private function requireIdle(Operation $op): void
    {
        if(self::liveLease($op,$this->clock)){
            throw new StaffReviewRefused('This request is being sent. Try again in a few minutes.');
        }
    }
    public function record(array $l,string $phase='completed',?\Throwable $failure=null): void
    {
        if(!$this->before||DB::transactionLevel()!==1){throw new \LogicException('Missing locked review.');}
        $op=$l['operations']->firstWhere('id',$this->operationId)->fresh(); $d=$l['domain']->fresh(); $t=$this->verifiedTicket;
        $this->requireIdle($op);
        $history=$op->policy['staff_actions']??[];
        $actor=User::find($this->actorId);
        $purchaseReturn = $this->action === 'credit' && $phase === 'completed' ? ReceiptReturns::purchaseReview($op, $d) : null;
        $history[]=['key'=>$t['key'],'action'=>$this->action,'phase'=>$phase,'actor_id'=>$this->actorId,'actor_name'=>$actor?(trim($actor->first_name.' '.$actor->last_name)?:'Staff #'.$actor->id):null,'reason'=>$this->reason,
            'at'=>$this->clock->now()->format(DATE_ATOM),'operation_key'=>$op->operation_key,'generation'=>$op->authority_generation,
            'before'=>$this->before,'after'=>self::state($op,$d),
            ...($purchaseReturn === null ? [] : ['purchase_return' => $purchaseReturn]),
            ...($this->action === 'replacement' ? ['auto_renew_off' => RenewalStop::offReason($l)] : []),
            ...($this->action==='recheck'&&$phase==='read_finished'&&in_array($op->action,['register','transfer','renew'],true)?['check'=>SavedCheck::forHistory($op)]:[]),
            // A change's check keeps its result, so History says what the registrar showed.
            ...($this->action==='recheck'&&$phase==='read_finished'&&ChangeRequest::is($op)?['management_check'=>['outcome'=>match($op->state){'succeeded'=>'confirmed','rejected'=>'failed',default=>'unconfirmed'}]]:[]),...($failure?['safe_code'=>OperationFailure::code($failure)]:[])];
        Operations::apply($op, OperationEvent::Note, ['policy'=>[...($op->policy??[]),'staff_actions'=>$history]]);
        if($phase==='completed'){StaffOperationNotices::completed($op,$d,end($history));}
    }
    public function local(\Closure $write): mixed
    {
        OperationClaims::outside(); $seed=Domain::findOrFail($this->domainId);
        return FreshTransaction::run(function()use($seed,$write){$l=HoldingLocks::take($seed,$this->actorId);$this->check($l);
            $result=$write($l['operations']->firstWhere('id',$this->operationId),$l);$this->record($l,$this->action==='recheck'?'read_requested':'completed');return $result;});
    }
    public function read(\Closure $read): mixed
    {
        $this->local(fn()=>null); // Durable request audit and key consumption before provider I/O; no locks over reads.
        $failure=null;
        try { return $read(); }
        catch(\Throwable $error){$failure=$error;throw $error;}
        finally {
            DB::transaction(function()use($failure){ $d=Domain::whereKey($this->domainId)->lockForUpdate()->firstOrFail();
                $l=['domain'=>$d,'operations'=>HoldingNativeLocks::rows($d->operations()->getQuery())];$this->record($l,$failure?'read_failed':'read_finished',$failure); });
        }
    }
    /** The observation is hashed as stored: a damaged one must not close the way to a refund. */
    private static function state(Operation $op,Domain $d): array
    { return ['state'=>$op->state,'reason'=>$op->safe_code,'domain_status'=>$d->status,'credit_marker'=>$op->returnDecided(),
        'polls'=>SavedReconciliation::polls($op),'observation'=>hash('sha256',(string)$d->getRawOriginal('observation'))]; }
}
