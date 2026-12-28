<?php
// Native staff workflow boundaries; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
$reuseRenewalHolding = true;
require __DIR__.'/Support/staff-operation-fixture.php';
require_once __DIR__.'/Support/notification-fixture.php';
use App\Models\{Credit,InvoiceTransaction};
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{EnomAnswerAction, OperationActions};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\CataloguePreview;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestNotice, StaffOperationReview, StaffReviewHistory};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffSyncReview;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSales;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{
    OperationReconciliation, ReconciliationEvidence, RegistrarAnswers, RegistrarCheck,
};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt,RenewalCompletion};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts,OperationSchema,OperationWriter,PurchaseFinalAnswer,ReadToken,StepKey};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    ObservationRecords, ObservationWork,
};
\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();
// Rows that differ only in a decision input read the page's own action objects instead of mounting the page again.
// Like a page test, the reader acts as staff: checkout fixtures sign the customer in.
$shown=static function(Paymenter\Extensions\Servers\Domains\Models\Operation $op,string $name)use($staff):bool{
    Auth::setUser($staff);$op=$op->fresh();if($name==='enom_answer'){return EnomAnswerAction::make($op,'')->isVisible();}
    return (bool)collect(OperationActions::make($op,StaffOperationReview::stamp($op,$op->domain)))->first(fn($a)=>$a->getName()===$name)?->isVisible();
};
$more=static fn($op)=>array_values(array_filter(['approve_charge','hold','disposition','refund','credit','replacement'],fn($name)=>$shown($op,$name)));
$domainResume=static function(Paymenter\Extensions\Servers\Domains\Models\Domain $d)use($staff):bool{Auth::setUser($staff);return (bool)(OperationActions::scheduledReads($d->fresh())[0]??null)?->isVisible();};
$seedAudit=static function($model,string $field,array $policy):void{
    $model->setAttribute($field,$policy);
    DB::table($model->getTable())->where('id',$model->id)->update([$field=>$model->getAttributes()[$field]]);
};
try{
// Native re-check calls the existing read-only reconciliation engine; actual proof alone can complete.
[$check]=$prepare(placeholderComFixtureName('staff-recheck-placeholder.com'));$calls=count($observation->calls);
$pendingPolicy=$check->policy;
$next=$clock->now()->modify('+7 minutes');
$last=$clock->now()->modify('-2 minutes')->getTimestamp();
// Last check keeps the latest read through a deferral, and History showing a staff check's time is enough.
foreach ([['deferred',null,false],['unavailable',$last,false],['checked',$last,false],['deferred',$last,false],['checked',$last,true]] as [$outcome,$read,$audited]) {
    $result=['outcome'=>$outcome,'reason'=>$outcome==='deferred'?'scheduled':null,'at'=>$last,'next_at'=>$next->getTimestamp(),'read_at'=>$read];
    $audit=$audited?['staff_actions'=>[['action'=>'recheck','phase'=>'read_finished','key'=>'seeded','at'=>gmdate(DATE_ATOM,$last),'actor_name'=>'Staff','check'=>$result]]]:[];
    $check->update(['policy'=>[...$pendingPolicy,'status_check'=>$result,...$audit]]);
    $pending=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$check->id])->assertSee('Checking')->assertDontSee('Needs review')->assertActionVisible('recheck');
    $document=new DOMDocument(); @$document->loadHTML($pending->html());
    $times=array_map(static fn(DOMAttr $time)=>strtotime($time->value),iterator_to_array((new DOMXPath($document))->query('//time/@datetime')));
    same(1,count(array_keys($times,$next->getTimestamp(),true)),'Staff see the scheduled check instant once after '.$outcome);
    same($read===null?0:1,count(array_keys($times,$last,true)),'The latest read time shows once: '.$outcome.($audited?' in History':''));
}
$check->update(['policy'=>$pendingPolicy]);
$checkedPage=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$check->id])->callAction('recheck')->assertNotified('Registrar checked')
    ->assertSee('Completed')->assertSee('Registrar checked')->assertDontSee('has not confirmed')->assertDontSee('More')->assertActionHidden('recheck');
same('succeeded',$check->fresh()->state,'request.check: Reconciliation engine verifies actual charge and expiry');expect(count($observation->calls)>$calls,'Only explicit action reads');
$history=$check->fresh()->policy['staff_actions'];same('read_finished',end($history)['phase'],'Read result audited');
// Captured unknown/sent replies use the same audited staff route as accepted orders.
$preflight->cost='8.95';
[$captured]=$prepare(placeholderComFixtureName('staff-captured-placeholder.com'),'captured');
$original=$captured->acquisitionAttempt()?->attempt();
$callCount = count($observation->calls);
$arrangedSuccessor = false;
$successor = null;
$writer = new OperationWriter($clock);
DB::listen(static function ($query) use ($captured, $observation, $callCount, $clock, $writer, &$arrangedSuccessor, &$successor): void {
    if ($arrangedSuccessor || count($observation->calls) <= $callCount || DB::transactionLevel() === 0
        || !str_contains($query->sql, 'from "domains_operations" where "domain_id"')) { return; }
    $arrangedSuccessor = true;
    $clock->instant = $clock->now()->modify('+'.OperationReconciliation::READ_SECONDS.' seconds');
    $sealed = OperationAttempts::sealed((int) $captured->id, new StepKey('register', 1), true);
    $successor = $writer->openRead($sealed->token, $clock->now()->modify('+1 minute'));
});
$reconcile->run($captured->id);
expect($successor instanceof ReadToken, 'A successor can claim the read after the first provider reply and deadline');
$sealed = OperationAttempts::attempt($successor->attempt);
same([true, 'uncertain', $successor->token], [$sealed->purchaseEvidence->ownership !== 'none', $captured->fresh()->state,
    $sealed->readToken], 'The former reader retains ownership evidence without settling or releasing its successor');
DB::transaction(static function () use ($captured, $writer, $successor): void {
    $captured->newQuery()->whereKey($captured->id)->lockForUpdate()->firstOrFail();
    $writer->closeRead($successor);
});
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$captured->id])->callAction('recheck')->assertNotified('Registrar checked');
same('succeeded',$captured->fresh()->state,'Staff settles captured order without another purchase');
same($original,array_diff_key($captured->fresh()->acquisitionAttempt()?->attempt(),['reconciliation'=>true]),'Staff recovery preserves original unknown execution');
// The send guard refuses before a response. The page must say that and name a next step.
[$deferred]=$prepare(placeholderComFixtureName('staff-deferred-placeholder.com'),'captured');
$observation->fault='send_guard';
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$deferred->id])->callAction('recheck')
    ->assertNotified('Check delayed')->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($deferred->fresh()->policy['status_check']['next_at']))->assertDontSee('Status checked');
same('deferred',$deferred->fresh()->policy['status_check']['outcome'],'Guard refusal is saved as deferred, never checked');
expect($deferred->fresh()->policy['status_check']['next_at']>$clock->now()->getTimestamp(),'Deferred read has an automatic next due time');
// A lost reply retains its staff answer boundary and cannot claim a completed read.
[$uncheckable]=$prepare(placeholderComFixtureName('staff-no-reply-placeholder.com'),'null');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$uncheckable->id])->callAction('recheck')
    ->assertNotified()->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($uncheckable->fresh()->policy['status_check']['answer_after']))->assertDontSee('Status checked');
same('awaiting_answer',$uncheckable->fresh()->policy['status_check']['outcome'],'Lost reply retains the registrar answer state');
same((new \DateTimeImmutable(($uncheckable->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']))->modify('+24 hours')->getTimestamp(),$uncheckable->fresh()->policy['status_check']['answer_after'],'Staff answer waits 24 hours from this dispatch');
expect(in_array(ReadCommand::Info,$observation->calls,true),'A lost Enom reply still reads the domain before staff ask for a case');
[$transportFailure]=$prepare(placeholderComFixtureName('staff-failed-read-placeholder.com'),'captured');
$observation->fault='transport';
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$transportFailure->id])->callAction('recheck')
    ->assertNotified('Cannot check registrar')->assertDontSee('Needs review')->assertActionVisible('recheck');
[$lastPoll]=$prepare(placeholderComFixtureName('staff-last-read-placeholder.com'),'captured');
$policy=$lastPoll->policy;$policy['reconciliation']['polls']=4;$lastPoll->update(['policy'=>$policy]);$observation->fault='wrong-charge';
$reconcile->run($lastPoll->id);
same([null,null],[$lastPoll->fresh()->policy['status_check']['next_at'],RuntimeCandidates::handler($lastPoll->fresh(),$clock->now(),true,true)],'Exhausted reads have no automatic wake');

// Proven completion with retained execution/seal closes every operation-scoped action.
expect((($check->fresh()->acquisitionAttempt()?->attempt() ?? [])['execution']??null)!==null,'Completed fixture retains a known send response');
$closed=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$check->id])->assertDontSee('More')
    ->assertSee('Completed')->assertDontSee('has not confirmed');
$notice=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestNotice::for($check->fresh());
same([null,'domain'],[$notice['action']??null,$notice['link']??null],'Completed request with details to fix offers no request action, only the domain');
$before=[$check->fresh()->getRawOriginal(),$check->domain->fresh()->getRawOriginal()];
foreach(array_keys(StaffOperationReview::ACTIONS) as $action){
    // Resume sync sits on the domain page; every action is still refused below.
    if($action!=='resume_observation'){$closed->assertActionHidden($action);}
    commerceReject(fn()=>$run($check->fresh(),$action));
    same($before,[$check->fresh()->getRawOriginal(),$check->domain->fresh()->getRawOriginal()],'Direct completed action leaves operation and domain unchanged');
}
// Domain recovery appears for stopped scheduled work, never on the completed request.
// Completion already queued the initial read. Stop that exact row instead of creating a duplicate.
$stoppedKey=['domain_id'=>$check->domain_id,'generation'=>$check->authority_generation,'phase'=>hash('sha256',$check->operation_key)];
DB::table('domains_observation_work')->updateOrInsert($stoppedKey,['server_id'=>$check->server_id,'account_fingerprint'=>$check->account_fingerprint,'due_at'=>0,'safe_code'=>'read_unavailable','tries'=>5]);
$stopped=DB::table('domains_observation_work')->where($stoppedKey)->value('id');
$savedPolicy=$check->fresh()->policy;
foreach([89,90] as $rows){
    $seedAudit($check->fresh(),'policy',[...$savedPolicy,'staff_actions'=>array_fill(0,$rows,$history[0])]);
    if($rows===90){commerceReject(fn()=>$run($check->fresh(),'resume_observation'));}
    same($rows===89,$domainResume($check->domain),'Scheduled resume respects request audit capacity');
}
$seedAudit($check->fresh(),'policy',$savedPolicy);
$stoppedPage=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$check->domain_id])->assertActionVisible('resume_observation');
same([],$more($check),'Stopped domain work adds no request action');
foreach(array_keys(StaffOperationReview::ACTIONS) as $action){if($action!=='resume_observation'){commerceReject(fn()=>$run($check->fresh(),$action));}}
$stoppedPage->callAction('resume_observation')->assertNotified('Sync resumed');
expect(str_contains($stoppedPage->html(),'wire:poll.2s.keep-alive="pollManagement"'),'An open page follows the resumed scheduler read');
DB::table('domains_observation_work')->where('id',$stopped)->update(['safe_code'=>'refreshed']);
$stoppedPage->call('pollManagement');
expect(!str_contains($stoppedPage->html(),'wire:poll.'),'Completed scheduled read stops polling');
DB::table('domains_observation_work')->where('id',$stopped)->update(['safe_code'=>null]);
same(1,(int)DB::table('domains_observation_work')->where('id',$stopped)->value('resumes'),'staff.sync-resume: Stopped domain work remains resumable after purchase completion');
same([],$more($check),'Resumed domain work adds no request action');
commerceReject(fn()=>$run($check->fresh(),'resume_observation'));
// 875ef5d4 keeps a healthy queued retry automatic; only stopped work needs staff resume.
ObservationRecords::hold($check->domain->fresh(),'records_unavailable',$clock->now());
$retryBefore=(array)DB::table('domains_observation_work')->where('id',$stopped)->first();
Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$check->domain_id])->assertActionHidden('resume_observation');
same($retryBefore,(array)DB::table('domains_observation_work')->where('id',$stopped)->first(),'Viewing a queued record hold cannot reset its retry');
expect(ObservationRecords::held($check->domain->fresh()),'The record hold waits for a real successful read');
DB::table('domains_observation_work')->where('id',$stopped)->update(['safe_code'=>'records_incomplete']);
Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$check->domain_id])->assertActionVisible('resume_observation')
    ->callAction('resume_observation')->assertNotified('Sync resumed');
expect(!ObservationRecords::held($check->domain->fresh()),'Domain recovery clears the record hold');
same(2,(int)DB::table('domains_observation_work')->where('id',$stopped)->value('resumes'),'Stopped record hold resumes its current job');
// Sync now reads outside a job row and can set a hold, so with no row its own button is the way back, and a complete read clears the hold.
DB::table('domains_observation_work')->where('id',$stopped)->delete();ObservationRecords::hold($check->domain->fresh(),'records_unavailable',$clock->now());
$noRow=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$check->domain_id])->assertActionHidden('resume_observation');
$noRow->assertActionEnabled('sync_now');
$noticeRecovery=static function(string $html,string $action): void {
    $dom=new DOMDocument;@$dom->loadHTML($html);$xpath=new DOMXPath($dom);
    $buttons='//button[@*[name()="wire:click"][contains(.,"sync_now") or contains(.,"resume_observation")]]';
    same(1,$xpath->query($buttons)->length,'The domain offers one read recovery');
    same(1,$xpath->query('//*[@data-piece="notice"]'.$buttons.'[contains(@*[name()="wire:click"],"'.$action.'")]')->length,'The stopped read offers '.$action);
};
$noticeRecovery($noRow->html(),'sync_now');unset($noRow);
// Any domain can stop syncing. One with no request resumes on its own page, through the same writer, audited in its history.
[$solo]=$prepare(placeholderComFixtureName('staff-solo-placeholder.com'));$run($solo,'recheck');$soloDomain=$solo->domain->fresh();
DB::table('domains_observation_work')->where('domain_id',$soloDomain->id)->delete();$removeFixtureRequest($solo->id);
$soloWork=DB::table('domains_observation_work')->insertGetId(['server_id'=>$soloDomain->server_id,'account_fingerprint'=>$soloDomain->account_fingerprint,'domain_id'=>$soloDomain->id,
    'generation'=>$soloDomain->authority_generation,'phase'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::phase($soloDomain),'due_at'=>0,'safe_code'=>'read_unavailable','tries'=>5]);
$savedPolicy=$soloDomain->renewal_policy??[];
foreach([99,100] as $rows){
    $seedAudit($soloDomain->fresh(),'renewal_policy',[...$savedPolicy,'staff_holdings'=>array_fill(0,$rows,['action'=>'resume_observation'])]);
    if($rows===100){commerceReject(fn()=>app(ObservationWork::class)->resume($soloWork,'staff_review',new StaffSyncReview((int)$staff->id,(int)$soloDomain->id,StaffSyncReview::stamp($soloDomain->fresh()),'Reviewed current evidence',$clock)));}
    same($rows===99,$domainResume($soloDomain),'Scheduled resume respects domain audit capacity');
}
$seedAudit($soloDomain->fresh(),'renewal_policy',$savedPolicy);
$soloPage=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$soloDomain->id])->assertActionVisible('resume_observation')->assertActionEnabled('sync_now');
same(5,(int)DB::table('domains_observation_work')->where('id',$soloWork)->value('tries'),'Viewing stopped work preserves its exhausted retry budget');
commerceReject(fn()=>app(ObservationWork::class)->resume($soloWork,'staff_review',new StaffSyncReview((int)$staff->id,(int)$soloDomain->id,'stale',StaffOperationReview::ACTIONS['resume_observation'],$clock)));
commerceReject(fn()=>app(ObservationWork::class)->resume($soloWork,'staff_review',new StaffSyncReview((int)$staff->id+1,(int)$soloDomain->id,StaffSyncReview::stamp($soloDomain->fresh()),StaffOperationReview::ACTIONS['resume_observation'],$clock)));
same(0,(int)DB::table('domains_observation_work')->where('id',$soloWork)->value('resumes'),'A stale or foreign review resumes nothing');
// Resuming a sync needs no manage right; without it Resume sync is the stopped read's only recovery.
$staff->role->update(['permissions'=>array_values(array_diff($all,['admin.domains.manage']))]);unset($soloPage);
$soloPage=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$soloDomain->id])->assertActionVisible('resume_observation');
$noticeRecovery($soloPage->html(),'resume_observation');
$soloPage->callAction('resume_observation')->assertNotified('Sync resumed');
same(1,(int)DB::table('domains_observation_work')->where('id',$soloWork)->value('resumes'),'No-request domain resumes');
same(false,$domainResume($soloDomain),'A resumed no-request domain offers no second resume');
$staff->role->update(['permissions'=>$all]);unset($soloPage);
// Read resume retains original attempt/funding; limits and current generation remain engine-owned.
[$resume]=$prepare(placeholderComFixtureName('staff-resume-placeholder.com'));
// A registration switches from Recheck to Resume at the fifth poll.
Auth::setUser($staff);
foreach([4,5] as $polls){
    $boundary=$resume->fresh();
    $policy=$boundary->policy;$policy['reconciliation']=['polls'=>$polls];$policy['renewal_polls']=0;
    $boundary->setAttribute('policy',$policy);
    $decide=collect(OperationActions::make($boundary,StaffOperationReview::stamp($boundary,$boundary->domain)))->keyBy(fn($a)=>$a->getName());
    same([$polls===4,$polls===5],[$decide['recheck']->isVisible(),$decide['resume_reads']->isVisible()],'Registration read limit at '.$polls.' polls');
}
$savedPolicy=$resume->policy;
foreach([4=>['recheck',88],5=>['resume_reads',89]] as $polls=>[$action,$limit]){
    foreach([$limit,$limit+1] as $rows){
        $seedAudit($resume->fresh(),'policy',[...$savedPolicy,'reconciliation'=>['polls'=>$polls],'staff_actions'=>array_fill(0,$rows,$history[0])]);
        if($rows>$limit){commerceReject(fn()=>$run($resume->fresh(),$action));}
        same([$rows===$limit,true],[$shown($resume,$action),$rows===$limit||(RequestNotice::for($resume->fresh())['action']??null)!==$action],'Request read and its notice step respect audit capacity: '.$action);
    }
}
DB::table($resume->getTable())->where('id',$resume->id)->update(['policy'=>$resume->getRawOriginal('policy')]);
same($resume->getRawOriginal(),$resume->fresh()->getRawOriginal(),'Deciding on copies writes nothing');
$p=$resume->policy;$p['reconciliation']=['polls'=>5];$resume->update(['policy'=>$p]);$original=$resume->fresh()->acquisitionAttempt()?->attempt();
$start=$clock->now();
$resumedPage=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$resume->id])->callAction('resume_reads')->assertNotified('Status checks restarted')
    ->assertSee('Status checks restarted')->assertActionHidden('resume_reads')->assertActionVisible('recheck');
expect(str_contains($resumedPage->html(),'wire:poll.'),'The request page follows a restarted status check');
same('scheduled',$resume->fresh()->policy['status_check']['outcome'],'Resume clears stale status');same($clock->now()->getTimestamp(),$resume->fresh()->policy['status_check']['next_at'],'Resume is due immediately');same(0,$resume->fresh()->policy['reconciliation']['polls'],'request.check-restart: Bounded read budget reset');same($original,$resume->fresh()->acquisitionAttempt()?->attempt(),'Read resume cannot reset attempt');
$resumedPage->call('pollRequest')->assertSuccessful();
expect(str_contains($resumedPage->html(),'wire:poll.'),'The request follows its pending check');
// The registrar can take hours: the page asks less often as it waits, and keeps asking.
$pace=[];
foreach([0,119,120,899,900,86400] as $seconds){
    $clock->instant=$start->modify('+'.$seconds.' seconds');
    $pace[$seconds]=preg_match('/wire:poll\.(\d+)s/',$resumedPage->call('$refresh')->html(),$found)?(int)$found[1]:null;
}
$clock->instant=$start;
same([0=>2,119=>2,120=>10,899=>10,900=>60,86400=>60],$pace,'A waiting page asks every 2, then 10, then 60 seconds');
// A worker books the next check before leaving the transaction to read the registrar.
$reading=(new ReflectionMethod($reconcile,'capture'))->invoke($reconcile,$resume->id,new RegistrarCheck($clock));
expect($reading!==null,'The restarted check acquired a read');
$resumedPage->call('pollRequest')->assertSuccessful();
expect(str_contains($resumedPage->html(),'wire:poll.'),'The request follows the live read after booking');
DB::transaction(static function()use($writer,$reading,$resume):void{
    $resume->newQuery()->whereKey($resume->id)->lockForUpdate()->firstOrFail();
    $writer->closeRead($reading->token);
});
// Registration confirmation makes record sync eligible and queues its initial work.
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$resume->id])->callAction('recheck')->assertNotified('Registrar checked');
$resume=$resume->fresh();
$resumedPage->call('pollRequest')->assertSuccessful();
same($resume->state,$resumedPage->instance()->getRecord()->state,'The original tab shows the completed request');
expect(!str_contains($resumedPage->html(),'wire:poll.'),'A completed check leaves the request page idle');
$jobKey=['domain_id'=>$resume->domain_id,'generation'=>$resume->authority_generation,'phase'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::phase($resume->domain->fresh())];
DB::table('domains_observation_work')->updateOrInsert($jobKey,['server_id'=>$resume->server_id,'account_fingerprint'=>$resume->account_fingerprint,'due_at'=>0,'safe_code'=>'read_unavailable','tries'=>5]);
$job=DB::table('domains_observation_work')->where($jobKey)->value('id');
// Resume sync lives on the domain page; the request page does not offer it.
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$resume->id])->assertDontSee('Resume sync');
Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$resume->domain_id])->callAction('resume_observation')->assertNotified('Sync resumed');
same(1,(int)DB::table('domains_observation_work')->where('id',$job)->value('resumes'),'Scheduled read resume counted');
// Selection shares the same binding/generation/phase scope as stopped-state detection.
$current=DB::table('domains_observation_work')->where('id',$job)->sole();
foreach (['server_id'=>$current->server_id+100,'account_fingerprint'=>str_repeat('a',64),'generation'=>$current->generation+1,'phase'=>'old-phase'] as $field=>$value) {
    DB::table('domains_observation_work')->where('id',$job)->update([$field=>$value]);
    same(null,ObservationWork::currentId($resume->domain->fresh()),'Foreign work cannot be selected for the current holding');
    commerceReject(fn()=>$run($resume->fresh(),'resume_observation'));
    DB::table('domains_observation_work')->where('id',$job)->update([$field=>$current->$field]);
}
// A newer historical phase or generation must not hide current resumable work.
$foreign=[];
foreach (['generation'=>$current->generation+1,'phase'=>'old-phase'] as $field=>$value) {
    $row=(array)$current;unset($row['id']);$row[$field]=$value;
    $id=DB::table('domains_observation_work')->insertGetId($row);$foreign[]=$id;
    $before=DB::table('domains_observation_work')->where('id',$job)->value('resumes');
    DB::table('domains_observation_work')->where('id',$job)->update(['safe_code'=>'read_unavailable','tries'=>5]);
    $run($resume->fresh(),'resume_observation');
    same($before+1,DB::table('domains_observation_work')->where('id',$job)->value('resumes'),'Staff resumes the current job despite newer historical work');
    same(1,DB::table('domains_observation_work')->where('id',$id)->value('resumes'),'Historical saved work stays unchanged');
}
DB::table('domains_observation_work')->where('id',$job)->update(['phase'=>'missing-current-phase']);
commerceReject(fn()=>$run($resume->fresh(),'resume_observation'));
foreach ($foreign as $id) { same(1,DB::table('domains_observation_work')->where('id',$id)->value('resumes'),'No current job never falls back to historical work'); }
DB::table('domains_observation_work')->where('id',$job)->update(['phase'=>$current->phase]);
DB::table('domains_observation_work')->where('id',$job)->update(['resumes'=>20]);commerceReject(fn()=>$run($resume->fresh(),'resume_observation'));
// A temporarily unfunded virgin renewal can re-release only after exact funding restoration.
[$renew,$domain,$binding]=$makeRenewal(placeholderComFixtureName('staff-renewal-placeholder.com'));$renew->update(['state'=>'held','safe_code'=>'renewal_funding_or_authority']);
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$renew->id])->callAction('release')->assertNotified('Hold released');
same('queued',$renew->fresh()->state,'Held renewal re-release');$run($renew->fresh(),'hold');$run($renew->fresh(),'refund');
// Exact old credit settlement automatically releases an ordinary replacement before expiry.
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');$automatic=$billing->invoice($domain->id,$user);
expect($automatic->id!==$renew->invoice_id,'Exact settled refund creates replacement without a staff step');
expect(RenewalReplacements::reviewed($renew->fresh(),$domain->fresh()),'Automatic exact-settlement proof retained');
same(null,$renew->fresh()->policy['renewal_replacement']['actor_id'],'Automatic recovery never invents a staff actor');
same([],RenewalReplacements::activity($domain->fresh()),'Unchanged refunded debt shows no false financial warning');
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');$invoice=$billing->invoice($domain->id,$user);
expect($invoice->id!==$renew->invoice_id,'Replacement creates separate invoice, keeps original');
$replacement=Paymenter\Extensions\Servers\Domains\Models\Operation::where('invoice_id',$invoice->id)->sole();
expect(str_contains($replacement->operation_key,':replacement:'),'Replacement key is distinct');StoredWait::unpaid($replacement,'pending')->check('Replacement is never sent or implicitly funded');same('pending',$invoice->fresh()->status,'Replacement is never sent or implicitly funded');
\App\Helpers\ExtensionHelper::addPayment($invoice,null,$replacement->amount);
$clock->instant=new DateTimeImmutable('2027-10-18T11:59:00Z');same('pending',$runRenewal($replacement,$binding)->state,'Replacement sealed normally');
InvoiceTransaction::create(['invoice_id'=>$renew->invoice_id,'amount'=>'0.01','fee'=>'0.00','status'=>'succeeded']);
// The clock is on the expiry date, where owner requests stop; the scheduled path still reuses issued debt.
same($invoice->id,$billing->invoice($domain->id)->id,'Late old payment never duplicates admitted replacement');
expect(RenewalReplacements::activity($domain->fresh())!==[],'Late old financial activity is a read-only review fact');
$completion=app(\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalCompletion::class);$state->fail=\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Info;
$calls=count($state->calls);same('pending',$completion->run($replacement->id)->state,'Engine read remains available after late old payment');expect(count($state->calls)>$calls,'No global lock-time freeze');
$state->fail=null;$state->expiry='2028-10-18';$state->charge='8.00';
same([(int)$renew->id],RenewalReplacements::activityIds($domain->fresh()),'Late refunded-debt activity exposes the affected request ID');

// The late payment shows on the refunded request it landed on; the replacement still offers Check status.
Auth::setUser($staff);same('invoice',RequestNotice::for($renew->fresh())['link']??null,'The late payment shows on the refunded request');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$replacement->id])->assertDontSeeText(RequestNotice::for($renew->fresh())['title'])
    ->callAction('recheck')->assertNotified('Registrar checked');
same('succeeded',$replacement->fresh()->state,'Staff readback completes sealed replacement after old late payment');
// Before admission, changed old settlement still blocks a new obligation.
[$late,$lateDomain]=$makeRenewal(placeholderComFixtureName('staff-replacement-late-placeholder.com'));$run($late,'hold');$run($late->fresh(),'refund');
// Approving another renewal issues nothing, so no surface claims an invoice. With Auto-renew off each says who acts next.
$approval=static fn()=>Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$late->id])->mountAction('replacement');
$asks=static fn($page)=>(string)$page->instance()->getMountedAction()->getModalDescription();$onWords=$asks($approval());
$lateDomain->update(['renewal_policy'=>[...($lateDomain->renewal_policy??[]),'owner_auto_renew'=>false]]);$offWords=$asks($approval());
$invoices=\App\Models\Invoice::count();fixtureNotifications();
$approval()->setActionData(['reason'=>'Customer asked to renew again'])->callMountedAction()->assertHasNoActionErrors();
$toast=collect(fixtureNotifications())->last();$entry=collect(StaffReviewHistory::rows($late->fresh()))->last();
same($invoices,\App\Models\Invoice::count(),'Approval issues no invoice');
$next=RenewalReplacements::next('owner');
same([false,true,$next,true],[str_contains($onWords,$next),str_contains($offWords,$next),$toast['body'],str_ends_with($entry['sub'],$next)],'The customer must request it, said only with Auto-renew off');
$lateDomain->update(['renewal_policy'=>[...$lateDomain->renewal_policy,'owner_auto_renew'=>true]]);
expect(str_ends_with(collect(StaffReviewHistory::rows($late->fresh()))->last()['sub'],$next),'History keeps what was true at the approval');
InvoiceTransaction::create(['invoice_id'=>$late->invoice_id,'amount'=>'0.01','fee'=>'0.00','status'=>'succeeded']);
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');commerceReject(fn()=>$billing->invoice($lateDomain->id,$user));
// Exhausted renewal read recovery is separately bounded and preserves all financial/send evidence.
[$readRenew,$readDomain,$binding]=$makeRenewal(placeholderComFixtureName('staff-renewal-resume-placeholder.com'));
$runRenewal($readRenew,$binding);$readRenew->refresh();$policy=$readRenew->policy;$policy['renewal_polls']=5;$readRenew->update(['policy'=>$policy]);
foreach([4,5] as $polls){
    $policy=$readRenew->fresh()->policy;$policy['renewal_polls']=$polls;$policy['reconciliation']=['polls'=>0];$readRenew->update(['policy'=>$policy]);
    same([$polls===4,$polls===5],[$shown($readRenew,'recheck'),$shown($readRenew,'resume_reads')],'Renewal read limit at '.$polls.' polls');
}

$before=[renewalRecord($readRenew),MoneyFacts::evidence($readRenew->fresh()),$readRenew->domain->fresh()->reservation_name];
$renewPage=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$readRenew->id])->callAction('resume_reads')->assertNotified('Status checks restarted')
    ->assertActionHidden('resume_reads')->assertActionVisible('recheck')->assertSee('Status checks restarted');
same(0,$readRenew->fresh()->policy['renewal_polls'],'Renewal read budget explicitly resumed');
same($before,[renewalRecord($readRenew),MoneyFacts::evidence($readRenew->fresh()),$readRenew->domain->fresh()->reservation_name],'Renewal resume preserves financial/send evidence');
$state->expiry = $state->after;
$renewPage->callAction('recheck')->assertNotified('Registrar checked')->assertSee('Completed')->assertDontSee('More')->assertDontSee('has not confirmed');
same('succeeded',$readRenew->fresh()->state,'Renewal readback completes original attempt');
commerceReject(fn()=>$run($readRenew->fresh(),'disposition'));
[$limitRenew,,$binding]=$makeRenewal(placeholderComFixtureName('staff-renewal-resume-limit-placeholder.com'));$runRenewal($limitRenew,$binding);$limitRenew->refresh();
$policy=$limitRenew->policy;$policy['renewal_polls']=5;$policy['renewal_resumptions']=array_fill(0,20,['prior_polls'=>5,'at'=>$clock->now()->format(DATE_ATOM)]);$limitRenew->update(['policy'=>$policy]);
commerceReject(fn()=>$run($limitRenew,'resume_reads'));
expect(RequestOffers::readLimit($limitRenew->fresh()),'Exhausted renewal remains stopped');
same([false,false],[$shown($limitRenew,'resume_reads'),$shown($limitRenew,'recheck')],'An exhausted resume budget offers neither status action');
expect(!in_array(RequestNotice::for($limitRenew->fresh())['action']??null,['resume_reads','recheck'],true),'Stopped notice offers no unavailable status action');
commerceReject(fn()=>operationWrite($limitRenew->fresh(),['policy'=>array_diff_key($limitRenew->fresh()->policy,['renewal_resumptions'=>true])]));
// An Enom lost reply reads the domain first. The read keeps facts only: no charge, completion or money change.
[$lost,$binding]=$prepare(placeholderComFixtureName('staff-lost-read-placeholder.com'),'absent');
$clock->instant=$clock->now()->modify('+25 hours');
DB::table('domains_accounts')->where('server_id',$lost->server_id)->update(['processing_enabled'=>false]);
$staff->role->update(['permissions'=>[...$all,Staff::POLICY,'admin.domains.settings.enom_answer']]);
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$lost->id])->assertActionHidden('enom_answer')->assertDontSee(\Paymenter\Extensions\Servers\Domains\Admin\Support\SupportDetails::LABEL)->assertActionVisible('recheck');
// The writer repeats the page rule: no Enom answer before one read of this attempt.
$unread=static function($op,string $why)use($staff,$clock):void{
    $r=new StaffSettingsReview($staff->id,$op->server_id,null,'enom_answer',StaffSettingsReview::ticket($staff->id,$op->server_id,null,'enom_answer',StaffSettingsReview::stamp($op->server_id,null)),'Record final synthetic Enom answer');
    $kept=$op->fresh()->getRawOriginal();$refusal=null;
    try{RegistrarAnswers::record($r,['operation_id'=>$op->id,'attempt_hash'=>RegistrarAnswers::reviewIdentity($op->fresh()),'outcome'=>'accepted','order_reference'=>'9001','case_reference'=>'synthetic-case-123',
        'evidence'=>'Enom checked the exact account, domain and attempt time.','confirmed'=>true],$clock->now());}catch(DomainException $error){$refusal=$error->getMessage();}
    same('Use Check status to read this attempt first, then record the registrar’s answer.',$refusal,$why.' refuses the answer before a read');
    same($kept,$op->fresh()->getRawOriginal(),$why.' stays unchanged');
};
$unread($lost,'An Enom lost registration reply');
$said=RegistrarCheck::forCustomer($lost->fresh());
same('Registration pending',$said['title'],'Before the first read the customer sees the pending registration line');
expect(!str_contains($said['body'],'Check status'),'Customers never see the staff Check status step');
// A read our send check stops before sending is no read of this attempt.
$observation->fault='send_guard';$reconcile->run($lost->id);$observation->fault='';
same(false,$lost->fresh()->policy['status_check']['read_attempted'],'A read refused before sending is not a read of this attempt');
$unread($lost,'A read refused before sending');
$before=[$lost->acquisitionAttempt()?->attempt(),MoneyFacts::evidence($lost),$lost->domain->reservation_name,$credit()];
$beforeExpiredCheck = $lost->fresh()->policy['status_check']; $clock->instant = new DateTimeImmutable('@'.$beforeExpiredCheck['next_at']);
$readStarted = count($observation->calls);
$delayed = false;
DB::listen(static function ($query) use ($clock, $observation, $readStarted, &$delayed): void {
    if (!$delayed && count($observation->calls) > $readStarted && DB::transactionLevel() > 0
        && str_contains($query->sql, 'from "users"')) {
        $delayed = true;
        $clock->instant = $clock->now()->modify('+'.OperationReconciliation::READ_SECONDS.' seconds');
    }
});
$reconcile->run($lost->id);
expect($delayed, 'The finishing lock crosses the read deadline after the registrar replied');
$sealed = OperationAttempts::sealed((int) $lost->id, new StepKey('register', 1));
same([true, true, null], [$sealed->purchaseEvidence->ownership !== 'none', $sealed->readUnresolved, $sealed->readToken],
    'Registrar ownership survives the delayed finishing lock and the read leaves a gap');
$booked = $lost->fresh()->policy['status_check']; same([$beforeExpiredCheck['next_at'], $beforeExpiredCheck['next_at'] + 600, [], false, 'deferred', 'scheduled'], [$booked['at'], $booked['next_at'], $booked['facts'], $booked['read_attempted'], $booked['outcome'], $booked['reason']], 'The expired read keeps only its booked time, not its result');
expect(in_array(ReadCommand::Info,$observation->calls,true),'Automatic recovery reads the domain before staff ask for a case');
expect(!in_array(ReadCommand::Order,$observation->calls,true)&&!in_array(ReadCommand::Orders,$observation->calls,true),'Missing order identity and unaccepted history never allow an order search');
$reconcile->run($lost->id); $lost->refresh();
same(['owned'=>true,'expiry'=>'2027-10-18','expiry_precision'=>'date','charge_confirmed'=>false],$lost->policy['status_check']['facts'],'Domain facts are kept without inventing an original charge');
same('awaiting_answer',$lost->policy['status_check']['outcome'],'Unknown original charge still needs the registrar answer');
same(1,$lost->policy['reconciliation']['polls'],'A completed read of a lost reply counts toward the read limit');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$lost->id])->assertActionVisible('enom_answer')->assertSee(\Paymenter\Extensions\Servers\Domains\Admin\Support\SupportDetails::LABEL);
// While an automatic check is scheduled the system can still read the result, so the page sends no one to the registrar's support yet.
$readPolicy=$lost->fresh()->policy;
$lost->fresh()->update(['policy'=>[...$readPolicy,'status_check'=>[...$readPolicy['status_check'],'outcome'=>'checked','next_at'=>$clock->now()->getTimestamp()+3600]]]);
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$lost->id])->assertActionHidden('enom_answer')->assertActionVisible('recheck')
    ->assertDontSee(\Paymenter\Extensions\Servers\Domains\Admin\Support\SupportDetails::LABEL);
// Once checks stop, recording the answer is the way out.
$lost->fresh()->update(['policy'=>[...$readPolicy,'status_check'=>[...$readPolicy['status_check'],'outcome'=>'checked','next_at'=>null]]]);
same(true,$shown($lost,'enom_answer'),'Once checks stop, the answer is offered');
$lost->fresh()->update(['policy'=>$readPolicy]);
same('uncertain',$lost->state,'A found domain cannot settle a lost purchase');
same(null,$lost->cost['actual']??null,'Unknown charge stays unknown');
same($before,[$lost->acquisitionAttempt()?->attempt(),MoneyFacts::evidence($lost),$lost->domain->fresh()->reservation_name,$credit()],'Reads keep the original attempt, reservation and payment');
// A matching domain read cannot prove the charge, but it rules out a negative answer and refund.
$recordNegativeAnswer = static function ($op) use ($staff, $clock): void {
    $review = new StaffSettingsReview($staff->id, $op->server_id, null, 'enom_answer',
        StaffSettingsReview::ticket($staff->id, $op->server_id, null, 'enom_answer', StaffSettingsReview::stamp($op->server_id, null)),
        'Record final synthetic Enom answer');
    RegistrarAnswers::record($review, ['operation_id' => $op->id, 'attempt_hash' => RegistrarAnswers::reviewIdentity($op),
        'outcome' => 'not_processed', 'order_reference' => '', 'case_reference' => 'synthetic-case-123',
        'evidence' => 'Enom checked the exact account, domain and attempt time.', 'confirmed' => true], $clock->now());
};
$refusesAnswer = static function ($op, string $scenario) use ($nativeMoney, $recordNegativeAnswer): void {
    $steps = DB::table(OperationSchema::STEPS)->where('operation_id', $op->id);
    $attempts = DB::table(OperationSchema::ATTEMPTS)->whereIn('step_id', (clone $steps)->select('id'));
    $evidence = DB::table(OperationSchema::EVIDENCE)->where('operation_id', $op->id);
    $rows = static fn ($query) => (clone $query)->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all();
    $snapshot = static fn () => [$op->fresh()->getRawOriginal(), $op->domain->fresh()->getRawOriginal(),
        $op->domain->service->fresh()->getRawOriginal(), $nativeMoney(), $rows($steps), $rows($attempts), $rows($evidence)];
    $before = $snapshot();
    $refused = false;
    try {
        $recordNegativeAnswer($op);
    } catch (DomainException $error) {
        $refused = true;
    }
    expect($refused, $scenario.' refuses a staff not-processed answer');
    same($before, $snapshot(), $scenario.' leaves the attempt, holding, native service and payment unchanged');
};
$refusesAnswer($lost, 'A matching registrar read');

$step = new StepKey('register', 1);
// The installed reader allows the same sealed-attempt read while its history gate stays closed.
$driver=$readBindings->reader($lost->server_id);
$reader=new CataloguePreview($driver, allowsReconciliation: true);
$context=requestContext($binding, CallConsumer::Staff, $clock);
same(true,$reader->reconcile(ReconciliationEvidence::attempt($lost,$lost->domain->fresh(),$binding),$context)->result()->evidence()->domain?->owned,'Installed reader reads a sealed lost attempt through a paid-changes hold');
// Once the read limit stops new reads, the earlier read of this attempt still lets staff record the answer.
$policy=$lost->fresh()->policy;$policy['reconciliation']['polls']=OperationReconciliation::POLL_LIMIT;$lost->fresh()->update(['policy'=>$policy]);$observation->fault='';$observation->calls=[];
$reconcile->run($lost->id);
same([],$observation->calls,'The read limit stops another read');
$answerPage = Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$lost->id])
    ->assertActionVisible('enom_answer');
DB::beginTransaction();
try {
    $attempt = PurchaseFinalAnswer::attempt($lost->fresh());
    DB::table(OperationSchema::EVIDENCE)->insert([
        'operation_id' => $lost->id, 'attempt_id' => $attempt->token->attemptId,
        'kind' => PurchaseFinalAnswer::KIND, 'source' => 'staff_answer', 'outcome' => 'not_processed',
        'recorded_at' => OperationAttempts::at($clock->now()),
        'authority_key' => hash('sha256', 'unreadable final purchase answer'), 'evidence' => 'unreadable',
    ]);
    Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $lost->id])
        ->assertSuccessful()->assertActionHidden('enom_answer');
    $answerPage->mountAction('enom_answer')->assertActionNotMounted('enom_answer');
} finally { DB::rollBack(); }
// A refused read and a resume keep that earlier read of this attempt.
$policy=$lost->fresh()->policy;$policy['reconciliation']['polls']=0;$lost->fresh()->update(['policy'=>$policy]);
$observation->fault='send_guard';$reconcile->run($lost->id);$observation->fault='';
same(true,$lost->fresh()->policy['status_check']['read_attempted'],'A refused read keeps the earlier read of this attempt');
$policy=$lost->fresh()->policy;$policy['reconciliation']['polls']=OperationReconciliation::POLL_LIMIT;$lost->fresh()->update(['policy'=>$policy]);
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$lost->id])->callAction('resume_reads')->assertNotified('Status checks restarted')->assertActionHidden('enom_answer');
same(true,$lost->fresh()->policy['status_check']['read_attempted'],'A resume keeps the earlier read of this attempt');
$refusesAnswer($lost->fresh(), 'A matching registrar read after resume');
$policy = $lost->fresh()->policy;
$policy['reconciliation']['polls'] = OperationReconciliation::POLL_LIMIT;
$lost->fresh()->update(['policy' => $policy]);
$clock->instant = $clock->now()->modify('+1 minute');
$run($lost, 'resume_reads');
same(0, $lost->fresh()->policy['reconciliation']['polls'], 'The first staff action restarts the exhausted checks');
$observation->fault = 'transport';
$run($lost->fresh(), 'recheck');
$observation->fault = '';
same([],$lost->fresh()->policy['status_check']['facts'],'A failed read cannot repeat earlier facts as current');
same(null,$lost->fresh()->cost['actual']??null,'A failed read cannot settle the fee');
$refusesAnswer($lost->fresh(), 'A matching registrar read followed by restart and a failed check');
$sealed = OperationAttempts::sealed((int) $lost->id, $step);
expect($sealed->purchaseEvidence->ownership !== 'none', 'The exact sealed attempt retains ownership after a later check fails');
DB::table(OperationSchema::ATTEMPTS)->where('id', $sealed->token->attemptId)->update(['purchase_evidence' => null]);
$recordNegativeAnswer($lost->fresh());
same('rejected', $lost->fresh()->state, 'The same reviewed answer can close the request when the retained ownership evidence is absent');
// A lost renewal reply outside its history window can still read the domain.
DB::table('domains_accounts')->where('server_id',$lost->server_id)->update(['processing_enabled'=>true]);
[$lostRenew,$lostDomain,$binding]=$makeRenewal(placeholderComFixtureName('staff-lost-renewal-placeholder.com'));
$state->lost=true;$runRenewal($lostRenew,$binding);$lostRenew->refresh();$state->calls=[];
$clock->instant=$clock->now()->modify('+25 hours');
DB::table('domains_accounts')->where('server_id',$lostRenew->server_id)->update(['processing_enabled'=>false]);
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$lostRenew->id])->assertActionHidden('enom_answer')->assertActionVisible('recheck')->assertDontSee('too old to check in its order history');
$unread($lostRenew,'An Enom lost renewal reply');
// Too old for order history, the notice still offers the first read: Check status, or the resume once reads are used up.
same('recheck',RequestNotice::for($lostRenew->fresh())['action']??null,'An unread too-old renewal offers Check status');
$policy=$lostRenew->fresh()->policy;$policy['renewal_polls']=OperationReconciliation::POLL_LIMIT;$lostRenew->fresh()->update(['policy'=>$policy]);
same('resume_reads',RequestNotice::for($lostRenew->fresh())['action']??null,'An unread too-old renewal with no reads left offers the resume');
$policy['renewal_polls']=0;$lostRenew->fresh()->update(['policy'=>$policy]);
$state->during=static function(){throw new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused('send_guard');};
(new RenewalCompletion($renewBindings,$clock))->run($lostRenew->id);$state->during=null;$state->calls=[];
same(false,$lostRenew->fresh()->policy['status_check']['read_attempted'],'A renewal read refused before sending is not a read of this attempt');
$unread($lostRenew,'A renewal read refused before sending');
$before=[renewalRecord($lostRenew),MoneyFacts::evidence($lostRenew),$lostDomain->fresh()->provider_expires_at->format('Y-m-d'),$credit(),$state->writes];
(new RenewalCompletion($renewBindings,$clock))->run($lostRenew->id);
expect(in_array(ReadCommand::Info,$state->calls,true),'Automatic renewal recovery reads before staff ask for a case');
same(false,$lostRenew->fresh()->policy['status_check']['facts']['charge_confirmed'],'A later expiry is not proof of this renewal charge');
same($before,[renewalRecord($lostRenew),MoneyFacts::evidence($lostRenew->fresh()),$lostDomain->fresh()->provider_expires_at->format('Y-m-d'),$credit(),$state->writes],'Unknown renewal cost keeps its original authority and money');
// When the answer leads, Check status stays on the page: staff can read again before answering.
same('enom_answer',RequestNotice::for($lostRenew->fresh())['primary']??null,'An unconfirmed renewal past the answer wait leads with the answer');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$lostRenew->id])->assertActionVisible('recheck')->assertActionVisible('enom_answer')
    ->assertSee(\Paymenter\Extensions\Servers\Domains\Admin\Actions\EnomAnswerAction::button($lostRenew))->assertSee('Check status')
    // Whoever can record the answer can copy the request's facts for the support ticket; nothing else on the page offers them.
    ->assertSee(\Paymenter\Extensions\Servers\Domains\Admin\Support\SupportDetails::LABEL)->assertSee('Our reference: Request #'.$lostRenew->id);
$renewalAnswerOptions = static function () use ($staff, $lostRenew): array {
    $page = Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $lostRenew->id])
        ->mountAction('enom_answer')->assertActionMounted('enom_answer')->instance();
    $form = $page->getSchema($page->getMountedActionSchemaName());
    return array_keys($form->getFlatFields(withHidden: true)['outcome']->getOptions());
};
DB::beginTransaction();
try {
    $observations = DB::table(OperationSchema::EVIDENCE)->where([
        'operation_id' => $lostRenew->id, 'kind' => 'observation',
    ]);
    same(1, $observations->delete(), 'The lost renewal retained one positive observation');
    same(['accepted', 'not_processed'], $renewalAnswerOptions(), 'A lost reply without proof offers both answers');
    foreach (['admin.domains.manage','admin.invoices.update'] as $missing) {
        $staff->role->update(['permissions'=>array_values(array_diff([...$all,Staff::POLICY,'admin.domains.settings.enom_answer'],[$missing]))]);
        same(['accepted'], $renewalAnswerOptions(), 'Answer staff without either refund permission can only record processed');
    }
} finally { DB::rollBack(); }
same(['accepted'], $renewalAnswerOptions(), 'A lost reply with retained expiry proof offers only the processed answer');
// The copied details survive any account name: a quote or an entity in it never cuts the text or becomes markup.
$serverName=\App\Models\Server::whereKey($lostRenew->server_id)->value('name');
\App\Models\Server::whereKey($lostRenew->server_id)->update(['name'=>'Enom "Primary" &amp; <b>main</b>']);
$page=new DOMDocument();$quiet=libxml_use_internal_errors(true);
$page->loadHTML('<?xml encoding="utf-8"?>'.Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$lostRenew->id])->html());libxml_clear_errors();libxml_use_internal_errors($quiet);
$copied=array_map(fn(DOMElement $e)=>$e->getAttribute('data-copy'),iterator_to_array((new DOMXPath($page))->query('//*[@data-copy]')));
same([\Paymenter\Extensions\Servers\Domains\Admin\Support\SupportDetails::text($lostRenew->fresh())],$copied,'The copy button carries the full details text unchanged');
expect(str_contains($copied[0]??'','Account: Enom "Primary" &amp; <b>main</b>'),'The account name is copied as typed');
\App\Models\Server::whereKey($lostRenew->server_id)->update(['name'=>$serverName]);
// An unreadable saved reply renders the request page without an answer form or a send.
// A TEST catalogue account with every write off still recovers its sealed requests.
$recovers=static function()use($binding):bool{
    $set=['domains.enom_identity.environment'=>'test'];
    $kept=array_combine(array_keys($set),array_map(static fn(string $key)=>config($key),array_keys($set)));
    config($set);
    try{return EnomSales::recoveryEnabled($binding);}finally{config($kept);}
};
same(true,$recovers(),'The account recovers its sealed requests');
$reply=DB::table(OperationSchema::EVIDENCE)->where(['operation_id'=>$lostRenew->id,'kind'=>'reply'])->orderBy('id')->first();
expect($reply!==null,'The lost renewal keeps its reply row');$writes=$state->writes;
DB::table(OperationSchema::EVIDENCE)->where('id',$reply->id)->update(['evidence'=>'d29-explicit-unreadable-fixture']);
$unchecked=$lostRenew->fresh();$policy=$unchecked->policy;unset($policy['status_check']);$unchecked->policy=$policy;
same(null,RegistrarCheck::status($unchecked),'Unreadable evidence cannot report a lost reply before the first check');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$lostRenew->id])->assertSuccessful()->assertActionHidden('enom_answer')->assertSee($lostDomain->domain)
    ->assertSee(RequestNotice::for($lostRenew->fresh())['title']);
same([false,$writes],[RegistrarAnswers::ready($lostRenew->fresh(),$clock->now()),$state->writes],'An unreadable reply is never ready for an answer and sends nothing');
// One unreadable reply hides only its own request: a batch read keeps the other renewal's facts, and the domain history still reads.
$batch=RenewalAttempt::loaded([$lostRenew->fresh(),$limitRenew->fresh()]);
same([false,true],[isset($batch[$lostRenew->id]),$batch[$limitRenew->id]?->sealed()],'A batch read keeps the readable renewal and leaves out the unreadable one');
expect(domainHistory($lostDomain)!==[],'The domain history still reads beside an unreadable reply');
same(true,$recovers(),'An unreadable reply never turns off recovery for the account');
DB::table(OperationSchema::EVIDENCE)->where('id',$reply->id)->update(['evidence'=>$reply->evidence]);
echo "Native staff actions: permissions, confirmations, reasons, audit, stale/replay/binding, read-only reconciliation, credit and cycle replacement passed.\n";
}catch(Throwable $error){throw new RuntimeException($error->getMessage().' at '.implode(' > ',array_map(static fn($frame)=>($frame['file']??'').':'.($frame['line']??0),$error->getTrace())),0,$error);}

$entry=['action'=>'recheck','phase'=>'read_finished','at'=>$clock->now()->format(DATE_ATOM),'actor_name'=>'Synthetic staff','check'=>['outcome'=>'awaiting_answer','registrar'=>'Enom','answer_after'=>0,'facts'=>['owned'=>false]]];
$repeat=[...$entry,'at'=>$clock->now()->modify('+1 minute')->format(DATE_ATOM)];
$changed=[...$repeat,'at'=>$clock->now()->modify('+2 minutes')->format(DATE_ATOM),'check'=>[...$repeat['check'],'facts'=>['owned'=>true]]];
$history=new Paymenter\Extensions\Servers\Domains\Models\Operation(['policy'=>['staff_actions'=>[$entry,$repeat,$changed]]]);
$times=array_map(static fn($entry)=>gmdate(DATE_ATOM,(new DateTimeImmutable($entry['at']))->getTimestamp()),[$entry,$changed]); // Each row carries its instant; the page shows it in the viewer's zone.
$rows=\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewHistory::rows($history);
same($times,array_column($rows,'time'),'History retains the original and changed ownership answers in recorded order');
same([$entry,$repeat,$changed],$history->policy['staff_actions'],'The complete status-check audit remains unchanged');
$nativeSuccessful=true;
