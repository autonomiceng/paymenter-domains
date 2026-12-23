<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview, StaffReviewHistory};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;

same('Missing: phone, city, contact details. The customer can finish setup on the order page.',
    (new \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation(['phone','contacts.registrant.phone','city','unrecognized']))->missingMessage(),'Undotted and dotted contact fields keep their complete leaf and deduplicate');

// Decode failures inside contact eligibility retain the saved-data repair notice.
$user->properties()->where('key','phone')->update(['value'=>'']);
$damaged=$new(placeholderComFixtureName('staff-corrupt-contact-placeholder.com'),true,true);ContactRecovery::hold($damaged->id);
$user->properties()->where('key','phone')->update(['value'=>'+1.2025550100']);
foreach([[$damaged,'payload'],[$damaged->domain,'snapshot']] as [$record,$field]){
    $saved=$record->getRawOriginal($field);$query=DB::table($record->getTable())->where('id',$record->id);
    $query->update([$field=>'not-encrypted']);
    try{
        \Illuminate\Support\Facades\Auth::setUser($staff);
        $row=$damaged->fresh();$facts=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::for($row);
        expect(isset($facts['unreadable']),'Unreadable contact '.$field.' remains a decode failure');
        Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$row->id])->assertActionHidden('release')->assertSeeText(\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($row,$facts)['title']);
    }finally{$query->update([$field=>$saved]);}
}

// An actual paid contact hold keeps the checkout snapshot until audited owner recollection.
foreach(['register','transfer'] as $kind){
    $user->properties()->where('key','phone')->update(['value'=>'']);
    $op=$new(placeholderComFixtureName('staff-contact-'.$kind.'-placeholder.com'),true,true,$kind);ContactRecovery::hold($op->id);$op=$op->fresh();
    same('contact_details_required',$op->safe_code,'Real contact hold: '.$kind);
    $before=$op->getRawOriginal();$deadline=TransferInputs::deadline($op,$clock->now())?->format(DATE_ATOM);$money=nativeFinancialSnapshot($op);$key=$ticket($op,'release');
    try{$run($op,'release');throw new RuntimeException('Expected incomplete contact refusal.');}
    catch(DomainException $error){same('Missing: phone. The customer can finish setup on the order page.',$error->getMessage(),'Incomplete contact refusal names fields');}
    Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertActionHidden('release')->assertSeeText(\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::for($op)['contact_missing']);
    same($before,$op->fresh()->getRawOriginal(),'Incomplete contact refusal leaves no audit or snapshot change');
    $user->properties()->where('key','city')->update(['value'=>'']);
    try{$run($op,'release');throw new RuntimeException('Expected multiple missing fields.');}
    catch(DomainException $error){same('Missing: city, phone. The customer can finish setup on the order page.',$error->getMessage(),'One line lists distinct fields, never contact values');}
    $user->properties()->where('key','city')->update(['value'=>'Seattle']);
    $user->properties()->where('key','phone')->update(['value'=>'+1.2025550100']);
    same('',$op->fresh()->payload['contacts']['registrant']['phone'],'Profile edit alone never changes checkout contacts');
    $restricted=Livewire::actingAs(staffUser(['admin.domains.view']))->test(ViewOperation::class,['record'=>$op->id])->assertActionHidden('release');
    $notice=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh());
    expect(isset($notice['fallback']), 'A reader without release needs a handoff when the customer has fixed the contact');
    $restricted->assertSeeText($notice['fallback'])->assertDontSeeText($notice['title']);
    Illuminate\Support\Facades\Auth::setUser($staff);
    $stable=$op->fresh()->getRawOriginal();
    foreach(['permission','stale','expired','foreign','wrong-action'] as $refusal){
        $key=$ticket($op,'release');
        if($refusal==='permission'){$staff->role->update(['permissions'=>array_diff($all,['admin.domains.operations.release'])]);}
        if($refusal==='stale'){$op->fresh()->update(['policy'=>[...$op->policy,'synthetic_review'=>true]]);}
        if($refusal==='expired'){$clock->instant=$clock->now()->modify('+901 seconds');}
        if($refusal==='foreign'){$key=StaffOperationReview::ticket($staff->id,$op->domain_id+1,$op->id,'release',StaffOperationReview::stamp($op,$op->domain),$clock);}
        if($refusal==='wrong-action'){$key=$ticket($op,'hold');}
        $unchanged=$op->fresh()->getRawOriginal();commerceReject(fn()=>$run($op,'release',$key));
        same($unchanged,$op->fresh()->getRawOriginal(),'Contact review refusal changes nothing: '.$refusal);
        $staff->role->update(['permissions'=>$all]);
        if($refusal==='expired'){$clock->instant=$clock->now()->modify('-901 seconds');}
        DB::table('domains_operations')->where('id',$op->id)->update($stable);
    }
    $key=$ticket($op,'release');
    $page=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id]);
    $page->assertSee('Use updated account details')->assertDontSee('Release hold');
    $page->callAction('release')->assertNotified('Contact details updated');
    $page->assertSee('Contact details updated')->assertDontSee('Use updated account details');
    if($kind==='register'){$page->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::Queued->label())->assertDontSee('Under review')->assertActionHidden('release')->assertActionVisible('hold');}
    else{$page->assertSee('Under review')->assertActionVisible('release');}
    $after=$op->fresh();same($kind==='transfer'?['held','transfer_setup_review_required']:['queued',null],[$after->state,$after->safe_code],'Design recovery state: '.$kind);
    same('+1.2025550100',$after->payload['contacts']['registrant']['phone'],'Recollect owner, never staff contacts');
    same(false,$after->payload['setup_required'],'Recollected contacts are ready');
    same([$staff->id,$user->id,'Use updated account details','contact_details_required'],array_values(array_intersect_key(\Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery::readmissions($after)[0],array_flip(['actor_id','owner_id','reason','previous_code']))),'Bound contact audit');
    same(['release'],array_column($after->policy['staff_actions'],'action'),'Staff review audit records recovery');
    $history=StaffReviewHistory::rows($after);
    same('Contact details updated',$history[0]['event'],'History names the actual recovery');
    same(null,$history[0]['sub'],'History does not repeat the action label');
    same($deadline,TransferInputs::deadline($after,$clock->now())?->format(DATE_ATOM),'Original transfer deadline retained');
    foreach(['epp','registry','registry_schema','nameservers','privacy'] as $field){same($op->payload[$field]??null,$after->payload[$field]??null,'Independent frozen input retained: '.$field);}
    foreach(['attempt','cost','completed_at'] as $field){same($op->$field,$after->$field,'Recovery preserves evidence: '.$field);}
    same(MoneyFacts::evidence($op),MoneyFacts::evidence($after),'Recovery preserves evidence: funding');
    same($money,nativeFinancialSnapshot($op),'Recovery changes no money, service or reservation');
    commerceReject(fn()=>$run($after,'release',$key));
    if($kind==='transfer'){
        $page->callAction('release')->assertNotified('Hold released')->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::Queued->label())->assertDontSee('Under review')->assertActionHidden('release');
        same('queued',$op->fresh()->state,'Transfer needs a separate reviewed release');
    }
    $run($op->fresh(),'hold');$run($op->fresh(),'release');same('queued',$op->fresh()->state,'A later ordinary hold can release');
}

// Late contact correction keeps the original code cutoff and the separate transfer review hold.
$user->properties()->where('key','phone')->update(['value'=>'']);
$late=$new(placeholderComFixtureName('staff-late-contact-transfer-placeholder.com'),true,true,'transfer');ContactRecovery::hold($late->id);$late=$late->fresh();
$deadline=TransferInputs::deadline($late,$clock->now());expect($deadline!==null,'Late fixture has its original paid deadline');
$policy=$late->policy;$code=$late->payload['epp'];$money=nativeFinancialSnapshot($late);
$user->properties()->where('key','phone')->update(['value'=>'+1.2025550100']);
$clock->instant=$deadline->modify('+1 second');Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
// Without a code saved by the deadline the same paid contact hold can only be cancelled.
$missing=clone $late;$missing->payload=[...$late->payload,'epp'=>null];
$query=DB::table('domains_operations')->where('id',$late->id);
$query->update(['payload'=>$missing->getAttributes()['payload']]);
try {
    $cutoff=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$late->id])->assertActionHidden('release')
        ->assertActionVisible('refund')->assertSee('Auth code deadline')->assertSee('Cancel and refund');
    same(1,substr_count($cutoff->html(),"wire:click=\"mountAction('refund',"),'Cancellation is offered once on the expired hold');
    $restricted=Livewire::actingAs(staffUser(['admin.domains.view']))->test(ViewOperation::class,['record'=>$late->id])->assertActionHidden('refund');
    $restricted->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::ActionRequired->label())
        ->assertDontSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::Failed->label());
    Illuminate\Support\Facades\Auth::setUser($staff);
    $cutoff->mountAction('refund')->assertActionMounted('refund');
} finally { $query->update(['payload'=>$late->getRawOriginal('payload')]); }
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$late->id])->assertActionVisible('release')
    ->assertSee('Use updated account details')->assertDontSee('Release hold')
    ->callAction('release')->assertNotified('Contact details updated');
same(['held','transfer_setup_review_required'],[$late->fresh()->state,$late->fresh()->safe_code],'Late correction cannot queue a transfer');
same($deadline->format(DATE_ATOM),TransferInputs::deadline($late->fresh(),$clock->now())?->format(DATE_ATOM),'Late recovery never resets deadline');
same([$policy['paid_at'],$policy['code_saved_at'],$code],[$late->fresh()->policy['paid_at'],$late->fresh()->policy['code_saved_at'],$late->fresh()->payload['epp']],'Original paid and code evidence retained');
same($money,nativeFinancialSnapshot($late),'Late correction preserves native money and reservation');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$late->id])->assertActionHidden('release')->assertDontSee('Release hold');
commerceReject(fn()=>$run($late->fresh(),'release'));
// Orders off held these paid requests before any attempt. Orders on takes them back with no staff step.
// This new order follows the earlier paid-code deadline; refresh current catalogue facts and costs.
activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$ports);
activeCommerceCostObservations($clock->now(),$clock->now()->modify('+30 days'),$ports);
$held=static function(string $name)use($new):\Paymenter\Extensions\Servers\Domains\Models\Operation {$op=$new(placeholderComFixtureName($name),true,true);DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'held','safe_code'=>'processing']);return $op->fresh();};
\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();$dispatch=app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch::class);
$ready=$held('staff-orders-ready-placeholder.com');\Illuminate\Support\Facades\Auth::setUser($staff);
$notice=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($ready);
expect(!isset($notice['link_label']),'Automatic readmission has no Orders switch');
// A release check that fails is not a refusal: staff are not told to cancel and refund the paid order, which stays on hold.
$checkFails=false;$failures=[];DB::connection()->beforeExecuting(static function(string $sql)use(&$checkFails):void{if($checkFails&&str_contains($sql,'from "orders"')){throw new RuntimeException('Synthetic private failure');}});
Illuminate\Support\Facades\Log::listen(static function($entry)use(&$failures):void{if($entry->message==='Domains saved data read failed.'){$failures[]=$entry->context;}});
// The first failure is the payment gateway's own code missing, as during an upgrade.
$noGateway=null;foreach([DomainException::class=>static function(bool $on)use(&$noGateway):void{
    if($on){$noGateway=\App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic card','type'=>'gateway','enabled'=>true]);}else{$noGateway->forceDelete();}},
    RuntimeException::class=>static function(bool $on)use(&$checkFails):void{$checkFails=$on;}] as $cause=>$fail){
    $failures=[];$fail(true);$title=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($ready->fresh())['title'];$said=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::reason($ready->fresh());$fail(false);
    expect(!str_contains($said,'Cancel and refund'),'A failed release check never tells staff to refund: '.$said);same(\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::CHECK_FAILED,$title,'The request page says the check failed and names no other step');
    same([$ready->id,$cause],[$failures[0]['record']??null,$failures[0]['exception_class']??null],'The failed check leaves its cause');same(['held','processing'],[$ready->fresh()->state,$ready->fresh()->safe_code],'A failed check keeps the paid order');
}
$dispatch->enqueue($ready->id);same(['queued',null],[$ready->fresh()->state,$ready->fresh()->safe_code],'Orders on readmits a paid request stopped by Orders off');
$suspended=$held('staff-orders-suspended-placeholder.com');\Illuminate\Support\Facades\Auth::setUser($staff);\App\Models\Service::findOrFail($suspended->service_id)->update(['status'=>'suspended']);
same('Not sent. This hold can’t be released. Cancel and refund it.',\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::reason($suspended),'A suspended service cannot return, so staff are not told to wait');
$dispatch->enqueue($suspended->id);same(['held','processing'],[$suspended->fresh()->state,$suspended->fresh()->safe_code],'The tick agrees with the words');
$run($suspended->fresh(),'refund');same('rejected',$suspended->fresh()->state,'Cancel and refund works, so the line is a real way out');
$user->properties()->where('key','phone')->update(['value'=>'']);
$blocked=$held('staff-orders-contact-placeholder.com');$dispatch->enqueue($blocked->id);
same(['held','contact_details_required'],[$blocked->fresh()->state,$blocked->fresh()->safe_code],'Incomplete details reach the hold with Finish setup, not a dead end');
$user->properties()->where('key','phone')->update(['value'=>'+1.2025550100']);
same(0,$state->writes,'Contact recovery never sends');
echo "Staff contact recovery passed\n";
$nativeSuccessful=true;
