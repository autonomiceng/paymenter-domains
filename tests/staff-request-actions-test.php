<?php
// Staff actions on a request page, one reset case each: hold and release, notices, refusals, refund warning, a completed request.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
require_once __DIR__.'/Support/fixture-cases.php';
\Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();
use App\Models\Notification;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReturnOutcome;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewHistory;
// Each case starts from the same prepared fixture; rows, config, clock, container and fakes are restored after it.
$fixture=get_defined_vars();
$cases=[];
$cases['hold-and-release']=static function()use($fixture):void{extract($fixture);
// Every visible Filament action the rendered page offers, by name, however it draws: the header actions, then every action in the
// content schema, notice actions and sheet links included. A menu reads as its label with its visible members, so More's are its own.
$actionSet=static function(Testable $page): array {
    $page->html(); $view=$page->instance();
    $names=static function(array $items)use(&$names): array {
        $visible=array_filter($items,static fn($item): bool=>($item instanceof Action||$item instanceof ActionGroup)&&$item->isVisible());
        $out=array_map(static fn($item): string=>$item instanceof ActionGroup?$item->getLabel().': '.implode(', ',$names($item->getFlatActions())):$item->getName(),array_values($visible));
        sort($out); return $out;
    };
    return ['header'=>$names($view->getCachedHeaderActions()),'content'=>$names($view->getSchema('content')->getFlatComponents())];
};
// A renewal held while unpaid offers no Release until it is paid.
[$unpaid]=$makeRenewal(placeholderComFixtureName('held-unpaid-renewal-placeholder.com'),paid:false);
$run($unpaid->fresh(),'hold');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$unpaid->id])->assertActionHidden('release');
\Illuminate\Support\Facades\DB::table('invoices')->where('id',$unpaid->invoice_id)->update(['status'=>'paid']);
\App\Models\InvoiceTransaction::create(['invoice_id'=>$unpaid->invoice_id,'amount'=>$unpaid->amount,'fee'=>'0.00','status'=>'succeeded']);
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$unpaid->id])->assertActionVisible('release');
// The next checkout reads fresh offers past the renewal year.
activeCommerceFacts($clock->now(),$clock->now()->modify('+1 day'),$ports);
activeCommerceCostObservations($clock->now(),$clock->now()->modify('+1 day'),$ports);
// An automatic balance hold offers no release or Check status outside More, and only Cancel and refund in More.
$balanceHeld=$claims->holdUnclaimed($new(placeholderComFixtureName('staff-hold-balance-placeholder.com'))->id,'usd_balance_required');
same(['held','usd_balance_required'],[$balanceHeld->state,$balanceHeld->safe_code],'Native automatic balance hold');
// The domain value is a direct link. The invoice still has an action.
$sheetLinks=['open_ee0167ae'];
same(['header'=>['More: refund'],'content'=>$sheetLinks],$actionSet(Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$balanceHeld->id])),
    'An unsent automatic balance hold offers no release and only Cancel and refund in More');
$op=$new(placeholderComFixtureName('staff-hold-release-placeholder.com'));
$money=$nativeMoney();
foreach(['Customer asked to wait','Customer confirmed the next attempt'] as $cycle=>$reason){
    $service->run($staff,$op->domain_id,$op->id,'hold',$ticket($op->fresh(),'hold'),$reason);
    same('held',$op->fresh()->state,'Native request is held before page release');
    $page=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id]);
    expect(str_contains((string)\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestNotice::for($op->fresh())['title'],trim($staff->first_name.' '.$staff->last_name)),'The hold names who made it');
    same(['header'=>['More: refund'],'content'=>[...$sheetLinks,'release']],$actionSet($page),
        'An unsent staff hold offers one Release hold outside More, no Check status, and only Cancel and refund in More');
    $page->assertActionVisible('release')->mountAction('release')->assertActionMounted('release')->assertDontSee('Reason');
    same('held',$op->fresh()->state,'Opening the release confirmation keeps the hold');
    same(2*$cycle+1,count($op->fresh()->policy['staff_actions']),'Opening confirmation writes no release audit');
    $page->callMountedAction()->assertActionNotMounted('release')
        ->assertHasNoActionErrors()->assertNotified('Hold released')->assertDontSee('Reason');
    $page->assertDontSee('Put on hold by '.trim($staff->first_name.' '.$staff->last_name))->assertDontSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview->label())
        ->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::Queued->label())->assertSee('Hold released')->assertActionHidden('release')->assertActionVisible('hold');
    same('queued',$op->fresh()->state,'Confirmed release queues the request without asking for a reason');
    $audit=$op->fresh()->policy['staff_actions'];
    same(2*($cycle+1),count($audit),'Exactly one completed audit entry for each action');
    same(array_fill(0,count($audit),'completed'),array_column($audit,'phase'),'No provisional audit phases');
    same(array_merge(...array_fill(0,$cycle+1,['hold','release'])),array_column($audit,'action'),'Exact action order');
    same(array_fill(0,count($audit),$staff->id),array_column($audit,'actor_id'),'Every audit belongs to the acting staff member');
}
$audit=$op->fresh()->policy['staff_actions'];
same(['Customer asked to wait','Release hold','Customer confirmed the next attempt','Release hold'],array_column($audit,'reason'),'Exact completed reasons across two cycles');
same(['Put on hold','Hold released','Put on hold','Hold released'],array_column(StaffReviewHistory::rows($op->fresh()),'event'),'Exact visible audit events');
same(['Customer asked to wait',null,'Customer confirmed the next attempt',null],array_column(StaffReviewHistory::rows($op->fresh()),'sub'),'Only entered reasons appear below events');
// Keep the same browser component through a further hold and release: no remount or refresh between actions.
$page->callAction('hold')->assertNotified(\Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::DONE['hold'])->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview->label())->assertSee(trim($staff->first_name.' '.$staff->last_name))
    ->assertActionVisible('release')->assertActionHidden('hold');
$page->callAction('release')->assertNotified('Hold released')->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::Queued->label())->assertSee('Hold released')
    ->assertDontSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview->label())->assertDontSee('Put on hold by '.trim($staff->first_name.' '.$staff->last_name))->assertActionVisible('hold')->assertActionHidden('release');
same(6,count($op->fresh()->policy['staff_actions']),'Each same-page action gets a current one-use review ticket');
$page->assertSee('History')
    ->assertSee('Customer asked to wait')->assertSee('Customer confirmed the next attempt')->assertSee('Hold released');
same($money,$nativeMoney(),'Hold and release retain all financial and queue rows');
same(0,$state->writes,'Hold and release do not send purchases');
// An Orders hold can be released before staff turn Orders on: it only queues the paid request.
\Illuminate\Support\Facades\DB::table('domains_accounts')->update(['processing_enabled'=>true]);
$paused=$new(placeholderComFixtureName('orders-held-release-placeholder.com'),action:'transfer');
$paused->update(['state'=>'held','safe_code'=>'processing']);
\Illuminate\Support\Facades\DB::table('domains_accounts')->where('server_id',$paused->server_id)->update(['processing_enabled'=>false]);
$money=$nativeMoney();$attempt=$paused->acquisitionAttempt()?->attempt();
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$paused->id])->callAction('release')->assertHasNoActionErrors()->assertNotified('Hold released');
same(['queued',null],[$paused->fresh()->state,$paused->fresh()->safe_code],'An Orders hold releases into the queue while Orders is off');
same([$money,$attempt,0],[$nativeMoney(),$paused->fresh()->acquisitionAttempt()?->attempt(),$state->writes],'Orders hold release preserves money and sends nothing');
echo "Native Hold and Release: confirmation, exact completed audit reasons, repeat cycles, no reason field passed.\n";
};
$cases['release-notices']=static function()use($fixture):void{extract($fixture);
$viewer=staffUser([Staff::VIEW]);
$other=staffUser(['admin.invoices.update']);
$op=$held('staff-notice-placeholder.com');
$url=OperationResource::getUrl('view',['record'=>$op->id]);
$inbox=fn()=>Notification::where('url',$url)->orderBy('id')->get();
same(0,$inbox()->count(),'No action has happened yet');
$key=$ticket($op,'release');
$run($op,'release',$key);
foreach([$staff,$viewer] as $recipient){
    same(1,$inbox()->where('user_id',$recipient->id)->count(),'Release creates one request-link notice per permitted recipient');
}
same(0,$inbox()->where('user_id',$other->id)->count(),'Staff without domain view rights receive no request details');
same(0,$inbox()->where('user_id',$user->id)->count(),'The customer receives no staff action notice');
echo "Staff action bell notices reach permitted staff only.\n";
};
$cases['refusals']=static function()use($fixture):void{extract($fixture);
$logs=[];Event::listen(MessageLogged::class,static function($e)use(&$logs):void{$logs[]=['level'=>$e->level,'message'=>$e->message,'context'=>$e->context];});
$op=$held('staff-unicode-server-placeholder.com');
\Illuminate\Support\Facades\Auth::setUser($staff);
// What the notices say and their tone. The title is free to change.
$shown=static fn():array=>array_map(static fn($notice)=>[$notice['status'],$notice['body']],array_values(fixtureNotifications()));
// Exercise the actual source guards through the staff action, without provider traffic.
$refuse=static function($op,string $name,string $code,string $message)use(&$logs,$ticket,$staff,$shown):string{
    \Illuminate\Support\Facades\Auth::setUser($staff);$logs=[];
    $action=collect(OperationActions::make($op,StaffOperationReview::stamp($op,$op->domain->fresh())))->first(fn($a)=>$a->getName()===$name);
    $key=$ticket($op,$name);($action->getActionFunction())(['review_key'=>$key,'reason'=>'Reviewed original evidence']);
    same([['danger',$message]],$shown(),'The refusal gives its reason');
    same([['level'=>'warning','message'=>'Domains staff operation refused.','context'=>['reason'=>$code,'action'=>$name,'operation_id'=>(int)$op->id]]],$logs,'Exactly one warning with only safe diagnostic fields');
    return $key;
};
$evidence=$held('staff-provider-evidence-placeholder.com');$evidence->domain->update(['provider_domain_id'=>'synthetic-private-id']);
$refuse($evidence,'refund','acquisition_provider_evidence',\Paymenter\Extensions\Servers\Domains\Operations\OperationFailure::ProviderEvidence->message());
$line=$held('staff-no-paid-line-placeholder.com');DB::table('domains_operations')->where('id',$line->id)->update(['funding_basis'=>'offline_demo']);$line->refresh();
$refuse($line,'release','no_eligible_paid_line',"This request has no paid invoice.");
$missing=$held('staff-missing-invoice-placeholder.com');DB::table('domains_operations')->where('id',$missing->id)->update(['invoice_id'=>999999,'state'=>'uncertain']);$missing->refresh();
$before=[$missing->acquisitionAttempt()?->attempt(),MoneyFacts::evidence($missing),$missing->domain->fresh()->getRawOriginal(),$credit(),count($observation->calls),$state->writes];
$key=$refuse($missing,'recheck','original_invoice_missing',"Invoice not found.");
$history=$missing->fresh()->policy['staff_actions'];
same(['read_requested','read_failed'],array_column($history,'phase'),'Failed read never claims to have finished');
same('original_invoice_missing',$history[1]['safe_code'],'Failed read retains its bounded reason');
same($before,[$missing->fresh()->acquisitionAttempt()?->attempt(),MoneyFacts::evidence($missing->fresh()),$missing->domain->fresh()->getRawOriginal(),$credit(),count($observation->calls),$state->writes],'Failed recheck preserves evidence, money and transport counts');
commerceReject(fn()=>$service->run($staff,$missing->domain_id,$missing->id,'recheck',$key,'Reviewed original evidence'));
same(2,count($missing->fresh()->policy['staff_actions']),'Consumed failed-read key cannot be reused');
foreach([new DomainException('PRIVATE-PROVIDER-SENTINEL'),new RuntimeException('PRIVATE-RUNTIME-SENTINEL'),
    (new Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(App\Models\User::class,['PRIVATE-CUSTOMER'])] as $error){
    app()->instance(StaffOperations::class,new class($error){
        public function __construct(private Throwable $error){}
        public function run(...$args):void{throw $this->error;}
    });
    $code=$error instanceof DomainException?'guard_refused':($error instanceof Illuminate\Database\Eloquent\ModelNotFoundException?'native_record_missing':'producer_failed');
    $refuse($op,'release',$code,'Reload the page and try again. Ref '.$code.'.');
    expect(!str_contains(json_encode($logs),'PRIVATE-')&&!str_contains(json_encode($logs),$error::class),'No exception message or class logged');
    expect(!str_contains(json_encode(fixtureNotifications()),'PRIVATE-'),'Raw exception text never shown');
}
app()->instance(StaffOperations::class,$service);
$unknown=$held('staff-read-unknown-placeholder.com');$error=new RuntimeException('PRIVATE-READ-SENTINEL');
$review=new StaffOperationReview($staff->id,$unknown->domain_id,$unknown->id,'recheck',$ticket($unknown,'recheck'),'Reviewed original evidence',$clock);
try{$review->read(fn()=>throw $error);expect(false,'Unknown read must propagate');}
catch(RuntimeException $caught){same($error,$caught,'Read propagates the original throwable');}
$history=$unknown->fresh()->policy['staff_actions'];
same(['read_requested','read_failed'],array_column($history,'phase'),'Unknown failed read never claims success');
same('producer_failed',$history[1]['safe_code'],'Unknown failed read uses a closed reason');
expect(!str_contains(json_encode($history),'PRIVATE-')&&!str_contains(json_encode($history),RuntimeException::class),'Read audit contains no raw exception');
echo "Staff Unicode reason boundaries passed.\n";
};
$cases['refund-warning']=static function()use($fixture):void{extract($fixture);
// A gateway refund that has not finished keeps its warning until the same return completes.

// A saved gateway plan can still be pending. Hide its warning only after the same return completes.
$gateway=App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic receipt','type'=>'gateway','enabled'=>true]);
$op=$held('staff-completed-gateway-placeholder.com');
DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'receipt_completed_warning']);
MoneyReceiptGateway::$lost=false;MoneyReceiptGateway::$outcome='pending';
$run($op,'refund');
expect(ReturnOutcome::of($op->fresh())->pending()>0,'The gateway return is unfinished');
same('Cancelled, refund not finished',OperationActions::refundPending($op->fresh(),'guard_refused')?->getTitle(),'A pending gateway return keeps its warning');
$key=array_key_last(MoneyReceiptGateway::$returns);$sends=MoneyReceiptGateway::$sends;
MoneyReceiptGateway::complete(App\Models\Invoice::findOrFail($op->invoice_id),$key);
app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class)->creditRejected($op->id);
same(0,ReturnOutcome::of($op->fresh())->pending(),'The gateway return finished');
same(null,OperationActions::refundPending($op->fresh(),'guard_refused'),'A completed gateway return needs no retry warning');
same($sends,MoneyReceiptGateway::$sends,'Completion reuses the same return');
Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$op->domain_id])
    ->assertSee('Reviewed current evidence')->assertSee('Request #'.$op->id)->assertSee('Cancelled by');
echo "Completed refunds do not show an unfinished refund warning.\n";
};
$cases['completed-request']=static function()use($fixture):void{extract($fixture);
// Recreate the original completed request through the same audited staff writer.
[$check]=$prepare(placeholderComFixtureName('staff-recheck-placeholder.com'));
$run($check,'recheck');
$preflight->cost='8.95';

// Proven completion with retained execution/seal closes every operation-scoped action.
expect(($check->fresh()->acquisitionAttempt()?->reply()['evidence']['execution']??null)!==null,'Completed fixture retains a known send response');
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
unset($closed);gc_collect_cycles();
// Domain recovery appears for stopped scheduled work, never on the completed request.
// Activation already queued this exact holding. Stop that row instead of inserting a duplicate.
$stopped=DB::table('domains_observation_work')->where(['server_id'=>$check->server_id,'account_fingerprint'=>$check->account_fingerprint,'domain_id'=>$check->domain_id,
    'generation'=>$check->authority_generation,'phase'=>hash('sha256',$check->operation_key)])->sole()->id;
DB::table('domains_observation_work')->where('id',$stopped)->update(['due_at'=>0,'safe_code'=>'read_unavailable','tries'=>5]);
$stoppedPage=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$check->domain_id])->assertActionVisible('resume_observation');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$check->id])->assertDontSee('More');
foreach(array_keys(StaffOperationReview::ACTIONS) as $action){if($action!=='resume_observation'){commerceReject(fn()=>$run($check->fresh(),$action));}}
$stoppedPage->callAction('resume_observation')->assertNotified('Sync resumed')->assertDontSee('Stopped after 5 attempts.');
same(1,(int)DB::table('domains_observation_work')->where('id',$stopped)->value('resumes'),'Stopped domain work remains resumable after purchase completion');
echo "Native staff-operation-sync passed.\n";
};
$cases['old-clicks']=static function()use($fixture):void{extract($fixture);
// A Release or Put on hold clicked on an older second page writes nothing and says what already happened.
$stale=$held(placeholderComFixtureName('truth-stale-placeholder.com'));
$open=static fn()=>Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$stale->id])->assertSuccessful();
$first=$open();$second=$open();
$first->callAction('release')->assertNotified('Hold released');$audit=count($stale->fresh()->policy['staff_actions']);
$second->call('mountAction','release')->assertNotified('Hold already released');
same($audit,count($stale->fresh()->policy['staff_actions']),'An old Release writes nothing');
$second->callAction('hold')->assertNotified(\Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::DONE['hold']);
$first->call('mountAction','hold')->assertNotified('Already on hold');
same(['held',$audit+1],[$stale->fresh()->state,count($stale->fresh()->policy['staff_actions'])],'An old Put on hold writes nothing');
};
nativeFixtureCases($cases,compact('clock','staff','user'));
$nativeSuccessful=true;
