<?php
// A paid NameSilo order held at its contact step before purchase. A saved profile can be checked again.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionLane,AcquisitionResult,OperationWriter,ProfileAttempt,SealTerms,StepKey,Transition,WireOutcome};
require __DIR__.'/Support/namesilo-registration-fixture.php';
require_once __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
require_once __DIR__.'/Support/fixture-checkpoint.php';
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\{ListOperations,ViewOperation};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{NavigationCount,OperationActions,RequestFacts,RequestRows,StaffReviewHistory};
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Money,SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Services\{BalanceRetries,ContactProfileHold,ContactStepRetries,ReadDeferred,DomainOperations,OperationClaims,ProfileContactOperations,Refunds,RegistrationProfiles,WriteAcceptance,WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperations,StaffOperationWrites};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistrationPreflight;
staffPanel();
app()->instance(Clock::class,$clock);app()->instance(Refunds::class,new Refunds($clock));
$all=[Staff::VIEW,'admin.domains.manage','admin.domains.fund','admin.invoices.update'];
foreach(array_keys(StaffOperationReview::ACTIONS) as $action){$all[]=StaffOperationReview::permission($action);}
$staff=staffUser($all);Auth::login($staff);$service=new StaffOperations($clock);
$ticket=fn(Operation $op,string $action)=>StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,$action,StaffOperationReview::stamp($op->fresh(),$op->domain->fresh()),$clock);
$run=fn(Operation $op,string $action,?string $key=null)=>$service->run($staff,$op->domain_id,$op->id,$action,$key??$ticket($op,$action),'Customer order reviewed by staff');
// Each refusal must be the expected one, so a type error or an unrelated failure cannot pass for it.
$refused=static function(callable $work,string $label,string $message,bool $prefix=false):void {
    try{$work();}catch(DomainException $e){if($prefix?str_starts_with($e->getMessage(),$message):$e->getMessage()===$message){return;}throw new LogicException($label.' (unexpected refusal: '.$e->getMessage().')',0,$e);}
    throw new LogicException($label);
};
$changed='This request changed. Reload the page and try again.';$original='This hold requires its original recovery or evidence path.';

// The order's own contact grant, as the installed runtime gives it: a local cap refusal stops before any send.
$grants=new OfflineProfileReservation($binding);
$sent=(object)['contactAdd'=>0,'registerDomain'=>0,'unlisted'=>false,'lost'=>false,'kill'=>false,'reads'=>[],'made'=>false,'lists'=>0,'malformed'=>false];
$wire=static function($origin,$command,$parameters,$timeout)use($exchange,$sent,$grants):string {
    if($command==='contactAdd'){$grants->consumed=true;$sent->contactAdd++;if($sent->kill){Fiber::suspend();}
        // made: NameSilo created the contact and only its reply was lost.
        if($sent->lost){if($sent->made){$exchange($origin,$command,$parameters,$timeout);}throw new RuntimeException('Synthetic lost contact response');}}
    if($command==='registerDomain'){$sent->registerDomain++;}
    if($command==='contactList'&&$parameters===[]){$sent->lists++;
        if($sent->malformed!==false){return '{"request":{"operation":"contactList"},"reply":{"code":300,"contact":'.$sent->malformed.'}}';}
        $list=json_decode($exchange($origin,$command,$parameters,$timeout),true);
        if($sent->made){$list['reply']['contact'][]=json_decode($exchange($origin,$command,['contact_id'=>'made'],$timeout),true)['reply']['contact'];}
        return json_encode($list);
    }
    if($command==='contactList'&&$parameters!==[]&&$sent->unlisted){
        $sent->reads[]=$parameters;
        return '{"request":{"operation":"contactList"},"reply":{"code":300,"contact":[]}}';
    }
    return $exchange($origin,$command,$parameters,$timeout);
};
$compose=static function()use($binding,$claims,$clock,$grants,$wire,$freshBindings,&$engine):DomainOperations {
    $features=new WriteFeatures(registration:true);
    $profiles=new RegistrationProfiles($binding,new ProfileContactOperations($binding,$claims,$clock,$grants,$wire));
    $acceptance=new WriteAcceptance($binding,true,true,25,$profiles,catalogue:$GLOBALS['caps']??null);
    $protocol=new NameSilo\Registration($binding,$profiles,$wire);
    $bridge=new \Paymenter\Extensions\Servers\Domains\Services\RegistrationBridge($binding,$features,$acceptance,static function()use(&$engine){return $engine;},$protocol);
    $engine=new DomainOperations($claims,new RegistrationPreflight($freshBindings,$features,$acceptance,$profiles),$bridge,$clock);
    Cache::forget('domains-write-slot:'.$binding->fingerprint);return $engine;
};
$execute=static function(Operation $op)use($compose,$registration):Operation {
    $registration->query=OperationClaims::query($op,$op->domain);return $compose()->execute($op->id);
};
// One paid order held at its contact step, like request #290: purchase never sealed, contact row still waiting.
$heldOrder=static function(string $name)use($nsNew,$grants,$execute,$sent,$clock,$staff):Operation {
    $op=$nsNew(placeholderComFixtureName($name));
    $op->update(['payload'=>$op->payload+['nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);
    $grants->cap=true;$before=[$sent->contactAdd,$sent->registerDomain];
    $held=$execute($op);$grants->cap=false;
    same(['held','contact_profile_proof_required'],[$held->state,$held->safe_code],'The order holds at its contact step');
    same(['absent','definitely_unsent'],[($held->acquisitionAttempt()?->attempt() ?? [])['seal'],($held->acquisitionAttempt()?->attempt() ?? [])['send_state']],'The purchase was never sealed');
    same('ready',ProfileAttempt::load($op->id)->state(),'The contact step never sent');
    same($before,[$sent->contactAdd,$sent->registerDomain],'Nothing went to NameSilo');
    $clock->instant=$clock->now()->modify('+60 seconds');
    Auth::login($staff); // Checkout signs the customer in.
    return $held->fresh();
};
// Rows that differ only in a decision input read the request's own action objects; one page case keeps each effect.
// Like a page test, the reader acts as the named staff member: checkout fixtures sign the customer in.
$actions=static function(Operation $op,App\Models\User $as):array{Auth::setUser($as);$op=$op->fresh();return collect(OperationActions::make($op,StaffOperationReview::stamp($op,$op->domain)))->keyBy(fn($a)=>$a->getName())->all();};
$serviceStatus=fn(Operation $op)=>App\Models\Service::findOrFail($op->service_id)->status;
$gateway=App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic receipt','type'=>'gateway','enabled'=>true]);
$viaGateway=static function(Operation $op,string $receipt)use($gateway):void {
    DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>$receipt]);
};

// Release sends the order once.
$op=$heldOrder('held-contact-release-placeholder.com');
expect(HeldRelease::offered($op,$clock->now()),'Release is offered for an unsent contact step hold');
expect(OperationActions::relevant('refund',$op),'Cancel and refund is offered for an unsent contact step hold');
$account=Account::where('server_id',$op->server_id)->sole();
$costStaff=staffUser([...$all,Staff::COSTS]);Auth::login($costStaff);
$costFacts=RequestFacts::for($op);
same('Not charged yet',$costFacts['cost'],'A proved unsent contact hold has no missing registrar charge');

// A release cannot enable the contact-creation deployment capability; both page and locked writer must refuse it.
$managementConfig=config('domains.namesilo_test.management',true);config(['domains.namesilo_test.management'=>false]);
$blocked='Contact creation is off on this site; the site administrator must enable NameSilo contact creation before this order can retry.';
foreach(['contact_profile_proof_required','write_rate_limited','processing'] as $reason){
    DB::table('domains_operations')->where('id',$op->id)->update(['safe_code'=>$reason]);$op->refresh();
    $before=[$nativeMoney(),$op->getRawOriginal(),$sent->contactAdd,$sent->registerDomain];
    expect(!HeldRelease::offered($op,$clock->now()),'Contact creation off prevents release for '.$reason);
    if($reason===ContactProfileHold::CODE){Livewire::actingAs($costStaff)->test(ViewOperation::class,['record'=>$op->id])->assertActionHidden('release');}
    else{same(false,$actions($op,$costStaff)['release']->isVisible(),'The page hides Release with contact creation off for '.$reason);}
    Auth::login($staff);$refused(fn()=>$run($op,'release'),'The writer refuses disabled contact creation',$blocked);
    $retryClock=clone $clock;$retryClock->instant=$clock->now()->modify('+1 day');
    expect(!ContactStepRetries::readmit($op->id,$retryClock),'Automatic contact release also waits for contact creation');
    same($before,[$nativeMoney(),$op->fresh()->getRawOriginal(),$sent->contactAdd,$sent->registerDomain],'Blocked contact retry changes no money, history or sends');
}
DB::table('domains_operations')->where('id',$op->id)->update(['safe_code'=>'contact_profile_proof_required']);$op->refresh();
config(['domains.namesilo_test.management'=>$managementConfig]);

// Prior holdings may keep held orders, but their controls do not belong on the current domain.
$heldRow=new ReflectionMethod(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,'heldOrderRow');
// The controls the domain page's held order row shows: name and whether staff can press it.
$heldControls=fn($d):?array=>($row=$heldRow->invoke(null,$d))===null?null:array_map(fn($x)=>[$x->getName(),$x->isDisabled()],(fn()=>$this->shownControls())->call($row));
foreach(['authority_generation'=>$op->authority_generation+1,'account_fingerprint'=>str_repeat('e',64)] as $field=>$other){
    $domainRow=$op->domain->fresh();$originalValue=$domainRow->$field;
    DB::table('domains_domains')->where('id',$domainRow->id)->update([$field=>$other]);
    same(null,$heldRow->invoke(null,$domainRow->fresh()),'An order from a different holding offers no current held-order controls');
    DB::table('domains_domains')->where('id',$domainRow->id)->update([$field=>$originalValue]);
}

// A confirmation keeps the state staff opened, even when another worker changes the same held order.
$stale=$op;
$releaseAction=Filament\Actions\Testing\TestAction::make('release')->schemaComponent(true,'content');
$stalePage=Livewire::actingAs($costStaff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$stale->domain_id])
    ->mountAction($releaseAction);
DB::table('domains_operations')->where('id',$stale->id)->update(['safe_code'=>'processing']);
$before=[$nativeMoney(),$stale->fresh()->getRawOriginal(),$sent->contactAdd,$sent->registerDomain];
$stalePage->callMountedAction();
same($before,[$nativeMoney(),$stale->fresh()->getRawOriginal(),$sent->contactAdd,$sent->registerDomain],'A changed held order cannot be released from its earlier confirmation');
DB::table('domains_operations')->where('id',$op->id)->update(['safe_code'=>'contact_profile_proof_required']);$op->refresh();
$clock->instant=$clock->now()->modify('+60 seconds');Auth::login($costStaff);

// Distinct hold causes must lead to a useful repair, with no blind retry for permanent or unknown failures.
foreach([
    'configuration_unavailable'=>'registrars',
    'registrar_price_missing'=>'registrars',
    'provider_membership_unconfirmed'=>'registrars',
    'renewal_invoice_unpaid'=>'invoice',
    'automatic_spend_paused'=>'domain',
    'registry_details_unsupported'=>null,
    'future_hold'=>'domain',
] as $code=>$destination){
    $row=clone $op;$row->safe_code=$code;
    $notice=RequestFacts::notice($row);
    if($code==='registrar_price_missing'){
        same(null, $notice['next_try'] ?? null, 'Changing a display reason cannot schedule a price check');
    }
    same($destination,$notice['link'],'The page leads to the repair for '.$code);
    if($code==='registry_details_unsupported'){
        same(null,\Paymenter\Extensions\Servers\Domains\Admin\Support\RequestHoldReasons::releaseBlocked($row),'Safe registry holds defer to the writer no-send proof');
    }
}

// Orders off is the only wait for an unsent contact hold: the pages lead to the Orders switch, Release waits for Orders
// while Cancel and refund stays, and the gate preserves the contact retry already scheduled.
$paused=$heldOrder('held-contact-paused-release-placeholder.com');
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
$before=[$nativeMoney(),$sent->contactAdd,$sent->registerDomain,$paused->acquisitionAttempt()?->attempt()];
$pausedActions=$actions($paused,$costStaff);
same([true,true,true,false],[$pausedActions['release']->isVisible(),$pausedActions['release']->isDisabled(),$pausedActions['refund']->isVisible(),$pausedActions['refund']->isDisabled()],'The request page waits Release for Orders and keeps Cancel and refund');
Auth::login($costStaff);same([['release',true],['refund',false]],$heldControls($paused->domain->fresh()),'The domain page waits Release for Orders and keeps Cancel and refund on the held order row');
$panel=Filament\Facades\Filament::getCurrentPanel();$panel->pages([Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class]);
Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($panel->getPath())->group(fn()=>Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::registerRoutes($panel));
app('router')->getRoutes()->refreshNameLookups();
same('registrars',RequestFacts::notice($paused)['link'],'The request page leads to the Orders switch');
same(Paymenter\Extensions\Servers\Domains\Admin\Support\RegistrarFacts::accountUrl((int)$paused->server_id,'orders'),
    Paymenter\Extensions\Servers\Domains\Admin\Support\DomainNotices::notice($paused->domain->fresh())['action']['url']??null,'The domain notice opens the registrar Orders switch');
expect(RequestFacts::reason($paused)!==Paymenter\Extensions\Servers\Domains\Admin\Support\Labels::operationReason($paused),'The saved contact cause is not shown while Orders are off');
expect(!ContactStepRetries::readmit($paused->id,$clock),'The tick does not release while Orders are off');
$savedRetry = AcquisitionResult::continuation($paused->fresh());
same(['held',ContactProfileHold::CODE,0],[$paused->fresh()->state,$paused->fresh()->safe_code,ContactStepRetries::tries($paused->fresh())],'Orders leaves the original contact hold and spends no try');
Auth::login($costStaff);
same('Not charged yet',RequestFacts::for($paused->fresh())['cost'],'An unsent contact order held for Orders off has no missing registrar charge');
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
expect(!ContactStepRetries::readmit($paused->id,$clock),'Orders on leaves the retained contact due time in force');
same($savedRetry->dueAt, AcquisitionResult::continuation($paused->fresh())->dueAt, 'Turning Orders off and on preserves the due time');
$clock->instant = $clock->now()->setTimestamp($savedRetry->dueAt);
expect(ContactStepRetries::readmit($paused->id,$clock),'It goes back by itself once the saved contact retry is due');
same(['queued',null],[$paused->fresh()->state,$paused->fresh()->safe_code],'Orders on puts the order back in the queue');
same($before,[$nativeMoney(),$sent->contactAdd,$sent->registerDomain,$paused->fresh()->acquisitionAttempt()?->attempt()],'Nothing was sent and money and unsent proof are kept');
same('Not charged yet',RequestFacts::for($paused->fresh())['cost'],'The unsent order back in the queue has no missing registrar charge');
// Held again at its contact step: the domain history shows each hold the request History shows, in order.
$grants->cap=true;$execute($paused->fresh());$grants->cap=false;
same(['held','contact_profile_proof_required'],[$paused->fresh()->state,$paused->fresh()->safe_code],'The retried order holds again at its contact step');
$requestRows=array_values(array_filter(Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::entries($paused->domain->fresh()),fn($r)=>is_array($r)&&($r['__request']??null)===$paused->id));
// The first hold's time comes from the app clock, not this fixture's clock, so only the entries and actors are compared here.
$entries=array_map(fn($r)=>[preg_replace('/-\d+(-\d+)?$/','',(string)$r['__key']),$r['by']],$requestRows);sort($entries);
same([['engine_hold','System'],['first-hold','System'],['release','System']],$entries,'Domain history has both system holds and the automatic release by the system: '.json_encode($entries));
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
Auth::login($costStaff);
[$heading,$submit,$words]=OperationActions::releaseConfirmation($op,$account,null,false);
same(['Send to NameSilo now?','Release and send'],[$heading,$submit],'Release asks before it sends');
expect(str_contains($words,'NameSilo charges about '.\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::exact($op->cost['estimated']).' from the registrar balance.'),'Release says what NameSilo charges');
$release=static fn()=>collect(OperationActions::make($op->fresh(),'held-contact-confirm'))->first(fn($a)=>$a->getName()==='release');
$action=$release();
same([$heading,$submit,$words],[(string)$action->getModalHeading(),(string)$action->getModalSubmitActionLabel(),(string)$action->getModalDescription()],'The real release modal shows the estimate to staff with Costs');
Auth::login($staff);
$action=$release();$restricted=(string)$action->getModalDescription();
same(['Send to NameSilo now?','Release and send'],[(string)$action->getModalHeading(),(string)$action->getModalSubmitActionLabel()],'Staff without Costs retain the send action');
expect($action->isVisible(),'Staff without Costs retain release authority');
expect(!str_contains($restricted,'charges about')&&!str_contains($restricted,'from the registrar balance.'),'The real modal hides the wholesale estimate without Costs');
expect(str_contains($restricted,'Once sent, it can\'t be taken back.'),'The send warning remains without Costs');
Auth::login($staff);
$key=$ticket($op,'release');$run($op,'release',$key);
same(['queued',null],[$op->fresh()->state,$op->fresh()->safe_code],'Release clears the hold');
same($op->acquisitionAttempt()?->attempt(),$op->fresh()->acquisitionAttempt()?->attempt(),'Release keeps the unsent claim');
$history=$op->fresh()->policy['staff_actions'];$audit=end($history);
same(['release','contact_profile_proof_required','queued'],[$audit['action'],$audit['before']['reason'],$audit['after']['state']],'Release writes one audit row');
$refused(fn()=>$run($op->fresh(),'release',$key),'A double click on Release is refused',$changed);
same(1,count($op->fresh()->policy['staff_actions']),'A double click writes no second audit row');
$done=$execute($op->fresh());
expect(in_array($done->state,['pending','uncertain'],true),'The released order is sent');
same([1,1],[$sent->contactAdd,$sent->registerDomain],'Release sends the contact and the purchase once');
$clock->instant=$clock->now()->modify('+60 seconds');$execute($op->fresh());
same([1,1],[$sent->contactAdd,$sent->registerDomain],'Running the worker again sends nothing more');
expect(!HeldRelease::offered($op->fresh(),$clock->now())&&!OperationActions::relevant('refund',$op->fresh()),'Both actions are gone once the order was sent');
$refused(fn()=>$run($op->fresh(),'refund'),'Cancel and refund is refused after a send','Only held unpaid-to-provider requests may be closed.');
same(null,MoneyFacts::authorization($op->fresh()),'No refund after a send');
echo "Release sends a held contact step order once.\n";

// Cancel and refund cancels the order and its service, then refunds once through the gateway.
$op=$heldOrder('held-contact-refund-placeholder.com');
$restoreHeld=nativeFixtureCheckpoint();
$heldAt=$clock->instant;
$nativeNow=Carbon\Carbon::now()->toImmutable();
$heldReturns=MoneyReceiptGateway::$returns;
$resetHeld=static function () use ($restoreHeld,$heldAt,$nativeNow,$heldReturns,$clock,$staff,$op): Operation {
    $restoreHeld();
    $clock->instant=$heldAt;
    Carbon\Carbon::setTestNow($nativeNow);
    Carbon\CarbonImmutable::setTestNow($nativeNow);
    MoneyReceiptGateway::$returns=$heldReturns;
    Auth::login($staff);
    return $op->fresh();
};
$viaGateway($op,'receipt_held_contact_refund');
MoneyReceiptGateway::$lost=false;MoneyReceiptGateway::$outcome='refunded';$sends=MoneyReceiptGateway::$sends;
$words=OperationActions::refundWords($op);
expect(str_contains($words,'Nothing went to NameSilo.'),'The confirm says nothing reached the registrar');
$promised=Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::closingRefund($op);
expect($promised>0&&str_contains($words,Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge($promised)),'The confirm names the refund amount');
$seenAtRefund=null;
MoneyReceiptGateway::$onAllocated=static function()use($op,&$seenAtRefund,$serviceStatus):void {
    $seenAtRefund=[$op->fresh()->state,$serviceStatus($op),$op->domain->fresh()->status];
};
$key=$ticket($op,'refund');$run($op,'refund',$key);
same(['rejected',App\Models\Service::STATUS_CANCELLED,'registration_rejected'],$seenAtRefund,'The order and its service were cancelled before the refund was sent');
same(['rejected','refund_approved','original_payment'],[$op->fresh()->state,$op->fresh()->safe_code,MoneyFacts::returnOf($op->fresh())['to']],'Refund goes to the original payment');
same($promised,MoneyFacts::returnOf($op->fresh())['minor'],'The refund posts the amount the confirm named');
same($sends+1,MoneyReceiptGateway::$sends,'One refund');
$history=$op->fresh()->policy['staff_actions'];
same(['refund','contact_profile_proof_required','rejected'],[end($history)['action'],end($history)['before']['reason'],end($history)['after']['state']],'Cancel and refund writes one audit row');
$refused(fn()=>$run($op->fresh(),'refund',$key),'A double click on Cancel and refund is refused',$changed);
$refused(fn()=>$run($op->fresh(),'refund'),'A second Cancel and refund is refused','Invalid retained refund disposition.');
$refused(fn()=>$run($op->fresh(),'release'),'Release is refused after Cancel and refund',$original);
same($sends+1,MoneyReceiptGateway::$sends,'Retries never refund twice');
same(1,count($op->fresh()->policy['staff_actions']),'Refused clicks write no audit row');
same([1,1],[$sent->contactAdd,$sent->registerDomain],'Cancel and refund sends nothing to NameSilo');
echo "Cancel and refund cancels first, then refunds once.\n";

// A failed refund leaves the service cancelled and the refund retryable, with honest words.
$op=$resetHeld();$viaGateway($op,'');$sends=MoneyReceiptGateway::$sends;
$page=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertActionVisible('refund')->assertActionVisible('release');
$page->callAction('refund',['reason'=>'Customer asked for a refund'])->assertHasNoActionErrors()
    ->assertNotified('Cancelled, refund not finished');
same(['rejected','refund_approved'],[$op->fresh()->state,$op->fresh()->safe_code],'The cancel is kept');
same(App\Models\Service::STATUS_CANCELLED,$serviceStatus($op),'The service stays cancelled when the refund fails');
same(null,MoneyFacts::returnOf($op->fresh()),'No refund was recorded');same($sends,MoneyReceiptGateway::$sends,'No refund was sent');
same('staff_review',MoneyFacts::authorization($op->fresh()),'The paid held-order cancellation records its close authority');
$order=\Paymenter\Extensions\Servers\Domains\Services\OwnedDomains::order($op->domain->fresh(),$op->fresh(),App\Models\Invoice::findOrFail($op->invoice_id));
same(true,$order['refund_pending']??false,'Only the marked held-order refund projects the pending customer step');
$viaGateway($op,'receipt_held_contact_retry');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertActionHidden('refund')->assertActionHidden('release')
    ->assertActionVisible('credit')->callAction('credit',['reason'=>'Payment receipt fixed'])->assertHasNoActionErrors()->assertNotified('Refund checked');
same(['original_payment',$sends+1],[MoneyFacts::returnOf($op->fresh())['to'],MoneyReceiptGateway::$sends],'Retry refund sends one refund');
$order=\Paymenter\Extensions\Servers\Domains\Services\OwnedDomains::order($op->domain->fresh(),$op->fresh(),App\Models\Invoice::findOrFail($op->invoice_id));
expect(!isset($order['refund_pending']),'A recorded return uses its existing customer presentation instead of the early-cancel step');
$retained=MoneyFacts::evidence($op->fresh());$auditBefore=$op->fresh()->policy['staff_actions'];$retryKey=$ticket($op->fresh(),'credit');
$refused(fn()=>$run($op->fresh(),'credit',$retryKey),'A settled refund cannot be retried','This payment has already been returned.',true);
same($retained,MoneyFacts::evidence($op->fresh()),'A retained-plan recheck preserves the confirmed refund evidence and the original refund authority');
same(['rejected','refund_approved',App\Models\Service::STATUS_CANCELLED],[$op->fresh()->state,$op->fresh()->safe_code,$serviceStatus($op)],'Rechecking a finished return keeps the order and service cancelled');
$auditAfter=$op->fresh()->policy['staff_actions'];
same($auditBefore,$auditAfter,'A refused settled-refund retry preserves staff history');
$refused(fn()=>$run($op->fresh(),'credit',$retryKey),'A repeated settled-refund retry is refused','This payment has already been returned.',true);
same($auditAfter,$op->fresh()->policy['staff_actions'],'The refused duplicate review writes no extra audit');
same($sends+1,MoneyReceiptGateway::$sends,'Never a second refund');
echo "A failed refund keeps the cancel and retries once.\n";

// A known ID that never appears in contactList leaves the purchase unsent and the payment under staff control.
$staffCount=static function():int {
    NavigationCount::forget('requests');
    return (int)OperationResource::getNavigationBadge();
};
$otherRequests=$staffCount();
$filtered=static function(string $key)use($staff){
    $list=Livewire::actingAs($staff)->test(ListOperations::class)->filterTable('status',[$key]);
    return $list->set('tableDeferredFilters',$list->get('tableFilters'))->call('applyTableFilters');
};
$op=$nsNew(placeholderComFixtureName('held-contact-sent-placeholder.com'));
$op->update(['payload'=>$op->payload+['nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);
$viaGateway($op,'receipt_held_contact_unlisted');
$sent->unlisted=true;$before=[$sent->contactAdd,$sent->registerDomain,MoneyReceiptGateway::$sends];
$held=$execute($op)->fresh();Auth::login($staff);
$profile=ProfileAttempt::load($op->id);
same(['held',ContactProfileHold::CODE,'created',true],[$held->state,$held->safe_code,$profile->state(),$profile->dispatched()],'Only contact creation reached NameSilo');
$restricted=staffUser([Staff::VIEW]);
$page=fn($actor)=>Livewire::actingAs($actor)->test(ViewOperation::class,['record'=>$op->id]);
$page($restricted)->assertActionHidden('release')->assertActionHidden('refund');
$page($staff)->assertActionVisible('release')->assertActionVisible('refund');
$filtered('in_progress')->assertCanSeeTableRecords([$held]);
$filtered('under_review')->assertCanNotSeeTableRecords([$held]);
same($otherRequests,$staffCount(),'Automatic contact checks leave the staff count unchanged');
foreach(ContactStepRetries::WAITS as $wait){
    same(State::Checking,RequestRows::state(RequestFacts::status($held),$held),'A scheduled contact check waits on the registrar');
    $notice=RequestFacts::notice($held);
    same($clock->now()->getTimestamp(),$notice['last_check']??null,'Staff see the last contact check');
    same($clock->now()->getTimestamp()+$wait,$notice['next_check']??null,'Staff see the next scheduled contact check');
    $clock->instant=$clock->now()->modify('+'.$wait.' seconds');
    expect(ContactStepRetries::readmit($op->id,$clock),'A due check queues the order');
    $held=$execute($op->fresh())->fresh();
}
same(null,(new Paymenter\Extensions\Servers\Domains\Services\RuntimeDispatch($clock))->route($held,false),'The scheduler stops after the last check');
same(null,MoneyFacts::authorization($held),'Automatic contact checks never authorize refunds');
same(State::UnderReview,RequestRows::state(RequestFacts::status($held),$held),'Staff decide once automatic checks stop');
$filtered('in_progress')->assertCanNotSeeTableRecords([$held]);
$filtered('under_review')->assertCanSeeTableRecords([$held]);
same($otherRequests+1,$staffCount(),'The stopped contact check adds one request to the staff count');
$page($staff)->assertActionVisible('release')->assertActionHasLabel('release','Check now')->assertActionVisible('refund')->callAction('release')->assertHasNoActionErrors();
same('queued',$op->fresh()->state,'Check now queues a fresh check');
$held=$execute($op->fresh())->fresh();
same(array_fill(0,2+count(ContactStepRetries::WAITS),['contact_id'=>$profile->providerId]),$sent->reads,'Every check reads the same contact');
$page($staff)->callAction('refund',['reason'=>'Customer cancelled the order'])->assertHasNoActionErrors();
same(['rejected','original_payment',$before[0]+1,$before[1],$before[2]+1],
    [$op->fresh()->state,MoneyFacts::returnOf($op->fresh())['to']??null,$sent->contactAdd,$sent->registerDomain,MoneyReceiptGateway::$sends],
    'Only staff cancellation returns the payment once, with one contact creation and no purchase');
$sent->unlisted=false;

// The saved contact step is bound to the original payload, so changed details cannot be released with it.
$op=$resetHeld();
$payload=$op->payload;$payload['contacts']['registrant']['first_name']='Changed';
\Paymenter\Extensions\Servers\Domains\Services\ContactSetup::recoveryWrite(fn()=>$op->update(['payload'=>$payload]));$op=$op->fresh();
$before=[$nativeMoney(),$sent->contactAdd,$sent->registerDomain,$op->acquisitionAttempt()?->attempt()];
expect(!HeldRelease::offered($op,$clock->now()),'Changed order details cannot release the saved contact step');
expect(OperationActions::relevant('refund',$op),'A changed unsent order can still be cancelled and refunded');
same('refund',RequestFacts::notice($op)['action']??null,'Cancellation is the primary recovery when the contact step cannot be retried');
same([false,true,ContactProfileHold::RETRY_BLOCKED],[$actions($op,$staff)['release']->isVisible(),$actions($op,$staff)['refund']->isVisible(),ContactProfileHold::releaseBlocked($op->fresh())],'The page offers only Cancel and refund and says why');
$refused(fn()=>$run($op,'release'),'The writer also refuses changed details','The contact step cannot be retried with these order details. Cancel and refund this order.');
same(['held','contact_profile_proof_required'],[$op->fresh()->state,$op->fresh()->safe_code],'Changed details stay held');
same($before,[$nativeMoney(),$sent->contactAdd,$sent->registerDomain,$op->fresh()->acquisitionAttempt()?->attempt()],'Refused release changes no money or send evidence');
echo "Changed details cannot release a saved contact step.\n";

// A completed unsent contact step cannot run again, even though its saved order details still match.
$op=$resetHeld();
DB::transaction(static function()use($op,$clock):void {
    $row=Operation::whereKey($op->id)->lockForUpdate()->firstOrFail();$step=ProfileAttempt::load($op->id,true);$writer=new OperationWriter($clock);
    $token=$step->facts->claiming($clock->now())?$step->facts->token:$writer->claim($op->id,StepKey::profile(),$clock->now()->modify('+60 seconds'),
        ['payload_digest'=>$step->payloadDigest,'parent_claim'=>$step->parentClaim]);
    same(Transition::Applied,$writer->seal($token,new SealTerms((int)$row->transition_revision,$step->payloadDigest,new Money('0.00','USD'),
        'contact_profile',$clock->now()->modify('+30 seconds'))),'The contact step sealed');
    same(Transition::Applied,$writer->recordReply($token,WireOutcome::localRefusal('contact_grant_unconsumed')),'Its worker proved nothing was sent');
}); $op->refresh();
$profile=static fn()=>($s=ProfileAttempt::load($op->id))?[$s->state(),$s->facts->token->attemptId,$s->payloadDigest]:null;
same(['unsent',OperationClaims::payloadDigest($op)],[$profile()[0],$profile()[2]],'The ended contact step still matches the order details');
$before=[$nativeMoney(),$sent->contactAdd,$sent->registerDomain,$op->acquisitionAttempt()?->attempt(),$profile()];
same([false,true,ContactProfileHold::RETRY_ENDED],[$actions($op,$staff)['release']->isVisible(),$actions($op,$staff)['refund']->isVisible(),ContactProfileHold::releaseBlocked($op->fresh())],'The page names the ended step without blaming unchanged details');
try{$run($op,'release');throw new LogicException('An ended contact step cannot be released');}
catch(DomainException $error){same('This contact step has ended and cannot be retried. Cancel and refund this order.',$error->getMessage(),'The writer names the ended step without blaming unchanged details');}
same(['held','contact_profile_proof_required'],[$op->fresh()->state,$op->fresh()->safe_code],'The ended contact step stays held');
same($before,[$nativeMoney(),$sent->contactAdd,$sent->registerDomain,$op->fresh()->acquisitionAttempt()?->attempt(),$profile()],'An ended contact step changes no money or send evidence');
echo "An ended contact step does not blame unchanged order details.\n";

// A late contactAdd receipt or readback changes the order: a Check status opened before it is refused, with no audit.
$op=$resetHeld();
$token=DB::transaction(static function()use($op,$clock){
    $row=Operation::whereKey($op->id)->lockForUpdate()->firstOrFail();$step=ProfileAttempt::load($op->id,true);$writer=new OperationWriter($clock);
    $token=$step->facts->claiming($clock->now())?$step->facts->token:$writer->claim($op->id,StepKey::profile(),$clock->now()->modify('+60 seconds'),
        ['payload_digest'=>$step->payloadDigest,'parent_claim'=>$step->parentClaim]);
    same(Transition::Applied,$writer->seal($token,new SealTerms((int)$row->transition_revision,$step->payloadDigest,new Money('0.00','USD'),
        'contact_profile',$clock->now()->modify('+30 seconds'))),'The contact step sealed');
    return $token;
});
$clock->instant=$clock->now()->modify('+60 seconds');
$late=[fn($w)=>$w->recordReply($token,WireOutcome::reply(SendState::Sent,'created',['contact_id'=>'4815162342'])),fn($w)=>$w->recordProfileReadback($token)];
foreach($late as $i=>$write){
    $key=$ticket($op,'recheck');
    DB::transaction(static function()use($op,$clock,$write):void{Operation::whereKey($op->id)->lockForUpdate()->firstOrFail();same(Transition::Applied,$write(new OperationWriter($clock)),'The late contact evidence is kept');});
    $audit=$op->fresh()->policy['staff_actions']??[];
    $refused(fn()=>$run($op->fresh(),'recheck',$key),'A Check status opened before late contact evidence '.$i.' is refused',$changed);
    same($audit,$op->fresh()->policy['staff_actions']??[],'The refused check writes no audit');
}
same('verified',ProfileAttempt::load($op->id)->state(),'Both late writes were kept');
echo "Late contact evidence refuses a Check status opened before it.\n";
// A new paid order with saved nameservers, ready for its contact step.
$order=static function(string $name)use($nsNew):Operation {
    $op=$nsNew(placeholderComFixtureName($name));
    $op->update(['payload'=>$op->payload+['nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);return $op;
};

// Orders turned off while the contact step waited: the order holds for Orders and goes back by itself once they are on.
$op=$order('held-contact-orders-off-placeholder.com');$before=[$sent->contactAdd,$sent->registerDomain];
$grants->fail=static function()use($account):void {DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);throw new DomainException('TEST NameSilo feature off.');};
$paused=$execute($op);$grants->fail=null;$clock->instant=$clock->now()->modify('+60 seconds');Auth::login($staff);
same(['held','processing'],[$paused->state,$paused->safe_code],'Orders off at the contact step holds for Orders, not for the contact');
expect(OperationActions::relevant('refund',$paused->fresh()),'Cancel and refund stays available while Orders are off');
expect(!ContactStepRetries::readmit($paused->id,$clock),'The order waits while Orders are off');
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);$releasedAt=$clock->now();
expect(ContactStepRetries::readmit($paused->id,$clock),'The order goes back by itself once Orders are on');
same(['queued',null],[$paused->fresh()->state,$paused->fresh()->safe_code],'Orders on puts the order back in the queue');
$clock->instant=$clock->now()->modify('+30 seconds');$resent=$execute($paused->fresh());
same([$before[0]+1,$before[1]+1],[$sent->contactAdd,$sent->registerDomain],'The resumed order sends once');
// The retry keeps the first claim's start, so History and the Sent row take the time it was really sent.
$sentAt=Paymenter\Extensions\Servers\Domains\Admin\Support\StaffReviewHistory::time(new DateTimeImmutable(($resent->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']));
expect($sentAt!==Paymenter\Extensions\Servers\Domains\Admin\Support\StaffReviewHistory::time($resent->acquisitionStart()),'The retried send is later than the first claim');
$timeline=Paymenter\Extensions\Servers\Domains\Admin\Support\StaffReviewHistory::timeline($resent,Paymenter\Extensions\Servers\Domains\Admin\Support\StaffReviewHistory::rows($resent));
$sentRows=array_values(array_filter($timeline,fn($r)=>$r['event']===Paymenter\Extensions\Servers\Domains\Admin\Support\StaffReviewHistory::SENT));
same([$sentAt],array_column($sentRows,'time'),'History has one Sent to registrar entry at the retried send');
expect(new DateTimeImmutable(($resent->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at'])>$releasedAt,'The send comes after the release that queued it');
same($sentAt,Paymenter\Extensions\Servers\Domains\Admin\Support\StaffReviewHistory::time(Paymenter\Extensions\Servers\Domains\Admin\Support\StaffReviewHistory::sentAt($resent)),'The Sent to registrar row shows the retried send');
echo "Orders off at the contact step resumes when Orders are on.\n";

// Turning Orders on again does not extend a queued contact retry past its saved send window.
$op=$order('held-contact-orders-off-lapsed-placeholder.com');$before=[$sent->contactAdd,$sent->registerDomain];
$grants->fail=static function()use($account):void {DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);throw new DomainException('TEST NameSilo feature off.');};
$paused=$execute($op);$grants->fail=null;$clock->instant=$clock->now()->modify('+60 seconds');Auth::login($staff);
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
expect(ContactStepRetries::readmit($paused->id,$clock),'The order goes back to the queue once Orders are on');
$window=AcquisitionResult::window($paused->fresh());
expect($window!==null,'The retry has a saved window');
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
$clock->instant=$clock->now()->modify('+'.(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::EXECUTION_SECONDS+60).' seconds');
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
$held=$execute($paused->fresh());Auth::login($staff);
same(['held','write_rate_limited'],[$held->state,$held->safe_code],'The elapsed contact retry holds');
same($before,[$sent->contactAdd,$sent->registerDomain],'The elapsed retry sends nothing');
expect($window==AcquisitionResult::window($held->fresh()),'The worker preserves the elapsed window');
$run($held,'release');
$readmitted=AcquisitionResult::window($held->fresh());
expect($readmitted->authorityId!==$window->authorityId && $readmitted->start>$window->start && $readmitted->end>$window->end,'Staff Release saves a fresh window');
$clock->instant=$clock->now()->modify('+30 seconds');
$sentAfter=$execute($held->fresh());
same([$before[0]+1,$before[1]+1],[$sent->contactAdd,$sent->registerDomain],'The explicit release sends once');
same(0,ContactStepRetries::tries($sentAfter->fresh()),'Waiting for Orders spends no automatic try');
echo "A queued contact retry with an elapsed window needs a fresh admission.\n";

// NameSilo never answers the contact request (request #57, Dec 17). The purchase was never sent, so nothing was bought.
// The order retries the contact step once, a day later like a failed registrar read; staff keep Cancel and refund, never Release.
$unanswered=static function(string $name,bool $made)use($order,$viaGateway,$sent,$execute,$clock,$staff):Operation {
    $op=$order($name);$viaGateway($op,'receipt_'.str_replace('-','_',strtok($name,'.')));
    $sent->lost=true;$sent->made=$made;$held=$execute($op)->fresh();$sent->lost=false;$clock->instant=$clock->now()->modify('+60 seconds');Auth::login($staff);
    same(['held',ContactProfileHold::CODE,'uncertain','absent'],[$held->state,$held->safe_code,ProfileAttempt::load($op->id)->state(),
        ($held->acquisitionAttempt()?->attempt() ?? [])['seal']],'The contact step got no answer and the purchase was never sealed');
    same(AcquisitionLane::ContactWait,AcquisitionResult::continuation($held)?->lane,'One automatic retry is scheduled');
    return $held;
};
$retried=static function(Operation $held)use($clock,$execute,$staff,$fixturePorts):Operation {
    expect(!ContactStepRetries::readmit($held->id,$clock),'The retry waits a day');
    $clock->instant=$clock->now()->modify('+'.BalanceRetries::DAILY_WAIT.' seconds');
    // The daily catalogue refresh keeps provider facts and costs current, as on a running site.
    activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$fixturePorts);activeCommerceCostObservations($clock->now(),$clock->now()->modify('+30 days'),$fixturePorts);
    expect(ContactStepRetries::readmit($held->id,$clock),'The due retry queues the order');
    $done=$execute($held->fresh())->fresh();Auth::login($staff);return $done;
};
$before=[$sent->contactAdd,$sent->registerDomain,MoneyReceiptGateway::$sends,$sent->lists];
$held=$unanswered('held-contact-unanswered-placeholder.com',false);
$link=route('filament.admin.resources.registrar-requests.view',['record'=>$held->id]);
$bell=static fn()=>App\Models\Notification::where('user_id',$staff->id)->where('url',$link)->get(['id','read_at']);
same($clock->now()->getTimestamp()-60+BalanceRetries::DAILY_WAIT,RequestFacts::notice($held)['next_check']??null,'Staff see when the retry runs');
same(State::Checking,RequestRows::state(RequestFacts::status($held),$held),'The request waits on its retry');
same([false,true],[$actions($held,$staff)['release']->isVisible(),$actions($held,$staff)['refund']->isVisible()],'The request page offers Cancel and refund, not Release');
Auth::login($staff);same([['refund',false]],$heldControls($held->domain->fresh()),'The domain page offers Cancel and refund on the held order row');
$refused(fn()=>$run($held,'release'),'Staff cannot run the retry',ContactProfileHold::RETRY_UNANSWERED);
same(0,$bell()->count(),'No bell notice while the retry is scheduled');
same(ContactProfileHold::RETRY_UNANSWERED,RequestFacts::notice($held)['title']??null,'The wait notice gives the retry as its cause');
// NameSilo holds no contact with these details and the second contactAdd gets no answer either.
$sent->lost=true;$held=$retried($held);$sent->lost=false;
same(['held',ContactProfileHold::CODE,'uncertain',null],[$held->state,$held->safe_code,ProfileAttempt::load($held->id)->state(),
    AcquisitionResult::continuation($held)?->lane],'The retry got no answer either, and nothing more is scheduled');
same([$before[0]+2,$before[1],$before[3]+1],[$sent->contactAdd,$sent->registerDomain,$sent->lists],'The retry looked for the contact once, sent one more contact request and no purchase');
same(ContactProfileHold::RETRIED_UNANSWERED,ContactProfileHold::releaseBlocked($held),'Staff see that the retry happened');
same('refund',RequestFacts::notice($held)['action']??null,'Cancel and refund is the primary step');
Auth::setUser($costStaff);same('Not charged yet',RequestFacts::for($held->fresh())['cost']??null,'A held order that bought nothing shows no cost to read');Auth::setUser($staff);
$clock->instant=$clock->now()->modify('+2 days');
expect(!ContactStepRetries::readmit($held->id,$clock),'There is no second retry');
DB::transaction(static function()use($held,$clock):void {
    Operation::whereKey($held->id)->lockForUpdate()->firstOrFail();
    same(Transition::Stale,(new OperationWriter($clock))->retryProfile(ProfileAttempt::load($held->id,true)->facts->token,$clock->now()->modify('+60 seconds'),[]),
        'The saved retry refuses another');
});
same([false],$bell()->map(fn($n)=>$n->read_at!==null)->all(),'Staff get one unread bell notice once the retry is spent');$notice=$bell()->sole();
$run($held->fresh(),'refund');
same(['rejected','original_payment',$before[0]+2,$before[1],$before[2]+1],[$held->fresh()->state,MoneyFacts::returnOf($held->fresh())['to']??null,
    $sent->contactAdd,$sent->registerDomain,MoneyReceiptGateway::$sends],'Cancel and refund returns the payment once; two contact requests and no purchase');
expect($notice->fresh()->read_at!==null,'The bell notice clears once the order is cancelled');
same([ContactProfileHold::SENT_UNANSWERED],array_column(array_filter(StaffReviewHistory::rows($held->fresh()),fn($r)=>$r['event']==='Back on hold'),'sub'),
    'History says the contact details were sent with no reply, not that nothing was sent');
echo "An unanswered contact step retries once, then can be cancelled and refunded.\n";

// NameSilo made the contact but its reply was lost: the retry adopts it, sends no second contactAdd and buys once.
$before=[$sent->contactAdd,$sent->registerDomain,$sent->lists];
$done=$retried($unanswered('held-contact-adopted-placeholder.com',true));$sent->made=false;
same([$before[0]+1,$before[1]+1,$before[2]+1],[$sent->contactAdd,$sent->registerDomain,$sent->lists],'One contact request, one contact list read and one purchase');
same('verified',ProfileAttempt::load($done->id)->state(),'The adopted contact was read back like a created one');
expect($done->state!=='held','The registration went on');
echo "The retry adopts the contact NameSilo already made.\n";

// NameSilo holds no matching contact: the retry sends the contactAdd again and buys once.
$before=[$sent->contactAdd,$sent->registerDomain,$sent->lists];
$done=$retried($unanswered('held-contact-resent-placeholder.com',false));
same([$before[0]+2,$before[1]+1,$before[2]+1],[$sent->contactAdd,$sent->registerDomain,$sent->lists],'Two contact requests, one list read and one purchase');
expect($done->state!=='held','The registration went on');
echo "The retry resends the contact when none matches.\n";

// The contact list reply is malformed: the retry holds as a failed check and sends no second contactAdd.
foreach(['"unexpected"','null'] as $i=>$malformed){
    $before=[$sent->contactAdd,$sent->registerDomain,$sent->lists];$held=$unanswered("held-contact-malformed-$i-placeholder.com",false);
    $sent->malformed=$malformed;$held=$retried($held);$sent->malformed=false;
    same(['held','registrar_read_failed',['step'=>'contact','cause'=>'error_reply']],[$held->state,$held->safe_code,$held->policy['read_failure']??null],"A contact list of $malformed holds as an error reply");
    same([$before[0]+1,$before[1],$before[2]+1],[$sent->contactAdd,$sent->registerDomain,$sent->lists],"Contact list of $malformed: one contact request, one list read and no purchase");
}
echo "A malformed contact list holds the retry.\n";

// A worker that saved the retry and stopped before sending: the next worker takes the saved claim, never a second retry.
$held=$unanswered('held-contact-restart-placeholder.com',false);$before=[$sent->contactAdd,$sent->registerDomain,$sent->lists];
DB::transaction(static function()use($held,$clock):void {
    $row=Operation::whereKey($held->id)->lockForUpdate()->firstOrFail();$step=ProfileAttempt::load($held->id,true);
    expect((new OperationWriter($clock))->retryProfile($step->facts->token,$clock->now()->modify('+60 seconds'),
        ['payload_digest'=>$step->payloadDigest,'parent_claim'=>$step->parentClaim]) instanceof Paymenter\Extensions\Servers\Domains\Operations\Authority\AttemptToken,'The first worker saved the retry');
});
$done=$retried($held->fresh());
same([$before[0]+1,$before[1]+1,$before[2]+1],[$sent->contactAdd,$sent->registerDomain,$sent->lists],'The next worker sent one contact request and bought once');
echo "A restarted retry sends the contact step at most once.\n";

// The worker is killed after the contact step sealed and before it saved NameSilo's reply. Once its lease ends, the next
// worker records the contactAdd as unanswered, so the order takes the same retry and Cancel and refund as a lost reply.
$op=$order('held-contact-killed-placeholder.com');$viaGateway($op,'receipt_held_contact_killed');$before=[$sent->contactAdd,$sent->registerDomain];
// A worker killed mid-send keeps everything it committed and runs nothing more: a fiber left suspended at contactAdd.
$sent->kill=true;$killed=new Fiber(fn()=>$execute($op));$killed->start();$sent->kill=false;$grants->active=null; // Its in-process send scope died with it.
expect($killed->isSuspended()&&DB::transactionLevel()===0,'The worker stopped during contactAdd with no open transaction');
same(['sealed','absent'],[ProfileAttempt::load($op->id)->state(),($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['seal']],'The contact step sealed with no reply and the purchase never sealed');
$clock->instant=$clock->now()->modify('+'.(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::LEASE_SECONDS+60).' seconds');
$held=$execute($op->fresh())->fresh();Auth::login($staff);
same(['held',ContactProfileHold::CODE,'uncertain',AcquisitionLane::ContactWait],[$held->state,$held->safe_code,ProfileAttempt::load($op->id)->state(),
    AcquisitionResult::continuation($held)?->lane],'The next worker records the unanswered contact step and schedules its one retry');
same([true,$before[1]],[$actions($held,$staff)['refund']->isVisible(),$sent->registerDomain],'Cancel and refund is offered and nothing was bought');
// The automatic retry's worker is killed the same way: the retry is spent, so the order waits for staff to cancel and refund.
$sent->kill=true;$killedRetry=new Fiber(fn()=>$retried($held));$killedRetry->start();$sent->kill=false;$grants->active=null;
expect($killedRetry->isSuspended(),'The retry worker stopped during contactAdd');
$clock->instant=$clock->now()->modify('+'.(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::LEASE_SECONDS+60).' seconds');
$held=$execute($op->fresh())->fresh();Auth::login($staff);
same(['held',ContactProfileHold::CODE,'uncertain',null,ContactProfileHold::RETRIED_UNANSWERED],[$held->state,$held->safe_code,ProfileAttempt::load($op->id)->state(),
    AcquisitionResult::continuation($held)?->lane,ContactProfileHold::releaseBlocked($held)],'The killed retry is unanswered too and nothing more is scheduled');
$run($held,'refund');
same(['rejected','original_payment',$before[0]+2,$before[1]],[$held->fresh()->state,MoneyFacts::returnOf($held->fresh())['to']??null,$sent->contactAdd,$sent->registerDomain],
    'Cancel and refund returns the payment; two contact requests and no purchase');
echo "A worker killed after the contact step sealed recovers without staff.\n";

// Orders stay off past the saved check time. The dispatcher skips the retry, which stays due: the page gives no time, says
// the retry waits for Orders and leads to the switch, and Cancel and refund stays by the invoice instead of becoming the way out.
$gone=$unanswered('held-contact-cancelled-placeholder.com',false);
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
$clock->instant=$clock->now()->modify('+'.(BalanceRetries::DAILY_WAIT+3600).' seconds');
$waits=RequestFacts::notice($gone->fresh());
same([ContactProfileHold::RETRY_WAITS_FOR_ORDERS,null,null,'registrars',null,'refund'],[$waits['title']??null,$waits['next_check']??null,$waits['next_try']??null,
    $waits['link']??null,$waits['action']??null,$waits['payment_action']??null],'A pause past the saved check shows no expired time: '.json_encode($waits));
same('Not sent. Orders are off for this account.',RequestFacts::reason($gone->fresh()),'The request reason says Orders are off');
expect(ContactStepRetries::candidate($gone->fresh())&&$actions($gone,$staff)['refund']->isVisible(),'The retry stays due and Cancel and refund stays available');
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
// Staff cancel during the wait: the cancelled request no longer promises the retry.
$run($gone,'refund');
same(['rejected',null],[$gone->fresh()->state,RequestFacts::notice($gone->fresh())['title']??null],'A request cancelled before its retry no longer promises one');

// A contact hold with nothing sent retries by itself a few spaced times, then stays for staff. It never cancels or refunds.
$op=$resetHeld();$viaGateway($op,'receipt_held_contact_auto_retry');
$money=[$nativeMoney(),$serviceStatus($op),MoneyReceiptGateway::$sends];$before=[$sent->contactAdd,$sent->registerDomain];
expect(!ContactStepRetries::readmit($op->id,$clock),'The first automatic try waits');
$autoBell=static fn()=>App\Models\Notification::where('user_id',$staff->id)->where('url',route('filament.admin.resources.registrar-requests.view',['record'=>$op->id]))->count();
same(0,$autoBell(),'No bell notice while automatic tries remain');
foreach(ContactStepRetries::WAITS as $i=>$wait){
    $clock->instant=$clock->now()->modify('+'.$wait.' seconds');
    expect(ContactStepRetries::readmit($op->id,$clock),'Automatic try '.($i+1).' starts');
    same(['queued',null],[$op->fresh()->state,$op->fresh()->safe_code],'Automatic try '.($i+1).' queues the order');
    $grants->cap=true;$held=$execute($op->fresh());$grants->cap=false;Auth::login($staff);
    same(['held','contact_profile_proof_required'],[$held->state,$held->safe_code],'Automatic try '.($i+1).' holds again');
}
same($before,[$sent->contactAdd,$sent->registerDomain],'Automatic tries sent nothing');
same(1,$autoBell(),'Staff get one bell notice, once the automatic tries stop');
$clock->instant=$clock->now()->modify('+2 days');
expect(!ContactStepRetries::readmit($op->id,$clock),'After the last try the hold stays for staff');
same(['held','contact_profile_proof_required'],[$op->fresh()->state,$op->fresh()->safe_code],'The hold is kept');
same($money,[$nativeMoney(),$serviceStatus($op),MoneyReceiptGateway::$sends],'No automatic cancel or refund');
same(null,MoneyFacts::authorization($op->fresh()),'No refund was authorized');
expect(OperationActions::relevant('refund',$op->fresh())&&HeldRelease::offered($op->fresh(),$clock->now()),'Staff keep Release hold and Cancel and refund');
same([['release',false],['refund',false]],$heldControls($op->domain->fresh()),'The domain page keeps both actions on the held order row');
echo "Automatic contact retries stop at the limit and never refund.\n";
$nativeSuccessful=true;
