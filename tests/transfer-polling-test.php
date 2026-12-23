<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Native funding/authority locks and the real read adapter are needed to prove automatic completion without another purchase.
require __DIR__.'/Support/transfer-completion-namesilo-fixture.php';
use Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{RuntimeComposition, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDispatch, RuntimeSchema, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountReadBudget, HistoryAcceptances, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{HistoryAcceptance, ReadDeferred};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
$op=$prepare('automatic-wait');
HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,8*86400,'namesilo_transfer_v1'));
$observe->status='Pending at Registry'; $sent=$state->calls;
for($i=0;$i<6;$i++){
    $before=count($observe->calls); $r=$reconcile->run($op->id);
    expect(count($observe->calls)>$before,'Expected pending transfer keeps checking beyond five polls');
    same(false,$r->policy['reconciliation']['staff_alert'],'Normal pending needs no staff action');
    $clock->instant=$clock->now()->modify('+12 hours');
}
$observe->status='Transfer Completed';
same('succeeded',$reconcile->run($op->id)->state,'Transfer completes automatically after the old poll stop');
same($sent,$state->calls,'Waiting and completion never resend the transfer');
// Restart/manual calls cannot defeat pacing; failed reservations retain their place in the schedule.
use Illuminate\Support\Facades\{DB,Queue};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\{TransferPolling,TransferReadBudget};
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Presentation\TransferNotice;
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
RuntimeSchema::install(); Queue::fake();
DB::table('domains_read_budgets')->delete();
$op=$prepare('held-automatic');HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,8*86400,'namesilo_transfer_v1'));
$observe->status='Domain is Locked';$observe->fault='reject';
$r=$reconcile->run($op->id);same('pending',$r->state,'Needs-action remains visible without resending');
same(true,$r->policy['reconciliation']['staff_alert'],'Old registrar action remains visible');
$calls=count($observe->calls);$early=$reconcile->run($op->id);same($calls,count($observe->calls),'Repeated manual check obeys durable backoff');
same('scheduled',$early->policy['status_check']['reason'],'Only the not-due return reports a scheduled deferral');
$clock->instant=new DateTimeImmutable('@'.$r->policy['reconciliation']['next_at']);
$offline=static fn()=>throw new LogicException('No additional send allowed');
$composition=RuntimeComposition::make($binding,$readBindings,$clock,new WriteFeatures(transfer:true),$accepted,new RenewalAcceptance($binding),
    new TransferPrecheck(new Rdap($offline)),new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Registration($binding,$profiles,$offline),$protocol,$offline,
    new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Management($binding,$offline),profiles:$profiles);
$ports=new RuntimePorts;$ports->register($binding->fingerprint,fn()=>$composition);
app()->instance(RuntimeDispatch::class,new RuntimeDispatch($clock));app()->instance(TransferInputs::class,$inputs);
$runtime=new RuntimeWork($clock,$ports);
$bindings->setProcessing($binding->serverId,false);$runtime->tickOperations();
expect(Queue::pushed(RunOperation::class)->contains(fn($job)=>$job->operationId===$op->id),'Held needs-action selected automatically while writes paused');
$observe->status='Transfer Completed';$observe->fault='';$runtime->operation($op->id);
same('succeeded',$op->fresh()->state,'Runtime completes held transfer while writes remain paused');
$bindings->setProcessing($binding->serverId,true,syntheticActivation());
// Subsequent independent checkout scenarios restart at the fixture instant.
$clock->instant=$now;
// No customer or staff event extends the original window, and a deadline is never negative proof.
DB::table('domains_read_budgets')->delete();
$op=$prepare('deadline');HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,8*86400,'namesilo_transfer_v1'));
$observe->status='Pending at Registry';$observe->fault='reject';$reads=[];
while($clock->now()->getTimestamp()<TransferPolling::deadline($op)){
    $reads[]=$clock->now()->getTimestamp();$r=$reconcile->run($op->id);
    $r=$op->fresh();$calls=count($observe->calls);$reconcile->run($op->id);same($calls,count($observe->calls),'Early duplicate does no I/O');
    $clock->instant=new DateTimeImmutable('@'.$r->policy['reconciliation']['next_at']);
}
$calls=count($observe->calls);$r=$reconcile->run($op->id);expect(count($observe->calls)>$calls,'Expiry performs a final bounded check');same('transfer_deadline_passed',$r->policy['reconciliation']['reason'],'Original seven-day deadline surfaces one exception');
same(true,$r->policy['reconciliation']['staff_alert'],'Deadline is visible');same(null,$r->completed_at,'Timeout never invents finality');
same(null,$refunds->creditRejected($r->id),'Deadline never grants a refund');same(null,$r->acquisitionTerminalProof() ?: null,'Deadline is not negative proof');
$calls=count($observe->calls);$clock->instant=$clock->now()->modify('+1 day');$r=$reconcile->run($r->id);same(['checkTransferStatus'],array_slice($observe->calls,$calls),'Overdue pending needs only the daily status read');
foreach($reads as $start){expect(count(array_filter($reads,fn($at)=>$at>=$start&&$at<$start+86400))<=4,'At most four automatic passes per rolling day');}
same(16,count($reads),'Seven-day watch has sixteen automatic passes');
$notice=RequestFacts::notice($r,['unreadable'=>false]);
same([true,'recheck'],[RequestFacts::transferChecks($r)['next_at']!==null,$notice['action']??null],'Scheduled transfers show their checks and retain ordinary read permission');
HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,9*86400,'namesilo_transfer_v1'));
$reconcile->resume($r->id,'provider_facts_updated');$observe->status='Transfer Completed';$observe->fault='';
same('succeeded',$reconcile->run($r->id)->state,'Explicit reviewed check can confirm a late success without extending the window');
// Background reads leave half the daily calls to checkout here too.
\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema::install();config(['domains.namesilo_test.daily_call_cap'=>10]);
DB::table('domains_read_budgets')->delete();$op=$prepare('daily-share');$observe->status='Pending at Registry';
$ledger=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveReservations(new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\TestReservationPolicy,$binding->environment);
for($i=0;$i<5;$i++){$ledger->reserve($binding);}
$r=$reconcile->run($op->id);same([],$observe->calls,'A transfer check waits once background reads used their share');
same(false,$r->policy['reconciliation']['staff_alert'],'Waiting for the next day asks no staff');config(['domains.namesilo_test.daily_call_cap'=>1000]);
// A database error says nothing about the transfer: the check ends with the error, and one that sent nothing takes no turn, so the next comes within a minute.
$broken=null;DB::listen(static function($query)use(&$broken):void {
    if($broken===null||array_diff($broken,array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function'))!==[]){return;}
    $broken=null;throw new Illuminate\Database\QueryException('sqlite',$query->sql,[],new PDOException('Synthetic lock timeout'));
});
foreach(['capture'=>[['capture','authority'],0,0],'read'=>[['acquire'],0,60],'finishobserved'=>[['finishObserved','authority'],1,7200]] as $case=>[$step,$checks,$wait]){
    DB::table('domains_read_budgets')->delete();$op=$prepare('database-error-'.$case);$observe->status='Pending at Registry';$broken=$step;
    try{$reconcile->run($op->id);$thrown=null;}catch(Throwable $error){$thrown=$error::class;}
    $r=$op->fresh();same([Illuminate\Database\QueryException::class,'pending',false],[$thrown,$r->state,in_array($r->policy['reconciliation']['reason']??null,['transfer_authority_changed','transfer_status_unavailable'],true)],'The error is no answer about the transfer');
    $saved=$r->policy['reconciliation']??[];$at=$clock->now()->getTimestamp();
    same([$checks,$wait],[$saved['checks']??0,max(0,($saved['next_at']??0)-$at)],'Only a check that asked the registrar uses its turn');
    $clock->instant=$clock->now()->modify('+'.$wait.' seconds');$r=$reconcile->run($op->id);
    same(['transfer_pending',false],[$r->policy['reconciliation']['reason'],$r->policy['reconciliation']['staff_alert']],'The next check reads it and asks no staff');
}
// Our shared account guard defers ordinary waits, then retries without staff readmission.
DB::table('domains_read_budgets')->delete();$op=$prepare('guard-recovery');$observe->status='Pending at Registry';
$budget=new AccountReadBudget($clock);
for($i=0;$i<25;$i++){$token=$budget->acquire($binding,RequestOrigin::Background);$budget->release($binding,RequestOrigin::Background,$token);}
$r=$reconcile->run($op->id);same([],$observe->calls,'Poll yields at our 25-read watch allowance');
same(false,$r->policy['reconciliation']['staff_alert'],'Our guard retries before asking staff');
same(null,RequestFacts::notice($r,['unreadable'=>false])['action']??null,'Our guard asks for no staff input');
$token=$budget->acquire($binding,RequestOrigin::Background);$budget->release($binding,RequestOrigin::Background,$token);
$token=$budget->acquire($binding,RequestOrigin::Interactive);$budget->release($binding,RequestOrigin::Interactive,$token);
$clock->instant=new DateTimeImmutable('@'.$r->policy['reconciliation']['next_at']);
$r=$reconcile->run($op->id);expect(count($observe->calls)>0,'Guard refusal recovers automatically at next paced check');
same(false,$r->policy['reconciliation']['staff_alert'],'Guard recovery returns to routine waiting');
$clock->instant=new DateTimeImmutable('@'.$r->policy['reconciliation']['next_at']);$observe->status='unknown';
$r=$reconcile->run($op->id);same(true,$r->policy['reconciliation']['staff_alert'],'Unexpected result escalates');
same('transfer_status_unavailable',$r->policy['reconciliation']['reason'],'Unexpected result has one clear cause');
// Preserve the unexpected-result stop at dispatch too, without losing the final check.
$p=$r->policy;$p['reconciliation']['polls']=OperationReconciliation::POLL_LIMIT;$p['reconciliation']['next_at']=$clock->now()->getTimestamp();$r->update(['policy'=>$p]);
Queue::fake();app(RuntimeDispatch::class)->enqueue($r->id);
expect(!Queue::pushed(RunOperation::class)->contains(fn($job)=>$job->operationId===$r->id),'Stopped unexpected results do not queue every minute');
expect(TransferPolling::due($r,TransferPolling::deadline($r)),'Unexpected poll stop still permits the single final check');
$afterDeadline=TransferPolling::deadline($r)+86400;
expect(TransferPolling::due($r,$afterDeadline),'A missed deadline leaves the final check due after a prior failure');
$notice=TransferNotice::for($r,$afterDeadline);
same(false,$notice['contact']??true,'Do not send the customer to support while the overdue automatic read is due');
$needsAction=clone $r;
$needsAction->policy=[...$r->policy,'reconciliation'=>[...$r->policy['reconciliation'],'transfer_status'=>'needs_action','transfer_privacy_blocked'=>true]];
$notice=TransferNotice::for($needsAction,$afterDeadline);
same(false,$notice['contact']??true,'A confirmed old-registrar task needs no support link');
expect(str_contains($notice['body'],'WHOIS privacy'),'A failed read preserves the confirmed old-registrar task');
$notice=TransferNotice::for($r,TransferPolling::cutoff($r));
same(true,$notice['contact']??true,'Support is available when the automatic read window has closed');
// A tighter configured background guard remains tighter than the transfer allowance.
DB::table('domains_read_budgets')->delete();$narrow=new TransferReadBudget($clock,new AccountReadBudget($clock,1));
$token=$narrow->acquire($binding,RequestOrigin::Background);$narrow->release($binding,RequestOrigin::Background,$token);
try{$narrow->acquire($binding,RequestOrigin::Background);expect(false,'Configured lower guard must win');}catch(ReadDeferred){}
// A transfer that missed all checks still gets the same deadline and recovery route.
DB::table('domains_read_budgets')->delete();$op=$prepare('missed-window');$clock->instant=$now->modify('+7 days');
Queue::fake();app(RuntimeDispatch::class)->enqueue($op->id);
expect(Queue::pushed(RunOperation::class)->contains(fn($job)=>$job->operationId===$op->id),'Deadline notice does not wait behind an old runtime backoff');
$r=$reconcile->run($op->id);same(true,OperationActions::readLimit($r),'Deadline has a recovery action even before five polls');
same(false,TransferPolling::due($r,$clock->now()->getTimestamp()),'Surfaced deadline stops automatic no-op jobs');
// A due read reserves its next poll before I/O; failed replies must not look like a not-due check.
$op=$prepare('read-outage');expect(TransferPolling::due($op,$clock->now()->getTimestamp()),'Outage transfer is due');
$outage=new class implements Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\DeadlineTransport {
    public int $calls=0;
    public bool $capped=false;
    public function send($e,$c,$r,string $k):Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\TransportResponse{throw new LogicException;}
    public function sendWithin($e,$c,$r,string $k,int $t):Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\TransportResponse{
        $this->calls++;
        if ($this->capped) { throw new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\LiveReservationLimit; }
        throw new RuntimeException('Synthetic registrar outage');
    }
};
$failureRegistry=new Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$failureRegistry->register('namesilo',['token'],$verifier,fn($b,$c)=>new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Driver(new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Client($b,$c['token'],$outage),['renew'],$clock),authenticator:$verifier);
$failureReconcile=new OperationReconciliation($claims,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($failureRegistry),$clock);
$writes=$state->calls;$r=$failureReconcile->run($op->id);
expect($outage->calls>0,'Outage attempted registrar requests');same($writes,$state->calls,'Outage never resends transfer');
same('uncertain',$r->state,'Outage never completes transfer');
same('Cannot check registrar',\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::for($r)['title'],'Failed due read must not claim it was not due');
same('unavailable',$r->policy['status_check']['outcome'],'No successful reply remains unavailable');
same(null,$r->policy['status_check']['reason'],'A future reservation is not a scheduled deferral');
expect($r->policy['reconciliation']['next_at']>$clock->now()->getTimestamp(),'Existing future retry remains reserved');
$order=\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::order($r->domain->fresh(),$r->fresh(),App\Models\Invoice::findOrFail($r->invoice_id));
same([true,false],[$order['retrying']??null,Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::orderHeld($order)],'A failed read with a reserved retry shows a scheduled check, not a stopped order');

$op = $prepare('daily-cap-refusal');
HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,16*86400,'namesilo_transfer_v1'));
$observe->status = 'Pending at Registry';
$observe->fault = 'reject';
$clock->instant = new DateTimeImmutable('@'.TransferPolling::deadline($op));
$op = $reconcile->run($op->id);
$clock->instant = $clock->now()->modify('+1 day');
$nowDue = $clock->now()->getTimestamp();
$previous = TransferPolling::schedule($op, $nowDue);
$outage->capped = true;
$r = $failureReconcile->run($op->id);
same($op->policy['reconciliation']['checks'], $r->policy['reconciliation']['checks'], 'A NameSilo pre-wire refusal spends no transfer check');
same([...$previous, 'next_read_at' => $nowDue + 60], TransferPolling::schedule($r, $nowDue), 'Account capacity defers the same observed transfer');
$observe->calls = [];
$clock->instant = $clock->now()->modify('+60 seconds');
$reconcile->run($op->id);
same(['checkTransferStatus'], $observe->calls, 'Returning capacity admits one status read');
echo "Automatic transfer pacing, held runtime dispatch, deadline, guard recovery, outages and late read-only completion passed.\n"; $nativeSuccessful=true;
