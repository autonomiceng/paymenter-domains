<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native send bounds with local provider responses.
declare(strict_types=1);
require __DIR__.'/Support/management-send-bound.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{ManagementEvidenceKind, OperationAttempts, OperationSchema};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementEvidence};
// Staff reviews read sealed operations without replaying their mutation.
require __DIR__.'/Support/staff-panel.php';
$staff=staffUser(['admin.domains.view','admin.domains.operations.recheck']);
app()->instance(DomainManagement::class,$management);
$staffRun=static function($op,?string $key=null)use($staff,$clock):string{
    $review=\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::class;
    $key??=$review::ticket($staff->id,$op->domain_id,$op->id,'recheck',$review::stamp($op->fresh(),$op->domain->fresh()),$clock);
    (new \Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations($clock))->run($staff,$op->domain_id,$op->id,'recheck',$key,'Review retained management result');
    return $key;
};
// Port resolution belongs to the same one-use audited read as provider observation.
[$portDomain,$portDriver,$portOp]=$uncertain('bound-port-failure');
$review=\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::class;
$portKey=$review::ticket($staff->id,$portOp->domain_id,$portOp->id,'recheck',$review::stamp($portOp->fresh(),$portOp->domain->fresh()),$clock);
app()->instance(\Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts::class,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts(static function(){throw new DomainException('Offline owner port unavailable');}));
$beforePort=count($state->calls);
commerceReject(fn()=>$staffRun($portOp,$portKey));
$portAudit=$portOp->fresh()->policy['staff_actions']??[];
same(['read_requested','read_failed'],array_column($portAudit,'phase'),'Port resolution failure is audited in one read');
same($beforePort,count($state->calls),'Port resolution failure sends nothing');
commerceReject(fn()=>$staffRun($portOp,$portKey));
same($portAudit,$portOp->fresh()->policy['staff_actions'],'Failed port ticket cannot be replayed');
// A frozen automatic correction survives a long outage after its fast-read budget is spent.
[$d,$driver,$original]=$holding(placeholderComFixtureName('bound-auto-recovery-placeholder.com'),\Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence::observed(['ns1.example.com','ns2.example.com'],'enom_getdns',$clock->now()));
$state->renew=true;$state->apply=false;
$driver=new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($driver->capabilities()->binding,
    static function($origin,$command,$parameters,$timeout)use($exchange,$state):string{
        $reply=$exchange($origin,$command,$parameters,$timeout);
        if($command==='GetRenew'&&$state->fault==='GetRenew'){throw new RuntimeException('Offline Enom outage');}
        return $reply;
    });
$original->update(['policy'=>[...$original->policy,'reconciliation'=>[...($original->policy['reconciliation']??[]),'observed_corrections'=>['auto_renew']]]]);
$op=\Paymenter\Extensions\Servers\Domains\Management\Changes\CorrectionWork::produce($d,$management,$driver);
same('auto_renew_off',$op->action,'Automatic correction uses the frozen authorization');
$state->fault='GetRenew';$management->run($op->id,$driver);
for($i=1;$i<20;$i++){ $delay=$i===1?60:min(21600,300*2**min(7,$i-2)); same([null,null,'management_read'],array_map(fn($s)=>\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates::handler($op->fresh(),$clock->now()->modify('+'.$s.' seconds'),true,true),[0,$delay-1,$delay]),'Management read reservation paces wakes');$management->reconcile($op->id,$driver);}
$sealed=managementEvidence($op->fresh());$funding=MoneyFacts::evidence($op->fresh());$payload=$op->fresh()->payload;
$clock->instant=$clock->now()->modify('+6 hours');$before=count($state->calls);
$state->fault = '';
same('uncertain', $management->reconcile($op->id,$driver)->state, 'Slow status read can leave the correction unconfirmed');
same($before+2,count($state->calls),'Exhausted automatic correction still makes a slow status read');
$lastRecoveryRead = $op->fresh()->managementAttempt()->recoveryRead;
same([1, $op->operation_key], [$lastRecoveryRead['recovery_number'], $lastRecoveryRead['operation_key']],
    'The saved readback belongs to the first recovery of this operation');
$state->fault = 'GetRenew';
app()->instance(\Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts::class,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts(static fn()=>$driver));
$before=count($state->calls);
try{$staffRun($op);expect(false,'Recent slow read must throttle Check status');}
catch(\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused $e){expect(str_contains($e->getMessage(),'Try again'),'Throttled staff check gives the next step');}
same($before,count($state->calls),'Staff cannot hammer an exhausted request');
$clock->instant=$clock->now()->modify('+15 minutes');$before=count($state->calls);
try{$staffRun($op);expect(false,'Outage must not be reported as Status checked');}
catch(\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused $e){expect(str_contains($e->getMessage(),'15 minutes'),'Failed staff read gives a plain retry step');}
same($before+2,count($state->calls),'Spaced Check status performs a real read after the fast budget');
$snapshot = $op->fresh()->managementAttempt();
same([2, $lastRecoveryRead], [$snapshot->recovery['number'], $snapshot->recoveryRead],
    'A failed reservation advances the count and keeps the last completed recovery read');
$recoveryRows = DB::table(OperationSchema::EVIDENCE)->where('operation_id', $op->id)
    ->where('kind', ManagementEvidenceKind::ReserveRead->value)->where('outcome', 'recovery');
same(2, $recoveryRows->count(), 'Both recovery reservations remain in the audit trail');
$projected = DB::transaction(fn () => OperationAttempts::managementEvidence([$op->id], true)[$op->id]);
same(1, count(array_filter($projected, static fn ($row) => $row['kind'] === ManagementEvidenceKind::ReserveRead->value
    && $row['outcome'] === 'recovery')), 'The locked reader loads only the latest recovery reservation payload');
\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();
$queued=\Illuminate\Support\Facades\Queue::pushed(\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class)->count();
(new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch($clock))->enqueue($op->id,true);
same($queued,\Illuminate\Support\Facades\Queue::pushed(\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class)->count(),'Cooldown does not enqueue another read');
$clock->instant=$clock->now()->modify('+6 hours -1 second');$before=count($state->calls);
$management->reconcile($op->id,$driver);same($before,count($state->calls),'Automatic recovery waits six hours after any reserved read');
$clock->instant=$clock->now()->modify('+1 second');$state->fault='';$state->renew=false;
$other=new DomainManagement($bindings,$clock,new WriteFeatures(management:true),true);
$state->during=static function()use($other,$op,$driver,$state):void{
    $before=count($state->calls);$other->reconcile($op->id,$driver);same($before,count($state->calls),'Concurrent tick cannot reserve another slow read');
};
same('succeeded',$management->reconcile($op->id,$driver)->state,'Automatic correction resolves alone when registrar reads recover');
foreach($sealed as $field=>$value){if($field!=='readAt'){same($value,managementEvidence($op->fresh())[$field]??null,'Recovery retains original sealed evidence');}}
same($funding,MoneyFacts::evidence($op->fresh()),'Read recovery retains all funding');same($payload,$op->fresh()->payload,'Read recovery retains frozen authorized details');
same(1,count(array_filter($state->calls,fn($v)=>$v[0]==='SetRenew')),'Slow and staff recovery never resend the correction');
same(true,ManagementEvidence::resolved($op->fresh(),$d->fresh()),'Recovered correction releases management and renewal blocker');
same('queued',$submit($d,$driver,'lock',['locked'=>false])->state,'Management can continue after autonomous readback');
// A completed first history remains immutable while a spaced staff read resolves it.
[$d,$driver,$op]=$uncertain('bound-full-history-recovery');
for($i=1;$i<20;$i++){$management->reconcile($op->id,$driver);}
$history=$op->fresh()->managementAttempt()->reads;$clock->instant=$clock->now()->modify('+15 minutes');$state->locked=false;
app()->instance(\Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts::class,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts(static fn()=>$driver));
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
$budget=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock);
app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class,new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime);
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,$budget);
$binding=$driver->capabilities()->binding;$origin=\Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background;$lease=$budget->acquire($binding,$origin);$before=count($state->calls);
try{$staffRun($op);expect(false,'Busy account must not report Status checked');}
catch(\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused $e){expect(str_contains($e->getMessage(),'account are busy')&&str_contains($e->getMessage(),'15 minutes'),'Busy account explains when to try again');}
same($before,count($state->calls),'Recovery respects the normal account read budget');$budget->release($binding,$origin,$lease);
$clock->instant=$clock->now()->modify('+15 minutes');$before=count($state->calls);$staffRun($op);
same($before+2,count($state->calls),'Spaced staff check reads beyond a full completed history');
same($history,$op->fresh()->managementAttempt()->reads,'The first twenty completed reads stay immutable');
same('succeeded',$op->fresh()->state,'Staff read can settle the sealed request after the fast limit');
same(true,ManagementEvidence::resolved($op->fresh(),$d->fresh()),'Latest recovery read supplies completion proof');
commerceReject(fn()=>operationWrite($op->fresh(),['completed_at'=>null]));
$nativeSuccessful = true;
echo "Management send seal and paced read recovery: fast bounds, six-hour automatic checks, spaced staff checks and immutable history passed.\n";
