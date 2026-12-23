<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Real native work leases, observer and fake wire; no live provider.
declare(strict_types=1);
require __DIR__.'/Support/owner-records.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    DomainObservation, HoldingObservationWork, HoldingReadRetry, ObservationSchema,
};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
ObservationSchema::install();[$d,$driver,$original]=$holding(placeholderComFixtureName('retry-records-placeholder.com'));
$d->server->settings()->updateOrCreate(['key'=>'domains_dns_tools'],['type'=>'boolean','value'=>true]);
$worker=new HoldingObservationWork(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports),$clock);
$queue=(object)['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint];$guard=static fn()=>null;
// Real Blade + native customer controller are required to witness both visible family presentations.
storefrontViews();
$familyViews=static function()use(&$d,$clock,$page):array {
 $facts=\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::read($d->fresh(),$clock->now());
 return ['staff'=>view('domains::management.record-families',['recordFamilies'=>$facts,'staff'=>true])->render(),'customer'=>$page()];
};
$assertFamily=static function(?State $expected,?int $queued=null,string $kind='dns')use($familyViews,$clock,&$d):void {
 $status=\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::read($d->fresh(),$clock->now());
 foreach($familyViews() as $surface=>$html){
  $dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);$xp=new DOMXPath($dom);
  if($surface==='customer'&&$kind==='srv'){continue;} // SRV has no row of its own.
  $node=$xp->query('//*[@data-record-family="'.$kind.'"]')->item(0);
  expect($node!==null,$surface.' renders the '.$kind.' family');
  if($queued!==null){
   same($expected->label(),trim($node->textContent),$surface.' checks the first read');
   expect($surface==='customer'?substr_count($html,e(\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::INITIAL_READ))===1:$xp->query('//time[@datetime="'.gmdate(DATE_ATOM,$queued).'"]')->length>0,$surface.' shows one queued read');
  }elseif($expected===null){
   // The family dates its count only when a read time line above the rows (data-read-time) does not already say that day.
   $day=substr((string)(collect($status['rows'])->firstWhere('kind',$kind)['confirmed']['at']??''),0,10);
   $said=$day!==''&&$xp->query('//*[@data-read-time]//time[starts-with(@datetime,"'.$day.'")]')->length>0;
   expect(preg_match('/^0\b/',trim($node->textContent))===1&&$xp->query('.//time',$node)->length===($said?0:1),$surface.' keeps the complete '.$kind.' count, dated once');
  }else{
   same($expected->label(),trim($node->textContent),$surface.' unread state');
  }
  if($surface==='customer'&&$queued===null){same(1,substr_count($dom->textContent,\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::READ_HELD),'One cause above the unread rows');}
 }
};
// Discover creates a due-now row. Yield at the existing catalogue seam before claiming any work.
$queued=$clock->now()->getTimestamp();
try {
 $worker->turn($queue,$guard,static function()use($d,$clock,$queued,$assertFamily):void {
  same($queued,(int)HoldingObservationWork::current($d->fresh())->sole()->due_at,'Discover schedules the first read now');
  $clock->instant=$clock->now()->modify('+5 seconds');$assertFamily(State::Checking,$queued);
  throw new ReadDeferred('Synthetic catalogue capacity yield before claim.');
 });
} catch(ReadDeferred) {}
$clock->instant=$clock->now()->setTimestamp($queued+20*60);$assertFamily(State::Checking,$queued); // A normal discovery batch queues up to 25 one-minute account turns.
$current=HoldingObservationWork::current($d->fresh());$current->update(['due_at'=>0,'claim'=>str_repeat('w',32),'lease_until'=>$clock->now()->getTimestamp()+300]);
$assertFamily(State::Checking,0); // An active worker lease is still an in-progress read, even after its due time.
$current->update(['due_at'=>$queued,'claim'=>null,'lease_until'=>0]);
$clock->instant=$clock->now()->setTimestamp($queued+31*60);$assertFamily(State::NotReadYet);
$observation->during=static fn()=>throw new DomainException('Registrar read failed.');
same('read_failed',$worker->turn($queue,$guard),'Transient primary failure is retained');
expect(!HoldingObservationWork::stopped($d->fresh()),'First transient failure schedules an automatic retry');
$assertFamily(State::CouldntRead);
$q=HoldingObservationWork::current($d->fresh());$job=(clone $q)->sole();same(60,$job->due_at-$clock->now()->getTimestamp(),'First retry uses bounded backoff');
same('idle',$worker->turn($queue,$guard),'No retry before due time');
$clock->instant=$clock->now()->modify('+60 seconds');same('refreshed',$worker->turn($queue,$guard),'Transient recovery needs no staff action');
expect(!ObservationRecords::held($d->fresh()),'Successful full-family retry clears stale failure hold');
// Our own database error stops nothing: the lookup or the records read again on the same schedule.
$locked=static fn()=>throw new \Illuminate\Database\QueryException('sqlite','select 1',[],new PDOException('Synthetic lock timeout.'));
$lockedBudget=new class($locked) implements \Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter {
    public function __construct(private Closure $fail) {}
    public function acquire($binding,$origin):string { return ($this->fail)(); }
    public function release($binding,$origin,string $token):void {}
};
foreach (['storage_unavailable'=>new DomainObservation($readBindings,$clock,$lockedBudget,$ports),
    'read_failed'=>new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports,observationReader:$locked)] as $code=>$observer) {
    $q->update(['due_at'=>0]);
    same($code,(new HoldingObservationWork($observer,$clock))->turn($queue,$guard),'A database error is kept as '.$code);
    same([false,60],[HoldingObservationWork::stopped($d->fresh()),(clone $q)->value('due_at')-$clock->now()->getTimestamp()],'A database error reads again after a minute');
    $clock->instant=$clock->now()->modify('+60 seconds');same('refreshed',$worker->turn($queue,$guard),'The next read recovers without staff');
}
// A family failure is also retried, even though the primary domain facts succeeded.
$q->update(['due_at'=>0]);$clock->instant=$clock->now()->modify('+61 seconds');$state->fault='GetDomainSRVHosts';
// Staff read how long reads have failed: the streak's first failure and its real count, apart from the scheduler's capped tries.
$streak=static function()use($d,$clock):array{$s=HoldingReadRetry::status($d->fresh(),$clock->now());return [$s['read_since'],$s['read_failures']];};$streakStart=$clock->now()->format(DATE_ATOM);
for($try=1;$try<=5;$try++){
 same('read_failed',$worker->turn($queue,$guard),'Family failure keeps its safe code');$job=(clone $q)->sole();same($try,(int)$job->tries,'Failure count is durable');
 if($try<5){expect(!HoldingObservationWork::stopped($d->fresh()),'Retry remains active before exhaustion');$clock->instant=$clock->now()->setTimestamp((int)$job->due_at);}
}
expect(HoldingObservationWork::stopped($d->fresh()),'Five failures stop with their exact cause');
same([$streakStart,5],$streak(),'The streak starts at its first failure and counts each one');
$assertFamily(State::CouldntRead,kind:'srv');$assertFamily(State::CouldntRead); // Ordinary records alone are not the whole list.
$known=$d->fresh()->observation;$read=$known;$read['records']['families']['srv']['state']='complete';$d->fresh()->update(['observation'=>$read]);$assertFamily(null);$d->fresh()->update(['observation'=>$known]);
same('srv',\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::read($d->fresh(),$clock->now())['failed_family'],'Exhaustion identifies the failed family');
// A read changes nothing at the registrar, so stopped transient work tries again once a day on its own and asks nothing of staff.
// Only a stop that needs staff raises the alert; the renewal reminder sweep closes it once a daily retry is scheduled again.
\Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema::install();
$alerts=static function()use($d,$clock):int {
 $now=$clock->now()->getTimestamp();$fresh=$d->fresh();ObligationAlerts::finish($fresh,ObligationAlerts::retained(['domain'=>$fresh,'operations'=>collect()],$now),$now);
 return DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','observation_review')->whereNull('resolved_at')->count();
};
same(0,$alerts(),'A daily retry raises no staff alert');
$job=(clone $q)->sole();same(86400,$job->due_at-$clock->now()->getTimestamp(),'Stopped transient work waits a day');
$calls=count($state->calls);$clock->instant=$clock->now()->modify('+1 hour');
same('idle',$worker->turn($queue,$guard),'Stopped work does not loop');same($calls,count($state->calls),'No read before the daily retry');
$clock->instant=$clock->now()->setTimestamp((int)$job->due_at);
same('read_failed',$worker->turn($queue,$guard),'The daily retry runs without staff');
same([HoldingReadRetry::LIMIT,86400],[(int)(clone $q)->value('tries'),(clone $q)->value('due_at')-$clock->now()->getTimestamp()],'A failed daily retry keeps the limit and the daily wait');
same([$streakStart,6],$streak(),'A second daily failure advances the real count and keeps the start');
same(0,$alerts(),'A failing daily retry still asks nothing of staff');
$q->update(['safe_code'=>'read_unavailable']);same(1,$alerts(),'A stop that needs staff raises one alert');
$q->update(['safe_code'=>'read_failed']);same(0,$alerts(),'Once the stop retries daily again, the sweep closes its alert');
// A hold no read clears keeps its alert through the daily retry, which staff still see scheduled.
$kept=$d->fresh()->observation;ObservationRecords::hold($d->fresh(),'caa_unsupported',$clock->now(),'read_failed','dns');
same([1,true],[$alerts(),\Paymenter\Extensions\Servers\Domains\Holding\Observation\ReadStates::read($d->fresh())->nextCheck!==null],'An unsupported-record hold keeps the alert beside its daily retry time');
$d->fresh()->update(['observation'=>$kept]);same(0,$alerts(),'Without that hold the daily retry closes the alert again');
$state->fault='';$clock->instant=$clock->now()->setTimestamp((int)(clone $q)->value('due_at'));
same('refreshed',$worker->turn($queue,$guard),'A later daily retry heals the stopped sync');
expect(!HoldingObservationWork::stopped($d->fresh())&&!ObservationRecords::held($d->fresh()),'Success clears the stop and the failed family');
same([null,null],$streak(),'Success ends the streak');
same(0,$alerts(),'Success leaves no staff alert');
// An unexpected records error keeps only its class and place for diagnosis, never its message.
$q->update(['due_at'=>0]);
$brokenWorker=new HoldingObservationWork(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports,
    observationReader:static fn()=>throw new LogicException('Synthetic reader text that is never saved.')),$clock);
same('read_failed',$brokenWorker->turn($queue,$guard),'An unexpected records error retries like a failed read');
$hold=$d->fresh()->observation['record_hold'];
same('read_exception',$hold['code'],'The hold keeps the closed code');
expect(preg_match('/^LogicException at self-heal-retry-test\.php:\d+$/D',$hold['detail']??'')===1,'The hold names the error class and place');
expect(!str_contains(json_encode($d->fresh()->observation),'never saved'),'The error message is not saved');
// A lookup that fails past the quick retries holds the records by itself, and the scheduler still reads it daily, so it is no stop for staff.
$p=$d->fresh()->observation;unset($p['record_hold']);$d->fresh()->update(['observation'=>$p]);$q->update(['tries'=>HoldingReadRetry::LIMIT-1,'due_at'=>0]);
$observation->during=static fn()=>throw new DomainException('Registrar read failed.');
same('read_failed',$worker->turn($queue,$guard),'The last quick lookup retry fails');
expect(HoldingObservationWork::stopped($d->fresh())&&HoldingReadRetry::status($d->fresh(),$clock->now())['read_retry_at']!==null,'A stopped lookup failure counts as a daily retry');
same(0,$alerts(),'The daily retry clears a lookup hold by itself, so it raises no staff alert');
$d->fresh()->update(['status'=>'grace']);expect(HoldingReadRetry::status($d->fresh(),$clock->now())['read_retry_at']!==null,'A domain in grace shows its daily retry time');
// A domain in grace reads no record family, so its next successful lookup of this identity ends the failure, its hold and the retry by itself.
$clock->instant=$clock->now()->setTimestamp((int)(clone $q)->value('due_at'));
same('refreshed',$worker->turn($queue,$guard),'The next lookup in grace succeeds');
$healed=$d->fresh();$read=HoldingReadRetry::status($healed,$clock->now());
same([false,false,null,false,0],[isset($healed->observation['record_failure']),ObservationRecords::held($healed),$read['read_retry_at'],HoldingObservationWork::stopped($healed),(int)(clone $q)->value('tries')],
    'A successful lookup in grace clears the failure, its hold and the daily retry');
// A family failure saved apart waits for that family's own read, which only an active domain gets: in grace the lookup stays a success.
ObservationRecords::hold($healed,'records_unavailable',$clock->now(),'read_failed','srv');
same(['refreshed',true],[HoldingReadRetry::result($d->fresh(),'refreshed'),ObservationRecords::held($d->fresh())],'In grace a family hold stays and leaves the lookup a success');
$d->fresh()->update(['status'=>'active']);same('read_failed',HoldingReadRetry::result($d->fresh(),'refreshed'),'An active domain retries its held family');
$p=$d->fresh()->observation;unset($p['record_hold']);$d->fresh()->update(['observation'=>$p]);
// Legacy stopped work has no retry receipt. A repaired, verified account gets one recovery only.
$p=$d->fresh()->observation;unset($p['read_retry']);$d->fresh()->update(['observation'=>$p]);$q->update(['safe_code'=>'configuration_unverified','tries'=>5]);$state->fault='';
same('refreshed',$worker->turn($queue,$guard),'Legacy stop automatically resumes after configuration matches');
// Repair verification after the failed read transaction, before the worker saves its receipt.
// Native rollback events and encrypted settings reproduce the persistence race without wire I/O.
$verified=$d->server->settings()->where('key','domains_verified_credentials')->sole();$valid=$verified->value;
$verified->value='';$verified->save();$repaired=false;
\Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class,static function()use($verified,$valid,&$repaired):void {
    if($repaired){return;}$repaired=true;$verified->value=$valid;$verified->save();
});
$q->update(['safe_code'=>null,'tries'=>0,'due_at'=>0]);$before=count($observation->calls);
same('configuration_unverified',$worker->turn($queue,$guard),'Pre-read verification failure is retained');
expect($repaired,'Verification was repaired between failure and persistence');same($before,count($observation->calls),'Unverified configuration sent no read');
$resumes=(int)(clone $q)->value('resumes');
same('refreshed',$worker->turn($queue,$guard),'Repair before failure persistence automatically resumes');
same($resumes+1,(int)(clone $q)->value('resumes'),'Repair uses one bounded automatic resume');
same('idle',$worker->turn($queue,$guard),'Successful recovery keeps the normal schedule');
// A refusal on unchanged verified credentials must not become an automatic retry loop.
$q->update(['safe_code'=>null,'tries'=>0,'due_at'=>0]);$clock->instant=$clock->now()->modify('+61 seconds');
$refusedWorker=new HoldingObservationWork(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports,
    observationReader:static fn()=>throw new DomainException('Registrar configuration could not be verified.')),$clock);
same('configuration_unverified',$refusedWorker->turn($queue,$guard),'Reader verification refusal is retained');
$before=count($observation->calls);same('idle',$worker->turn($queue,$guard),'Unchanged failed configuration stays stopped');
same($before,count($observation->calls),'Stopped verification refusal sends no repeated read');
same($resumes+1,(int)(clone $q)->value('resumes'),'Unchanged failure consumes no extra resume');
$q->update(['safe_code'=>'binding_mismatch','tries'=>1,'due_at'=>0]);$calls=count($state->calls);
same('idle',$worker->turn($queue,$guard),'Permanent binding refusal stays stopped');same($calls,count($state->calls),'Permanent refusal sends no wire');
require_once __DIR__.'/Support/staff-panel.php';
$actor=staffUser([\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,'admin.domains.manage']);
(new \Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords($actor->id,$d->id,$d->authority_generation,$d->account_fingerprint))->handle(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports));
expect(!HoldingObservationWork::stopped($d->fresh()),'Successful optional staff retry restores daily read work');
same('refreshed',(clone $q)->value('safe_code'),'Manual read success does not leave a stale stopped heading');
foreach(['pending'=>300,'observed'=>86400]as$followState=>$delay){
 $current=$d->fresh();$p=$current->observation;$p['followup']=[...($p['followup']??[]),'state'=>$followState];$current->update(['observation'=>$p]);
 \Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::completedManually($current);
 same($clock->now()->getTimestamp()+$delay,(int)HoldingObservationWork::current($current)->sole()->due_at,$followState.' manual read keeps automatic follow-up cadence');}
// Scheduled reads and Sync now keep one failed-read streak and one count of tries: a failure of either extends it, a success of either ends it.
$observation->during=null;$state->fault='';$q=HoldingObservationWork::current($d->fresh());
$syncNow=static function(?\Closure $gate=null)use($actor,&$d,$readBindings,$clock,$ports):void {$clock->instant=$clock->now()->modify('+61 seconds');
 (new \Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords($actor->id,$d->id,$d->authority_generation,$d->account_fingerprint))->handle(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports,$gate));};
$scheduledRead=static function()use($q,$clock,$worker,$queue,$guard):string {$clock->instant=$clock->now()->modify('+61 seconds');(clone $q)->update(['due_at'=>0]);return $worker->turn($queue,$guard);};
$outcome=static fn():array=>[...$streak(),(int)(clone $q)->value('tries')];
$state->fault='GetDomainSRVHosts';same('read_failed',$scheduledRead(),'A scheduled read fails');$started=$clock->now()->format(DATE_ATOM);
$syncNow();same([$started,2,2],$outcome(),'A failed Sync now extends the scheduled streak');
$state->fault='';$syncNow();same([null,null,0],$outcome(),'A successful Sync now ends the streak');
expect(!isset($d->fresh()->observation['read_retry']['since']),'No start is left for a later failure to continue');
$state->fault='GetDomainSRVHosts';same('read_failed',$scheduledRead(),'The next scheduled read fails');$started=$clock->now()->format(DATE_ATOM);
same([$started,1,1],$outcome(),'A failure after a successful Sync now starts a new streak');
// The registrar fixture uses this once, so each failing lookup sets it again.
$state->fault='';$failing=static fn()=>throw new DomainException('Registrar read failed.');
$observation->during=$failing;$syncNow();same([$started,2,2],$outcome(),'A lookup that fails in Sync now counts too');
$observation->during=$failing;$syncNow(static fn()=>false);same([$started,3,3],$outcome(),'So does one that fails while record checks are closed');
for($i=4;$i<=HoldingReadRetry::LIMIT+1;$i++){$observation->during=$failing;$syncNow();}
same([$started,HoldingReadRetry::LIMIT+1,HoldingReadRetry::LIMIT],$outcome(),'Sync now keeps the same limit on tries');
same(86400,(int)(clone $q)->value('due_at')-$clock->now()->getTimestamp(),'Past the limit the next scheduled read is a day later');
$nativeSuccessful=true;echo "Bounded automatic read recovery passed\n";
