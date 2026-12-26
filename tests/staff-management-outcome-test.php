<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Staff close an unconfirmed free change as failed.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/staff-panel.php';
$role=App\Models\Role::create(['name'=>'Domain changes','permissions'=>['admin.domains.manage']]);
$staff=commerceUser();$staff->update(['role_id'=>$role->id]);
use Illuminate\Support\Facades\{Cache,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Notices;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementEvidence, ManagementProgress};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
staffPanel();
$role->update(['permissions'=>[...$role->permissions,Staff::VIEW,StaffOperationReview::permission('mark_failed')]]);
$service=new StaffOperations($clock);
$run=static function($op)use($staff,$clock,$service):void{
    $key=StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,'mark_failed',StaffOperationReview::stamp($op->fresh(),$op->domain->fresh()),$clock);
    $service->run($staff,$op->domain_id,$op->id,'mark_failed',$key,'Registrar support found no change');
};
$page=static fn($op)=>Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id]);
// Reads can't settle an unconfirmed free change, so staff close it as failed from the request page.
[$d,$driver]=$holding(placeholderComFixtureName('outcome-free-placeholder.com'));$state->apply=false;
$op=$submit($d,$driver,'lock',['locked'=>false]);same('uncertain',$management->run($op->id,$driver)->state,'The free change is unconfirmed');
ObligationAlerts::record($d->fresh(),'operation_review',time(),(int)$op->id);
$calls=count($state->calls);$attempt=managementEvidence($op->fresh());$observation=$d->fresh()->observation;$note='Enom support found no lock change';
$viewer=staffUser(array_values(array_diff($role->permissions,[StaffOperationReview::permission('mark_failed')])));
Livewire::actingAs($viewer)->test(ViewOperation::class,['record'=>$op->id])->assertActionHidden('mark_failed');
$page($op)->assertActionVisible('mark_failed')
    ->callAction('mark_failed',['reason'=>'no'])->assertHasActionErrors(['reason'=>'min'])->unmountAction()
    ->callAction('mark_failed',['reason'=>$note])->assertHasNoActionErrors()->assertSee($note)->assertActionHidden('mark_failed');
$after=$op->fresh();
same(['rejected',ManagementEvidence::STAFF_FAILED],[$after->state,$after->safe_code],'request.failed: Staff record a final failed result');
same($calls,count($state->calls),'Marking as failed sends nothing to the registrar');
foreach($attempt as $field=>$value){same($value,managementEvidence($after)[$field]??null,'The original send evidence is kept');}
same($observation,$d->fresh()->observation,'The domain keeps what normal reads saved');
$history=$after->policy['staff_actions'];$audit=end($history);
same(['mark_failed','completed',$staff->id,$note],[$audit['action'],$audit['phase'],$audit['actor_id'],$audit['reason']],'History keeps who and the note');
expect(is_string($audit['at'])&&$audit['at']!=='','History keeps when');
same(0,DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->whereNull('resolved_at')->count(),'The request alert resolves');
same(true,ManagementEvidence::resolved($after,$d->fresh()),'The closed change no longer blocks new changes');
commerceReject(fn()=>$run($after));
echo "Free unconfirmed change marked as failed.\n";
// A queued change has not gone out, and one being sent is still in flight.
$queued=$submit($d->fresh(),$driver,'lock',['locked'=>true]);same('queued',$queued->state,'A new change can follow');
$page($queued)->assertActionHidden('mark_failed');commerceReject(fn()=>$run($queued));
[$busyDomain,$busyDriver]=$holding(placeholderComFixtureName('outcome-busy-placeholder.com'));
$state->apply=false;Cache::flush();$busy=$submit($busyDomain,$busyDriver,'lock',['locked'=>false]);$inFlight=[];
// The worker's own sealed attempt is on the wire with no reply yet: staff can't close it from the page or the service.
$state->afterWrite=static function()use($busy,$page,$run,&$inFlight):void{$attempt=$busy->fresh()->managementAttempt();
    $before=$busy->fresh()->only(['state','safe_code','transition_revision']);
    $page($busy)->assertActionHidden('mark_failed');commerceReject(fn()=>$run($busy));
    $inFlight=[$attempt?->sealed(),$attempt?->ack,$attempt?->facts?->token->attemptId,$before===$busy->fresh()->only(['state','safe_code','transition_revision'])];};
same('uncertain',$management->run($busy->id,$busyDriver)->state,'A second unconfirmed change');
$sealed=$busy->fresh()->managementAttempt()?->facts?->token->attemptId;
same([true,[],$sealed,true],$inFlight,'A change being sent, sealed on its own attempt with no reply, is left alone');
// A confirmed change is already settled.
$state->apply=true;[$doneDomain,$doneDriver]=$holding(placeholderComFixtureName('outcome-done-placeholder.com'));
Cache::flush();$done=$submit($doneDomain,$doneDriver,'lock',['locked'=>false]);same('succeeded',$management->run($done->id,$doneDriver)->state,'A confirmed change');
$page($done)->assertActionHidden('mark_failed');commerceReject(fn()=>$run($done));
// An auth code email the registrar never confirmed closes by itself as that staff step closes it, and only then.
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs;
use Paymenter\Extensions\Servers\Domains\Holding\History\DomainHistory;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
$email=static function(string $name)use($holding,$submit,$management,$state):array{
    [$d,$driver]=$holding(placeholderComFixtureName($name));$state->fault='empty_ack';
    $op=$submit($d,$driver,'auth_code_email');same('uncertain',$management->run($op->id,$driver)->state,'The registrar never confirmed the email');
    $state->fault='';return [$d,$driver,$op];
};
$story=static fn($d)=>collect(DomainHistory::entries($d->fresh(),DomainStateInputs::one($d->fresh()),Reader::Customer))->firstWhere('kind','auth_code_email');
$at=static function(string $wait)use($clock):void{$clock->instant=$clock->now()->modify($wait);Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());Cache::flush();};
[$pressed,,$byStaff]=$email('outcome-email-staff-placeholder.com');$run($byStaff);$staffStory=$story($pressed);
[$d,$driver,$op]=$email('outcome-email-self-placeholder.com');
$alert=static fn()=>ObligationAlerts::review($op->fresh(),$d->operations()->get(),$d->fresh(),$clock->now()->getTimestamp());
$at('+9 minutes');same('uncertain',$management->reconcile($op->id,$driver)->state,'It waits its ten minutes');
same(ObligationAlerts::CLEAR,$alert(),'Nobody has a step while it waits');commerceReject(fn()=>$submit($d->fresh(),$driver,'lock',['locked'=>false]));
$sent=count(array_filter($state->calls,static fn($call)=>$call[0]==='SynchAuthInfo'));
$at('+1 minute');same('management_read',RuntimeCandidates::handler($op->fresh(),$clock->now(),true,true),'The scheduler closes it as soon as it may');
$closed=$management->reconcile($op->id,$driver);$ownStory=$story($d);
same([$byStaff->fresh()->state,$byStaff->fresh()->safe_code],[$closed->state,$closed->safe_code],'It ends as the staff step ends it');
same([$staffStory['title'],$staffStory['lines'],$staffStory['outcome']],[$ownStory['title'],$ownStory['lines'],$ownStory['outcome']],'History tells both the same way');
same([$sent,ObligationAlerts::CLEAR],[count(array_filter($state->calls,static fn($call)=>$call[0]==='SynchAuthInfo')),$alert()],'It is never sent again and leaves no alert');
same('queued',$submit($d->fresh(),$driver,'lock',['locked'=>false])->state,'The transfer lock opens again without staff');
$nativeSuccessful=true;echo "staff-management-outcome-test.php passed\n";
