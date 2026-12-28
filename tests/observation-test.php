<?php
// Enom444f31c synthetic observation regressions; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/observation-work.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationSchema, ObservationWork};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
ObservationSchema::install(); $budget=new AccountReadBudget($clock); $observer=new DomainObservation($readBindings,$clock,$budget);
// Moved from the former observation-completion-test.php.
ObservationSchema::install(); $budget=new AccountReadBudget($clock);
[$d,$unused,$original]=$holding(placeholderComFixtureName('completion-holder-placeholder.com'));
$before=$original->fresh()->getAttributes();
$registry=new Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$registry->register('enom',['token'],new class implements Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier {
    public function verify(Environment $e,array $c):string {return 'account-enom';}
},fn($b,$c)=>new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver(new Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter($b,'account-enom',$c['token'],$wire),['com']));
$readBindings=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($registry);
$work=observationFixtureScheduler(new DomainObservation($readBindings,$clock,$budget),$clock,$ports);
$afterProjection=null; $projected=false;
Domain::updated(static function(Domain $saved)use(&$afterProjection,&$projected,$d):void {
    if($saved->id!==$d->id || !$saved->wasChanged('observation') || !$afterProjection){return;}
    $hook=$afterProjection; $afterProjection=null;
    DB::afterCommit(static function()use($hook,&$projected):void {$projected=true; $hook();});
});
foreach(['rotation','generation'] as $scenario){
    DB::table('domains_observation_work')->where('domain_id',$d->id)->delete();
    $projected=false;
    $afterProjection=$scenario==='rotation'
        ? static fn()=>$readBindings->configure($d->server_id,'enom',Environment::Test,['token'=>'synthetic-completion-rotation'])
        : static fn()=>advanceOfferGeneration();
    $outcome=$work->tick(2)[$d->server_id]['holding'];
    same(true,$projected,'The competing change happens after a committed projection');
    same('read_deferred',$outcome,$scenario.' after projection must refuse the completion outcome');
    $job=DB::table('domains_observation_work')->where('domain_id',$d->id)->sole();
    same(null,$job->safe_code,'A stale acknowledgement cannot record refreshed');
    same(null,$job->claim,'A refused completion releases its owned claim');
    same(0,(int)$job->lease_until,'A refused completion drains its lease');
    expect((int)$job->due_at<$clock->now()->getTimestamp()+86400,'No stale daily success postponement');
    same($before,$original->fresh()->getAttributes(),'Completion races preserve financial evidence');
    $clock->instant=$clock->now()->modify('+1 minute');
}
// Manual Sync now and the scheduler share one lease: neither claims work the other holds.
$work=observationFixtureScheduler(new DomainObservation($readBindings,$clock,$budget),$clock,$ports);
DB::table('domains_observation_work')->where('domain_id',$d->id)->delete();
$lease=\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::claimManual($d->fresh(),$clock->now(),300);
expect(is_array($lease)&&$lease[0]>0&&strlen($lease[1])===32,'Manual sync queues and leases the holding read');
same('idle',$work->tick(2)[$d->server_id]['holding'],'The scheduler does not claim work under a live manual lease');
same(0,(int)DB::table('domains_observation_work')->where('id',$lease[0])->value('tries'),'A manual lease spends no scheduled try');
same(null,\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::claimManual($d->fresh(),$clock->now(),300),'A second claim waits for the live lease');
\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::releaseManual(...$lease);
expect($work->tick(2)[$d->server_id]['holding']!=='idle','The scheduler claims once the manual lease is released');
expect((int)DB::table('domains_observation_work')->where('id',$lease[0])->value('due_at')>$clock->now()->getTimestamp(),'The scheduled read finishes and sets its next due time');
echo "Holding completion credential and generation boundaries passed.\n";
// Moved from the former observation-acquisition-work-test.php.
$useFundedRegistration = true;
ObservationSchema::install();$budget=new AccountReadBudget($clock);$observer=new DomainObservation($readBindings,$clock,$budget);
[$d,$driver,$original]=$holding(fundedRegistrationFixtureName());
$work=observationFixtureScheduler($observer,$clock,$ports);$work->tick(2);
$job=DB::table('domains_observation_work')->where('domain_id',$d->id)->sole();
// The existing holding already had its scheduled read; only the new acquisition is due.
DB::table('domains_observation_work')->where('id',$job->id)->update(['due_at'=>$clock->now()->getTimestamp()+86400]);
// Exhausted pre-acquisition history cannot suppress a new completed-acquisition phase.
$bindings->setProcessing($d->server_id, true, syntheticActivation());$clock->instant=$now;Carbon\Carbon::setTestNow($now);Carbon\CarbonImmutable::setTestNow($now);activeFixtureSeller($fixturePorts,'com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->value('revision'),$d->server_id,true,true);[$pending]=$prepare(placeholderComFixtureName('followup-after-exhaustion-placeholder.com'));$pendingDomain=$pending->domain()->firstOrFail();$work->tick(2);
$pendingJob=DB::table('domains_observation_work')->where('domain_id',$pendingDomain->id)->sole();DB::table('domains_observation_work')->where('id',$pendingJob->id)->update(['safe_code'=>'budget_exhausted','tries'=>5]);
same('succeeded',$reconcile->run($pending->id)->state,'Actual completion after pending work exhausted');
for($i=0;$i<3;$i++){$clock->instant=$clock->now()->modify('+301 seconds');(observationFixtureScheduler($observer,$clock,$ports))->tick(2);}
same('observed',$pendingDomain->fresh()->observation['followup']['state'],'New acquisition phase drains through restarted queue');
same(2,DB::table('domains_observation_work')->where('domain_id',$pendingDomain->id)->count(),'Distinct acquisition work retains pending history');same(5,DB::table('domains_observation_work')->where('id',$pendingJob->id)->value('tries'),'Old exhausted history unchanged');
// Account-level failures retain a safe cause and never consume provider capacity.
$calls=count($observation->calls);$worker=new \Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork($observer,$clock);
commerceReject(fn()=>$worker->turn((object)['server_id'=>$d->server_id,'account_fingerprint'=>str_repeat('e',64)],static fn()=>null));
same($calls,count($observation->calls),'Stale holding account hint never reads provider');
// A broken catalogue audit cannot prevent an independent due domain read.
$savedOfferWork=DB::table('domains_accounts')->where('server_id',$d->server_id)->value('offer_work');
DB::table('domains_accounts')->where('server_id',$d->server_id)->update(['offer_work'=>'invalid-json']);
DB::table('domains_observation_work')->where('domain_id',$d->id)->update(['safe_code'=>null,'due_at'=>0,'lease_until'=>0]);
$calls=count($observation->calls);$isolated=observationFixtureScheduler($observer,$clock,$ports);$isolated->tick(2);
expect(count($observation->calls)>$calls,'Catalogue diagnostic persistence cannot skip independent domain reads');
// Unsent acquisitions have no holding to observe, including work retained by an older sweep.
DB::table('domains_accounts')->where('server_id',$d->server_id)->update(['offer_work'=>$savedOfferWork]);$clock->instant=$now;Carbon\Carbon::setTestNow($now);Carbon\CarbonImmutable::setTestNow($now);
DB::table('domains_observation_work')->update(['due_at'=>$now->getTimestamp()+30*86400]);
$unsent=[];
foreach([['held','usd_balance_required'],['held','staff_review_required'],['held','usd_balance_required'],['waiting',null],['waiting','transfer_code_required']] as $i=>[$opState,$reason]){
    $o=$new(placeholderComFixtureName('unsent-observation-'.$i.'-placeholder.com'),false,true,$i===4?'transfer':'register');
    $o->update(['state'=>$opState,'safe_code'=>$reason]);$unsent[]=$o->domain()->firstOrFail();
}
$preseal=$new(placeholderComFixtureName('unsent-preseal-placeholder.com'));[$claimed]=$claims->claim($preseal->id);
$claims->finish($claimed,null,'pre_send_interrupted');$unsent[]=$preseal->domain()->firstOrFail();
$calls=count($observation->calls);$money=$nativeMoney();
$work->tick(2);same($calls,count($observation->calls),'Unsent acquisitions consume no provider reads');
same(0,DB::table('domains_observation_work')->whereIn('domain_id',array_map(fn($d)=>$d->id,$unsent))->count(),'Unsent acquisitions are not enrolled');
foreach($unsent as $u){
    DB::table('domains_observation_work')->insert(['server_id'=>$u->server_id,'account_fingerprint'=>$u->account_fingerprint,'domain_id'=>$u->id,'generation'=>$u->authority_generation,'due_at'=>0,'safe_code'=>'read_failed','tries'=>1]);
    expect(!ObservationWork::stopped($u),'Old false failure is not a current sync stop');
    try{$observer->run($u->id);expect(false,'Unsent direct read must defer');}catch(\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred){}
}
$reads=new Paymenter\Extensions\Servers\Domains\Holding\Observation\ReadStates($unsent);same([],array_filter($unsent,fn($u)=>$reads->of($u)->stopped),'Batched sync status also ignores old unsent failures');
$work->tick(2);same($calls,count($observation->calls),'Retained unsent work and direct reads spend no provider reads');
same(0,DB::table('domains_observation_work')->whereIn('domain_id',array_map(fn($d)=>$d->id,$unsent))->count(),'Old unsent queue diagnostics are removed, not permanently stopped');
same($money,$nativeMoney(),'Exclusion changes no invoices, payments or jobs');
// Dispatch may beat discovery after apply: an old false failure must not revive at seal.
$send=$unsent[3]->operations()->sole();
DB::table('domains_observation_work')->insert(['server_id'=>$send->server_id,'account_fingerprint'=>$send->account_fingerprint,
    'domain_id'=>$send->domain_id,'generation'=>$send->authority_generation,'due_at'=>0,'safe_code'=>'read_failed','tries'=>1]);
// A real stopped holding on the same account must remain stopped.
DB::table('domains_observation_work')->where('domain_id',$d->id)->update(['safe_code'=>'binding_mismatch']);
$holdingWork=DB::table('domains_observation_work')->where('domain_id',$d->id)->get()->toJson();
// Supply funding through the normal fixture before claiming this previously unpaid order.
DB::table('invoices')->where('id',$send->invoice_id)->update(['status'=>'paid']);
App\Models\InvoiceTransaction::create(['invoice_id'=>$send->invoice_id,'amount'=>$send->amount,'fee'=>'0.00','status'=>'succeeded']);
[$claimed,$sending,$binding]=$claims->claim($send->id);
$ctx=requestContext($binding, CallConsumer::Staff, $clock, 300, 10);
$sealed=$claims->seal($claimed,$preflight->inspect($claimed,$sending,$ctx),$clock->now());expect($sealed!==null,'Previously unsent order sealed');$claims->finish($sealed,null);
expect(!ObservationWork::stopped($sending->fresh()),'Dispatch before discovery must not revive an unsent sync failure');
same($holdingWork,DB::table('domains_observation_work')->where('domain_id',$d->id)->get()->toJson(),'Dispatch preserves a real holding failure');
expect(ObservationWork::stopped($d->fresh()),'Real holding still requires resume');
$observation->name=$sending->domain;$calls=count($observation->calls);
$work->tick(2);expect(count($observation->calls)>$calls,'Possibly sent acquisition is observed without a receipt');
expect(DB::table('domains_observation_work')->where('domain_id',$sending->id)->exists(),'Submitted acquisition can enroll after exclusion');
// A failure from after submission must remain stopped, including on later discovery turns.
DB::table('domains_observation_work')->where('domain_id',$sending->id)->update(['safe_code'=>'read_failed']);
$calls=count($observation->calls);$work->tick(2);
same($calls,count($observation->calls),'Submitted acquisition failure is not retried before its due time');
expect(!ObservationWork::stopped($sending->fresh()),'Possibly-sent read failure is retryable, never permission to resend the purchase');
// A known registrar holding stays observable even when the pending order was not its source.
$known=$unsent[0]->fresh();$known->update(['observation'=>['facts'=>['name'=>$known->domain,'generation'=>$known->authority_generation,'account_fingerprint'=>$known->account_fingerprint,'owned'=>true]]]);
$observation->name=$known->domain;$calls=count($observation->calls);$work->tick(2);
expect(count($observation->calls)>$calls,'Current owned registrar evidence remains eligible');
// The moved holdings stay out of the scheduling cases below.
DB::table('domains_observation_work')->update(['due_at'=>$clock->now()->modify('+10 years')->getTimestamp()]);
[$d,$driver,$original]=$holding(placeholderComFixtureName('observed-old-holder-placeholder.com'));
// The holding fixture rewinds the clock. Start a fresh minute after the pending order above.
DB::table('domains_read_budgets')->where('server_id',$d->server_id)->update(['window_at'=>0]);
$original=$original->fresh(); $before=$original->getAttributes(); $anchor=$d->renewal_policy; $expiry=$d->provider_expires_at; $revision=$d->confirmed_revision;
same('pending',$d->observation['followup']['state'],'Acquisition atomically seeds durable follow-up');
activeFixtureSeller($fixturePorts,'com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->value('revision'),$tlds[1]->server_id,true,true); $bindings->setProcessing($d->server_id,false);
same('refreshed',$observer->run($d->id),'Old holder reads its account after seller switch and spending pause');
same($before,$original->fresh()->getAttributes(),'Observation does not edit original attempt or finance');
same($anchor,$d->fresh()->renewal_policy,'Observation never changes billing anchor');same($expiry->format('Y-m-d'),$d->fresh()->provider_expires_at->format('Y-m-d'),'Confirmed expiry retained');same($revision,$d->fresh()->confirmed_revision,'Revision retained');
// Fresh foreign or drifted facts are diagnostic only, including unknown flags.
$observation->years=3; $observer->run($d->id);same('2029-10-18',$d->fresh()->observation['facts']['expiry'],'Drift stored with date precision');
same('2027-10-18',$d->fresh()->provider_expires_at->format('Y-m-d'),'Drift cannot reanchor');expect($d->fresh()->observation['drift'],'Drift marker retained');
$prior=$d->fresh()->observation; $observation->during=fn()=>$d->fresh()->update(['status'=>'held']);
commerceReject(fn()=>$observer->run($d->id));same($prior,$d->fresh()->observation,'Stale read discarded'); $d->fresh()->update(['status'=>'active']);
commerceReject(fn()=>$observer->run($d->id,999));
// Durable restart/duplicate delivery, due times, failure hold and explicit bounded resume.
$observation->years=1;
$work=observationFixtureScheduler($observer,$clock,$ports);
$work->tick(2); $job=DB::table('domains_observation_work')->where('domain_id',$d->id)->sole(); $calls=count($observation->calls);
(observationFixtureScheduler($observer,$clock,$ports))->tick(2);same($calls,count($observation->calls),'Due/lease survives new worker');
DB::table('domains_observation_work')->where('id',$job->id)->update(['due_at'=>$clock->now()->getTimestamp(),'lease_until'=>$clock->now()->getTimestamp()+300]);
$work->tick(2);same($calls,count($observation->calls),'Live worker not duplicated');
$clock->instant=$clock->now()->modify('+301 seconds');$observation->fault='info_missing';
same('read_no_evidence',$work->tick(2)[$d->server_id]['holding'],'Failed domain read retains its cause');
same('read_no_evidence',DB::table('domains_observation_work')->where('id',$job->id)->value('safe_code'),'Scheduled failure retains safe cause with bound account');
expect(ObservationWork::stopped($d->fresh()),'Specific failure cause remains stopped');$calls=count($observation->calls);
$clock->instant=$clock->now()->modify('+1 day');$work->tick(2);same($calls,count($observation->calls),'Failed read has no automatic retries');
$observation->fault='';$work->resume($job->id,'staff_read_resume');
DB::table('domains_read_budgets')->where('server_id',$d->server_id)->update(['window_at'=>$clock->now()->getTimestamp()*1000000,'leases'=>json_encode(['background_reads'=>['route'=>'background_reads','until'=>($clock->now()->getTimestamp()+60)*1000000,'calls'=>60]])]);
same('read_deferred',$work->tick(2)[$d->server_id]['holding'],'Local quota refusal is retryable');same(0,DB::table('domains_observation_work')->where('id',$job->id)->value('tries'),'Local denial spends no failure try');
$clock->instant=$clock->now()->modify('+60 seconds');$work->tick(2);expect(count($observation->calls)>$calls,'Quota reset permits read without another resume');
expect(isset($d->fresh()->observation['resumptions'][0]),'Resume audit retained');same($before,$original->fresh()->getAttributes(),'Refresh/restart/resume preserves operation bytes');
// Enom TEST cap denial is also local: no failure try or stopped state, then automatic recovery.
DB::table('domains_observation_work')->where('id',$job->id)->update(['due_at'=>$clock->now()->getTimestamp()]);
$priorJob=DB::table('domains_observation_work')->where('id',$job->id)->sole();
$observation->during=static fn()=>throw new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused;
same('read_deferred',$work->tick(2)[$d->server_id]['holding'],'TEST call cap defers scheduled primary read');
$capped=DB::table('domains_observation_work')->where('id',$job->id)->sole();
same([$priorJob->tries,$priorJob->safe_code,null,$clock->now()->getTimestamp()+60,(int)$priorJob->due_at],[$capped->tries,$capped->safe_code,$capped->claim,(int)$capped->lease_until,(int)$capped->due_at],'Cap retries in a minute, keeps the due time and restores tries and prior safe code');
$calls=count($observation->calls);$clock->instant=$clock->now()->modify('+60 seconds');
same('refreshed',$work->tick(2)[$d->server_id]['holding'],'Capacity recovery needs no staff resume');expect(count($observation->calls)>$calls,'Next due tick performs read');
same($before,$original->fresh()->getAttributes(),'Cap recovery preserves original operation evidence');
// A disabled TEST limit is the same non-consuming refusal, even over successive due turns.
$capConfig=config('domains.enom_test_sends_per_day',1000);config(['domains.enom_test_sends_per_day'=>0]);
foreach([1,2] as $turn){
 DB::table('domains_observation_work')->where('id',$job->id)->update(['due_at'=>$clock->now()->getTimestamp()]);
 $observation->during=static fn()=>\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy::admit(\Paymenter\Extensions\Servers\Domains\Data\Environment::Test,'synthetic-uid','GetDomainInfo', CallConsumer::Staff);
 same('read_deferred',$work->tick(2)[$d->server_id]['holding'],'Cap zero remains deferred on due turn '.$turn);
 $zero=DB::table('domains_observation_work')->where('id',$job->id)->sole();same([0,'refreshed',null,0,$clock->now()->getTimestamp()],[(int)$zero->tries,$zero->safe_code,$zero->claim,(int)$zero->lease_until,(int)$zero->due_at],'Cap zero never spends a failure try or stops work');
 $clock->instant=$clock->now()->modify('+60 seconds');
}
config(['domains.enom_test_sends_per_day'=>$capConfig]);same('refreshed',$work->tick(2)[$d->server_id]['holding'],'Restored capacity recovers without staff resume');
// Separately authorized correction: immutable link and appended readback progress, never closure.
$bindings->setProcessing($d->server_id, true, syntheticActivation());$op=$management->request($user,$d->id,'auto_renew_off',[],$key(),$driver,correction:$original->operation_key);
same('auto_renew',$op->policy['management']['correction_link']['section'],'Frozen section link');same('succeeded',$management->run($op->id,$driver)->state,'Separate correction execution');
$clock->instant=$clock->now()->modify('+1 minute');$observer->run($d->id);
same($op->policy['management']['correction_link'],$op->fresh()->managementAttempt()->reads[0]['correction_link'],'Separate append-only progress links original section');
same($before,$original->fresh()->getAttributes(),'Original corrections retained byte-for-byte');
$policy=$op->fresh()->policy;$policy['management']['correction_link']['section']='contacts';commerceReject(fn()=>operationWrite($op->fresh(),['policy'=>$policy]));
// Same-clock legacy requests created A/B but executed B/A project the final physical readback.
Illuminate\Support\Facades\Cache::flush();$a=$submit($d,$driver,'nameservers',['nameservers'=>['ns5.example.com','ns6.example.com']]);$legacy=$a->fresh()->getAttributes();
$b=$submit($d,$driver,'nameservers',['nameservers'=>['ns7.example.com','ns8.example.com']]);
same('management_retired',$a->fresh()->safe_code,'A new choice retires the earlier unsent request');
// Retained work from before per-setting retirement can still contain both queued choices.
DB::transaction(static function () use ($a, $legacy): void {
    DB::table('domains_operations')->where('id', $a->id)->update($legacy);
    DB::table(OperationSchema::EVIDENCE)->where(['operation_id'=>$a->id, 'kind'=>'terminal'])->delete();
});
same('succeeded',$management->run($b->id,$driver)->state,'Later request executes first');Illuminate\Support\Facades\Cache::flush();same('succeeded',$management->run($a->id,$driver)->state,'Earlier request executes last');
$observer->run($d->id);same($a->operation_key,$d->fresh()->observation['sections']['nameservers']['operation_key'],'Projection follows durable readback sequence, not creation ID');
// A real management preparation interleaving cannot be held by a background projection save.
Illuminate\Support\Facades\Cache::flush();$race=$submit($d,$driver,'auto_renew_off');$priorTries=DB::table('domains_observation_work')->where('id',$job->id)->value('tries');
DB::table('domains_observation_work')->where('id',$job->id)->update(['due_at'=>$clock->now()->getTimestamp()]);
// This interleaving targets holding projection saves. A separate in-flight offer turn
// owns its lease, so the shared scheduler cannot also republish expired acquisition prices.
$offerLeases=DB::table('domains_accounts')->get(['id','offer_lease']);
DB::table('domains_accounts')->update(['offer_lease'=>$clock->now()->getTimestamp()+300]);
$raceFailure=null;
$state->during=function()use($work,$d,$job,$priorTries,&$raceFailure){
    try {same('read_deferred',$work->tick(2)[$d->server_id]['holding'],'Observation yields during management preparation');same($priorTries,DB::table('domains_observation_work')->where('id',$job->id)->value('tries'),'Busy authority spends no observation try');}
    catch(Throwable $error){$raceFailure=$error;throw $error;}
};
try{$raceResult=$management->run($race->id,$driver);}finally{
    foreach($offerLeases as $lease){DB::table('domains_accounts')->where('id',$lease->id)->update(['offer_lease'=>$lease->offer_lease]);}
}
if($raceFailure!==null){throw $raceFailure;}
same('succeeded',$raceResult->state,'Live management claim consumes and sends after deferred observation');
$nativeSuccessful=true;echo "Shared observation, follow-up and correction projections passed\n";
