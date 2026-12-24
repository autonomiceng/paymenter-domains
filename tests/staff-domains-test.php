<?php
// Native Filament permission/filter/leak regressions; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
require_once __DIR__.'/Support/renewal-attempts.php';
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains, ViewDomain};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers\RequestsRelationManager;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundCandidates;
use Paymenter\Extensions\Servers\Domains\Admin\Support\OneLine;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, RequestFacts};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainNotices};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries;
use Paymenter\Extensions\Servers\Domains\Policies\DomainPolicy;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
staffPanel(); [$held,$active,$long]=staffData();
function staffFilter($page, string $name, mixed $value) {
    // Filament 4 defers filters: exercise the same Apply action as its native form.
    $page->filterTable($name,$value);
    return $page->set('tableDeferredFilters',$page->get('tableFilters'))->call('applyTableFilters');
}
$permissions=[Staff::VIEW,Staff::COSTS,Staff::METADATA,Staff::POLICY]; $policy=new DomainPolicy;
foreach (range(0,15) as $mask) {
    $granted=array_values(array_filter($permissions,fn($p,$i)=>(bool)($mask & (1<<$i)),ARRAY_FILTER_USE_BOTH));
    $user=staffUser($granted); Auth::setUser($user);
    $view=(bool)($mask&1); $cost=$view&&(bool)($mask&2); $metadata=$view&&(bool)($mask&4);
    same($view,$policy->viewAny($user),'Default-deny view matrix');
    same($view,$policy->view($user,$held),'Explicit record view matrix');
    same($cost,Staff::allows($user,Staff::COSTS),'Independent costs matrix');
    same($metadata,Staff::allows($user,Staff::METADATA),'Independent metadata matrix');
    same($view&&(bool)($mask&8),Staff::allows($user,Staff::POLICY),'Independent policy permission');
    expect(!$policy->update($user,$held)&&!$policy->create($user)&&!$policy->delete($user,$held),'No staff writes');
    $page=Livewire::actingAs($user)->test(ListDomains::class);
    if (!$view) { $page->assertForbidden(); continue; }
    $page->assertCanSeeTableRecords([$held,$active,$long])->assertSeeHtml('domains-name-cell');
    staffTableStandard($page,'Search domain or customer',['domain','customer','note','server_id']);staffRowsStandard($page,['server_id']);
    $page=Livewire::actingAs($user)->test(ViewDomain::class,['record'=>$held->id]);
    $page->assertSuccessful()->assertSet('data',null);
    $activity=Livewire::actingAs($user)->test(RequestsRelationManager::class,['ownerRecord'=>$held,'pageClass'=>ViewDomain::class]);
    $activity->assertSee('Request #'.$held->operations()->sole()->id);
    $body=$page->html().json_encode($page->snapshot).$activity->html().json_encode($activity->snapshot);
    expect(!str_contains($body,'PRIVATE-')&&!str_contains($body,'private-operation-'),'No secret/raw evidence in HTML or Livewire');
    expect(!str_contains($body,'827.43')&&!str_contains($body,'839.47')&&!str_contains($body,'Transfer code')&&!str_contains($body,'Auth code'),'Costs and metadata stay on the request page');
    // The request page keeps the independent cost and metadata permissions.
    $request=Livewire::actingAs($user)->test(ViewOperation::class,['record'=>$held->operations()->sole()->id]);
    $detail=$request->html().json_encode($request->snapshot);
    expect(!str_contains($detail,'PRIVATE-')&&!str_contains($detail,'private-operation-'),'No secret/raw evidence on the request page');
    same($cost,str_contains($request->html(),'827.43'),'Cost HTML independent permission');
    same($cost,str_contains($request->html(),'839.47'),'Actual nested charge permission');
    same($metadata,str_contains($request->html(),'Auth code'),'Metadata independent permission');
    expect(!str_contains(json_encode($request->snapshot),'827.43'),'No cost in public component data');
}
echo "Permission matrix passed.\n";
$wild=staffUser(['*']); Auth::setUser($wild);
expect(Staff::can(Staff::COSTS)&&Staff::can(Staff::METADATA)&&Staff::can(Staff::POLICY),'Native wildcard includes all read permissions');
expect(!$policy->update($wild,$held),'Wildcard cannot add staff writes');
$viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer);

DB::beginTransaction();
try {
    $peers=[];
    foreach (['active','cancelled'] as $i=>$status) {
        $peer=$active->replicate()->fill(['domain'=>'combined-'.$status.'.example.com','sld'=>'combined-'.$status,'service_id'=>1401+$i,'status'=>$status]);$peer->save();
        $request=$active->operations()->sole()->replicate()->fill(['domain_id'=>$peer->id,'service_id'=>$peer->service_id,'operation_key'=>'combined-'.$status]);$request->save();$peers[$status]=$peer;
    }
    DB::table('domains_domains')->where('id',$active->id)->update(['provenance'=>'adoption_pending']);
    $pending=$active->fresh();expect($pending->adoptionPending(),'Pending provenance overrides stored active status');
    // Held transfers read Under review, never Pending transfer.
    staffFilter(Livewire::actingAs($viewer)->test(ListDomains::class),'status',['pending_transfer'])->assertCountTableRecords(0);
    foreach ([['active'],['under_review'],['active','under_review']] as $groups) {
        $included=in_array('active',$groups,true)?[$peers['active']]:[];
        if(in_array('under_review',$groups,true)){$included=[...$included,$pending,$held,$long];}
        $excluded=array_values(array_filter([$pending,$held,$long,...array_values($peers)],fn($d)=>!in_array($d->id,array_map(fn($r)=>$r->id,$included),true)));
        staffFilter(Livewire::actingAs($viewer)->test(ListDomains::class),'status',$groups)
            ->assertCanSeeTableRecords($included)->assertCanNotSeeTableRecords($excluded)->assertCountTableRecords(count($included));
        $expected=array_map(fn($d)=>$d->id,$included);sort($expected);
        same($expected,DomainQueries::status(Domain::query(),$groups)->orderBy('id')->pluck('id')->all(),'SQL status selection matches exact native filter membership');
    }
    same(['Under review','Import not confirmed. Check open invoices.'],[DomainDecisions::status($pending)['label'],DomainDecisions::statusLine(DomainDecisions::status($pending))],'Pending import needs staff action');
} finally {DB::rollBack();}
DB::table('domains_domains')->where('id',$active->id)->update(['provenance'=>null]);
$acquisition=$active->operations()->sole();$storedState=$acquisition->state;
DB::table('domains_domains')->where('id',$active->id)->update(['status'=>'needs_review']);
foreach(['held'=>['Under review','Not sent. Check request #'.$acquisition->id.'.'],'uncertain'=>['Under review','Registrar has not confirmed the result. Check request #'.$acquisition->id.'.']] as $shown=>$read){
    DB::table('domains_operations')->where('id',$acquisition->id)->update(['state'=>$shown]);
    staffFilter(Livewire::actingAs($viewer)->test(ListDomains::class),'status',['under_review'])->assertCanSeeTableRecords([$active]);
    staffFilter(Livewire::actingAs($viewer)->test(ListDomains::class),'status',['active','pending_transfer'])->assertCanNotSeeTableRecords([$active]);
    same($read,[DomainDecisions::status($active->fresh())['label'],DomainDecisions::statusLine(DomainDecisions::status($active->fresh()))],'Latest acquisition: the customer word, then its request');
}
DB::table('domains_operations')->where('id',$acquisition->id)->update(['state'=>'succeeded']);
staffFilter(Livewire::actingAs($viewer)->test(ListDomains::class),'status',['under_review'])->assertCanSeeTableRecords([$active]);
same(['Under review','Check the domain and its requests.'],[DomainDecisions::status($active->fresh())['label'],DomainDecisions::statusLine(DomainDecisions::status($active->fresh()))],'Stored review status without a held acquisition');
DB::table('domains_domains')->where('id',$active->id)->update(['status'=>'active']);
DB::table('domains_operations')->where('id',$acquisition->id)->update(['state'=>$storedState]);


// Current record holds are safe review alerts; stale identities and arbitrary reasons never leak.
$recordService=\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::class;
$requestId=$active->operations()->sole()->id;$requestUrl=\Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource::getUrl('view',['record'=>$requestId]);
foreach (['ownership_drift'=>'Sync stopped: domain is not in the registrar account.',
    'glue_unavailable'=>null,'records_unavailable'=>null,'unmapped_reason_code'=>null] as $reason=>$label) {
    $recordService::hold($active->fresh(),$reason,new DateTimeImmutable('2026-10-18T12:00:00Z'));
    $alert=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id]);
    $read=\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::read($active->fresh(),app(Clock::class)->now());
    same($reason==='glue_unavailable'?'glue':null,$read['failed_family'],'Only a known family can be blamed by a legacy hold');
    // A hold with its own step says it; any other failed read is one line, without the shared reason.
    if ($label!==null) { $alert->assertSee($label); } else { $failedRead=domainPage($alert->html())['notices'][0]??[];same([\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->value,false],[$failedRead['state']??null,str_contains($failedRead['text']??'',$read['read_cause'])],'A failed read is one line: '.$reason); }
    $alert->assertActionHidden('sync_now')->assertDontSee('Check request #'.$requestId)->assertDontSee('unmapped_reason_code')->assertDontSee('Resume sync')->assertSet('data',null);
    expect(!str_contains(json_encode($alert->snapshot),'record_hold'),'Encrypted hold is absent from public state');
}
$op=$active->operations()->sole();DB::table('domains_operations')->where('id',$op->id)->update(['authority_generation'=>$active->authority_generation+1]);
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->label())->assertDontSee('Check request #');
DB::table('domains_operations')->where('id',$op->id)->update(['authority_generation'=>$active->authority_generation]);
$copy=$active->fresh();$p=$copy->observation;$p['record_hold']['identity']['generation']=0;$copy->update(['observation'=>$p]);
same([],array_filter(domainPage(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->html())['notices']??[],fn(array $n)=>$n['state']===\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->value),'A hold of another identity is no failed read');
$p=$copy->fresh()->observation;unset($p['record_hold']);$copy->update(['observation'=>$p]);
same(null,DomainDecisions::recordHold($copy->fresh()),'An ordinary domain has no record alert');
$work=DB::table('domains_observation_work')->insertGetId(['server_id'=>$held->server_id,'account_fingerprint'=>$held->account_fingerprint,
    'domain_id'=>$held->id,'generation'=>$held->authority_generation,'due_at'=>0]);
foreach (['read_unavailable','budget_exhausted','superseded']as$code) {
    DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>$code]);
    // The notice owns the failure, including for viewers who cannot sync.
    Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$held->id])->assertDontSee('Read stopped')->assertSee('The registrar read stopped.')->assertDontSee('Cause: '.$code.'.');
    foreach(['generation'=>$held->authority_generation+1,'server_id'=>$held->server_id+100,'account_fingerprint'=>str_repeat('a',64),'phase'=>'foreign']as$field=>$value){
        $old=DB::table('domains_observation_work')->where('id',$work)->value($field);DB::table('domains_observation_work')->where('id',$work)->update([$field=>$value]);
        expect(!$recordService::stopped($held->fresh()),'Foreign scheduled work never stops this holding');DB::table('domains_observation_work')->where('id',$work)->update([$field=>$old]);
    }
}
$sync=static function()use($held): array { $f=DomainDecisions::for($held->fresh()); return array_key_exists('Last sync',$f)?[$f['Last sync']['value'],$f['Last sync']['sub']]:['absent',null]; };
foreach ([['read_unavailable',1],['budget_exhausted',5]] as [$code,$tries]) {
    DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>$code,'tries'=>$tries]);
    same(['Read stopped',null],$sync(),'Stopped read row does not repeat the notice or cause');
    same($code,\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::status($held->fresh())['read_code'],'Stopped read retains its exact safe cause');
    same($tries,\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::status($held->fresh())['read_attempts'],'Stopped read retains its attempt count');
}
foreach ([null,'healthy_pending','refreshed','unresolved'] as $code) {
    DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>$code,'tries'=>2]);
    same([null,'Fills in by itself within a day'],$sync(),'Running sync without a saved read shows Missing with its cause, not a failure');
}
DB::table('domains_domains')->where('id',$held->id)->update(['last_synced_at'=>'2026-10-20 15:05:00']);
$readAt=$held->fresh()->last_synced_at->getTimestamp();
$syncAt=static fn()=>DomainDecisions::for($held->fresh())['Last sync']['at']??null;
same($readAt,$syncAt(),'Last sync shows the saved read time');
$previousClock=app(Clock::class);
$expiry=new DateTimeImmutable('2026-10-20T16:00:00Z');
$leaseClock=new FakeClock($expiry->modify('-1 second'));
app()->instance(Clock::class,$leaseClock);
try {
    DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>null,'claim'=>str_repeat('a',32),'lease_until'=>$expiry->getTimestamp(),'tries'=>1]);
    $row=DomainDecisions::for($held->fresh())['Last sync'];
    $hint=$row['sub'];
    same([$readAt,true],[$row['at'],is_string($hint)&&$hint!==''],'Last sync shows an in-progress hint and keeps the saved read time before lease expiry');
    Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$held->id])->assertSee($hint);

    $leaseClock->instant=$expiry;
    $row=DomainDecisions::for($held->fresh())['Last sync'];
    same([$readAt,null],[$row['at'],$row['sub']],'Last sync drops the in-progress hint and keeps the saved read time at lease expiry');
    Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$held->id])->assertDontSee($hint);
} finally {app()->instance(Clock::class,$previousClock);}
DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>'unmapped_reason_code']);
expect(!str_contains(json_encode(DomainDecisions::for($held->fresh())),'unmapped_reason_code'),'Unknown saved work code never echoes');
DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>'read_unavailable','generation'=>$held->authority_generation+1]);
same([$readAt,null],[$syncAt(),HoldingObservationWork::currentId($held->fresh())],'Foreign work cannot replace the last read time');
DB::table('domains_domains')->where('id',$held->id)->update(['last_synced_at'=>null]);
DB::table('domains_observation_work')->where('id',$work)->delete();
Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable('review.example')->assertCanSeeTableRecords([$held])->assertCanNotSeeTableRecords([$active,$long]);
foreach ([['status',['under_review'],[$held,$long],[$active]],['server_id','2',[$active],[$held,$long]],
    ['expiring','30',[$held,$long],[$active]],['status',['active'],[$active],[$held,$long]]] as [$filter,$value,$yes,$no]) {
    staffFilter(Livewire::actingAs($viewer)->test(ListDomains::class),$filter,$value)->assertCanSeeTableRecords($yes)->assertCanNotSeeTableRecords($no);
}
DB::table('domains_operations')->where('domain_id',$long->id)->update(['state'=>'uncertain']);
staffFilter(Livewire::actingAs($viewer)->test(ListDomains::class),'status',['under_review'])->assertCanSeeTableRecords([$held,$long])->assertCanNotSeeTableRecords([$active]);
same([$long->id],\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries::attention(Domain::query(),['uncertain'])->pluck('id')->all(),'Unconfirmed transfer query');
same(['Under review','Old registrar needs approval. Check request #'.$long->operations()->sole()->id.'.'],[DomainDecisions::status($long->fresh())['label'],DomainDecisions::statusLine(DomainDecisions::status($long->fresh()))],'Unconfirmed transfer reads as its request, with its saved reason');
// Rejected paid obligations remain visible even when a credit retry failed.
$review=$long->operations()->sole();
DB::table('domains_operations')->where('id',$review->id)->update(['state'=>'rejected','funding_basis'=>'paid_invoice','safe_code'=>'transfer_code_timeout']);
$review->refresh();
expect(RefundCandidates::matches($review),'Paid timeout is a review candidate, never eligibility proof');
same(['No credit added','credit'],[RequestFacts::for($review)['refund'],RequestFacts::for($review)['refund_fix']],'Failed credit retry candidate is visible with its fix');
// A failed request reads Failed for customer and staff. The step points at the failed request.
staffFilter(Livewire::actingAs($viewer)->test(ListDomains::class),'status',['failed'])->assertCanSeeTableRecords([$long]);
same('Request failed. Check request #'.$review->id.'.',DomainDecisions::status($long->fresh())['step'],'Failed request step on a pending transfer');
$review->safe_code='transfer_provider_rejected'; expect(!RefundCandidates::matches($review),'Sent rejection is not an unsent credit candidate');
DB::table('domains_operations')->where('id',$review->id)->update(['safe_code'=>'transfer_provider_rejected']);
$review->safe_code='transfer_code_timeout'; $review->funding_basis='complimentary';
$neverPaid=RequestFacts::for($review); expect(array_key_exists('refund',$neverPaid)&&!isset($neverPaid['refund_fix']),'Never-paid rejections do not imply customer credit');
same([null,\Paymenter\Extensions\Servers\Domains\Presentation\Missing::NO_PAID_INVOICE],[$neverPaid['refund'],$neverPaid['refund_sub']],'Never-paid refund is Missing with its cause');
// A cross-bound operation must never appear just because its domain_id was forged through privileged SQL.
$ordinaryActivity=Livewire::actingAs($viewer)->test(RequestsRelationManager::class,['ownerRecord'=>$active,'pageClass'=>ViewDomain::class]);
$ordinaryActivity->assertSee('Request #'.$active->operations()->sole()->id)->assertDontSee('Reason missing');
DB::table('domains_operations')->where('domain_id',$active->id)->update(['safe_code'=>'unmapped_reason_code']);
Livewire::actingAs($viewer)->test(RequestsRelationManager::class,['ownerRecord'=>$active,'pageClass'=>ViewDomain::class])
    ->assertSee('Missing (unmapped_reason_code)')->assertDontSee('Review retained evidence')->assertDontSee('Reason missing');
DB::table('domains_operations')->where('domain_id',$active->id)->update(['safe_code'=>'PRIVATE-UNKNOWN']);
Livewire::actingAs($viewer)->test(RequestsRelationManager::class,['ownerRecord'=>$active,'pageClass'=>ViewDomain::class])
    ->assertSee('Missing')->assertDontSee('Review retained evidence')->assertDontSee('Reason missing')->assertDontSee('PRIVATE-UNKNOWN');
$heldRequest=$held->operations()->sole();
DB::table('domains_operations')->where('domain_id',$active->id)->update(['domain_id'=>$held->id,'safe_code'=>'PRIVATE-FORGED-CODE']);
$activity=Livewire::actingAs($viewer)->test(RequestsRelationManager::class,['ownerRecord'=>$held,'pageClass'=>ViewDomain::class]);
$activity->assertCountTableRecords(2);
same([ViewOperation::getUrl(['record'=>$heldRequest])],$activity->instance()->getTableRecords()->pluck('url')->filter()->unique()->values()->all(),
    'History rows link only the request belonging to this holding');
expect(!str_contains($activity->html(),'PRIVATE-FORGED'),'Foreign service/account/generation activity excluded');
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>999999])->assertStatus(404);
$customer=staffUser([]); $customer->update(['role_id'=>null]);
Livewire::actingAs($customer)->test(ViewDomain::class,['record'=>$held->id])->assertForbidden();
// Direct support entry points require view too; cost-only/owner IDs grant nothing.
Auth::setUser($customer);
try { DomainDecisions::for($held); expect(false,'Customer read denied'); } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { same(403,$e->getStatusCode(),'Support default deny'); }
Auth::setUser($viewer); $op=$held->operations()->first();
$op->safe_code='PRIVATE-UNKNOWN'; same('Missing. Check the request history.',RequestFacts::for($op)['reason'],'Unknown private strings never echo');
foreach(['provider exception: secret','<script>secret</script>',"read_failed\nsecret",str_repeat('a',65),'unsafe__code','_unsafe'] as $invalid){
    same('Missing. Check the request history.',Labels::reason($invalid),'Invalid reason strings remain hidden');
}
same('Missing ('.str_repeat('a',64).'). Check the request history.',Labels::reason(str_repeat('a',64)),'Safe code length boundary remains visible');
$op->safe_code='transfer_provider_rejected'; $op=MoneyFacts::forged($op,'return-marker');
same('recheck',RequestFacts::notice($op)['action'],'The unknown transfer offers a check of the original attempt');
expect(!isset(RequestFacts::for($op)['registrar_refund']),'Registrar refund shows only once the request failed or was cancelled');
$op->state='rejected';
foreach(['enom'=>'Enom','namesilo'=>'NameSilo'] as $key=>$who){$op->registrar_key=$key;$facts=RequestFacts::for($op);expect(str_contains($facts['registrar_refund'],$who),'A failed transfer names who to ask for the registrar refund');}
same('Refund needs review',$facts['refund'],'An unreadable credit marker requires a payment check');
expect($facts['refund_sub']!==Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::REVIEW[1],'Staff never see the customer support text on an unreadable credit marker');
expect(!str_contains($facts['registrar_refund'],'credit'),'Registrar refund does not duplicate customer-credit wording');
$op->state='rejected'; $op->safe_code='transfer_code_timeout';
expect(!isset(RequestFacts::for($op)['registrar_refund']),'Local unsent rejection does not imply a registrar charge');
// Check explicit map keys. Passthrough alone must never satisfy mapping coverage.
$labelsSource=file_get_contents(dirname(__DIR__).'/Domains/Staff/Requests/Labels.php');
$reasonSource=explode('public static function reason(', $labelsSource, 2)[1];
same('Domain not found in the registrar account',Labels::reason('domain_not_in_account'),'Staff can identify a domain missing from its registrar account');
same('SRV records',Labels::reason('srv'),'Staff can identify the affected record family');
same('Cancelled',Labels::reason('cancelled'),'Staff can identify a cancelled order');
same('Captured registrar charge approved by staff',Labels::reason('captured_charge_approved'),'Staff can identify an approved captured renewal charge');
preg_match_all("/'([a-z][a-z0-9_]*)'\\s*=>/",$reasonSource,$mapped);
$mapped=array_fill_keys($mapped[1],true);$emitted=[];
foreach (\Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode::cases() as $reason) { $emitted[$reason->value][]='RenewalCode'; }
foreach ([\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::class,\Paymenter\Extensions\Servers\Domains\Operations\OperationFailure::class] as $enum) {
    foreach($enum::cases() as $reason){$emitted[$reason->value][]=$enum;}
}
foreach(\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadFailure::CODES as $code){$emitted[$code][]='ReadFailure::CODES';}
// Driver results and the demo seed's held and uncertain requests store these codes on requests too.
foreach(\Paymenter\Extensions\Servers\Domains\Data\ResultReason::cases() as $reason){$emitted[$reason->value][]='ResultReason';}
foreach(['configuration_unavailable','unverified','authority_changed'] as $code){$emitted[$code][]='request safe_code';}
// Tokenize expressions so multiline ternaries, double quotes, comments and nested arrays do not hide codes.
$inventory=static function(string $source):array{
    $tokens=array_values(array_filter(token_get_all($source),fn($t)=>!is_array($t)||!in_array($t[0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT],true)));
    $text=static fn($t)=>is_array($t)?$t[1]:$t;$codes=[];$bodies=[];$contexts=[];
    foreach($tokens as $i=>$token){
        if(!is_array($token)||$token[0]!==T_FUNCTION){continue;}$signature='';
        for($j=$i+1;isset($tokens[$j])&&!in_array($text($tokens[$j]),['{',';'],true);$j++){$signature.=$text($tokens[$j]);}
        $bodies[$j]=(bool)preg_match('/:\??string$/D',$signature);
    }
    foreach($tokens as $i=>$token){
        $next=$text($tokens[$i+1]??'');$value=$text($token);
        if($value==='{'){$contexts[]=$bodies[$i]??(end($contexts)?:false);}
        if($value==='}') {array_pop($contexts);}
        $field=is_array($token)&&$token[0]===T_CONSTANT_ENCAPSED_STRING&&in_array(substr($value,1,-1),['safe_code','reason'],true);
        $start=null;
        if($field&&$next==='=>'){$start=$i+2;}
        elseif($field&&$next===']'&&$text($tokens[$i+2]??'')==='='){$start=$i+3;}
        elseif(in_array($value,['$code','$reason','safe_code'],true)&&$next==='='){$start=$i+2;}
        elseif(is_array($token)&&$token[0]===T_RETURN&&(end($contexts)||is_array($tokens[$i+1]??null)&&$tokens[$i+1][0]===T_CONSTANT_ENCAPSED_STRING&&$text($tokens[$i+2]??'')===';')){$start=$i+1;}
        elseif(is_array($token)&&$token[0]===T_NEW&&str_ends_with($next,'WriteHeld')&&$text($tokens[$i+2]??'')==='('){$start=$i+3;}
        if(is_array($token)&&$token[0]===T_FOREACH){
            for($j=$i+1;isset($tokens[$j])&&$text($tokens[$j])!=='as';$j++){}
            if($text($tokens[$j+1]??'')==='$code'){$start=$i+2;}
        }
        if($start===null){continue;}$depth=0;$callDepth=null;
        for($j=$start;isset($tokens[$j]);$j++){
            $t=$tokens[$j];$v=$text($t);
            if($depth===0&&in_array($v,[',',';',')',']','}'],true)){break;}
            if($v==='('&&is_array($tokens[$j-1]??null)&&in_array($tokens[$j-1][0],[T_STRING,T_VARIABLE,T_MATCH],true)){$callDepth??=$depth;}
            if(in_array($v,['(','[','{'],true)){$depth++;}
            if(in_array($v,[')',']','}'],true)){$depth--;}
            if($callDepth!==null&&$depth===$callDepth){$callDepth=null;}
            if($callDepth!==null||!is_array($t)||$t[0]!==T_CONSTANT_ENCAPSED_STRING){continue;}
            // Array keys and indexed field names are data structure, not emitted values.
            if($text($tokens[$j+1]??'')==='=>'||$text($tokens[$j-1]??'')==='['&&$text($tokens[$j+1]??'')===']'){continue;}
            $adjacent=[$text($tokens[$j-1]??''),$text($tokens[$j+1]??'')];
            if(array_intersect($adjacent,['===','!==','==','!=','.'])){continue;}
            $v=substr($v,1,-1);if(preg_match('/^[a-z][a-z0-9_]*$/D',$v)){$codes[]=$v;}
        }
    }
    return array_unique($codes);
};
$probe=$inventory(<<<'PHP'
<?php
function diagnostic(): string { return $ready ? "ternary_reason" : 'alternate_reason'; }
$code = match ($state) { 'unrelated_status' => 'matched_reason', default => 'default_reason' };
$record = ['safe_code' => $ok ? 'field_reason' : 'fallback_reason', 'status' => 'unrelated_result'];
throw new \Example\WriteHeld("held_reason"); // 'ignored_comment'
PHP);
sort($probe);
same(['alternate_reason','default_reason','fallback_reason','field_reason','held_reason','matched_reason','ternary_reason'],$probe,'Inventory covers quoted, conditional and typed reasons without status fields');
// These values have separate presenters or describe results, audit events, inputs or configuration.
// Exclusions are per file and code: a new reason in any service still fails coverage.
$excluded=[
    // Reminder retention diagnostics are not operation reason codes.
    // These results have their own owner/money presenters, not operation reason labels.
    'OwnedDomains.php'=>['closed','credited','paid','pending','registration','returned','review','split'], // registration: a word in the transfer-out date line.
    'DomainStates.php'=>['closed','paid','pending','review', // Renewal invoice states, shown by DomainPage::slots.
        'expired','order_cancelled','transfer_stays'], // Customer status keys from reasonKey, never written as request reasons.
    'Storefront.php'=>['ending'],
    'DepartureChecks.php'=>['hosting','other','registrar'], // DNS cases for the departure review, worded by dnsNote and staffDnsCase.
    'ReceiptReturns.php'=>['credit','original','split'],
    // Storefront maps these RDAP transfer checks to customer guidance.
    'Rdap.php'=>['transfer_creation_lock','transfer_previous_lock'],
    'DomainObservation.php'=>['records_disabled'], // Manual result rendered by SyncDomainRecords; scheduled work passes readRecords:false.
    'AccountBindings.php'=>['matched','server_unavailable','server_disabled','not_configured','site_invalid','site_mismatch','configuration_unavailable'],
    'RegistrarBalances.php'=>['rate_limited','configuration_unavailable','read_failed','test_call_refused','not_answering'], // Balance facts.
    'AdoptionReader.php'=>['identity_unconfirmed','expiry_disagrees','read_failed','auto_renew_on','auto_renew_unknown',
        'expired','expiry_unconfirmed','state_unconfirmed'], // Adoption Review::LABELS presenter.
    'PublicRegistryReader.php'=>['no_expiry','facts','endpoint_failed','deferred'], // Result reason, distinct safe_code.
    'DnsResolverSettings.php'=>['dns_rcode_'], // DNS response prefix, formatted locally.
    'DomainManagement.php'=>['nameservers','lock','auto_renew_off','privacy','contacts','dns','ds','glue',
        'ds_add','glue_add','glue_update','privacy_enable','privacy_disable','privacy_purchase'], // Capability names.
    'ManagementRequests.php'=>['owner_request','staff_correction'], // Audit reasons.
    'ManagementAuthority.php'=>['legacy','ordinary','recovery'], // Read reservation modes.
    'ManagementProgress.php'=>['contacts','dns','privacy','ds','glue','privacy_enable','privacy_disable','privacy_purchase','ds_add','glue_add','glue_update','under_review','failed'], // Grouped settings and status keys.

    'NativeServiceRefusal.php'=>['identity','price'], // Structured log fields.
    'ProviderSendGuard.php'=>['not_callable','clock_failed','guard_threw'], // Structured log fields.
    'CartHandoffFailure.php'=>['unclassified','eligibility_unconfirmed'], // Structured cart handoff log keys, never request safe codes.
    'PriceSync.php'=>['call_cap'], // Daily sync log context, covered by Support/enom-catalogue.php.
    'StaffSettingsReview.php'=>['unavailable'], // Configuration snapshot sentinel.
    'TransferInputs.php'=>['transfer_code'], // Request field name.
    'OwnerFormValidation.php'=>['mx_pref','priority','weight'], // Owner form field names in grouped match arms.
    'RefundProof.php'=>['unsent'], // Driver execution disposition.
    'RenewalAttempt.php'=>['unknown'], // Reader reply outcome, not request safe_code.
    'NativeCatalogue.php'=>['registration','transfer'], // Product slug suffixes.
    'RenewalCycles.php'=>['cancel','keep','partial'], // What turning Auto-renew off does to an open invoice, worded by its dialog.
    'RenewalDecision.php'=>['admit','quarantine','advanced','unconfirmed'], // Internal admission and registrar-read decisions.
    'RenewalStop.php'=>['cancellation','staff','adopted','unreadable'], // Renewal intent/read state; the domain policy notice presents unreadable data.
    // Shared workers also emit phase names and audit events without a request reason.
    'RuntimeCandidates.php'=>['acquisition','correction','management','reconciliation','renewal'], // Handler names, not staff reasons.
    'ObservationWork.php'=>['holding'], // Work phase identity.
    'HoldingObservationWork.php'=>['holding','idle','configuration_restored','records_incomplete'], // Phase, turn result, audit event and HoldingReadRetry cause.
    'HoldingReadRetry.php'=>['records_incomplete'], // Read stop code, shown by its own read_cause.
    'AccountComplimentaryRenewals.php'=>['account_complimentary'], // Funding authorization reason, not request safe_code.
    'RegistrarAnswers.php'=>['registrar_not_processed'], // Refund authorization audit reason, not request safe_code.
    'RequestOffers.php'=>['payment','code'], // What the customer still owes, not request safe_code.
    'DomainSheet.php'=>['glue','glue_add','hosting','support'], // Row actions, not request safe_code.
    'RecordFamilies.php'=>['hosting','other','ours'], // Whose nameservers answer (dnsHost), read by the rows and never shown.
    'DomainHistory.php'=>['done','held','queued','refused','review','sent','unconfirmed'],'HistoryWords.php'=>['added','deleted','edited','held'], // How a request stands and what it did to a record, worded by HistoryWords.
    'DnsFacts.php'=>['unconfirmed'], // How a save ended, worded by the DNS form.
    'RegistrarCheck.php'=>['scheduled'], // Booked status check reason, worded by RegistrarCheck::words.
    'SellRule.php'=>['limit','sell','skipped','waiting'], // Row decisions, shown by TLDs for sale.
    'EnomTestCalls.php'=>['send_check'],'EnomTestCallLimit.php'=>['send_check'], // Refusal reasons, shown by SettingsActions::testRefusal.
];
// Screens, labels and state names in these folders. This check has never covered them.
$ownWords=['AccountChecklist.php','DnsAnswer.php','DomainStatus.php','Labels.php','Missing.php','NextSteps.php','OfferTerms.php','OperationEvent.php','OwnerHelp.php',
    'PaidUncertainty.php','ProfileAttempt.php','RequestFacts.php','RequestStatus.php','SalesSetupReview.php','SellTable.php','SettingsCatalogue.php','Snapshots.php',
    'StatusPill.php','TermChoice.php','TldFacts.php','TldRegistrar.php'];
foreach(['Catalogue/Pricing','Catalogue/Publication','Catalogue/Staff','Dns','Holding','Installation','Management','Money',
    'Operations','Presentation','Registrars/Accounts','Registrars/Contract','Registrars/Dispatch','Registrars/Enom/Accounts','Registration','Renewal',
    'Staff/Alerts','Staff/Requests','Staff/Settings','Storefront','Support','Transfer'] as $folder){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/Domains/'.$folder)) as $file){
    if($file->getExtension()!=='php'||in_array($file->getBasename(),$ownWords,true)){continue;}
    foreach(array_diff($inventory(file_get_contents($file->getPathname())),$excluded[$file->getBasename()]??[]) as $code){$emitted[$code][]=$file->getBasename();}
}}
// These services forward codes from closed vocabularies rather than emitting literals at the write.
foreach(\Paymenter\Extensions\Servers\Domains\Operations\WriteHeld::REASONS as $code){$emitted[$code][]='WriteHeld whitelist';}
$missing=array_diff_key($emitted,$mapped);ksort($missing);
expect($missing===[],'Service reason codes need explicit staff mappings: '.json_encode($missing));
echo 'Explicit staff reason mapping coverage: '.count($emitted)." codes.\n";
foreach(['acquisition_definitely_unsent','management_definitely_unsent'] as $code){
    same('Not sent. Nothing changed at the registrar.',Labels::reason($code),'Proven unsent request has the existing outcome sentence: '.$code);
}
// Every known reason has its own cause text, or is one of the internal codes that show no reason line.
// An unknown one is Missing, with its safe code for staff.
preg_match_all("/'([a-z][a-z0-9_]*)'\\s*=>/",preg_split('/\\n    (?:public|private) static function /',$reasonSource,2)[0],$known);
expect(count($known[1])>150,'Known reasons come from the reason() map');
$noLine=[];
foreach($known[1] as $code){ $label=Labels::reason($code);
    if($label===null){$noLine[]=$code;continue;}
    expect(!str_starts_with($label,'Missing')&&$label!==$code&&$label!=='Review retained evidence'&&$label!=='Reason missing','Known reason has cause text: '.$code); }
same(['refreshed','renewal_admitted','management_deferred','readback_confirmed','auth_email_accepted','ready'],$noLine,'Only internal codes show no reason line');
same("Not sent: couldn't load the registrar account's settings",Labels::reason('configuration_unavailable'),'Held demo request reads as status-model.md 2.2');
same('Registrar has not confirmed the result',Labels::reason('unverified'),'Uncertain demo request reads as status-model.md 2.2');
same('Missing (future_reason_code). Check the request history.',Labels::reason('future_reason_code'),'Unknown reason code is Missing with the code');
same('Missing. Check the request history.',Labels::reason(null),'Absent reason is Missing');
same(null,RequestFacts::for($op)['outcome'],'A Failed request is final even with a lost send response');
$op->state='held'; same('NameSilo has not confirmed this transfer.',RequestFacts::for($op)['outcome'],'Null execution remains unknown');
$ordinary=Operation::where('action', 'transfer')->where('state', 'succeeded')->firstOrFail()->replicate();
$ordinary->safe_code=null; $ordinary->policy=[]; $ordinary->forceFill(MoneyFacts::blank());
$plain=RequestFacts::for($ordinary); same(null,RequestFacts::notice($ordinary,$plain),'Ordinary rows have no notice');
// A reason that already ends a sentence does not get a second period.
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new \Paymenter\Extensions\Servers\Domains\Support\SystemClock);
$guarded=clone $ordinary; $guarded->state='held'; $guarded->safe_code='namesilo_account_guard';
expect(!str_ends_with(RequestFacts::notice($guarded)['title'],'..'),'Hold notice has one period');
$guardedRow=$held->operations()->first(); $guardedSaved=$guardedRow->only(['state','safe_code']);
DB::table('domains_operations')->where('id',$guardedRow->id)->update(['state'=>'held','safe_code'=>'namesilo_account_guard']);
expect(!str_ends_with(DomainNotices::notice($held->fresh())['title'],'..'),'Domain notice has one period');
DB::table('domains_operations')->where('id',$guardedRow->id)->update($guardedSaved);
expect(!array_key_exists('refund',$plain)&&$plain['outcome']===null&&!isset($plain['correction'])&&!isset($plain['audit']),'Ordinary rows omit refund, outcome, corrections and audit');
same('$0.00',\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::exact('0'),'Known zero is distinct'); same(null,\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::exact(null),'Unknown cost is not zero');
same('$123,456,789,012,345,678.1234',\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::exact('123456789012345678.12340000'),'Exact money without floats');
// Historic admitted renewals retain the sealed authorization, even without a checkout estimate.
$costUser=staffUser([Staff::VIEW,Staff::COSTS]); Auth::setUser($costUser);
// Saved request rows on the held domain, so the renewal fixture builder can seal them. Each sets only the columns its probe names.
$saved=static fn(string $key,array $columns)=>tap((new Operation)->forceFill(['domain_id'=>$held->id,'service_id'=>$held->service_id,'server_id'=>$held->server_id,
    'registrar_key'=>$held->registrar_key,'operation_key'=>'staff-cost-'.$key,...$columns]))->saveQuietly();
$renewal=sealRenewal($saved('renewal',['action'=>'renew','state'=>'succeeded','cost'=>['actual'=>['amount'=>'8.95','currency'=>'USD']],
    'policy'=>['renewal'=>['cost_cap'=>['amount'=>'12.00','currency'=>'USD']]],...MoneyFacts::blank()]),amount:'8.9500');
$retained=$renewal->getAttributes(); $cost=fn(Operation $op)=>[($f=RequestFacts::for($op))['cost'],$f['cost_sub']];
same(['$8.95','Maximum cost: $8.95'],$cost($renewal),'Historic renewal shows authorized registrar cost');
same($retained,$renewal->getAttributes(),'Reading renewal facts never backfills retained cost evidence');
$renewal->cost=['estimated'=>'7.00','currency'=>'USD'];
same([null,'Maximum cost: $8.95'],$cost($renewal),'Renewal authorization stays distinct from an existing estimate');
foreach(['pending','uncertain','held'] as $state){
    $renewal->state=$state;
    same(['Not confirmed','Maximum cost: $8.95'],$cost($renewal),'Retained authorization survives unresolved renewal states');
}
// Nothing sent: no charge yet, and the renewal cap reads as a spending limit, never as a cost.
foreach(['waiting','held'] as $state){
    $unsent=new Operation(['action'=>'renew','state'=>$state,'cost'=>null,...MoneyFacts::blank(),
        'policy'=>['renewal'=>['cost_cap'=>['amount'=>'8.9500','currency'=>'USD']]]]);
    same(['Not charged yet','Spending limit $8.95'],$cost($unsent),'Unsent renewal shows its spending limit: '.$state);
    $unsent->action='register'; $unsent->cost=['estimated'=>'8.95','currency'=>'USD'];
    [$actual,$estimate]=$cost($unsent); same('Not charged yet',$actual,'Unsent registration has no charge');
    expect(str_contains($estimate,'$8.95'),'Unsent registration keeps its estimate: '.$state);
}
// An unpaid request that closed before sending never cost anything, so its Cost row is not Missing.
foreach(['renewal_cancelled_unpaid'=>'renew','acquisition_cancelled_unpaid'=>'register'] as $code=>$action){
    $unpaid=$saved($code,['action'=>$action,'state'=>'rejected','safe_code'=>$code,'cost'=>null,...MoneyFacts::blank(),
        'policy'=>['renewal'=>['cost_cap'=>['amount'=>'8.9500','currency'=>'USD']]]]);
    $proof = ['operation_key'=>$unpaid->operation_key,'generation'=>$unpaid->authority_generation,'invoice_id'=>null,'transactions'=>[]];
    DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationWriter::at(new DateTimeImmutable)
        ->recordTerminal((int)$unpaid->id,$action === 'renew' ? $code : 'unpaid_closed',$action === 'renew' ? $proof : [...$proof, 'unfunded'=>true]));
    same(['Not charged',null],$cost($unpaid),'Closed unpaid request was not charged: '.$code);
    if($action==='renew'){$possible=sealRenewal($unpaid);}else{
        $possible=$saved('possibly-sent',['action'=>'register','state'=>'rejected','safe_code'=>$code]);
        fixturePurchaseAttempt($possible,new DateTimeImmutable);$possible->refresh();
    }
    same(null,$cost($possible)[0],'A send attempt keeps the cost Missing: '.$code);
}
// A finished renewal, so the sealed authorization is read without an unconfirmed send.
$renewal->forceFill(['state'=>'succeeded'])->saveQuietly();
// The sealed attempt row holds the authorization; each case damages it on a fresh seal.
foreach([['authorized_currency'=>null],['authorized_amount'=>null],['authorized_currency'=>'EUR'],['authorized_amount'=>'private']] as $authorized){
    $renewal=sealRenewal($renewal);
    DB::table(Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema::ATTEMPTS)->where('id',renewalAttempt($renewal)->attempt()->token->attemptId)->update($authorized);
    same([null,'No cost recorded. Check at the registrar.'],$cost($renewal),'Missing or invalid authorization never falls back to estimate or cap');
}
$renewal=sealRenewal($renewal,amount:'0.00');
same([null,'Maximum cost: $0.00'],$cost($renewal),'Known zero authorization remains distinct from unknown');
$renewal=sealRenewal($renewal,amount:'123456789012345678.123400');
same([null,'Maximum cost: $123,456,789,012,345,678.1234'],$cost($renewal),'Authorized cost preserves exact money');
foreach(['register','transfer'] as $action){
    $renewal->action=$action;
    same([null,'Estimated $7.00'],$cost($renewal),'Acquisitions still render frozen checkout estimates');
    $renewal->cost=[...$renewal->cost,'actual'=>['amount'=>'7.0000','currency'=>'USD']];
    same(['$7.00',null],$cost($renewal),'A confirmed cost replaces an equal estimate');
    $renewal->cost=['estimated'=>'7.00','currency'=>'USD'];
}
$renewal->action='renew'; Auth::setUser($viewer);
expect(!array_key_exists('cost',RequestFacts::for($renewal)),'Renewal authorization requires staff cost rights');
$op->policy=['management'=>['correction_link'=>['operation_key'=>'missing']]];
expect(!isset(RequestFacts::for($op)['correction']),'Correction state is internal and never shown');
$metadataUser=staffUser([Staff::VIEW,Staff::METADATA]); Auth::setUser($metadataUser);
$op->payload=['epp'=>null];
same([null,'Customer has not entered it'],[RequestFacts::for($op)['auth_code'],RequestFacts::for($op)['auth_code_sub']],'Null transfer-code slot is not a stored code');
$op->payload=['epp'=>'PRIVATE-EPP']; same('Saved',RequestFacts::for($op)['auth_code'],'Stored auth code reads Saved, never its value');
Auth::setUser($viewer);
$open=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$held->id]);
// Same authenticated object and open components must lose revoked role permissions.
$role=$viewer->role; $role->update(['permissions'=>[]]);
$open->call('$refresh')->assertForbidden();
expect(!Staff::can()&&!DomainResource::canViewAny(),'Revocation reloads current role');
// Staff rows are one line: the tooltip has the full text only when it may be cut.
same(null,OneLine::tip('example.com',OneLine::NAME[1]),'A short name has no tooltip');
same(str_repeat('a',40).'.com',OneLine::tip(str_repeat('a',40).'.com',OneLine::NAME[1]),'A long name shows in full on hover');
expect(str_contains(Paymenter\Extensions\Servers\Domains\Admin\Support\Sheet::moment(1761000000)->toHtml(),'title="'.gmdate('M j, Y, g:i A',1761000000).' UTC"'),'Staff times show UTC on hover');
same('Put on hold & checked',OneLine::tip(new Illuminate\Support\HtmlString('<span class="x">Put on hold &amp; checked</span>'),5),'The tooltip is plain text');
expect(!DomainResource::canCreate()&&!DomainResource::canEdit($held)&&!DomainResource::canDelete($held),'No resource writes');
expect(!class_exists('Paymenter\\Extensions\\Servers\\Domains\\Domains',false),'Dormant entry');
echo "Staff domains: native Filament list/view/history, 16 permission combinations, filters, binding and secret/cost boundaries passed.\n";
$nativeSuccessful=true;
