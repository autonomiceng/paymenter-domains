<?php
// Native engine attempts and the real scheduler admission are required; wire calls are synthetic.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
require_once __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Cache,DB,Queue};
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDispatch, RuntimeSchema, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementEvidence, ManagementProgress};
RuntimeSchema::install();[$d,$driver]=$holding(placeholderComFixtureName('runtime-recovery-placeholder.com'));
$op=$submit($d,$driver,'lock',['locked'=>false]);
$b=$driver->capabilities()->binding;
$offline=static fn()=>throw new RuntimeException('No unrelated provider calls');
$runtimePorts=new RuntimePorts;
$builds=0;
$runtimePorts->register($b->fingerprint,static function()use(&$builds,$b,$bindings,$clock,$offline,$driver){
    $builds++;
    return \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimeComposition::make(
    $b,$bindings,$clock,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures(management:true),
    new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance($b),new Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance($b),
    new Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck(new \Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap($offline)),
    new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Registration($b,$offline),new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Transfer($b,$offline),$offline,$driver,true);
});
app()->instance(RuntimeDispatch::class,new RuntimeDispatch($clock));
$work=new RuntimeWork($clock,$runtimePorts);
$job=new RunOperation($op->id);
$account=Account::where('server_id',$d->server_id)->sole();
same('queued',$op->state,'Owner lock request begins queued');
expect($runtimePorts->accepted($account),'The queued lock has an accepted offline runtime');
$observation->calls=[];

// A job already queued before staff pause must not enter the provider runtime.
$builds=0;
$bindings->setProcessing($d->server_id,false);
$job->handle($work);
same('queued',$op->fresh()->state,'Paused Orders keeps the lock request queued');
same([],$state->calls,'Paused delivery makes no management provider reads or writes');
same([],$observation->calls,'Paused delivery makes no observation reads');
same(0,$builds,'Paused delivery does not build the provider runtime');

// Orders on alone is not acceptance. Losing the runtime must not fail the queued job.
$bindings->setProcessing($d->server_id,true,static fn()=>null);
$missing=new RuntimePorts;
expect(!$missing->accepted($account->fresh()),'The runtime without a deployment composition is unaccepted');
$job->handle(new RuntimeWork($clock,$missing));
same('queued',$op->fresh()->state,'Unaccepted runtime keeps the lock request queued');
same([],$state->calls,'Unaccepted delivery makes no management provider reads or writes');
same([],$observation->calls,'Unaccepted delivery makes no observation reads');

$state->fault='GetDomainInfo';$management->run($op->id,$driver);$op->refresh();
same('held',$op->state,'Failed preparation leaves a held request');
same('management_unconfirmed',$op->safe_code,'The walk preparation failure');
same(true,ManagementEvidence::idle($op),'No write grant means Not sent is true');
// The change was never sent. When the site lets changes through and the account's DNS switch is off, the request names that switch and links to Registrars.
$acting=Illuminate\Support\Facades\Auth::user();Illuminate\Support\Facades\Auth::login(staffUser([\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW]));
$said=static fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh());$names=static fn(?array $notice)=>str_contains((string)($notice['title']??''),\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::SWITCHES['dns']);
$site=['domains.enom_writes.management'=>true,'domains.enom_catalogue.enabled'=>true,'domains.enom_identity.environment'=>'test'];$was=array_map(static fn($value)=>null,$site);foreach($was as $key=>$none){$was[$key]=config($key);}
DB::beginTransaction();App\Models\Server::findOrFail($d->server_id)->settings()->where('key',\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\EnomTestManagement::KEY)->delete();
config(['domains.enom_writes.management'=>false]);$bySite=$said();config($site);$bySwitch=$said();config($was);DB::rollBack();$acting===null?Illuminate\Support\Facades\Auth::logout():Illuminate\Support\Facades\Auth::login($acting);
same(['warning','registrars',true,false],[$bySwitch['tone']??null,$bySwitch['link']??null,$names($bySwitch),$names($bySite)],'An unsent change names the switch only when that switch is what stopped it');
expect(ManagementProgress::for($d)['lock']['pending'],'Customer is promised an automatic retry');
$before=count($state->calls);$clock->instant=$clock->now()->modify('+15 minutes');$state->fault='';
(new RuntimeDispatch($clock))->enqueue($op->id);
Queue::assertPushed(RunOperation::class,fn($job)=>$job->operationId===$op->id);
$job->handle($work);$op->refresh();
same('succeeded',$op->state,'The retained failed preparation settles after the next scheduled retry');
same(1,count(array_filter($state->calls,fn($call)=>$call[0]==='SetRegLock')),'Exactly one toggle, after preparation recovers');
same(false,ManagementProgress::for($d)['lock']['pending'],'Customer returns to a completed state');
same(true,ManagementEvidence::resolved($op,$d->fresh()),'Confirmed readback releases the toggle');

// A worker that dies while preparing leaves its claim behind. Once the claim ends, the scheduler takes the change up again.
Cache::flush();$left=$submit($d->fresh(),$driver,'auto_renew_off');fixtureManagementClaim($left,$clock->now(),$clock->now()->modify('+360 seconds'));
$state->calls=[];Queue::fake();$work->operation($left->id);same('queued',$left->fresh()->state,'A live claim is left to its worker');
$clock->instant=$clock->now()->modify('+361 seconds');$work->tickOperations();
expect(Queue::pushed(RunOperation::class)->contains('operationId',$left->id),'The scheduler takes up the ended claim');
(new RunOperation($left->id))->handle($work);same(['held',[]],[$left->fresh()->state,$state->calls],'The ended claim is released with nothing sent');
$clock->instant=$clock->now()->modify('+15 minutes');(new RunOperation($left->id))->handle($work);
same('succeeded',$left->fresh()->state,'The next try makes the change');

// Free changes on one account follow each other at once: each gives the write slot back with its recorded answer.
$sends=static fn()=>count(array_filter($state->calls,fn($call)=>$call[0]==='SetRegLock'));
Cache::flush();Queue::fake();$state->calls=[];Carbon\Carbon::setTestNow($clock->now());
$first=$submit($d->fresh(),$driver,'lock',['locked'=>true]);$sent=(new RunOperation($first->id))->withFakeQueueInteractions();$sent->handle($work);
$second=$submit($d->fresh(),$driver,'lock',['locked'=>false]);$next=(new RunOperation($second->id))->withFakeQueueInteractions();$next->handle($work);
same(['succeeded','succeeded',2,false,false],[$first->fresh()->state,$second->fresh()->state,$sends(),$sent->job->isReleased(),$next->job->isReleased()],'Two free changes are sent one right after the other');
// A paid order may follow at once too, and keeps the slot its full time: away from the next paid order, and from a free change, which comes back when it ends.
$paid=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance($b,true,true,25);
$held=static function()use($paid,$b):?string{try{$paid->reserve($b);return null;}catch(\Paymenter\Extensions\Servers\Domains\Operations\WriteHeld $e){return $e->reason;}};
same([null,'write_rate_limited'],[$held(),$held()],'A paid order starts right after a free change and keeps its distance from the next paid order');
Carbon\Carbon::setTestNow(now()->addSecond());$third=$submit($d->fresh(),$driver,'lock',['locked'=>true]);
$last=(new RunOperation($third->id))->withFakeQueueInteractions();$last->job->attempts=$last->tries;$last->handle($work);same(false,$last->job->isReleased(),'A job on its last try ends and leaves the change to the scheduler');
$waits=(new RunOperation($third->id))->withFakeQueueInteractions();$waits->handle($work);
same(['queued',2],[$third->fresh()->state,$sends()],'The free change waits for the paid order\'s slot');same([true,25],[$waits->job->isReleased(),$waits->job->releaseDelay],'Its job comes back a second after the slot ends');
// The job that came back and a scheduler wake meet: the claim lets one of them send.
Carbon\Carbon::setTestNow(now()->addSeconds(25));$back=(new RunOperation($third->id))->withFakeQueueInteractions();$scan=(new RunOperation($third->id))->withFakeQueueInteractions();
$back->handle($work);$scan->handle($work);same(['succeeded',3],[$third->fresh()->state,$sends()],'The change is sent once, right after the slot ends');
same([false,false],[$back->job->isReleased(),$scan->job->isReleased()],'Neither job comes back again');
// The slot goes back only to the write that holds it, and only with ten seconds or more left: answers that late leave it to run out.
$slot='domains-write-slot:'.$b->fingerprint;$late=static function(\Closure $then)use($state,$submit,$d,$driver,$work,$held):array{
    Cache::flush();Carbon\Carbon::setTestNow(now()->addMinute());$op=$submit($d->fresh(),$driver,'lock',['locked'=>!$state->locked]);$state->afterWrite=$then;
    (new RunOperation($op->id))->handle($work);return [$op->fresh()->state,$held()];
};
same(['succeeded','write_rate_limited'],$late(static fn()=>Carbon\Carbon::setTestNow(now()->addSeconds(16))),'An answer with nine seconds left keeps the slot');
same(['succeeded','write_rate_limited'],$late(static fn()=>Cache::put($slot,now()->getTimestamp()+60,60)),'A slot another write took meanwhile stays');
// Old blocked steps fill the first page of both the wake and the ring. A fresh change still goes out in the next pass, and the ring keeps its order.
Cache::flush();$row=(array)DB::table('domains_operations')->where('id',$second->id)->first();unset($row['id']);$old=[];
for($i=0;$i<30;$i++){$old[]=DB::table('domains_operations')->insertGetId([...$row,'operation_key'=>'ring-old-'.$i,'domain_id'=>999000+$i,'state'=>'queued','safe_code'=>null,'created_at'=>now()->subDay()]);}
$fresh=$submit($d->fresh(),$driver,'lock',['locked'=>!$state->locked]);
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',(int)$d->server_id,['after_id'=>$old[0]-1,'pending'=>null]);
Queue::fake();$woken=static fn()=>Queue::pushed(RunOperation::class)->pluck('operationId')->unique()->values()->all();
$at=static fn()=>(int)\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::position('operation',(int)$d->server_id)->after_id;
$clock->instant=$clock->now()->modify('+61 seconds');$work->tickOperations();
same([[$fresh->id],$old[24]],[$woken(),$at()],'A fresh change goes out in the next pass, and the ring took its 25 old rows as before');
$clock->instant=$clock->now()->modify('+61 seconds');$work->tickOperations();same(0,$at(),'The rest of the old rows get their turn in the pass after');
// A form sends right after the response. What it could not send goes on as a job when the paid order's slot ends.
Queue::fake();Cache::flush();$held();\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementStart::afterResponse($fresh,$management,$driver);app()->terminate();
same([['queued',$fresh->id,26]],Queue::pushed(RunOperation::class)->map(fn($job)=>[$fresh->fresh()->state,$job->operationId,$job->delay])->all(),'The form leaves one job for the end of the slot');
// A change still queued after its run, here because Orders are off, comes back at once, one time.
DB::table('domains_operations')->whereIn('id',$old)->delete();Cache::flush();$bindings->setProcessing($d->server_id,false);
$more=(new RunOperation($fresh->id))->withFakeQueueInteractions();$more->handle($work);$bindings->setProcessing($d->server_id,true,static fn()=>null);
same(['queued',true,0],[$fresh->fresh()->state,$more->job->isReleased(),$more->job->releaseDelay],'A change still queued with a free slot comes back at once');
// A send without a clear answer keeps the slot its full time.
$state->apply=false;(new RunOperation($fresh->id))->handle($work);$state->apply=true;
same(['uncertain','write_rate_limited'],[$fresh->fresh()->state,$held()],'After an unclear answer the next write waits the full time');
$nativeSuccessful=true;echo "Unsent lock preparation retries and settles once.\n";
