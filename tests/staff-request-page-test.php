<?php
// Staff Registrar requests: list columns and filters, request page heading, one notice, Details facts, History and action names.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require_once __DIR__.'/Support/management-attempts.php';
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\{ListOperations, ViewOperation};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationWriter, Transition};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{
    Labels, RequestFacts, StaffOperationReview, StaffReviewHistory,
};
staffPanel(); [$held,$active,$long]=staffData(ordinaryCompleted:true);
// Notice links lead to the account page or Registrars, so their routes are registered too.
$setupPanel=\Filament\Facades\Filament::getPanel('admin');
\Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($setupPanel->getPath())->middleware($setupPanel->getMiddleware())
    ->group(function()use($setupPanel){Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup::registerRoutes($setupPanel);Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::registerRoutes($setupPanel);});
app('router')->getRoutes()->refreshNameLookups(); app('router')->getRoutes()->refreshActionLookups();
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new \Paymenter\Extensions\Servers\Domains\Support\SystemClock);
$viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer);
[$heldOp,$doneOp,$longOp]=Operation::orderBy('id')->get()->all();

// Request status set, short reason lines that keep the real cause, and new type names.
same(['Under review','warning',"Not sent: couldn't load the registrar account's settings"],
    array_values(Labels::requestStatus(new Operation(['state'=>'held','safe_code'=>'configuration_unavailable']))),'Held request keeps its real cause');
same(['Under review','warning','Registrar has not confirmed the result'],array_values(Labels::requestStatus(new Operation(['state'=>'uncertain']))),'Unconfirmed request');
same(['Cancelled','gray'],array_slice(array_values(Labels::requestStatus(new Operation(['state'=>'rejected','safe_code'=>'refund_approved']))),0,2),'Closed by staff is Cancelled');
// The cancellation actor can differ from the person who created the request.
// Stored management rows, built from the completed request, carry their attempt facts in the ledger.
$manageRow=static function(array $fill) use ($doneOp): Operation {
    $op=$doneOp->fresh()->replicate();
    $op->forceFill(['operation_key'=>'manage-fixture-'.bin2hex(random_bytes(6)),'action'=>'contacts','funding_basis'=>'non_billable_management','invoice_id'=>null,'invoice_item_id'=>null,
        'provider_order_id'=>null,'confirmed_expires_at'=>null,'completed_at'=>null,...MoneyFacts::blank(),'policy'=>['management'=>['action'=>'contacts']],'state'=>'held','safe_code'=>'management_unconfirmed',...$fill])->save();
    return $op;
};
$dropRows=static function(Operation ...$ops): void {
    $ids=array_map(static fn(Operation $op)=>(int)$op->id,$ops);fixtureDeleteOperationLedger($ids);DB::table('domains_operations')->whereIn('id',$ids)->delete();
};
$fixtureNow=new DateTimeImmutable('now',new DateTimeZone('UTC'));
foreach ([(int)$held->user_id=>'customer',(int)$viewer->id=>'staff'] as $actor=>$who) {
    $retired=$manageRow(['state'=>'queued','safe_code'=>null]);
    DB::transaction(static fn()=>same(Transition::Applied,OperationWriter::at($fixtureNow)->recordTerminal((int)$retired->id,'management_retired',['approval'=>['actor_id'=>$actor]]),'Fixture retires the change'));
    DB::table('domains_operations')->where('id',$retired->id)->update(['state'=>'rejected','safe_code'=>'management_retired','authorized_by'=>$viewer->id]);
    $shown=$retired->fresh()->setRelation('domain',$held);
    same('Cancelled by '.$who,Labels::requestStatus($shown)['reason'],'Request history names the retirement actor');
    $dropRows($retired);
}
same(['Put on hold by staff','Not sent: Orders off for this account','Not sent: low registrar balance','Old registrar needs approval','Missing. Check the request history.'],
    [Labels::reason('staff_review_required'),Labels::reason('processing'),Labels::reason('balance'),Labels::reason('transfer_needs_action'),Labels::reason(null)],'Reason lines');
same('Not sent: stopped by our test send check',Labels::reason('enom_test_call_cap'),'Enom test limit is one short line');
same(null,Labels::reason('refreshed'),'Internal codes have no reason line');
same(['Transfer lock','Auth code email','DNS records','Other'],[Labels::action('lock'),Labels::action('auth_code_email'),Labels::action('dns'),Labels::action('future')],'Type names');
same(['recheck','resume_reads','resume_observation','hold','release','disposition','mark_failed','approve_charge','refund','credit','replacement'],
    array_keys(StaffOperationReview::ACTIONS),'Staff request actions');

// List: Request, Status, Domain, Type, Note, Created, Registrar account; Status, Type and Registrar account filters. One-line rows.
$list=Livewire::actingAs($viewer)->test(ListOperations::class)->assertSuccessful()
    ->assertSee('Request #'.$heldOp->id)
    ->assertSee('Under review')->assertSee('Old registrar needs approval')->assertSee('Registrar account')->assertSee('Note')->assertSeeHtml('placeholder="Search domain"')
    ->assertDontSee('Awaiting reconciliation')->assertDontSee('Requests appear when');
$tableDoc=new DOMDocument();@$tableDoc->loadHTML($list->html());
$cells=(new DOMXPath($tableDoc))->query('//tbody/tr/td[contains(., "Request #") and .//*[normalize-space(text())="Test"]]');
same(3,$cells->length,'All three test requests identify the test environment beside the request number');
// An all-Test store says Test once, so its test requests carry no tag of their own (Test mode ruling, Dec 17).
app()->instance(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class,new class extends \Paymenter\Extensions\Servers\Domains\Storefront\Storefront { public function __construct() {} public function testMode(): bool|string { return true; } });
$allTest=new DOMDocument();@$allTest->loadHTML(Livewire::actingAs($viewer)->test(ListOperations::class)->html());
same(0,(new DOMXPath($allTest))->query('//tbody/tr/td[contains(., "Request #") and .//*[normalize-space(text())="Test"]]')->length,'An all-Test store tags no request Test');
app()->forgetInstance(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class);
same([],array_values($list->instance()->getBreadcrumbs()),'The list has no crumb tail, as the other tab lists');
// Staff can turn on Created and Registrar account in Columns.
staffTableStandard($list,'Search domain',['domain.domain','state','note']);staffRowsStandard($list,['created_at','server_id']);
same(['id','state','domain.domain','action'],array_slice(array_keys($list->instance()->getTable()->getColumns()),0,4),'Status sits beside the request number, so a phone shows it without scrolling');
$list->assertTableColumnStateSet('server_id','Synthetic registrar',$heldOp);
$filter=static function(string $name,array $value){$p=Livewire::actingAs(Auth::user())->test(ListOperations::class)->filterTable($name,$value);
    return $p->set('tableDeferredFilters',$p->get('tableFilters'))->call('applyTableFilters');};
$filter('status',['under_review'])->assertCanSeeTableRecords([$heldOp,$longOp])->assertCanNotSeeTableRecords([$doneOp]);
$filter('status',['completed'])->assertCanSeeTableRecords([$doneOp])->assertCountTableRecords(1);
$filter('action',['transfer'])->assertCountTableRecords(3);
$filter('server_id',[$active->server_id])->assertCanSeeTableRecords([$doneOp])->assertCountTableRecords(1);

// Request #1: held on a real cause. The heading, its recovery link and history stay visible.
restoreAcquisitionFixture([...$heldOp->fresh()->getRawOriginal(),'state'=>'held','safe_code'=>'configuration_unavailable']);
$manager=staffUser([Staff::VIEW,'admin.domains.manage',...array_map(StaffOperationReview::permission(...),array_keys(StaffOperationReview::ACTIONS))]); Auth::setUser($manager);
$page=Livewire::actingAs($manager)->test(ViewOperation::class,['record'=>$heldOp->id])->assertSuccessful();
$customer = staffUser([]);
$held->newQuery()->whereKey($held->id)->update(['user_id'=>$customer->id]);
Livewire::actingAs($manager)->test(ViewOperation::class, ['record'=>$heldOp->id])->assertSuccessful()
    ->assertSee('Customer #'.$customer->id)->assertDontSee($customer->email)->assertDontSee('Open customer');
$customerReader = staffUser([Staff::VIEW, 'admin.users.view']);
Livewire::actingAs($customerReader)->test(ViewOperation::class, ['record'=>$heldOp->id])->assertSuccessful()
    ->assertSee($customer->email)->assertDontSee('Open customer');
$held->newQuery()->whereKey($held->id)->update(['user_id'=>$held->user_id]);
Auth::setUser($manager);
expect(str_contains((string)$page->instance()->getHeading(),'Request #'.$heldOp->id)&&str_contains($page->instance()->getSubheading()->toHtml(),'Under review'),'The line under the heading carries the request state');
same([Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource::getUrl()=>'Registrar requests','Request #'.$heldOp->id],$page->instance()->getBreadcrumbs(),'Breadcrumbs');
// Retained expiry and actual charge in this display fixture cannot prove an unsent acquisition.
$page->assertSee('Open account')->assertSeeHtml(e(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::getUrl(['account'=>$heldOp->server_id])))->assertDontSee('Release hold')->assertSee('History')
    ->assertSee('Registrar account')->assertSee('NameSilo, Test')->assertSee('Request created')
    ->assertDontSee('Domain not found')->assertDontSee('No time recorded')->assertDontSee('Review actions')->assertDontSee('Saved evidence')->assertDontSee('Request type')->assertDontSee('Customer credit');
$page->assertActionHidden('release')->assertActionHidden('refund')->assertActionHidden('hold');
same(['recheck'],array_values(array_filter(['recheck','resume_reads'],fn($a)=>\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers::relevant($a,$heldOp->fresh()))),'One Check status at a time');
// Check status while the registrar refuses the account's login names the account to fix, with a link.
$login=['server_id'=>$heldOp->server_id,'account_fingerprint'=>$heldOp->account_fingerprint];DB::table('domains_read_budgets')->insert([...$login,'window_at'=>0,'leases'=>'[]','login_refused'=>LoginRefused::KEY]);
$check=collect(OperationActions::make($heldOp->fresh(),'synthetic-stamp'))->first(static fn($action)=>$action->getName()==='recheck');fixtureNotifications();($check->getActionFunction())([]);
$said=collect(fixtureNotifications())->sole()['body'];
expect($said===RegistrarFacts::refusedLoginHelp((int)$heldOp->server_id)&&str_contains($said,e((string)RegistrarFacts::accountUrl($heldOp->server_id))),'Check status links the account to fix: '.$said);
DB::table('domains_read_budgets')->where($login)->delete();
// Each account cause names its own fix; provider evidence keeps release hidden.
$links=[];
same(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::getUrl(['account'=>$active->server_id]),Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($active)['Registrar']['url'],'Registrar row opens that account');
same(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup::getUrl(),RegistrarFacts::accountUrl(0),'A missing account opens the list');
same(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::getUrl(['account'=>$active->server_id,'switch'=>'orders']).'#switch-orders',RegistrarFacts::accountUrl($active->server_id,'orders'),'A switch link carries its anchor');
same(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup::getUrl(),RegistrarFacts::accountUrl(0,'orders'),'A missing account has no switch to land on');
same([],array_diff(RequestFacts::SWITCH_LINKS,array_keys(RegistrarFacts::SWITCHES)),'Each link that promises a switch lands on a switch row of the account page');
foreach(['configuration_unavailable','processing','balance','usd_balance_required','write_disabled','staff_review_required'] as $code){
    DB::table('domains_operations')->where('id',$heldOp->id)->update(['safe_code'=>$code]);
    $n=RequestFacts::notice($heldOp->fresh()); $links[$code]=[$n['link']??null,$n['link_label']??null,$n['action']??null];
}
// domains-fixes-r2-fix-r1 restores queue-only release while Orders is off; staff holds no longer direct release to the Orders switch.
same(['configuration_unavailable'=>['registrars','Open account',null],'processing'=>['registrars','Go to Orders switch',null],
    'balance'=>['registrars','Go to balance',null],'usd_balance_required'=>[null,null,null],
    'write_disabled'=>['registrars','Go to System checks',null],'staff_review_required'=>[null,null,null]],$links,'Notice link per cause');
// Repair links depend on retained safe codes even if display copy changes.
$accountCodes=[
    'authority'=>'Open account','renewal_authority_invalid'=>'Open account','renewal_binding_changed'=>'Open account',
    'claim_authority_invalid'=>'Open account','seal_authority_invalid'=>'Open account','registration_authority_changed'=>'Open account',
    'configuration_unavailable'=>'Open account','transfer_setup_review_required'=>'Open account','enom_test_transfer_setup_required'=>'Open account','enom_test_setup_required'=>'Open account',
    'processing'=>'Go to Orders switch','balance'=>'Go to balance','funding'=>'Go to balance',
    'registrar_balance_insufficient_or_unknown'=>'Go to balance','registrar_balance_insufficient'=>'Go to balance',
    'usd_balance_required'=>null,'enom_test_transfer_usd_balance_required'=>null,
    'awaiting_acceptance'=>'Go to System checks','write_disabled'=>'Go to System checks','write_acceptance_required'=>'Go to System checks','renewal_acceptance_required'=>'Go to System checks','grace_capability_unaccepted'=>'Go to System checks'];
foreach([...$accountCodes,'staff_review_required'=>null,'enom_test_call_cap'=>'Open account','nameservers_required'=>null,
    'name_unavailable'=>null,'premium_name'=>null,'order_not_supported'=>null,'registrar_price_missing'=>'Open account','registrar_read_failed'=>null] as $code=>$label){
    DB::table('domains_operations')->where('id',$heldOp->id)->update(['safe_code'=>$code]);
    $copy=RequestFacts::for($heldOp->fresh());$copy['reason']='Reviewed cause with different wording';
    $notice=RequestFacts::notice($heldOp->fresh(),$copy);
    $destination=in_array($code,['nameservers_required','name_unavailable','premium_name','order_not_supported'],true)?'domain':($label?'registrars':null);
    same([$destination,$label],[$notice['link']??null,$notice['link_label']??null],'Repair link uses safe code '.$code);
}
// This NameSilo display fixture retains registrar evidence, so these recovery codes cannot offer Release.
foreach(['pre_send_interrupted','renewal_term_refused','registry_details_unsupported'] as $code){
    DB::table('domains_operations')->where('id',$heldOp->id)->update(['safe_code'=>$code]);
    $notice=RequestFacts::notice($heldOp->fresh());
    same(['domain',null],[$notice['link']??null,$notice['action']??null],'A refused recovery opens the domain instead of offering release: '.$code);
    Livewire::actingAs($manager)->test(ViewOperation::class,['record'=>$heldOp->id])->assertActionHidden('release');
}
// Customer payment and renewal settings are not registrar balance problems, so they open their own record.
foreach(['renewal_invoice_unpaid'=>'invoice','renewal_funding_or_authority'=>'domain','automatic_spend_paused'=>'domain','renewal_spend_paused'=>'domain'] as $code=>$link){
    DB::table('domains_operations')->where('id',$heldOp->id)->update(['safe_code'=>$code]);
    $notice=RequestFacts::notice($heldOp->fresh());same([$link,null],[$notice['link'],$notice['link_label']??null],'Own record for '.$code);
}
// A refusal label cannot authorize a return when the display fixture retains provider evidence.
foreach(['name_unavailable','premium_name','order_not_supported'] as $code){
    DB::table('domains_operations')->where('id',$heldOp->id)->update(['safe_code'=>$code]);
    same(null,RequestFacts::notice($heldOp->fresh())['action']??null,'The notice offers no return for contradictory evidence: '.$code);
}

DB::table('domains_operations')->where('id',$heldOp->id)->update(['safe_code'=>'configuration_unavailable']);
$facts=RequestFacts::for($heldOp->fresh());
same(null,$facts['invoice']??null,'No invoice is Missing');
same(\Paymenter\Extensions\Servers\Domains\Presentation\Missing::NO_INVOICE,$facts['invoice_sub']??null,'Missing invoice names its cause');
// A free change has no money rows, finished or not.
DB::table('domains_operations')->where('id',$heldOp->id)->update(['action'=>'nameservers','state'=>'rejected','funding_basis'=>'none']);
same([],array_intersect_key(RequestFacts::for($heldOp->fresh()),['invoice'=>1,'cost'=>1,'refund'=>1]),'No money rows on a free change');
$queued=$heldOp->fresh()->forceFill(['state'=>'queued','provider_order_id'=>null,'cost'=>[]]);
Auth::setUser(staffUser([Staff::VIEW,Staff::COSTS]));
same([],array_intersect_key(RequestFacts::for($queued),['invoice'=>1,'cost'=>1,'refund'=>1]),'No money rows on a free change before it is sent');
Auth::setUser($manager);
DB::table('domains_operations')->where('id',$heldOp->id)->update(['action'=>'transfer','state'=>'held','funding_basis'=>$heldOp->funding_basis]);

// The pending request is within its transfer window and displays the recorded send time.
DB::table('domains_operations')->where('id', $heldOp->id)->update(['state'=>'pending', 'safe_code'=>null]);
$sent = new DateTimeImmutable('-5 minutes', new DateTimeZone('UTC'));
sealTransferForPolling($heldOp, $sent->getTimestamp());
$pending = Livewire::actingAs($manager)->test(ViewOperation::class,['record'=>$heldOp->id])
    ->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::Checking->label())->assertSee(StaffReviewHistory::SENT);
$dom = new DOMDocument(); @$dom->loadHTML($pending->html());
$times = array_map(static fn (DOMAttr $time) => strtotime($time->value), iterator_to_array((new DOMXPath($dom))->query('//time/@datetime')));
expect(in_array($sent->getTimestamp(), $times, true), 'The staff page shows the recorded send instant');

// After a lost reply a separate attempt is uncertain, with its own Check status action.
restoreAcquisitionFixture([...$heldOp->fresh()->getRawOriginal(),'state'=>'uncertain','funding_basis'=>'paid_invoice']);
fixturePurchaseAttempt($heldOp,$sent);
Livewire::actingAs($manager)->test(ViewOperation::class,['record'=>$heldOp->id])->assertDontSee('has not confirmed this transfer')
    ->assertDontSee('WHOIS privacy')->assertSee('Check status')
    ->assertDontSee('Release hold')->assertDontSee('Account spending holds')->assertDontSee('Paid outcome review');
restoreAcquisitionFixture($heldOp->fresh()->getRawOriginal());

// Completed: Completed pill, no notice and no More menu.
$done=Livewire::actingAs($manager)->test(ViewOperation::class,['record'=>$doneOp->id]);
expect(str_contains($done->instance()->getSubheading()->toHtml(),'Completed'),'Completed pill');
$done->assertDontSee('More')->assertDontSee('Registrar completion confirmed');

// Cancelled with credit: History names staff actions in plain words; Credit row says Added to account credit.
$manager->role->update(['permissions'=>[...$manager->role->permissions,Staff::COSTS]]);
$policy=['staff_actions'=>[['key'=>'k1','action'=>'hold','phase'=>'completed','actor_id'=>1,'actor_name'=>'Ada Admin','reason'=>'Customer asked to wait','at'=>'2026-10-21T09:00:00+00:00'],
    ['key'=>'k2','action'=>'refund','phase'=>'completed','actor_id'=>1,'reason'=>'Customer cancelled','at'=>'2026-10-21T10:00:00+00:00'],['broken']]];
restoreAcquisitionFixture([...$longOp->fresh()->getRawOriginal(),'state'=>'rejected','funding_basis'=>'paid_invoice','safe_code'=>'terminal_unsent']);
Operation::find($longOp->id)->forceFill(['policy'=>$policy,...MoneyFacts::returned(MoneyFacts::credit(null, []))])->saveQuietly();
$rows=StaffReviewHistory::rows(Operation::find($longOp->id));
same([StaffReviewHistory::EVENTS['hold'],StaffReviewHistory::EVENTS['refund'],'Staff action'],array_column($rows,'event'),'History event names');
same(['Ada Admin','Staff'],[$rows[0]['by'],$rows[1]['by']],'By shows the stored name, else Staff');
same(['Customer asked to wait',null],[$rows[0]['sub'],$rows[2]['sub']],'Reason as the event sub-line');
same(null,$rows[2]['time'],'Unreadable entry time is Missing');
same('Refund needs review',RequestFacts::for(Operation::find($longOp->id))['refund'],'A credit marker without amount or payment coverage needs a check');
Livewire::actingAs($manager)->test(ViewOperation::class,['record'=>$longOp->id])->assertSee('Failed')->assertSee('Put on hold')->assertSee('Ada Admin')
    ->assertSee(StaffReviewHistory::EVENTS['refund'])->assertSee('Refund needs review')->assertDontSee('older staff review');

// Gateway return facts keep their title but direct staff to the invoice/gateway, never to support.
require __DIR__.'/Support/money-receipt.php';
class StaffPageReceiptGateway extends MoneyReceiptGateway {
    public static int $locks=0;
    public function receiptLedger(\App\Models\Invoice $invoice):array {self::$locks++;return parent::receiptLedger($invoice);}
    public function receiptLedgerProjection(\App\Models\Invoice $invoice):array {return parent::receiptLedger($invoice);}
}
class_alias(StaffPageReceiptGateway::class,'Paymenter\Extensions\Gateways\AeStripe\AeStripe');
$returnGateway=App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic return','type'=>'gateway','enabled'=>true]);
$returnInvoice=new App\Models\Invoice(['user_id'=>$manager->id,'currency_code'=>'USD','status'=>'paid']);$returnInvoice->send_create_email=false;$returnInvoice->save();
$returnPayment=DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$returnInvoice->id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$returnGateway->id,'transaction_id'=>'synthetic_staff_return']);
$staffKey='domains:operation:'.$longOp->id.':refund:receipt:'.hash('sha256','synthetic_staff_return');
// The gateway's refund reference marks a pending card return as sent; review wins over both.
foreach([['review','synthetic-sent','Refund needs review'],['pending',null,'Refund pending'],['pending','synthetic-sent','Refund sent'],['refunded',null,'Refunded']] as [$result,$refund,$title]){
    $row=Operation::find($longOp->id);$row->forceFill(['invoice_id'=>$returnInvoice->id,...MoneyFacts::returned(MoneyFacts::card([['key'=>$staffKey,'amount_minor'=>100,'transaction_id'=>$returnPayment,
        'gateway_id'=>$returnGateway->id,'receipt'=>'synthetic_staff_return']],[$returnPayment=>100]))])->saveQuietly();
    MoneyReceiptGateway::$returns[$staffKey]=['state'=>$result,...['key'=>'synthetic_staff_reversal','amount_minor'=>100,'refund_id'=>$refund,'receipt'=>'synthetic_staff_return','invoice_id'=>(int)$returnInvoice->id]];
    if($result==='refunded'){MoneyReceiptGateway::complete($returnInvoice,$staffKey);}
    $facts=RequestFacts::for($row);same($title,$facts['refund'],'Staff keeps the gateway return title');
    expect(!str_contains($facts['refund_sub'],'Contact support')&&!str_contains($facts['refund_sub'],'We are returning'),'Staff guidance does not address the customer');
    same('Refund',$facts['refund_label'],'A gateway return is named Refund, not Credit');
}
same(0,StaffPageReceiptGateway::$locks,'Staff request return facts never enter the locked ledger read');
// rw-J9-1: a card refund is a refund, and its row says where the money went.
same('Refund approved',Labels::reason('refund_approved'),'The staff approval reads Refund approved');
// Review: the staff approval reads Refund approved wherever the money went; the refund row says where.
DB::table('domains_operations')->where('id',$longOp->id)->update(['safe_code'=>'refund_approved']);
$approved=static function(array $money)use($longOp):string{$row=Operation::find($longOp->id);$row->forceFill($money)->saveQuietly();return Labels::requestStatus(Operation::find($longOp->id))['reason'];};
$staffReturn=static function(string $state)use($returnPayment,$returnGateway,$returnInvoice,$staffKey,$longOp,$manager):array{
    DB::table('invoice_transactions')->where('invoice_id',$returnInvoice->id)->where('id','!=',$returnPayment)->delete();
    DB::table('invoice_transactions')->where('id',$returnPayment)->update(['refunded_amount'=>'0.00']);
    if($state==='account'){unset(MoneyReceiptGateway::$returns[$staffKey]);$own=App\Models\Credit::firstOrCreate(['user_id'=>$manager->id,'currency_code'=>'USD'],['amount'=>'0.00'])->id;
        MoneyFacts::row(Operation::find($longOp->id),'refund',-100,[$returnPayment=>100],$own);return MoneyFacts::returned(MoneyFacts::credit($own,[$returnPayment=>100]));}
    MoneyReceiptGateway::$returns[$staffKey]=['state'=>'pending','key'=>'synthetic_staff_reversal','amount_minor'=>100,'refund_id'=>null,'receipt'=>'synthetic_staff_return','invoice_id'=>(int)$returnInvoice->id];
    if($state==='credited'){MoneyReceiptGateway::credit($returnInvoice,$staffKey);}
    if($state==='refunded'){MoneyReceiptGateway::complete($returnInvoice,$staffKey);}
    return MoneyFacts::returned(MoneyFacts::card([['key'=>$staffKey,'amount_minor'=>100,'transaction_id'=>$returnPayment,'gateway_id'=>$returnGateway->id,
        'receipt'=>'synthetic_staff_return']],[$returnPayment=>100]));};
same(['Refund approved','Refund approved','Refund approved','Refund approved'],
    [$approved($staffReturn('account')),$approved($staffReturn('credited')),$approved($staffReturn('refunded')),$approved($staffReturn('pending'))],
    'Credit and card returns, done or pending, read Refund approved');

// A change that never reached the registrar has no button, so its notice gives the first pause: no matching account, Orders off, then management.
$unsent=$manageRow([]);fixtureManagementClaim($unsent,$fixtureNow->modify('-400 seconds'),$fixtureNow->modify('-1 second'));$unsent=$unsent->fresh();
$step=static fn(Operation $op)=>[($n=RequestFacts::notice($op,['reason'=>'Registrar has not confirmed the result']))['tone'],$n['link']??null,$n['link_label']??null];
$title='Not sent. Nothing changed at the registrar.';
$accounts=Paymenter\Extensions\Servers\Domains\Models\Account::query();$ordersWere=$accounts->toBase()->pluck('processing_enabled','server_id')->all();$accounts->update(['processing_enabled'=>true]);
$namesilo=(clone $unsent)->forceFill($heldOp->only(['server_id','registrar_key','account_fingerprint']));$wrong=(clone $unsent)->forceFill(['account_fingerprint'=>str_repeat('0',64)]);
same([['warning','registrars',null],['warning','registrars',null]],[$step($unsent),$step($namesilo)],'Paused Enom and NameSilo changes send staff to the account, never to a switch');
$flags=['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.management'=>true];$flagsWere=array_map('config',array_combine(array_keys($flags),array_keys($flags)));config($flags);
$b=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('account_fingerprint',$unsent->account_fingerprint)->sole());
$consent=App\Models\Server::findOrFail($b->serverId)->settings()->updateOrCreate(['key'=>\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\EnomTestManagement::KEY],['encrypted'=>true,'type'=>'string','value'=>json_encode(['fingerprint'=>$b->fingerprint,'feature'=>'management','version'=>1])]);
expect(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\EnomTestManagement::accepted($b),'TEST management is approved for the matching Enom account, so only Orders can stop the change');
$line=static fn(Operation $op)=>Labels::requestStatus($op)['reason'];
same($title,$line($unsent),'Held and never sent reads Not sent');
foreach([false,true] as $on){
    Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$b->serverId)->update(['processing_enabled'=>$on]);$steps[]=$step($unsent);
    same(RequestFacts::reason($unsent),Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::row($unsent,$unsent->domain,true)['status']['reason'],'The rail names the same current retry gate');
}
$spent=$manageRow([]);fixtureManagementDeferrals($spent,array_map(static fn(int $i)=>$fixtureNow->modify('-'.(300-$i).' seconds'),range(0,4)));$spent=$spent->fresh();
same([['warning',null,null],['warning','registrars',null],['info',null,null],['warning','domain',null]],$steps=[$step($wrong),...$steps,$step($spent)],'No matching account, then Orders off, is the step; an approved change asks nothing; spent tries send staff to the domain: '.json_encode($steps));
config($flagsWere);$consent->delete();foreach($ordersWere as $server=>$on){Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server)->update(['processing_enabled'=>$on]);}
$sealed=$manageRow([]);fixtureManagementSeal($sealed,$fixtureNow->modify('-120 seconds'));$sealed=$sealed->fresh();
same('Registrar has not confirmed the result',$line($sealed),'Only a change that may have gone out is unknown');
same('Under review',Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::row((clone $sealed)->forceFill(['state'=>'succeeded','completed_at'=>now()]),$unsent->domain,true)['status']['label'],'A change the registrar has not read back reads Under review on the rail, as in customer History');
same('Under review',RequestFacts::status((clone $sealed)->forceFill(['state'=>'succeeded','completed_at'=>now()])->setRelation('domain',$unsent->domain))['label'],'The request list and page read it the same');
$failedUnsent=(clone $unsent)->forceFill(['state'=>'rejected']);
same($title,$line($failedUnsent),'A failed change that never went out says so');
same('We couldn’t make this change.',$line((clone $sealed)->forceFill(['state'=>'rejected'])),'A failed row never says the result is unknown');
$dropRows($unsent,$spent,$sealed);
// Orders off stop all queued work. A queued request that waits on them is held for staff: it reads Under review, as its domain does, on its page, in the list and on the rail, with the hold in its reason.
$queued=$heldOp->fresh()->forceFill(['state'=>'queued','safe_code'=>null,'invoice_id'=>null,'funding_basis'=>'non_billable_management']);
$orders=Paymenter\Extensions\Servers\Domains\Models\Account::where('account_fingerprint',$heldOp->account_fingerprint);
$orders->update(['processing_enabled'=>true]);
same('In progress',RequestFacts::status($queued)['label'],'Queued with Orders on is moving');
$orders->update(['processing_enabled'=>false]);
// One map: for every request kind, a request in a state its domain also has reads the domain's word, on the page and list (RequestFacts) and on the rail.
$words=[]; $domainWord=fn(string $state)=>Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus::for($state)['label'];
foreach(['register','transfer','renew','nameservers','contacts','lock','privacy_purchase','dns'] as $kind){
    // Each stored state with the domain state it must read as. The two waits are fixed here, by their reason: a payment
    // wait reads Unpaid, a paid transfer's code wait Action required. Other states share the domain's name.
    $pairs=array_map(fn($wait)=>['waiting',['safe_code'=>$wait[0]],$wait[1]],[[null,'awaiting_payment'],['transfer_code_required','awaiting_code']]);
    foreach(array_keys(Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus::STATES) as $stored){
        if(isset(Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus::STATES[$stored])){$pairs[]=[$stored,[],$stored];}
    }
    foreach($pairs as [$stored,$reason,$state]){
        $op=$heldOp->fresh()->forceFill(['action'=>$kind,'state'=>$stored,...$reason]);
        foreach(['page'=>RequestFacts::status($op,true,$heldOp->domain)['label'],'rail'=>Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::row($op,$heldOp->domain,true)['status']['label']] as $where=>$word){
            if($word!==($kind==='register'&&$state==='held'?'Under review':$domainWord($state))){$words[]="$kind $state ($where): request \"$word\", domain \"{$domainWord($state)}\"";}
        }
    }
    $op=(clone $queued)->forceFill(['action'=>$kind]);
    if(($word=RequestFacts::status($op)['label'])!==($kind==='register'?'Under review':$domainWord('held'))){$words[]="$kind queued, Orders off: request \"$word\", domain \"{$domainWord('held')}\"";}
}
same([],$words,'A request reads the same word as its domain for the same state, for every kind');
same(['Under review','warning','Not sent. Orders are off for this account.'],array_values(RequestFacts::status($queued)),'Queued with Orders off reads Under review, amber, with the hold');
same('Under review',Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::row($queued,$heldOp->domain,true)['status']['label'],'The rail reads the same');
same('In progress',RequestFacts::status($queued,false)['label'],'A list that knows Orders are on skips the check');
// The Status filter reads the same map: a queued request on an account with Orders off is in Under review, not In progress.
DB::table('domains_operations')->where('id',$queued->id)->update(['state'=>'queued','safe_code'=>null]);
$filter('status',['under_review'])->assertCanSeeTableRecords([$queued]);
$filter('status',['in_progress'])->assertCanNotSeeTableRecords([$queued]);
$orders->update(['processing_enabled'=>true]);
$filter('status',['in_progress'])->assertCanSeeTableRecords([$queued]);
$filter('status',['under_review'])->assertCanNotSeeTableRecords([$queued]);
// A Live account saved On sends nothing without its approval, so the filter and the word read it as off too.
$mode=(clone $orders)->toBase()->value('environment');(clone $orders)->toBase()->update(['environment'=>'live']);
$filter('status',['under_review'])->assertCanSeeTableRecords([$queued]);
$filter('status',['in_progress'])->assertCanNotSeeTableRecords([$queued]);
same('Under review',RequestFacts::status($queued->fresh())['label'],'The word reads the same account as off');
(clone $orders)->toBase()->update(['environment'=>$mode]);
// The list reads the Orders switches once, for its Status filter and its rows, even when a switch changes while it is built.
DB::table('domains_operations')->where('id',$queued->id)->update(['action'=>'register','state'=>'queued','safe_code'=>null]);
$flip=static function(bool $enabled) use ($orders): void {
    $armed=true;
    DB::listen(function($query) use (&$armed,$orders,$enabled): void {
        if (!$armed) { return; }
        $sql=strtolower($query->sql);
        if (!str_contains($sql,'domains_accounts')||!str_contains($sql,'processing_enabled')||str_contains($sql,'exists')) { return; }
        $armed=false; (clone $orders)->update(['processing_enabled'=>$enabled]);
    });
};
$parity=[]; $seen=[];
// On hold reads Under review and In progress reads Checking, the closed state words.
foreach (['on_hold'=>'Under review','in_progress'=>'Checking'] as $key=>$word) {
    foreach ([false,true] as $enabled) {
        $orders->update(['processing_enabled'=>!$enabled]);
        $p=Livewire::actingAs(Auth::user())->test(ListOperations::class)->filterTable('status',[$key]);
        $p->set('tableDeferredFilters',$p->get('tableFilters')); $flip($enabled); $p->call('applyTableFilters');
        $column=$p->instance()->getTable()->getColumns()['state'];$note=$p->instance()->getTable()->getColumns()['note'];
        foreach ($p->instance()->getTableRecords() as $record) {
            if ($record->id===$queued->id) {
                $seen[$enabled?'on':'off'][]=$key;
                // The note reads the same switches as the word: Orders off at the start, so the row says so.
                if (str_contains((string)$note->record($record)->getState(),'Orders are off for this account.')!==($key==='on_hold')) { $parity[]="$key, Orders turned ".($enabled?'on':'off').': the note reads "'.$note->record($record)->getState().'"'; }
            }
            if (($shown=$column->record($record)->getState())!==$word) { $parity[]="$key, Orders turned ".($enabled?'on':'off').": request #{$record->id} reads $shown"; }
        }
    }
}
same([],$parity,'Every row the request Status filter keeps reads that status');
ksort($seen); same(['off'=>['in_progress'],'on'=>['on_hold']],$seen,'The list reads the switches as they were when it started');
// A note may shorten, so every nonempty note links to the record that shows it in full; an empty note is no link.
$list=Livewire::actingAs(Auth::user())->test(ListOperations::class)->set('tableRecordsPerPage',100);$table=$list->instance()->getTable();$noteColumn=$table->getColumns()['note'];$cell=null;
foreach ($list->instance()->getTableRecords() as $record) {
    $cell=$noteColumn->record($record);$text=trim(html_entity_decode(strip_tags((string)$cell->getState())));
    if ($text==='') { expect($cell->isClickDisabled(),'An empty note is no link');continue; }
    expect(!$cell->isClickDisabled()&&($cell->getUrl()??$table->getRecordUrl($record))!==null,'The note links to the record that shows it in full: '.$text);
}
expect($cell!==null,'The list has a note');
// Many accounts with Orders off: the Status filter's statement stays the same size, however many there are.
$orders->update(['processing_enabled'=>false]);
$statement=static function(array $keys) use ($filter): array {
    DB::enableQueryLog(); DB::flushQueryLog(); $page=$filter('status',$keys); $log=DB::getQueryLog(); DB::disableQueryLog();
    $log=array_filter($log,static fn(array $q)=>str_contains($q['query'],'domains_operations'));
    return [$page,max(array_map(static fn(array $q)=>count($q['bindings']),$log)),max(array_map(static fn(array $q)=>strlen($q['query']),$log))];
};
[,$fewBindings,$fewBytes]=$statement(['under_review','on_hold']);
for($n=0;$n<60;$n++){App\Models\Server::forceCreate(['id'=>500+$n,'name'=>'Paused registrar','extension'=>'Domains','type'=>'server','enabled'=>true]);
    Paymenter\Extensions\Servers\Domains\Models\Account::withVerifiedBindingWrite(static fn()=>Paymenter\Extensions\Servers\Domains\Models\Account::create(['server_id'=>500+$n,'registrar_key'=>'enom','environment'=>'test','stable_identity'=>'PAUSED-ACCOUNT-'.$n]));}
DB::table('domains_accounts')->where('server_id','>=',500)->update(['processing_enabled'=>false]);
[$page,$manyBindings,$manyBytes]=$statement(['under_review','on_hold']);
expect($manyBindings<=$fewBindings&&$manyBytes<=$fewBytes+200,"61 paused accounts keep the statement bounded: $fewBindings/$fewBytes then $manyBindings/$manyBytes");
same(null,\Paymenter\Extensions\Servers\Domains\Staff\Requests\OperationQueries::ordersOffAccounts(),'Past the limit the list reads the switches live');
$page->assertCanSeeTableRecords([$queued]);
same('Under review',$page->instance()->getTable()->getColumns()['state']->record($queued->fresh())->getState(),'The row still reads its status');
$filter('status',['in_progress'])->assertCanNotSeeTableRecords([$queued]);
DB::table('domains_accounts')->where('server_id','>=',500)->delete(); App\Models\Server::where('id','>=',500)->delete();
$orders->update(['processing_enabled'=>true]);
DB::table('domains_operations')->where('id',$queued->id)->update(['action'=>$heldOp->action]);
// Held for setup reads Action required, as its domain does, with the next step it already shows.
$setup=[]; $next=[];
foreach(['register','transfer','renew','nameservers','contacts','lock','privacy_purchase','dns'] as $kind){
    foreach(['contact_details_required','nameservers_required'] as $code){
        $op=$heldOp->fresh()->forceFill(['action'=>$kind,'state'=>'held','safe_code'=>$code]);
        $page=RequestFacts::status($op,true,$heldOp->domain);
        foreach(['page'=>$page['label'],'rail'=>Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::row($op,$heldOp->domain,true)['status']['label']] as $where=>$word){
            if($word!==$domainWord('setup_required')){$setup[]="$kind $code ($where): request \"$word\", domain \"{$domainWord('setup_required')}\"";}
        }
        if(!is_string($page['reason'])||$page['reason']===''||$page['reason']==='Status missing'){$next[]="$kind $code";}
    }
}
same([],$setup,'A request held for setup reads Action required, as its domain does, for every kind');
same([],$next,'A request held for setup keeps its next step');
DB::table('domains_operations')->where('id',$queued->id)->update(['state'=>'held','safe_code'=>'contact_details_required']);
$filter('status',['action_required'])->assertCanSeeTableRecords([$queued]);
$filter('status',['under_review'])->assertCanNotSeeTableRecords([$queued]);
// The Domains list names each account whose paid changes are held, once. Its reads stay the same however many accounts are held.
$saved=DB::table('domains_operations')->orderBy('id')->get(['id','state','safe_code']);
$holds=static function(): array {
    DB::connection()->flushQueryLog(); DB::connection()->enableQueryLog();
    $html=(string)\Paymenter\Extensions\Servers\Domains\Staff\Requests\PaidUncertainty::accounts()?->toHtml();
    $reads=count(DB::connection()->getQueryLog()); DB::connection()->disableQueryLog();
    return [array_map(fn(string $line)=>trim(html_entity_decode(strip_tags($line))),explode('<br>',$html)),$reads];
};
$name=static fn(int $server)=>\App\Models\Server::whereKey($server)->value('name');
DB::table('domains_operations')->whereIn('id',[$heldOp->id,$longOp->id])->update(['state'=>'uncertain','safe_code'=>null,'funding_basis'=>'paid_invoice']);
[$lines,$oneAccount]=$holds();
same(['Check 2 requests Paid orders on '.$name($heldOp->server_id).' have no registrar result yet.'],$lines,'One held account');
DB::table('domains_operations')->where('id',$doneOp->id)->update(['state'=>'uncertain','safe_code'=>null]);
[$lines,$twoAccounts]=$holds();
same(['Check 2 requests Paid orders on '.$name($heldOp->server_id).' have no registrar result yet.','Check request #'.$doneOp->id.' A paid order on '.$name($doneOp->server_id).' has no registrar result yet.'],
    $lines,'Two held accounts, each named once');
same($oneAccount,$twoAccounts,'Held accounts are read together, not one by one');
// The Domains list shows both held accounts, each with the link to its requests.
$domains=Livewire::actingAs(Auth::user())->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains::class)->assertSuccessful();
foreach ([RegistrarFacts::requestsUrl((int)$heldOp->server_id,[],paidUncertainty:true),\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices::requestUrl(['request'=>$doneOp->id])] as $url) {
    expect(is_string($url)&&str_contains($domains->html(),'href="'.e($url).'"'),'Each held account links to its requests on the Domains list');
}
foreach ($saved as $row) { DB::table('domains_operations')->where('id',$row->id)->update(['state'=>$row->state,'safe_code'=>$row->safe_code]); }
// A sealed transfer with stale reads returns to staff review before its seven-day deadline.
$readNow=time();$storedTransfer=$longOp->fresh()->getRawOriginal();
DB::table('domains_operations')->where('id',$longOp->id)->update(['state'=>'uncertain','safe_code'=>null]);
$transfer=sealTransferForPolling($longOp,$readNow-2*86400);$policy=$transfer->policy;
$policy['reconciliation']=['transfer_status'=>'pending','reason'=>'transfer_pending','staff_alert'=>false,'read_at'=>$readNow-25*3600];
$transfer->update(['policy'=>$policy]);
same(false,RequestFacts::automaticTransfer($transfer),'A stale transfer read cannot promise automatic progress');
same(Labels::requestStatus($transfer)['label'],RequestFacts::status($transfer)['label'],'A stale uncertain transfer keeps its review status');
$filter('status',['under_review'])->assertCanSeeTableRecords([$transfer]);
$policy['reconciliation']['read_at']=$readNow;$transfer->update(['policy'=>$policy]);
same(true,RequestFacts::automaticTransfer($transfer),'A fresh pending read still progresses automatically');
$filter('status',['under_review'])->assertCanNotSeeTableRecords([$transfer]);
// A checklist or failed read does not replace the schedule. The latter still permits a manual check.
$missingChecks=[];
foreach (['needs_action'=>'transfer_needs_action','unknown'=>'transfer_status_unavailable'] as $result=>$reason) {
    $read=['transfer_status'=>$result,'reason'=>$reason,'staff_alert'=>$result==='unknown','read_at'=>$readNow-600,'next_at'=>$readNow+3600];
    $transfer->update(['policy'=>[...$policy,'reconciliation'=>$read]]);
    $page=Livewire::actingAs($manager)->test(ViewOperation::class,['record'=>$transfer->id])->assertSuccessful();
    $times=[];
    foreach (\Dom\HTMLDocument::createFromString($page->html(),LIBXML_NOERROR)->querySelectorAll('time[datetime]') as $time) {
        $times[]=strtotime($time->getAttribute('datetime'));
    }
    if (array_diff([$read['read_at'],$read['next_at']],$times)) { $missingChecks[]=$result; }
    if ($result==='unknown') { expect(str_contains($page->html(),"mountAction('recheck',"),'Staff can retry the failed read now'); }
    else { $page->assertSee(RequestFacts::OLD_REGISTRAR_FIX); }
}
same([],$missingChecks,'Both check times appear beside the checklist or the retry action');
unset($policy['reconciliation']['read_at']);$transfer->update(['policy'=>$policy]);
same(false,RequestFacts::automaticTransfer($transfer),'Without a read the old transfer start is stale');
sealTransferForPolling($transfer,$readNow-3600);
same(true,RequestFacts::automaticTransfer($transfer),'A newly started transfer can await its first read');
sealTransferForPolling($transfer,$readNow-8*86400);
$policy['reconciliation']=['transfer_status'=>'pending','reason'=>'transfer_deadline_passed','staff_alert'=>true,
    'read_at'=>$readNow-3600,'next_at'=>$readNow+3600,'final_check'=>'done'];
$policy = Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferFollowup::record($transfer, $policy, $readNow-3600, 'pending');
$transfer->update(['policy'=>$policy]);
$filter('status',['delayed'])->assertCanSeeTableRecords([$transfer]);
$filter('status',['under_review'])->assertCanNotSeeTableRecords([$transfer]);
$timing=RequestFacts::transferChecks($transfer);
same([$readNow-3600,null],[$timing['last_at'],$timing['next_at']],'A stopped transfer retains the last read and ignores the expired schedule');
Livewire::actingAs($manager)->test(ViewOperation::class,['record'=>$transfer->id])->assertSuccessful()
    ->assertActionVisible('resume_reads')->assertActionHidden('recheck')->assertActionHidden('release');
$policy['reconciliation']['manual_check']=true;
$policy['status_check']=['outcome'=>'scheduled','at'=>$readNow];
$transfer->update(['policy'=>$policy]);
same($readNow+3600,RequestFacts::transferChecks($transfer)['next_at'],'A manual check deferred by the registrar limit uses the recorded retry time');
// Reserve the missed final check shortly before cutoff, when the next retry is already outside the window.
$nearCutoff=$readNow-14*86400+1800;
$lastReadAt = $readNow-8*86400;
$failedRead = ['reason'=>'transfer_status_unavailable', 'staff_alert'=>true, 'read_failed'=>true];
foreach ([false, true] as $checking) {
    sealTransferForPolling($transfer,$nearCutoff,$checking ? $readNow+120 : null);
    $policy['reconciliation'] = $failedRead + ($checking ? [
        'final_check'=>'running', 'next_at'=>$readNow+3600,
    ] : []);
    $policy = Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferFollowup::record($transfer, $policy, $lastReadAt, 'unavailable');
    $transfer->update(['policy'=>$policy]);
    $page = Livewire::actingAs($manager)->test(ViewOperation::class, ['record'=>$transfer->id])->assertSuccessful();
    $checks = RequestFacts::transferChecks($transfer);
    same([!$checking,$checking],[$checks['due'],$checks['checking']],'A prior read failure still has a due or running automatic check');
    $html = $page->html();
    $times = [];
    $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    foreach ($document->querySelectorAll('time[datetime]') as $time) {
        $times[(new DateTimeImmutable($time->getAttribute('datetime')))->getTimestamp()] = $time;
    }
    $lastRow = ($times[$lastReadAt] ?? null)?->closest('[data-domains-row]');
    expect($lastRow !== null, 'The request displays the last failed read while the final check is due or running');
    if ($checking) {
        same(null,$checks['next_at'],'The active reservation survives when the next retry falls outside the window');
        expect($lastRow->closest('section')?->querySelector('[data-domains-row][data-domains-wait]') !== null,
            'The active read displays its checking state beside the last result');
    } else {
        expect(isset($times[$checks['next_at']]), 'The due request renders the time of its automatic check');
    }
    same(!$checking,str_contains($html, "mountAction('recheck',"),'Only the due check offers an immediate staff read');
    unset($page,$document,$times,$lastRow);
    gc_collect_cycles();
}
// A queued or running manual read keeps the previous registrar instruction until a new result replaces it.
foreach ([null, $readNow+120] as $reservation) {
    sealTransferForPolling($transfer,$nearCutoff,$reservation);
    $policy['reconciliation'] = ['reason'=>'resumed','transfer_status'=>'needs_action',
        'transfer_privacy_blocked'=>true,'manual_check'=>true,'final_check'=>'done'];
    $policy = Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferFollowup::record($transfer, $policy, $lastReadAt, 'needs_action');
    $transfer->update(['policy'=>$policy]);
    $instruction = RequestFacts::transferChecks($transfer)['customer_action'];
    expect($instruction !== null, 'The stored response requires action at the old registrar');
    $page = Livewire::actingAs($manager)->test(ViewOperation::class, ['record'=>$transfer->id])->assertSuccessful()
        ->assertSee($instruction);
    expect(!str_contains($page->html(), "mountAction('resume_reads',") && !str_contains($page->html(), "mountAction('recheck',"),
        'The request does not offer a duplicate check');
    if ($reservation === null) {
        $rows = \Dom\HTMLDocument::createFromString($page->html(), LIBXML_NOERROR)->querySelectorAll('[data-domains-row]');
        $next = array_values(array_filter(iterator_to_array($rows), static fn ($row) => str_contains($row->textContent, 'Next check')))[0] ?? null;
        expect($next !== null && str_contains($next->textContent, 'Queued') && $next->querySelector('time') === null,
            'A queued manual check without a saved time shows Queued, never the scheduler\'s substitute time');
    }
    unset($page);
    gc_collect_cycles();
}
$policy['reconciliation'] = ['reason'=>'transfer_pending', 'transfer_status'=>'pending', 'staff_alert'=>false];
$transfer->update(['policy'=>$policy]);
sealTransferForPolling($transfer,$readNow-8*86400);
same(true,RequestFacts::transferChecks($transfer)['due'],'A missed day-seven read is due even if the saved deadline is in the past');
$customerNotice = Paymenter\Extensions\Servers\Domains\Presentation\TransferNotice::for($transfer, $readNow);
same(false,$customerNotice['contact']??true,'A missed day-seven read still due automatically does not send the customer to support');
sealTransferForPolling($transfer,$readNow-15*86400);
$recovery = staffUser([Staff::VIEW, StaffOperationReview::permission('resume_reads')]);
$stopped = Livewire::actingAs($recovery)->test(ViewOperation::class, ['record'=>$transfer->id])->assertSuccessful()
    ->assertActionVisible('resume_reads')->assertSee('Check now');
$dom = new DOMDocument; @$dom->loadHTML($stopped->html());
same(1, (new DOMXPath($dom))->query("//*[@data-domains-row='notice']//button[@*[contains(., 'resume_reads')]]")->length,
    'The stopped check notice offers the manual check');
Livewire::actingAs($viewer)->test(ViewOperation::class, ['record'=>$transfer->id])->assertSuccessful()
    ->assertActionHidden('resume_reads')->assertDontSee('Check now');
Auth::setUser($manager);
restoreAcquisitionFixture($storedTransfer);
// Unreadable saved data: one notice with its fix, never an "unavailable" value.
DB::table('domains_operations')->where('id',$longOp->id)->update(['policy'=>'not-encrypted']);
Livewire::actingAs($manager)->test(ViewOperation::class,['record'=>$longOp->id])->assertSeeText(RequestFacts::notice($longOp->fresh())['title'])->assertDontSee('unavailable');
echo "Staff request page: status set, reasons, list, notice, history and actions passed.\n";
$nativeSuccessful=true;
