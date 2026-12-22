<?php
// Native staff workflow boundaries; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
$fixtureReadyRegistration = true;
require __DIR__.'/Support/staff-operation-fixture.php';
require_once __DIR__.'/Support/transfer-reads.php';
use App\Models\{Credit,InvoiceTransaction};
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Filament\Notifications\Notification;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationSchema, ObservationWork};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget, HistoryAcceptances};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
$all[]=Staff::COSTS;$staff->role->update(['permissions'=>$all]);
\Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
$alertFailure=$held('staff-alert-failure-placeholder.com');$creditBefore=$credit();$recipientFailed=false;
DB::listen(static function($query)use(&$recipientFailed):void {
    if(!$recipientFailed&&str_contains($query->sql,'from "users"')&&str_contains($query->sql,'limit 100')){
        $recipientFailed=true;throw new RuntimeException('Synthetic recipient query failure');
    }
});
$run($alertFailure,'refund');
expect($recipientFailed,'Recipient query failure occurs after the durable action');
same('rejected',$alertFailure->fresh()->state,'Notification failure preserves cancellation');
expect($credit()>$creditBefore,'Notification failure cannot prevent immediate account credit');
same('account_credit',MoneyFacts::returnOf($alertFailure->fresh())['to']??null,'Immediate credit retains its once-only receipt');
$op=$held('staff-actions-placeholder.com'); $page=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertSuccessful();
// Every action has an independent default-deny permission; a general manager has none of them.
// Each grant is checked on a mounted page where its action shows: removing only that grant hides the page's own action,
// and the writer refuses for permission. A page action reads the grant when it is checked, so one page serves each record.
$refusedWithout=static function(string $action,$op)use($staff,$all,$run):void {
    $staff->role->update(['permissions'=>array_values(array_diff($all,[StaffOperationReview::permission($action)]))]);
    try{$run($op->fresh(),$action);expect(false,'Without its permission the '.$action.' writer refuses');}
    catch(Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused $refused){same("You don't have permission to do this.",$refused->getMessage(),'The '.$action.' writer refuses for its permission');}
    finally{$staff->role->update(['permissions'=>$all]);}
};
$hiddenWithout=static function($page,string $action,$op)use($staff,$all,$refusedWithout):void {
    $page->assertActionVisible($action);
    $staff->role->update(['permissions'=>array_values(array_diff($all,[StaffOperationReview::permission($action)]))]);
    try{$page->assertActionHidden($action);}finally{$staff->role->update(['permissions'=>$all]);}
    $refusedWithout($action,$op);
};
foreach(['recheck','release','refund'] as $action){$hiddenWithout($page,$action,$op);}
// Hold, Resume sync, Retry refund, Close request and Reissue renewal invoice are checked below on records that offer them. Check status
// after its limit (tests/staff-request-page-test.php), Mark as failed (tests/staff-management-outcome-test.php) and Approve
// captured charge (tests/Support/captured-charge-review.php) have their page pairs on their own fixtures.
foreach(['resume_reads','mark_failed','approve_charge'] as $action){$refusedWithout($action,$op);}
$staff->role->update(['permissions'=>array_values(array_diff($all,[Staff::VIEW]))]);
commerceReject(fn()=>$run($op,'refund')); $staff->role->update(['permissions'=>$all]);
// Native modal reason validation on a money action, then allowed release, audit, immutable attempt and single-use key.
$page->mountAction('refund')->setActionData(['reason'=>'no'])->callMountedAction()->assertHasActionErrors(['reason'=>'min']);
$page->unmountAction()->mountAction('refund')->setActionData(['reason'=>"Review\nwith newline"])->callMountedAction()->assertHasActionErrors(['reason'=>'regex']);
// The dialog's confirm button submits the typed reason; the refund action itself as that button only reopens the dialog.
$submit=$page->unmountAction()->mountAction('refund')->instance()->getMountedAction()->getModalSubmitAction();
same(['submit','danger'],[$submit?->getName(),$submit?->getColor()],'Cancel and refund confirms with a red submit button');
$page->unmountAction();
$key=$ticket($op,'release'); $before=$op->acquisitionAttempt()?->attempt(); $run($op,'release',$key);
same('queued',$op->fresh()->state,'Unattempted hold queues through explicit writer'); same($before,$op->fresh()->acquisitionAttempt()?->attempt(),'No attempt reset');
$audit=$op->fresh()->policy['staff_actions'][0]; same($staff->id,$audit['actor_id'],'Current staff audited');
same('held',$audit['before']['state'],'Before retained');same('queued',$audit['after']['state'],'After retained');
commerceReject(fn()=>$run($op,'release',$key));
foreach([array_diff_key($op->fresh()->policy,['staff_actions'=>true]),[...$op->fresh()->policy,'staff_actions'=>[]]] as $changed){
    commerceReject(fn()=>operationWrite($op->fresh(),['policy'=>$changed]));
}
echo "Release guard passed.\n";
// Authorized native hold and refund confirmations invoke only the engine refund path.
$holdText='Put on hold by '.trim($staff->first_name.' '.$staff->last_name);
$actions=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id]);$hiddenWithout($actions,'hold',$op);
$actions->callAction('hold')->assertNotified(\Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::DONE['hold'])
    ->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview->label())->assertSee(trim($staff->first_name.' '.$staff->last_name))->assertActionHidden('hold')->assertActionVisible('release');
echo "Native hold passed.\n"; same('held',$op->fresh()->state,'Native hold action'); $before=$credit();
$actions->assertActionVisible('refund')->callAction('refund',['reason'=>'Customer cancelled this unsent order'])->assertHasNoActionErrors()->assertNotified(\Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::DONE['refund'])
    ->assertSee('Cancelled')->assertSee('Added to account credit')->assertDontSee('On hold')->assertDontSee($holdText)
    ->assertActionHidden('release')->assertActionHidden('refund')->assertActionHidden('disposition');
echo "Native refund passed.\n";
same('rejected',$op->fresh()->state,'Native refund uses engine disposition');expect($credit()>$before,'Exact engine account credit applied');
same('account_credit',MoneyFacts::returnOf($op->fresh())['to'],'Engine once marker');
\Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations::releaseTerminal($op->domain->domain);
same(null,$op->domain->fresh()->reservation_name,'Proven unsent registration releases only after committed credit');
// A failed native credit keeps the audited rejection; the separately permitted UI retry succeeds once.
$retry=$held('staff-credit-retry-placeholder.com'); $before=$credit();
DB::unprepared("CREATE TRIGGER staff_credit_fail BEFORE UPDATE ON credits BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
$retryPage=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$retry->id])->assertActionVisible('refund')->callAction('refund',['reason'=>'Customer cancelled unsent order'])->assertHasNoActionErrors()
    ->assertSee('Cancelled')->assertSee('No credit added')->assertDontSee('Cancelled, credit added')->assertDontSee('On hold')->assertDontSee($holdText)
    ->assertActionHidden('refund')->assertActionHidden('release')->assertActionVisible('credit');
$warning=collect(fixtureNotifications())->where('title','Cancelled, refund not finished')->sole();
same(['warning','persistent',true],[$warning['status'],$warning['duration'],str_contains($warning['body'],'database_failure')],'Failed credit keeps a persistent warning and its reference');
same(App\Models\Service::STATUS_CANCELLED,App\Models\Service::findOrFail($retry->service_id)->status,'The service is cancelled before the credit');
echo "Failed credit retained.\n";
DB::unprepared('DROP TRIGGER staff_credit_fail'); same('rejected',$retry->fresh()->state,'Decision survives failed credit');same($before,$credit(),'Failed credit atomic');
$hiddenWithout($retryPage,'credit',$retry);
$retryPage->callAction('credit',['reason'=>'Retry verified retained credit'])->assertHasNoActionErrors()->assertNotified('Refund checked')
    ->assertSee('Added to account credit')->assertSee('Refund checked')->assertDontSee('No credit added');
echo "Native credit passed.\n";
$after=$credit();commerceReject(fn()=>$run($retry->fresh(),'credit'));same($after,$credit(),'Repeat credit never duplicates');
// Close request is only for a failed request nobody has closed yet.
$failed=$new(placeholderComFixtureName('staff-close-placeholder.com'));[$claimed]=$claims->claim($failed->id);$claims->finish($claimed);
$failed=Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof::encode($claims,$failed->id);
$unchanged=[$nativeMoney(),$failed->acquisitionAttempt()?->attempt(),$failed->acquisitionTerminalProof(),$failed->domain->reservation_name];
$closing=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$failed->id]);$hiddenWithout($closing,'disposition',$failed);
$closing->callAction('disposition')->assertNotified('Request closed')->assertSee('Request closed')->assertActionHidden('disposition');
same($unchanged,[$nativeMoney(),$failed->fresh()->acquisitionAttempt()?->attempt(),$failed->fresh()->acquisitionTerminalProof(),$failed->domain->fresh()->reservation_name],'Closing real unsent proof changes no money, send evidence or reservation');
echo "Native disposition passed.\n";
// Open page and old tickets cannot act after state changes, expiration, domain spoofing or role revocation.
$staleWarning=static fn()=>same('warning',collect(fixtureNotifications())->where('title','This request changed')->sole()['status'],'A stale request warns staff');
$stale=$held('staff-stale-placeholder.com');$open=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$stale->id]);$key=$ticket($stale,'release');
$stale->update(['safe_code'=>'funding']);$open->call('mountAction','release');
$staleWarning();
$open->assertSee(\Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::MESSAGE)->assertDontSee($holdText);
// A dialog left open while another tab refunds answers its confirm the same way and refunds nothing more.
$twice=$held('staff-stale-confirm-placeholder.com');$dialog=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$twice->id])->mountAction('refund');
$run($twice,'refund');$before=$credit();
$dialog->callMountedAction();
$staleWarning();
same([[],'rejected',$before],[$dialog->get('mountedActions'),$twice->fresh()->state,$credit()],'An old dialog closes without a second refund');
commerceReject(fn()=>$run($stale,'release',$key));
$foreign=$held('staff-foreign-placeholder.com');$key=$ticket($stale->fresh(),'refund');
commerceReject(fn()=>$service->run($staff,$foreign->domain_id,$foreign->id,'refund',$key,'Cross domain review refused'));
$key=$ticket($foreign,'refund');$clock->instant=$clock->now()->modify('+901 seconds');commerceReject(fn()=>$run($foreign,'refund',$key));
$key=$ticket($foreign,'refund');$staff->role->update(['permissions'=>[Staff::VIEW]]);commerceReject(fn()=>$run($foreign,'refund',$key));$staff->role->update(['permissions'=>$all]);
// A release ticket issued before its permission was removed is refused, and the hold stays.
$key=$ticket($foreign,'release');$staff->role->update(['permissions'=>array_values(array_diff($all,[StaffOperationReview::permission('release')]))]);
commerceReject(fn()=>$run($foreign,'release',$key));$staff->role->update(['permissions'=>$all]);same('held',$foreign->fresh()->state,'A revoked release changes nothing');
// Every UI entry point preserves sent/null/unknown financial evidence, reservation and customer credit.
// One sent request walks through each state; every state reads the same retained evidence.
[$sent]=$prepare(placeholderComFixtureName('staff-sent-placeholder.com'),'null');
// Resume sync sits on the domain page; a sent registration with stopped scheduled work offers it.
$d=$sent->domain->fresh();$work=['domain_id'=>$d->id,'generation'=>$d->authority_generation,'phase'=>Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::phase($d)];
DB::table('domains_observation_work')->updateOrInsert($work,['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint,'due_at'=>0,'safe_code'=>'read_unavailable','tries'=>5]);
$hiddenWithout(Livewire::actingAs($staff)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$sent->domain_id]),'resume_observation',$sent);
// The held row is a real sent transfer the old registrar must approve.
$account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$tlds[0]->server_id)->sole();$processing=$account->processing_enabled;
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);$binding=AccountBindings::binding($account->fresh());
HistoryAcceptances::save(new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance($binding,'America/Los_Angeles',0,86400,'enom_transfer_v1'));
try{$needsAction=needsActionTransfer($engine,$writer,$claims,$clock,$binding,$new(placeholderComFixtureName('staff-needs-action-placeholder.com'),action:'transfer'));}
finally{DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>$processing]);}
foreach(['uncertain','pending','held','rejected'] as $stateName){
    if($stateName==='held'){$target=$needsAction;}else{$sent->update(['state'=>$stateName,'safe_code'=>'transfer_provider_rejected']);$target=$sent;}
    $before=[$target->fresh()->acquisitionAttempt()?->attempt(),MoneyFacts::evidence($target->fresh()),$target->domain->fresh()->reservation_name,$credit()];
    $view=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$target->id]);
    foreach(['hold','release','refund','credit','disposition','replacement'] as $action){$view->assertActionHidden($action);commerceReject(fn()=>$run($target->fresh(),$action));}
    same($before,[$target->fresh()->acquisitionAttempt()?->attempt(),MoneyFacts::evidence($target->fresh()),$target->domain->fresh()->reservation_name,$credit()],'No UI action releases, credits or erases unknown/sent evidence: '.$stateName);
}
// Read actions leave ten audit entries available for financial/disposition recovery.
$headroom=$held('staff-audit-headroom-placeholder.com');$history=array_fill(0,90,['key'=>'synthetic-prior']);$headroom->update(['policy'=>[...$headroom->policy,'staff_actions'=>$history]]);
commerceReject(fn()=>$run($headroom->fresh(),'recheck'));$run($headroom->fresh(),'release');same(91,count($headroom->fresh()->policy['staff_actions']),'Read cap preserves local recovery headroom');
// A saved gateway return offers no staff retry, even with a valid review.
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');MoneyReceiptGateway::$lost=false;MoneyReceiptGateway::$outcome='pending';
$gateway=App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic receipt','type'=>'gateway','enabled'=>true]);
$returning=$held('staff-gateway-return-placeholder.com');
DB::table('invoice_transactions')->where('invoice_id',$returning->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'receipt_staff_synthetic']);
$run($returning,'refund');$key=$ticket($returning->fresh(),'credit');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$returning->id])->assertActionHidden('credit');
commerceReject(fn()=>$run($returning->fresh(),'credit',$key));
same(1,MoneyReceiptGateway::$sends,'Refused staff retry does not reserve a second return');
same(1,count($returning->fresh()->policy['staff_actions']),'Only the original refund decision is audited');
// Secondary refund feedback reads must not replace the original safe failure notification with an exception.
$feedback=$held('staff-refund-feedback-placeholder.com');
$storedFunding=MoneyFacts::stored($feedback);$primaryFailures=0;$secondaryReads=0;$readFailure=false;
DB::connection()->beforeExecuting(static function($query)use(&$readFailure,&$secondaryReads):void {
    if($readFailure&&str_contains($query,'from "domains_operations"')){++$secondaryReads;throw new RuntimeException('Synthetic secondary read failure');}
});
foreach(['read','decrypt'] as $failure){
    $actions=\Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::make($feedback,'synthetic-feedback-stamp');
    $refundAction=collect($actions)->first(fn($action)=>$action->getName()==='refund');
    expect($refundAction!==null,'The refund callback is present');
    app()->bind(StaffOperations::class,static function()use($failure,&$primaryFailures,&$readFailure,$feedback):never {
        ++$primaryFailures;
        if($failure==='read'){$readFailure=true;}else{DB::table('domains_operations')->where('id',$feedback->id)->update(['state'=>'rejected']);MoneyFacts::forge($feedback,'unreadable');}
        throw new RuntimeException('Synthetic primary refund failure');
    });
    fixtureNotifications();
    try{($refundAction->getActionFunction())(['review_key'=>'synthetic-feedback-key','reason'=>'Review failed refund feedback']);}
    finally{$readFailure=false;app()->instance(StaffOperations::class,$service);}
    Notification::assertNotified(Notification::make()->danger()->persistent()->title(\Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::FAILED)->body('Reload the page and try again. Ref producer_failed.'));
    DB::table('domains_operations')->where('id',$feedback->id)->update(['state'=>'held']);MoneyFacts::restore($feedback,$storedFunding);
}
same(2,$primaryFailures,'Both controls reach the original failure handler');
same(1,$secondaryReads,'The read control reaches the secondary request lookup');
// A real staff hold and release. The hold's alert stays open while the request is held. After the release the queued
// request reads as moving, and the next inspection closes the alert. An alert raised after the release names the request again.
$paused=$new(placeholderComFixtureName('staff-hold-release-placeholder.com'));$stages=[];
$inspect=static function($op)use($clock):void{$d=$op->domain->fresh();$now=$clock->now()->getTimestamp();ObligationAlerts::finish($d,ObligationAlerts::retained(['domain'=>$d,'operations'=>$d->operations()->get()],$now),$now);};
$stage=static fn(string $at,$op)=>[$at,$op->fresh()->state,DB::table('domains_obligation_alerts')->where('domain_id',$op->domain_id)->where('code','operation_review')
    ->where('operation_id',$op->id)->whereNull('resolved_at')->exists(),DomainDecisions::status($op->domain->fresh())['step']];
$run($paused,'hold');ObligationAlerts::record($paused->domain->fresh(),'operation_review',$clock->now()->getTimestamp(),(int)$paused->id);$inspect($paused);$stages[]=$stage('held',$paused);
$clock->instant=$clock->now()->modify('+60 seconds');$run($paused->fresh(),'release');$stages[]=$stage('released',$paused);
Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$paused->domain_id])->assertSee('Pending registration')->assertDontSee('Registrar request needs a check');
$inspect($paused);$stages[]=$stage('inspected',$paused);
ObligationAlerts::record($paused->domain->fresh(),'operation_review',$clock->now()->getTimestamp()+60,(int)$paused->id);$stages[]=$stage('raised again',$paused);
$named='Registrar request needs a check. Check request #'.$paused->id.'.';$moving='Registration in progress.';
same([['held','held',true,$holdText.'. Check request #'.$paused->id.'.'],['released','queued',true,$moving],['inspected','queued',false,$moving],['raised again','queued',true,$named]],
    $stages,'A staff hold keeps its alert; the release lets the request move and the next inspection closes the alert, until it is raised again');
// Held while open, a request names its check once: on the status line, not again on the Registrar row.
$run($paused->fresh(),'hold');same(false,str_contains((string)DomainDecisions::for($paused->domain->fresh())['Registrar']['sub'],'needs a check'),'Held request is named once, not again on the Registrar row');
// A registration that settles with a below-cost charge keeps its alert. A request that succeeds clean closes its own alert:
// management-correction-deferral-test.php.
[$settling]=$prepare(placeholderComFixtureName('staff-settle-below-placeholder.com'));
ObligationAlerts::record($settling->domain->fresh(),'operation_review',$clock->now()->getTimestamp(),(int)$settling->id);$settling=$reconcile->run($settling->id);
same(['succeeded','below_cost',true],[$settling->state,$settling->policy['reconciliation']['reason'],DB::table('domains_obligation_alerts')->where('domain_id',$settling->domain_id)
    ->where('code','operation_review')->where('operation_id',$settling->id)->whereNull('resolved_at')->exists()],'Success with a charge difference keeps the alert');
// Reissue renewal invoice shows only on a failed renewal. The renewal moves the shared clock, so it runs last.
[$renewal]=$makeRenewal(placeholderComFixtureName('staff-replacement-placeholder.com'),false);$renewal->update(['state'=>'rejected','safe_code'=>'refund_approved']);
$hiddenWithout(Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$renewal->id]),'replacement',$renewal);
echo "Native financial review and refusal boundaries passed.\n";
$nativeSuccessful=true;
