<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/demo-c-c1-observation.php';
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ObservationReader;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    DomainObservation, HoldingObservationWork, HoldingReadRetry,
};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;

staffPanel();$actor=staffUser([Staff::VIEW,'admin.domains.manage']);Auth::setUser($actor);
$wired=new DomainObservation($readBindings,$clock,$budget,$ports,null,static fn($binding)=>new ObservationReader($binding,$exchange));
$worker=new HoldingObservationWork($wired,$clock);
$queue=(object)['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint];$guard=static fn()=>null;
$work=static fn()=>HoldingObservationWork::current($d->fresh())->sole();
$due=static function()use($clock,$work):void{$clock->instant=$clock->now()->setTimestamp((int)$work()->due_at);};
$money=$nativeMoney();$originalBefore=$original->fresh()->getAttributes();

// A failed settings read saves its successful siblings and retries through the ordinary scheduler.
$state->fault='GetContacts';$tick();
same('read_failed',$worker->turn($queue,$guard),'A partial settings read schedules a retry');
same([1,60],[(int)$work()->tries,$work()->due_at-$clock->now()->getTimestamp()],'First partial failure uses the existing backoff');
expect(ObservationRecords::held($d->fresh()),'Partial settings remain unconfirmed');
same('complete',$d->fresh()->observation['records']['families']['dns']['state'],'Successful DNS is saved');
same(null,DomainNotices::notice($d->fresh()),'Automatic retry needs no staff warning');
expect(!HoldingObservationWork::stopped($d->fresh()),'Retryable settings do not stop the job');
$page=Livewire\Livewire::actingAs($actor)->test(ViewDomain::class,['record'=>$d->id]);
$page->assertSee('Sync will retry automatically')->assertActionEnabled('sync_now');
expect(str_contains(implode(' ',array_column(domainPage($page->html())['notices']??[],'text')),'Sync will retry automatically'),'Retry progress is a notice beside the Sync now button');
$page->assertActionHidden('resume_observation');
expect(str_contains($page->html(),'wire:poll.2s.keep-alive="pollManagement"'),'The page follows the automatic retry');
$state->calls=[];same('idle',$worker->turn($queue,$guard),'The backoff prevents immediate repeat reads');same([],$state->calls,'No reads before due');
$state->fault='';$due();same('refreshed',$worker->turn($queue,$guard),'The next scheduled read heals the settings');
expect(!ObservationRecords::held($d->fresh()),'Complete read clears the warning evidence');
same([0,false],[(int)$work()->tries,HoldingObservationWork::stopped($d->fresh())],'Success resets retries');
$page->call('pollManagement')->assertDontSee('Sync will retry automatically')->assertDontSee('Sync stopped');

// Manual Sync now must schedule the same recovery instead of leaving the old daily due time.
$state->fault='GetContacts';$tick();
$manual=new SyncDomainRecords((int)$actor->id,(int)$d->id,$d->authority_generation,$d->account_fingerprint);
$manual->handle($wired);
same([1,60],[(int)$work()->tries,$work()->due_at-$clock->now()->getTimestamp()],'Manual partial read schedules automatic recovery');
same('Sync retry scheduled',SyncDomainRecords::result($d->fresh())['title'],'Manual partial read reports automatic recovery');
expect(in_array('Sync retry scheduled',array_column(\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::entries($d->fresh()),'event'),true),'History records that manual sync scheduled automatic recovery');
$link=route('filament.admin.resources.domains.view',['record'=>$d->id]);$bell=App\Models\Notification::class;
$retryNotice=$bell::where('user_id',$actor->id)->where('title','Sync retry scheduled')->where('url',$link)->whereNull('read_at')->sole();
$colleague=$bell::create(['user_id'=>staffUser([Staff::VIEW])->id,'title'=>'Sync retry scheduled','body'=>$d->domain,'url'=>$link]);
$event=$bell::create(['user_id'=>$actor->id,'title'=>'Domain records changed','body'=>$d->domain,'url'=>$link]);
$elsewhere=$bell::create(['user_id'=>$actor->id,'title'=>'Sync retry scheduled','body'=>'other.test','url'=>route('filament.admin.resources.domains.view',['record'=>$d->id+1000])]);
$state->fault='';$due();same('refreshed',$worker->turn($queue,$guard),'Scheduled worker heals manual partial read');
same(null,SyncDomainRecords::result($d->fresh()),'Automatic success clears the cached partial result');
same([true,true],[$retryNotice->fresh()?->read_at!==null,$colleague->fresh()?->read_at!==null],'A complete read marks this domain\'s failed-read notices read for every staff member');
same([null,null],[$event->fresh()->read_at,$elsewhere->fresh()->read_at],'Event notices and other domains\' notices stay unread');
// A lookup after expiry reads no record families, so a family notice stays unread until an active read releases the hold.
$state->fault='GetContacts';$tick();$manual->handle($wired);
$familyNotice=$bell::where('title','Sync retry scheduled')->where('url',$link)->whereNull('read_at')->sole();
foreach(['grace','expired'] as $status){
    $d->update(['status'=>$status]);$state->fault='';$tick();same('refreshed',$wired->run($d->id),'A '.$status.' lookup succeeds');
    same([true,null],[ObservationRecords::held($d->fresh()),$familyNotice->fresh()->read_at],'A '.$status.' lookup keeps the held family\'s notice unread');
}
$d->update(['status'=>'active']);$wired->run($d->id);
expect(!ObservationRecords::held($d->fresh())&&$familyNotice->fresh()->read_at!==null,'The active read that releases the family marks its notice read');
// A complete records read releases the family even when the registrar facts differ from the saved domain.
$state->fault='GetContacts';$tick();$manual->handle($wired);
$familyNotice=$bell::where('title','Sync retry scheduled')->where('url',$link)->whereNull('read_at')->sole();
$expiry=$d->fresh()->provider_expires_at;$d->update(['provider_expires_at'=>$expiry->copy()->addYear()]);
$state->fault='';$tick();same('unresolved',$wired->run($d->id),'A read with a different expiry reports the mismatch');
expect(!ObservationRecords::held($d->fresh())&&$familyNotice->fresh()->read_at!==null,'The drifting read that releases the family marks its notice read');
$d->update(['provider_expires_at'=>$expiry]);

// A partial job saved by the previous policy resumes without staff resetting its budget.
$state->fault='GetContacts';$tick();$wired->run($d->id,readRecords:true);
HoldingObservationWork::current($d)->update(['safe_code'=>'read_exception','tries'=>1,'due_at'=>$clock->now()->getTimestamp()]);
same('read_failed',$worker->turn($queue,$guard),'An old partial stop resumes through the existing worker');
same(2,(int)$work()->tries,'Resuming old partial work preserves its attempts');
$state->fault='';$due();$worker->turn($queue,$guard);

// Unknown flag values are partial without a transport exception, and need the same bounded retries.
$observation->fault='unknown_lock';
HoldingObservationWork::current($d)->update(['due_at'=>$clock->now()->getTimestamp()+61]);$due();
for($try=1;$try<=HoldingReadRetry::LIMIT;$try++){
    same('read_failed',$worker->turn($queue,$guard),'Partial flag retry '.$try);
    same($try,(int)$work()->tries,'Each failed attempt consumes its retry budget');
    same(HoldingReadRetry::delay($try),$work()->due_at-$clock->now()->getTimestamp(),'Bounded backoff '.$try);
    same($try===HoldingReadRetry::LIMIT,HoldingObservationWork::stopped($d->fresh()),'Warning appears only after the retry budget');
    if($try<HoldingReadRetry::LIMIT){same(null,DomainNotices::notice($d->fresh()),'No warning before retries finish');}
    $due();
}
same('read_failed',$worker->turn($queue,$guard),'Exhausted work retries a day later on its own');
same([HoldingReadRetry::LIMIT,true],[(int)$work()->tries,HoldingObservationWork::stopped($d->fresh())],'The warning stays while the daily retry still fails');
$notice=DomainNotices::notice($d->fresh());
same(['flags',true],[$d->fresh()->observation['record_hold']['family'],$notice['sync']],'Exhaustion leaves one authorized recovery for the failed settings');
same(null,$notice['body'],'No duplicate recovery instruction');
$page->call('pollManagement')->assertActionEnabled('sync_now');
$observation->fault='';$manual->handle($wired);
expect(!ObservationRecords::held($d->fresh()),'Manual override succeeds after exhaustion');
same(0,(int)$work()->tries,'Manual success resets the exhausted budget');

// A permanent unsupported family must still warn immediately instead of burning retries.
$state->dns[]=$caa;$tick();HoldingObservationWork::current($d)->update(['due_at'=>$clock->now()->getTimestamp()]);
$worker->turn($queue,$guard);
expect(HoldingObservationWork::stopped($d->fresh()),'Unsupported CAA stops immediately');
expect(str_contains(DomainNotices::notice($d->fresh())['title'],"CAA records"),'Permanent cause stays explicit');
same($money,$nativeMoney(),'Read retries make no financial changes');
same($originalBefore,$original->fresh()->getAttributes(),'Read retries preserve the original registration');
foreach($state->calls as [$command]){expect(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::tryFrom($command)!==null,'Retries send only reads');}
$nativeSuccessful=true;echo "Partial sync scheduling, manual recovery, bounded exhaustion and permanent failure passed.\n";
