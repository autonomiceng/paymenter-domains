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
same(['rejected',ManagementEvidence::STAFF_FAILED],[$after->state,$after->safe_code],'Staff record a final failed result');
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
// A closed privacy change hides the setting only until a newer read confirms it.
[$hidden,$hiddenDriver]=$holding(placeholderComFixtureName('outcome-privacy-placeholder.com'));$state->apply=false;$state->privacy=$state->enabled=true;Cache::flush();
$op=$submit($hidden,$hiddenDriver,'privacy_disable');same('uncertain',$management->run($op->id,$hiddenDriver)->state,'The privacy change is unconfirmed');$run($op);
foreach([[-1,true],[1,false]] as [$minutes,$unknown]){
    $read=['operation_key'=>'observation','at'=>$op->fresh()->completed_at->copy()->addMinutes($minutes)->format(DATE_ATOM),'facts'=>['enabled'=>true]];
    $hidden->fresh()->update(['observation'=>['sections'=>['privacy'=>ObservationProjection::section($hidden->fresh(),$read)]]+($hidden->fresh()->observation??[])]);
    same($unknown,ManagementProgress::for($hidden->fresh())['privacy']['unknown'],'Only a read after the staff outcome shows the setting again');
}
// So does a closed forwarding change, once the records are read again.
[$hidden,$hiddenDriver]=$holding(placeholderComFixtureName('outcome-forwarding-placeholder.com'));$before=$state->ns;$state->ns=['dns1.name-services.com','dns2.name-services.com'];$state->fault='SetHosts';
$op=$submit($hidden,$hiddenDriver,'forwarding',['before'=>false,'target'=>'https://example.org']);same('uncertain',$management->run($op->id,$hiddenDriver)->state,'The forwarding change is unconfirmed');$run($op);$at=$clock->instant;
foreach([[-1,'complete',true],[1,'unknown',true],[2,'complete',false]] as [$minutes,$read,$unknown]){
    $clock->instant=$op->fresh()->completed_at->toDateTimeImmutable()->modify($minutes.' minutes');
    \Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::save($hidden->fresh(),['dns'=>['state'=>$read,'records'=>[]]],$clock->now(),$hiddenDriver->observationCapabilities());
    same($unknown,ManagementProgress::for($hidden->fresh())['forwarding']['unknown'],'Only a complete read after the staff outcome shows forwarding again');
}
$clock->instant=$at;$state->fault='';$state->ns=$before;
// A closed nameserver change may still have been made, so the customer is told that nothing changed only after a refusal or an unsent change.
$notice=static fn($op)=>DB::transaction(static fn()=>Notices::noticeFacts(\App\Models\Service::findOrFail($op->service_id),'nameservers',$op->id));
$ends=[];foreach(['closed','refused','unsent'] as $case){
    [$nsDomain,$nsDriver]=$holding(placeholderComFixtureName('outcome-nameservers-'.$case.'-placeholder.com'));Cache::flush();
    $state->apply=false;$state->fault=['refused'=>'refused','unsent'=>'GetDomainInfo'][$case]??'';
    $ns=$submit($nsDomain,$nsDriver,'nameservers',['nameservers'=>['ns3.example.net','ns4.example.net']]);$management->run($ns->id,$nsDriver);
    if($case==='closed'){same('uncertain',$ns->fresh()->state,'The nameserver change is unconfirmed');$run($ns);}
    for($i=0;$case==='unsent'&&$i<6;$i++){$clock->instant=$clock->now()->modify('+16 minutes');Cache::flush();$management->run($ns->id,$nsDriver);}
    same('rejected',$ns->fresh()->state,'The '.$case.' change ended');$ends[$case]=$notice($ns)['notice']??null;
    if($case==='closed'){same(ManagementEvidence::outcome($ns->fresh()),ManagementProgress::for($nsDomain->fresh())['nameservers']['outcome']??null,'The page and the request give one outcome');
        $row=ManagementProgress::for($nsDomain->fresh())['nameservers'];
        same([true,false],[str_ends_with($row['text'],ManagementProgress::CHECK_FIRST),str_contains(\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::askUs($row,false)['text'],ManagementProgress::CHECK_FIRST)],'Only a customer who can redo the change is asked to check it first');
        $closed=$ns->fresh();}
}
same(['closed'=>null,'refused'=>'nameservers_failed','unsent'=>'nameservers_failed'],$ends,'Only a proved end sends the notice that nothing changed');
expect(ManagementEvidence::outcome($closed)!==RequestStatus::NOT_MADE,'A closed unconfirmed change is not called unmade');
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
$nativeSuccessful=true;echo "staff-management-outcome-test.php passed\n";
