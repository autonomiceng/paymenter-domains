<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Native funding/authority locks and the real read adapter are needed to prove automatic completion without another purchase.
require __DIR__.'/Support/transfer-completion-namesilo-fixture.php';
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{RuntimeComposition, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDispatch, RuntimeSchema, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{HistoryAcceptances, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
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
same('succeeded',$reconcile->run($op->id)->state,'transfer.completes: Transfer completes automatically after the old poll stop');
same($sent,$state->calls,'Waiting and completion never resend the transfer');
// Old registrar action stays visible, and the runtime completes a held transfer while writes are paused.
use Illuminate\Support\Facades\{DB,Queue};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
RuntimeSchema::install(); Queue::fake();
DB::table('domains_read_budgets')->delete();
$op=$prepare('held-automatic');HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,8*86400,'namesilo_transfer_v1'));
$observe->status='Domain is Locked';$observe->fault='reject';
$r=$reconcile->run($op->id);same('pending',$r->state,'Needs-action remains visible without resending');
same(true,$r->policy['reconciliation']['staff_alert'],'Old registrar action remains visible');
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
$observe->status='Pending at Registry';$observe->fault='reject';
while($clock->now()->getTimestamp()<TransferPolling::deadline($op)){
    $reconcile->run($op->id);$clock->instant=new DateTimeImmutable('@'.$op->fresh()->policy['reconciliation']['next_at']);
}
$calls=count($observe->calls);$r=$reconcile->run($op->id);expect(count($observe->calls)>$calls,'Expiry performs a final bounded check');same('transfer_deadline_passed',$r->policy['reconciliation']['reason'],'Original seven-day deadline surfaces one exception');
same(true,$r->policy['reconciliation']['staff_alert'],'Deadline is visible');same(null,$r->completed_at,'Timeout never invents finality');
same(null,$refunds->creditRejected($r->id),'Deadline never grants a refund');same(null,$r->acquisitionTerminalProof() ?: null,'Deadline is not negative proof');
HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,9*86400,'namesilo_transfer_v1'));
$reconcile->resume($r->id,'provider_facts_updated');$observe->status='Transfer Completed';$observe->fault='';
same('succeeded',$reconcile->run($r->id)->state,'Explicit reviewed check can confirm a late success without extending the window');
// A database error says nothing about the transfer: the check ends with the error, and the next one reads it.
$broken=null;DB::listen(static function($query)use(&$broken):void {
    if($broken===null||array_diff($broken,array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function'))!==[]){return;}
    $broken=null;throw new Illuminate\Database\QueryException('sqlite',$query->sql,[],new PDOException('Synthetic lock timeout'));
});
DB::table('domains_read_budgets')->delete();$op=$prepare('database-error');$observe->status='Pending at Registry';$broken=['finishObserved','authority'];
try{$reconcile->run($op->id);$thrown=null;}catch(Throwable $error){$thrown=$error::class;}
$r=$op->fresh();same([Illuminate\Database\QueryException::class,'pending',false],[$thrown,$r->state,in_array($r->policy['reconciliation']['reason']??null,['transfer_authority_changed','transfer_status_unavailable'],true)],'The error is no answer about the transfer');
$clock->instant=$clock->now()->modify('+7200 seconds');$r=$reconcile->run($op->id);
same(['transfer_pending',false],[$r->policy['reconciliation']['reason'],$r->policy['reconciliation']['staff_alert']],'The next check reads it and asks no staff');
// An unexpected result escalates with one clear cause.
DB::table('domains_read_budgets')->delete();$op=$prepare('unexpected');$observe->status='unknown';
$r=$reconcile->run($op->id);same(true,$r->policy['reconciliation']['staff_alert'],'Unexpected result escalates');
same('transfer_status_unavailable',$r->policy['reconciliation']['reason'],'Unexpected result has one clear cause');
// A transfer that missed all checks still gets the same deadline and recovery route.
DB::table('domains_read_budgets')->delete();$op=$prepare('missed-window');$clock->instant=$now->modify('+7 days');
Queue::fake();app(RuntimeDispatch::class)->enqueue($op->id);
expect(Queue::pushed(RunOperation::class)->contains(fn($job)=>$job->operationId===$op->id),'Deadline notice does not wait behind an old runtime backoff');
$r=$reconcile->run($op->id);same(true,RequestOffers::readLimit($r),'Deadline has a recovery action even before five polls');
// A failed read never resends or completes the transfer.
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
echo "Automatic transfer completion, held runtime dispatch, deadline, database errors and outages passed.\n"; $nativeSuccessful=true;
