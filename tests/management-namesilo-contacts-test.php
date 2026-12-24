<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureTransferRegistrars=['namesilo'];
require __DIR__.'/Support/management-namesilo.php';
require_once __DIR__.'/Support/fixture-cases.php';
require_once __DIR__.'/Support/management-attempts.php';
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementProgress, ManagementRequest};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ManagementProfiles;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ProfileContactOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
// Each case starts from the one prepared NameSilo fixture with its own completed holding: profile staging and
// association, delayed association, lost write and lost email acknowledgements, and a write-slot race retry.
$cases['contacts']=static function()use($holding,$submit,$management,$ms,$writes,$clock,$user,&$binding):void {
    [$d,$driver,$original]=$holding('contacts'); $contact=$original->payload['contacts']['registrant']; $input=['role'=>'all','contact'=>$contact];
    try { $submit($d,$driver,'contacts',$input+['profile_id'=>'100']); throw new LogicException('Caller profile admitted'); } catch (DomainException) {}
    same(null,ManagementProfiles::approved($d),'No approved details before a stage');
    $stage=$submit($d,$driver,'contact_profile',$input); same('succeeded',$management->run($stage->id,$driver)->state,'Separate durable profile creation');
    same($input,ManagementProfiles::approved($d),'Step 2 offers exactly what association requires');
    same(['contactAdd'],array_column($writes(),0),'Stage gets only contactAdd');
    $stage->refresh(); $id=$stage->managementAttempt()?->ack['profile_id'];
    expect($stage->profile_fingerprint !== null,'Verified creation claims the provider identity'); $stageNonce=hash('sha256','stage-association'); Cache::flush(); $ms->calls=[]; $ms->apply=false;
    $op=$management->request($user,$d->id,'contacts',$input,$stageNonce,$driver);
    $seen=$d->fresh()->observation;$seen['facts']['verification']=['required'=>true,'email'=>'old@example.com','due'=>'2027-01-04','suspension'=>null];$d->fresh()->update(['observation'=>$seen]);
    same('uncertain',$management->run($op->id,$driver)->state,'Association ack without readback remains uncertain');
    $check=$d->fresh()->observation['facts']['verification'];
    same([true,null,null],[$check['required'],$check['email'],$check['due']],'A sent contact change drops the old destination, not the requirement');
    same(['contactDomainAssociate'],array_column($writes(),0),'Association gets its own one-write grant');
    expect(!isset($op->fresh()->managementAttempt()->reads[0]['facts']['contacts']),'Unconfirmed association retains no desired-as-observed contacts');
    same(null,ManagementProfiles::approved($d),'A used stage is no longer offered');
    same($op->id,$management->request($user,$d->id,'contacts',$input,$stageNonce,$driver)->id,'Same request remains idempotent');
    $management->run($op->id,$driver); same(1,count($writes()),'Async association never retries');
    $clock->instant=$clock->now()->modify('+1 hour'); $ms->route='apibatch'; // NameSilo OTE sends contact_ids as integers; the readback still confirms the association.
    $ms->ids=array_fill_keys(['registrant','administrative','technical','billing'],(int)$id);
    same('succeeded',$management->reconcile($op->id,$driver)->state,'Delayed readback confirms association'); same(1,count($writes()),'Readback sends no association');
    Cache::flush(); $ms->route='api'; $ms->apply=true; $newStage=$submit($d,$driver,'contact_profile',$input);
    same('succeeded',$management->run($newStage->id,$driver)->state,'Later matching profile stage');
    same($op->id,$management->request($user,$d->id,'contacts',$input,$stageNonce,$driver)->id,'Retry preserves original stage despite newer matching stage');
};
$cases['suspended']=static function()use($holding,$submit,$management,$ms,$writes):void {
    [$d,$driver,$original]=$holding('suspended');
    $ms->info=['status'=>'Suspended (default contact values)'];
    $projection=$d->observation;
    $projection['facts']['verification']=['required'=>true,'email'=>'old@example.com','suspension'=>'contacts'];
    $d->update(['observation'=>$projection]);
    $op=$submit($d,$driver,'contacts',['role'=>'all','contact'=>$original->payload['contacts']['registrant']]);
    same('queued',$management->run($op->id,$driver)->state,'A suspension still permits contact creation');
    Cache::flush();
    same('succeeded',$management->run($op->id,$driver)->state,'Suspended owner can replace the contact');
    same(['required'=>null,'suspension'=>'contacts'],$d->fresh()->observation['facts']['verification'],'The old address expires before the suspension');
    Cache::flush();
    $lock=$submit($d,$driver,'lock',['locked'=>false]);$management->run($lock->id,$driver);
    same(['contactAdd','contactDomainAssociate'],array_column($writes(),0),'No unrelated write is admitted while suspended');
};
$cases['shared-profile']=static function()use($holding,$submit,$management,$ms,$writes,$clock,&$binding):void {
    [$a,$driver,$original]=$holding('shared-a');
    [$b]=$holding('shared-b');
    $old=$original->payload['contacts']['registrant'];
    $edited=[...$old,'email_address'=>'updated@example.com'];
    $ms->profiles['800001']=array_combine(['first_name','last_name','company','address','address2','city','state','zip','country','email','phone'],array_values($old));
    $ms->ids=array_fill_keys(['registrant','administrative','technical','billing'],'800001');
    $expected=[$a->id=>$original->payload['contacts'],$b->id=>$original->payload['contacts']];
    foreach ([[$a,'tech','technical'],[$b,'auxbilling','billing']] as [$d,$role,$wireRole]) {
        $ms->next=900000; $ms->calls=[]; // Both adds return the same edited profile.
        $asked=['required'=>true,'email'=>'owner@example.com','due'=>'2027-01-04','suspension'=>null];
        $seen=$d->fresh()->observation; $seen['facts']['verification']=$asked; $d->fresh()->update(['observation'=>$seen]);
        $op=$submit($d,$driver,'contacts',['role'=>$role,'contact'=>$edited]);
        same(1,ManagementProgress::for($d->fresh())['contacts']['queued']??null,'No worker has taken the change yet');
        same('queued',$management->run($op->id,$driver)->state,'The edit first verifies its own contact');
        Cache::flush();
        same('succeeded',$management->run($op->id,$driver)->state,$role.' now uses the verified profile');
        same($asked,$d->fresh()->observation['facts']['verification'],'Another role leaves the registrant check as it was');
        same(['contactAdd','contactDomainAssociate'],array_column($writes(),0),'No shared profile update or replay');
        same(['domain'=>$d->domain,$wireRole=>'900001'],$writes()[1][1],'Only the selected role on this domain changes');
        $expected[$d->id][$role]=$edited;
        foreach ([$a,$b] as $domain) {
            $request=new ManagementRequest($binding,'shared-read',$domain->domain,'discovery',[],domainId:$domain->id);
            $ctx=new RequestContext($binding,RequestOrigin::Interactive,$clock->now()->modify('+120 seconds'),new RequestBudget(10),$clock);
            $contacts=$driver->discover($request,$ctx)['settings']['contacts'];
            same($expected[$domain->id],$contacts['facts']['contacts'],'Both domains retain every unedited contact field and role');
        }
        Cache::flush();
    }
};
$cases['delayed-profile']=static function()use($holding,$submit,$management,$ms,$clock):void {
    [$d,$driver,$original]=$holding('delayed-profile'); $input=['role'=>'tech','contact'=>$original->payload['contacts']['tech']];
    $stage=$submit($d,$driver,'contact_profile',$input); same('succeeded',$management->run($stage->id,$driver)->state,'New isolated stage');
    $ms->calls=[]; $op=$submit($d,$driver,'contacts',$input);
    Cache::put('domains-write-slot:'.$op->account_fingerprint,true,25); // Another write of this account.
    same('queued',$management->run($op->id,$driver)->state,'A busy write slot defers association'); same([],$ms->calls,'Busy slot performs no reads or writes');
    $clock->instant=$clock->now()->modify('+181 seconds'); Carbon\Carbon::setTestNow($clock->now()); Carbon\CarbonImmutable::setTestNow($clock->now());
    same('succeeded',$management->run($op->id,$driver)->state,'Delayed association uses fresh named profile proof after slot expires');
    same(['getDomainInfo','contactList','contactDomainAssociate','getDomainInfo','contactList'],array_column($ms->calls,0),'Fresh exact profile read precedes delayed association');
};
$cases['unknown']=static function()use($holding,$submit,$management,$ms,$writes):void {
    [$d,$driver]=$holding('unknown'); $ms->fault='lost'; $op=$submit($d,$driver,'lock',['locked'=>false]);
    same('uncertain',$management->run($op->id,$driver)->state,'Lost response stays uncertain'); same(1,count($writes()),'One uncertain write');
    $nativeBeforeReplay = nativeFinancialSnapshot($op);
    $management->run($op->id,$driver); same(1,count($writes()),'Unknown write never replayed');
    same($nativeBeforeReplay, nativeFinancialSnapshot($op), 'Replay preserves native/financial state');
    $ms->fault=''; $ms->route='apibatch'; same('succeeded',$management->reconcile($op->id,$driver)->state,'Read-only recovery'); same(1,count($writes()),'Recovery emits no write');
};
$cases['email-unknown']=static function()use($holding,$submit,$management,$ms,$writes):void {
    [$d,$driver]=$holding('email-unknown'); $ms->fault='lost'; $op=$submit($d,$driver,'auth_code_email');
    same('uncertain',$management->run($op->id,$driver)->state,'Lost email acknowledgement stays unknown');
    $ms->fault=''; $ms->route='apibatch'; same('uncertain',$management->reconcile($op->id,$driver)->state,'Readback cannot invent original email acknowledgement');
    same(['retrieveAuthCode'],array_column($writes(),0),'Email never resent by observation');
};
$cases['slot-race']=static function()use($holding,$submit,$management,$ms,$writes):void {
    [$d,$driver]=$holding('slot-race'); $op=$submit($d,$driver,'auto_renew_off');
    $ms->during=fn()=>Cache::put('domains-write-slot:'.$op->account_fingerprint,true,25);
    same('queued',$management->run($op->id,$driver)->state,'Consume slot race defers before first send');
    same('management_deferred',$op->fresh()->safe_code,'Bounded retryable deferral'); same(false,$op->fresh()->managementAttempt()->sealed(),'Deferred operation never sealed'); same([],$writes(),'Consume race emits no write');
    Cache::flush(); same('succeeded',$management->run($op->id,$driver)->state,'Unsent deferral retries safely');
    same(['removeAutoRenewal'],array_column($writes(),0),'Retry spends only one actual write grant');
};
// The contactAdd reply is lost. The owner's request and its profile step, after the worker's one try.
$lost=static function(string $label,string $fault='lost')use($holding,$submit,$management,$ms,$clock):array {
    [$d,$driver,$original]=$holding($label); $contact=[...$original->payload['contacts']['registrant'],'email_address'=>'moved@example.com'];
    $ms->profiles['700001']=array_combine(['first_name','last_name','company','address','address2','city','state','zip','country','email','phone'],array_values($original->payload['contacts']['registrant']));
    $ms->fault=$fault; $parent=$submit($d,$driver,'contacts',['role'=>'tech','contact'=>$contact]); $management->run($parent->id,$driver);
    $step=Operation::where('operation_key',$parent->operation_key.':prerequisite')->sole();
    same(['queued','uncertain'],[$parent->fresh()->state,$step->state],'A lost reply leaves the contact unconfirmed and the change waiting');
    $ms->fault=''; $ms->route='apibatch'; Cache::flush(); $clock->instant=$clock->now()->modify('+10 minutes');
    return [$d,$driver,$parent,$step,['role'=>'tech','contact'=>$contact]];
};
$cases['lost-created']=static function()use($lost,$management,$ms,$writes):void {
    [$d,$driver,$parent,$step]=$lost('lost-created');
    same('succeeded',$management->reconcile($step->id,$driver)->state,'The contact in the account list settles the lost reply');
    same('900001',$step->fresh()->managementAttempt()->ack['profile_id'],'The exact match is adopted, not the older contact');
    $ms->route='api'; Cache::flush();
    same('succeeded',$management->run($parent->id,$driver)->state,'The change goes on with the adopted contact');
    same([['contactAdd'],['contactDomainAssociate',['domain'=>$d->domain,'technical'=>'900001']]],[[$writes()[0][0]],$writes()[1]],'One contact was made and this domain got it');
};
$cases['lost-not-created']=static function()use($lost,$submit,$management,$ms,$writes):void {
    [$d,$driver,$parent,$step,$input]=$lost('lost-not-created','contactAdd');
    $role=App\Models\Role::create(['name'=>'Synthetic viewer','permissions'=>[Staff::VIEW]]);
    $staff=App\Models\User::create(['first_name'=>'Synthetic','last_name'=>'Staff','email'=>'viewer@example.test','password'=>'synthetic-password','role_id'=>$role->id]);
    $management->reconcile($step->id,$driver);
    same(array_fill(0,2,['rejected','management_provider_refused']),array_map(static fn($op)=>[$op->fresh()->state,$op->fresh()->safe_code],[$step,$parent]),'Nothing was made, so the step and its change end as failed');
    $told=static fn($op)=>Audit::used(hash('sha256','request:'.$op->id.':failed|'.$staff->id));
    same([true,false],[$told($step),$told($parent)],'Staff hear of the failure once');
    $ms->route='api'; Cache::flush(); $again=$submit($d,$driver,'contacts',$input);
    expect($again->id!==$parent->id,'The owner can save the same details again');
    $management->run($again->id,$driver); Cache::flush();
    same('succeeded',$management->run($again->id,$driver)->state,'The second save goes through');
    same(['contactAdd','contactAdd','contactDomainAssociate'],array_column($writes(),0),'Only the new save sends another contactAdd');
};
$cases['lost-unproven']=static function()use($lost,$management,$ms,$writes,$clock):void {
    [$d,$driver,$parent,$step]=$lost('lost-unproven','contactAdd');
    foreach ([['','1 to 1 of 2 contacts'],['contactList',null]] as [$fault,$note]) {
        $ms->fault=$fault; $ms->note=$note;
        same('uncertain',$management->reconcile($step->id,$driver)->state,'An incomplete or failed list proves nothing');
        same('queued',$parent->fresh()->state,'The change keeps waiting'); Cache::flush(); $clock->instant=$clock->now()->modify('+10 minutes');
    }
    same(['contactAdd'],array_column($writes(),0),'No second contact is made');
};
$cases['lost-other-owner']=static function()use($lost,$holding,$management,&$binding):void {
    [$theirs,,$order]=$holding('other-owner'); // Another customer's domain already holds the matching contact.
    [$d,$driver,$parent,$step]=$lost('lost-other-owner');
    $stranger=App\Models\User::create(['first_name'=>'Synthetic','last_name'=>'Stranger','email'=>'stranger@example.test','password'=>'synthetic-password']);
    DB::table('domains_domains')->where('id',$theirs->id)->update(['user_id'=>$stranger->id]);
    DB::table('domains_operations')->where('id',$order->id)->update(['profile_fingerprint'=>ProfileContactOperations::fingerprint($binding,'900001')]);
    same('rejected',$management->reconcile($step->id,$driver)->state,"Another owner's contact is never adopted");
    same(null,$step->fresh()->profile_fingerprint,'It stays theirs');
};
// A worker that died while preparing: the ended claim goes to the same handler as on Enom, which releases it for another try.
$cases['ended-claim']=static function()use($holding,$submit,$management,$ms,$clock):void {
    [$d,$driver]=$holding('ended-claim'); $op=$submit($d,$driver,'lock',['locked'=>false]); fixtureManagementClaim($op,$clock->now(),$clock->now()->modify('+360 seconds'));
    $handler=static fn()=>RuntimeCandidates::handler($op->fresh(),$clock->now(),true,true);
    same(null,$handler(),'A live claim is left to its worker'); $clock->instant=$clock->now()->modify('+361 seconds');
    same('management',$handler(),'An ended claim that sent nothing is taken up again');
    same(['held',[]],[$management->run($op->id,$driver)->state,$ms->calls],'It is released with nothing sent'); $clock->instant=$clock->now()->modify('+15 minutes');
    same(['management','succeeded'],[$handler(),$management->run($op->id,$driver)->state],'The next try makes the change');
};
// The RDAP reader caches the registry bootstrap; restoring it makes every case read it as a fresh process does.
nativeFixtureCases($cases,compact('clock','ms','observe','state','rdap','management','user','engine','claims'));
$nativeSuccessful=true;echo "Native NameSilo management safety case passed.\n";
