<?php
// Registrars list and account page: status, balance, Due in 30 days and Add funds; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/reserved-fixtures.php';
require dirname(__DIR__).'/native-app.php';
require __DIR__.'/commerce.php';
require __DIR__.'/native-commerce.php';
require __DIR__.'/staff-panel.php';
require_once __DIR__.'/accounts.php';
use Filament\Facades\Filament;
use Illuminate\Support\Facades\{Auth,DB,Route};
use Livewire\Livewire;
use Filament\Actions\Testing\TestAction;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{RegistrarAccount,RegistrarBalances as BalancesPage,RegistrarHistory,RegistrarSetup};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, BalanceReads, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts,StaffSettingsReview};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestSendLimit;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema;
// The feature-readiness matrix deliberately retains the pre-enrollment NameSilo account.
extract(commerceFixture(true,nameSiloLocal:$registrarsPart!=='features'));$clock=new Paymenter\Extensions\Servers\Domains\Tests\FakeClock($now);
app()->instance(AccountBindings::class,$bindings);app()->instance(Clock::class,$clock);app()->instance(RegistrarBalances::class,new RegistrarBalances($bindings,$clock,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock)));
$enom=Account::where('server_id',$tlds[0]->server_id)->sole();$silo=Account::where('server_id',$tlds[1]->server_id)->sole();
App\Models\Server::whereKey($enom->server_id)->update(['name'=>'Enom test account']);App\Models\Server::whereKey($silo->server_id)->update(['name'=>'NameSilo test account']);
$user=commerceUser();$product=$native->product($tlds[0],'register');
// This page fixture needs real checkout, not a separate credit-checkbox render. Livewire's
// native update batches that property and the checkout call, as one browser request does.
$checkout=static function(App\Models\Cart $cart)use($user){
    Illuminate\Support\Once::flush();
    $params=$user->properties()->whereIn('key',['address','city','zip','country','phone'])->distinct()->count('key')===5
        ? [] : [['contact'=>commerceOrderContact($user),'save_account'=>false]];
    return Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)
        ->update(calls:[['method'=>'checkout','params'=>$params,'path'=>'']],updates:['use_credits'=>false]);
};
// The balance forecast needs real service/domain bindings; native checkout exercises the admission and invoice hooks.
// Synthetic offer composition keeps registrar deployment and physical sends outside this page fixture.
$eligibility=new class($bindings,$clock) extends \Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility {
    public \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers $fixtureOffers;
    protected function catalogue(): \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers {return $this->fixtureOffers;}
};$eligibility->fixtureOffers=$offers;
$admission=new class($native,$eligibility) extends \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission {
    public \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers $fixtureOffers;
    protected function catalogue(): \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers {return $this->fixtureOffers;}
};$admission->fixtureOffers=$offers;$admission->boot();
$invoiceBinding=new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding($admission,$native,$clock);
app()->instance(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding::class,$invoiceBinding);$invoiceBinding->boot();
$cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName('registrars-due-placeholder.com'));
$checkout($cart)->assertHasNoErrors();gc_collect_cycles();gc_mem_caches();
$service=App\Models\Service::where('user_id',$user->id)->sole();$service->update(['status'=>'active']);
// One renewal due within 30 days at registrar cost 8.00; the balance is one cent short.
$domain=Domain::where('service_id',$service->id)->sole();
DB::table('domains_domains')->where('id',$domain->id)->update(['status'=>'active','provider_expires_at'=>'2026-11-10']);
BalanceReads::record(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($enom),new Money('7.99','USD'),$clock->now(),'manual');
$facts=RegistrarBalances::facts($enom,$clock->now());
same('$7.99',$facts['balance'],'Staff money reads $7.99');same('Low balance',$facts['status'],'A balance below the renewal costs is Low balance');
same('$8.00',$facts['total'],'Renewal costs');same(strtotime('2026-10-18T12:00:00Z'),$facts['checked'],'Balance check retains its instant');same(null,$facts['cause'],'A read balance has no cause');
$siloFacts=RegistrarBalances::facts($silo,$clock->now());same(null,$siloFacts['balance'],'Unread balance is Missing');same(null,$siloFacts['cause'],'A balance never checked needs no cause');same(\Paymenter\Extensions\Servers\Domains\Presentation\State::NotReadYet,$siloFacts['missing'],'A balance never checked reads Not read yet');
same('https://ote.namesilo.com/cart/add-funds',RegistrarBalances::fundsUrl('namesilo','test'),'NameSilo Test funds the sandbox account');
same('https://www.namesilo.com/cart/add-funds',RegistrarBalances::fundsUrl('namesilo','live'),'NameSilo Live funds the live account');
same('https://cp.enom.com/',RegistrarBalances::fundsUrl('enom','test'),'Enom funding home');
// A server without an account, a disabled server and a seeded demo account.
$empty=App\Models\Server::create(['name'=>'Spare account','extension'=>'Domains','type'=>'server','enabled'=>true]);
$off=App\Models\Server::create(['name'=>'Old account','extension'=>'Domains','type'=>'server','enabled'=>false]);
$demoId=(int)App\Models\Server::max('id')+1;fixtureAccount($demoId,'namesilo','demo-namesilo');$demo=Account::where('server_id',$demoId)->sole();
App\Models\Server::whereKey($demo->server_id)->update(['name'=>'Demo NameSilo']);
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__,2).'/Domains/resources/views');
staffPanel();$panel=Filament::getCurrentPanel();$pages=[RegistrarSetup::class,RegistrarAccount::class,RegistrarHistory::class,BalancesPage::class];$panel->pages($pages);
Route::name('filament.admin.')->prefix($panel->getPath())->group(function()use($panel,$pages){foreach($pages as $page){$page::registerRoutes($panel);}});app('router')->getRoutes()->refreshNameLookups();
$staff=staffUser([Staff::VIEW]);Auth::setUser($staff);
$sync=\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::lastSync((int)$enom->server_id);
expect($sync!==null,'Last sync uses the saved registrar price read even without a runtime tick');
\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::verify();
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at'=>$clock->now()->getTimestamp()+60]);
same($sync,\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::lastSync((int)$enom->server_id),'A worker tick without a read does not change Last sync');
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at'=>0]);
config(['settings.credits_enabled'=>false]);
$credits=static fn()=>collect(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::system()['failing'])->firstWhere('label','Account credit');
same(['Off','warning'],[$credits()['value']??null,$credits()['tone']??null],'Account credit that customers cannot see is a warning');
config(['settings.credits_enabled'=>true]);
same(null,$credits(),'Warning clears when customers can see account credit');



if ($registrarsPart !== 'list') {
$admin=staffUser([Staff::VIEW,Staff::POLICY,...array_map([StaffSettingsReview::class,'permission'],array_keys(StaffSettingsReview::ACTIONS))]);
// Setup buttons show only when they can run: bind a writer that can reach the registrar.
app()->instance(\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites::class,new \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites(app(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class),true));
$siloAccount=Account::where('server_id',$silo->server_id)->sole();$siloServer=(int)$silo->server_id;
$siloRows=static fn()=>array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup($siloAccount->fresh(),['label'=>'Active','reason'=>null]),null,'label');
}

if ($registrarsPart === 'list') {
// Navigation: one Registrars entry; Balances and Activation leave the menu and Balances redirects.
same('Registrars',RegistrarSetup::getNavigationLabel(),'Registrars navigation label');
foreach([BalancesPage::class,RegistrarAccount::class] as $page){expect(!$page::shouldRegisterNavigation(),$page.' is not in navigation');}
Livewire::actingAs($staff)->test(BalancesPage::class)->assertRedirect(RegistrarSetup::getUrl());
Livewire::actingAs(staffUser([]))->test(RegistrarSetup::class)->assertForbidden();
// List page.
$list=Livewire::actingAs($staff)->test(RegistrarSetup::class)->assertSuccessful()->assertSee('Registrars')->assertActionDoesNotExist('add_account');
same(1,count(array_filter($list->instance()->getSubNavigation(),fn($tab)=>$tab->isActive())),'The accounts list is the one active tab of Registrars');
staffTableStandard($list,'Search account',['name','note'],['balance','due']);
staffRowsStandard($list,['checked','domains'],['balance','due']);
// One line per account: the reason, a missing balance's cause and a low balance go in Note, each with its step.
// Neither fixture account sells a TLD under the installed rules, so each leads with Not for sale and its fix.
$rows=$list->instance()->getTableRecords()->keyBy('id');$cell=fn(string $column,int $id)=>$list->instance()->getTable()->getColumn($column)->record($rows[$id]);
same('Low balance. Add funds. No TLDs are for sale. Check registrar account for .com. Open the TLD to see what it needs.',$cell('note',$enom->server_id)->getState(),'Low balance leads the note and says to add funds');
same('warn',$cell('note',$enom->server_id)->getExtraAttributes()['data-domains-tone']??null,'Low balance is a job');
same(\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::status(App\Models\Server::findOrFail($silo->server_id),$silo)['reason'],$cell('note',$silo->server_id)->getState(),'A balance never checked adds nothing to Note');
same('Off in Paymenter.',$cell('note',$off->id)->getState(),'The status reason is in Note');
same([null,null],[$cell('note',$empty->id)->getState(),$cell('note',$empty->id)->getExtraAttributes()['data-domains-tone']??null],'Nothing to say, no Note');
same(['Enom','1','NameSilo','0'],[$cell('registrar',$enom->server_id)->getState(),(string)$cell('domains',$enom->server_id)->getState(),$cell('registrar',$silo->server_id)->getState(),(string)$cell('domains',$silo->server_id)->getState()],'Registrar and domain count have columns');
expect(str_contains((string)$cell('checked',$enom->server_id)->formatState($cell('checked',$enom->server_id)->getState()),'data-domains-time'),'Balance checked shows in the viewer time');
// Each read-only filter case hydrates its own copy of the same initial native page.
// This keeps filters independent and tests every real request without remounting an unchanged list.
// A search that hides every account says so.
(clone $list)->searchTable('no-such-account')->assertSee('No accounts match')->assertSee('Clear filters');
foreach(['Account','Registrar','Mode','Status','Note','Balance','Enom test account','Test','Not for sale','$7.99','$8.00',
    'Not read yet','Add funds','Not connected','Connect','Off in Paymenter','Demo NameSilo','Demo'] as $needle){$list->assertSee($needle);}
$html=$list->html();
foreach(['https://ote.namesilo.com/cart/add-funds','https://cp.enom.com/','noopener noreferrer',RegistrarAccount::getUrl(['account'=>$enom->server_id]),RegistrarAccount::getUrl(['account'=>$silo->server_id])] as $needle){
    expect(str_contains($html,$needle),'List links: '.$needle);}
foreach(['Registrar setup','Registrar balances','Server #','Unknown','Viewing uses saved local facts','unavailable','Unavailable',"\u{2014}",'account-enom','account-namesilo',$enom->account_fingerprint] as $needle){
    expect(!str_contains($html,$needle),'List never shows: '.$needle);}
$missing=ContactDetails::missingRequiredProperties();
if($missing){$list->assertSee("Customers can't enter")->assertSee('Add them as custom properties.')->assertSee('Open custom properties');}
// Search and filters work on this short list too.
(clone $list)->assertSee('Search account')->searchTable('Spare')->assertSee('Spare account')->assertDontSee('Old account');
(clone $list)->filterTable('registrar','namesilo')->assertSee('Demo NameSilo')->assertDontSee('Enom test account')->assertDontSee('Spare account');
(clone $list)->filterTable('mode','live')->assertDontSee('Enom test account');
(clone $list)->filterTable('status','Not connected')->assertSee('Spare account')->assertDontSee('Enom test account');
// Native create permission and a usable route are both required.
$creator=staffUser([Staff::VIEW,'admin.servers.create']);
$routes=app('router')->getRoutes();$withoutCreate=new Illuminate\Routing\RouteCollection;
$createName=\App\Admin\Resources\ServerResource::getRouteBaseName($panel).'.create';
foreach($routes as $route){if($route->getName()!==$createName){$withoutCreate->add($route);}}
app('router')->setRoutes($withoutCreate);
Livewire::actingAs($creator)->test(RegistrarSetup::class)->assertActionDoesNotExist('add_account');
app('router')->setRoutes($routes);
// Add registrar account names the account in a dialog and opens its page to connect, not the stock Create Server form.
$added=Livewire::actingAs($creator)->test(RegistrarSetup::class)->assertActionVisible('add_account')->assertActionDoesNotHaveUrl('add_account',\App\Admin\Resources\ServerResource::getUrl('create'))
    ->callAction('add_account',['name'=>'  Enom live account '])->assertHasNoActionErrors();
$new=App\Models\Server::where('name','Enom live account')->sole();
same(['Domains','server',true],[$new->extension,$new->type,(bool)$new->enabled],'The new account is a Domains server');
$added->assertRedirect(RegistrarAccount::getUrl(['account'=>$new->id]));unset($added);
Livewire::actingAs($creator)->test(RegistrarSetup::class)->callAction('add_account',['name'=>''])->assertHasActionErrors(['name'=>'required']);
$creator->role()->first()->update(['permissions'=>[Staff::VIEW]]);$creator->unsetRelation('role');
Livewire::actingAs($creator)->test(RegistrarSetup::class)->assertActionDoesNotExist('add_account');
// Release the completed table before building the account forms.
unset($list,$rows,$cell);gc_collect_cycles();gc_mem_caches();
}

if ($registrarsPart === 'account') {
// Account page.
$page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertSuccessful();
foreach(['Enom test account','Not for sale','Check balance','Account','Registrar','Enom','Mode','Test','Balance','$7.99','Low balance','Add funds','$8.00',
    'Domains','0 of 1,000'] as $needle){$page->assertSee($needle);}
$html=$page->html();
foreach(['https://cp.enom.com/','Registrars'] as $needle){expect(str_contains($html,$needle),'Account page: '.$needle);}
foreach(['Server #','Unknown','Enom TEST daily calls','Verified user ID','Retained domains','Environment',"\u{2014}"] as $needle){expect(!str_contains($html,$needle),'Account page never shows: '.$needle);}
// System checks, renewal section and header actions for staff who can change settings.
$admin=staffUser([Staff::VIEW,Staff::POLICY,...array_map([StaffSettingsReview::class,'permission'],array_keys(StaffSettingsReview::ACTIONS))]);
// Setup buttons show only when they can run: bind a writer that can reach the registrar.
app()->instance(\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites::class,new \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites(app(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class),true));
$page=Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertSuccessful();
// The History tab must present rows, not JSON-serialized objects.
$review=new StaffSettingsReview($admin->id,(int)$enom->server_id,null,'acceptance',
    StaffSettingsReview::ticket($admin->id,(int)$enom->server_id,null,'acceptance',StaffSettingsReview::stamp((int)$enom->server_id,null)),
    'Reviewed <strong>catalogue</strong>');
$review->local(static fn()=>null);
expect(\Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts::history((int)$enom->server_id,(int)$tlds[0]->id)!==null,'TLD History reads both catalogue observations and staff review rows');
$history=Livewire::actingAs($admin)->test(RegistrarHistory::class,['account'=>$enom->server_id])->assertSuccessful();
foreach(['Time','Change','Detail','By','Sales settings changed','Reviewed &lt;strong&gt;catalogue&lt;/strong&gt;'] as $needle){
    expect(str_contains($history->html(),$needle),'History tab renders readable escaped rows: '.$needle);
}
$history->searchTable('no such change')->assertDontSee('Sales settings changed')->assertSee('No changes match');
// The setup actions are the same on both tabs, so a change can start from History.
$headerNames=static fn(string $page)=>array_keys(Livewire::actingAs($admin)->test($page,['account'=>$silo->server_id])->instance()->getCachedHeaderActions());
expect($headerNames(RegistrarAccount::class)!==[],'The account has setup actions');
same($headerNames(RegistrarAccount::class),$headerNames(RegistrarHistory::class),'History keeps the account\'s setup actions');
$detail=$history->instance()->getTable()->getColumn('reason');same([true,2],[$detail->canWrap(),$detail->getLineClamp()],'History Detail wraps to 2 lines');
Livewire::actingAs($admin)->test(RegistrarHistory::class,['account'=>$empty->id])->assertSee('No changes yet');
unset($history,$detail);gc_collect_cycles();gc_mem_caches();
// Dialog help is a button keyboard users can reach, and a click can't open another action over the dialog.
$dialog=Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])->mountAction(setupAction('configure',(int)$enom->server_id));
$html=$dialog->instance()->getSchema($dialog->instance()->getMountedActionSchemaName())->toHtml();
$help=Dom\HTMLDocument::createFromString($html,LIBXML_NOERROR)->querySelector('button[x-tooltip]:not([disabled])');
expect(filled($help?->getAttribute('x-tooltip')),'Dialog help renders as a button with a tooltip');
expect(!$help->hasAttribute('wire:click'),'Help button runs nothing');
unset($dialog,$html,$help);gc_collect_cycles();gc_mem_caches();

foreach(['Account','API connection','OK','Test connection','Sales','TLDs for sale','TLD prices','Transfers (Experimental)','Renewals','DNS, nameservers and contacts',
    'Registrar requests','API user','History',
    'System checks','Background worker','Payment events'] as $needle){$page->assertSee($needle);}
$page->assertSeeHtml('href="'.e(\Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings::getUrl()).'"');
foreach(['Connected','Working','View price history'] as $needle){$page->assertDontSee($needle);}
foreach(['reminders','reminders_switch','unpaid_hold','renew_early','renewal_billing'] as $action){
    $page->assertActionDoesNotExist(setupAction($action,(int)$enom->server_id));
}
$html=$page->html();
foreach(['Catalogue acceptance','Account binding','Worker cadence','Native server settings','Registrar setup','(defaults)','Read capacity','Runtime account','Notification safety',
    'Verify identity','Read balance','Enable processing','Pause processing','Missing Paymenter records','Start after payment','Change recorded','Confirm'] as $needle){
    expect(!str_contains($html,$needle),'Account page never shows: '.$needle);}
// Legacy fixtures have no authenticated local NameSilo runtime. They cannot acquire send permission.
config(['domains.namesilo_test.management'=>false,'domains.namesilo_test.renewal'=>false]);
$siloAccount=Account::where('server_id',$silo->server_id)->sole();$siloServer=(int)$silo->server_id;
$siloRows=static fn()=>array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup($siloAccount->fresh(),['label'=>'Active','reason'=>null]),null,'label');
foreach(['test','live'] as $mode){
    $modeBinding=new AccountBinding('namesilo',$siloServer,Environment::from($mode),$siloAccount->stable_identity);
    DB::table('domains_accounts')->where('id',$siloAccount->id)->update(['environment'=>$mode,'account_fingerprint'=>$modeBinding->fingerprint,
        'identity_fingerprint'=>hash('sha256',json_encode(['namesilo',$mode,$siloAccount->stable_identity],JSON_THROW_ON_ERROR))]);
    $rows=$siloRows();
    same(['Not available yet',null],[$rows['DNS, nameservers and contacts']['value'],$rows['DNS, nameservers and contacts']['action']],$mode.' without admitted runtime stays closed');
    same(['Not available yet',null],[$rows['Renewals']['value'],$rows['Renewals']['action']],$mode.' without sending cannot enable billing');
    same(false,isset($rows['Late renewal']),'Late renewal is no row while the site keeps it off');
    fixtureRules($siloServer,['late_renewal'=>true]);$late=$siloRows()['Late renewal'];fixtureRules($siloServer,['late_renewal'=>false]);
    same(null,$late['action'],'The site switch leaves NameSilo without late renewal in '.$mode);
}
DB::table('domains_accounts')->where('id',$siloAccount->id)->update(['environment'=>'test','account_fingerprint'=>$silo->account_fingerprint,'identity_fingerprint'=>$silo->identity_fingerprint]);

Auth::setUser($admin);
// System checks: failing checks first in danger or warning with their cause, then passing checks.
// Service listeners present, invoice-paid listener gone: paid orders wait for the scheduler.
foreach(['saving','updating','updated'] as $event){Illuminate\Support\Facades\Event::listen('eloquent.'.$event.': '.App\Models\Service::class,static fn()=>null);}
Illuminate\Support\Facades\Event::forget(App\Events\Invoice\Paid::class);
$checks=static fn($page)=>array_column(array_merge(...array_values($page->instance()->checks())),null,'label');
$check=static fn(string $label)=>$checks($page)[$label];
$page->assertSeeHtml('data-piece="trace"')->assertSeeHtml('<li class="domains-panel-step"');
same(['Delayed','warning'],[$check('Payment events')['value'],$check('Payment events')['tone']],'Missing paid listener delays paid orders');
same([null,'danger'],[$check('Background worker')['value'],$check('Background worker')['tone']],'A stopped worker is danger');
Illuminate\Support\Facades\Schema::rename('domains_runtime_turns','saved_runtime_turns');nextRequest();
same('danger',array_column(array_merge(...array_values(Livewire::test(RegistrarAccount::class,['account'=>$enom->server_id])->instance()->checks())),null,'label')['Background worker']['tone'],'An unfinished setup still draws its checks');
Illuminate\Support\Facades\Schema::rename('saved_runtime_turns','domains_runtime_turns');nextRequest();
unset($short,$worker);gc_collect_cycles();gc_mem_caches();
// Open domain alerts: a count row per account that links to the Domains list filtered to those domains.
same('OK',$check('Domain alerts')['value'],'No open domain alerts');
$alerted=Domain::where('sld','registrars-due-placeholder')->sole();
\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::record($alerted,'native_identity_missing',time());
$alerts=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$enom->server_id]);
$row=$checks($alerts)['Domain alerts'];
same(['1','warning'],[$row['value'],$row['tone']],'One domain with an open alert is a warning');
$filtered=Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource::getUrl('index',['filters'=>['server_id'=>['value'=>(string)$enom->server_id],'alerts'=>['isActive'=>true]]]);
$alerts->assertActionVisible(TestAction::make('domain_alerts')->schemaComponent('system_checks','content'))->assertSee('View domains')->assertSeeHtml('href="'.e($filtered).'"');
same([],$checks(Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$silo->server_id]))['Domain alerts']['buttons']??[],'No alerts, no link to them');
unset($alerts,$row);gc_collect_cycles();gc_mem_caches();
// The same alert on a domain whose service still exists: the Service row keeps its value and link, with the cause below in danger.
Route::name('filament.admin.')->prefix($panel->getPath())->group(fn()=>App\Admin\Resources\ServiceResource::registerRoutes($panel));app('router')->getRoutes()->refreshNameLookups();
$serviceUrl=App\Admin\Resources\ServiceResource::getUrl('edit',['record'=>$service->id]);
$fact=Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($alerted->fresh())['Service'];
same(['#'.$service->id,"Customer, order or service missing. The name stays reserved. Don't restore records by hand.",'danger',$serviceUrl],[$fact['value'],$fact['sub'],$fact['tone'],$fact['url']],'A live service keeps its value and link under the alert');
Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$alerted->id])
    ->assertSeeHtml('href="'.e($serviceUrl).'"')->assertSeeInOrder(['Service','#'.$service->id,'Customer, order or service missing']);
$groups=$page->instance()->checks();
expect(!str_contains(json_encode($groups),'Domain editing is ready'),'A site check does not promise edits a registrar account can still block');
expect(in_array('Domain editor',array_column($groups['passing'],'label'),true)&&in_array('Payment events',array_column($groups['failing'],'label'),true),'Failing checks stay apart from passing checks');
// Release completed permission, reminder and system-check components, including closures that capture them.
unset($page,$check,$checks,$groups,$rows);gc_collect_cycles();gc_mem_caches();
}

if ($registrarsPart === 'capacity') {
$capAccount=Account::where('server_id',$enom->server_id)->sole();
$capFacts=\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::class;
same('0 of 1,000',$capFacts::calls($capAccount)['value'],'Absent setting uses the default limit of 1000');
$capKey='domains.enom_test.'.EnomTestSendLimit::account((string)$capAccount->stable_identity).':day';Illuminate\Support\Facades\RateLimiter::increment($capKey,86400,50);
config(['domains.enom_test_sends_per_day'=>50]);
$capPage=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertSee('50 of 50')->assertSee('Limit reached. Try again later.');
same('50 of 50',$capFacts::calls($capAccount)['value'],'Window sends fill the limit');
same(\Paymenter\Extensions\Servers\Domains\Presentation\State::Paused,$capFacts::calls($capAccount)['state'],'Enom calls pause at the limit');
$capPage->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::Paused->label());
config(['domains.enom_test_sends_per_day'=>0]);same('50 of 0',$capFacts::calls($capAccount)['value'],'Zero explicitly refuses all test calls');
foreach([[0,60],[50,0]] as [$dayLimit,$minuteLimit]){
    config(['domains.enom_test_sends_per_day'=>$dayLimit,'domains.enom_test_sends_per_minute'=>$minuteLimit]);
    same('Our test send limit is 0, so no Enom test requests are sent.',$capFacts::calls($capAccount)['sub'],'Zero limit explains that waiting cannot restore capacity');
    $capPage->call('$refresh')->assertSee('Our test send limit is 0, so no Enom test requests are sent.')->assertDontSee('Limit reached. Try again later.');
}
config(['domains.enom_test_sends_per_day'=>0,'domains.enom_test_sends_per_minute'=>60]);
$beforeCap=[DB::table('domains_operations')->count(),EnomTestSendLimit::usage((string)$capAccount->stable_identity)['day']];
foreach(['many',-1] as $invalidCap){
    config(['domains.enom_test_sends_per_day'=>$invalidCap]);
    same('Our test send limit on this site is invalid, so no Enom test requests are sent. Ask your site admin to fix it.',$capFacts::calls($capAccount)['sub'],'Invalid limit explains refusal');
}
same($beforeCap,[DB::table('domains_operations')->count(),EnomTestSendLimit::usage((string)$capAccount->stable_identity)['day']],'Reading bad limit facts changes no requests or counts');
config(['domains.enom_test_sends_per_day'=>50]);
$fault=true;Illuminate\Support\Facades\Event::listen(Illuminate\Cache\Events\RetrievingKey::class,static function($e)use(&$fault){if($fault&&str_starts_with($e->key,'domains.enom_test.')){throw new RuntimeException('Synthetic cache failure');}});
same("Couldn't read our test send count, so no Enom test requests are sent. Try again.",$capFacts::calls($capAccount)['sub'],'Unreadable count has its own cause');
$fault=false;
// A valid persisted Live binding must not fall back to TEST counts or limits when deployment is off.
$liveCapServer=App\Models\Server::create(['name'=>'Synthetic Live count','extension'=>'Domains','type'=>'server','enabled'=>true]);
$liveCap=Account::withVerifiedBindingWrite(fn()=>Account::create(['server_id'=>$liveCapServer->id,'registrar_key'=>'enom','environment'=>'live','stable_identity'=>'live-count-uid']));
$identityEnvironment=config('domains.enom_identity.environment');config(['domains.enom_identity.environment'=>'test']);
$liveCapFacts=$capFacts::calls($liveCap);
same(null,$liveCapFacts['value'],'Unconfigured Live account never reports the TEST count or cap');
expect(str_contains($liveCapFacts['sub'],'Live account setup'),'Missing Live count or cap says what to fix');
config(['domains.enom_identity.environment'=>$identityEnvironment]);

config(['domains.enom_test_sends_per_day'=>'many']);
$capPage->call('$refresh')->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->label())->assertSee('Our test send limit on this site is invalid, so no Enom test requests are sent. Ask your site admin to fix it.');
config(['domains.enom_test_sends_per_day'=>1000]);
unset($capPage);gc_collect_cycles();gc_mem_caches();
Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$silo->server_id])->assertSee('NameSilo test account')->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::NotReadYet->label())
    ->assertSee('Add funds')->assertSeeHtml('https://ote.namesilo.com/cart/add-funds');
Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$off->id])->assertSee('Not connected')->assertSee('Off in Paymenter')->assertDontSee('Add funds');
// Overview has an API connection row; History and an account without setup say the cause in a notice.
$historyViewer=staffUser([Staff::VIEW,Staff::POLICY]);
App\Models\Server::whereKey($silo->server_id)->update(['enabled'=>false]);
$disconnected=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$silo->server_id])->assertSee('Not connected');
same(1,substr_count($disconnected->html(),'Off in Paymenter'),'The connection cause appears once on Overview');
expect(!str_contains(strip_tags((string)$disconnected->instance()->getSubheading()),'Off in Paymenter'),'Overview leaves the connection cause to the API row');
Livewire::actingAs($historyViewer)->test(RegistrarHistory::class,['account'=>$silo->server_id])->assertSuccessful()->assertSee('Off in Paymenter');
App\Models\Server::whereKey($silo->server_id)->update(['enabled'=>true]);
$identityBefore=$silo->getRawOriginal('stable_identity');
DB::table('domains_accounts')->where('id',$silo->id)->update(['stable_identity'=>'broken ciphertext']);
$failed=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$silo->server_id])->assertSee('Connection failed');
same(1,substr_count($failed->html(),'Could not load account settings'),'A failed connection cause appears once on Overview');
expect(!str_contains(strip_tags((string)$failed->instance()->getSubheading()),'Could not load account settings'),'Failed Overview leaves its cause to the API row');
Livewire::actingAs($historyViewer)->test(RegistrarHistory::class,['account'=>$silo->server_id])->assertSuccessful()->assertSee('Could not load account settings');
DB::table('domains_accounts')->where('id',$silo->id)->update(['stable_identity'=>$identityBefore]);
$unset=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$off->id]);
same([1,false],[substr_count($unset->html(),'Off in Paymenter'),str_contains(strip_tags((string)$unset->instance()->getSubheading()),'Off in Paymenter')],'An unconfigured account says the cause once, in its Account notice, not the head');

Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$empty->id])->assertSee('Not connected')->assertDontSee('Check balance');
Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$demo->server_id])->assertSee('Demo NameSilo')->assertSee('Demo');
// Orders paused: by staff, and by an unconfirmed paid request.
DB::table('domains_accounts')->where('server_id',$silo->server_id)->update(['processing_enabled'=>false]);
$ordersOff=Paymenter\Extensions\Servers\Domains\Presentation\State::OrdersPaused->label();
// The head says Orders off, so the Orders row (Off) gives only the actual setup step, the same one the refusal toast names.
$savedCache=config('cache.default');config(['cache.default'=>'array']);$cacheStep='Use a shared cache (database, Redis or Memcached), then try Orders again.';
$pausedHtml=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$silo->server_id])->assertSee($ordersOff)->assertSee($cacheStep)->html();
same(1,substr_count($pausedHtml,$ordersOff)+substr_count($pausedHtml,'Orders are off'),'Orders off shows once on the account page');unset($pausedHtml);
same($cacheStep,\Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions::refusal(new DomainException('Runtime acceptance and shared workers are required.'),'processing',[],(int)$silo->server_id),
    'The Orders refusal names the same setup step as the row');
config(['cache.default'=>$savedCache]);
DB::table('domains_accounts')->where('server_id',$silo->server_id)->update(['processing_enabled'=>true]);
// Admit the second registrar's service too; retain its real request when arranging an uncertain result.
$siloBinding=AccountBindings::binding($silo->fresh());
$siloQuery=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($siloBinding,['com'],'register');
$ports->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::seller($siloBinding,'com',['register','transfer']),
    $ports->readOffers($siloQuery,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
$siloCart=commerceCart($user);commerceAdd($siloCart,$native->product($tlds[1],'register'),placeholderComFixtureName('registrars-held-placeholder.com'));
$checkout($siloCart)->assertHasNoErrors();gc_collect_cycles();gc_mem_caches();
$siloDomain=Domain::where('domain',placeholderComFixtureName('registrars-held-placeholder.com'))->sole();
$siloService=$siloDomain->service;$siloService->update(['status'=>'active']);
$held=Paymenter\Extensions\Servers\Domains\Models\Operation::where('service_id',$siloService->id)->sole();
DB::table('domains_operations')->where('id',$held->id)->update(['state'=>'uncertain']);$held->refresh();
$enomBinding=AccountBindings::binding($enom->fresh());
$enomQuery=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($enomBinding,['com'],'register');
$ports->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::seller($enomBinding,'com',['register','transfer']),
    $ports->readOffers($enomQuery,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
// A paid request waiting for the registrar counts on the Registrar requests row, linked to the open requests, never as the account's state.
Livewire::actingAs($staff)->test(RegistrarSetup::class)->assertDontSee('Request #'.$held->id.' unconfirmed');
Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$silo->server_id])->assertSee('1 open')->assertSeeHtml(e(RegistrarFacts::requestsUrl((int)$silo->server_id,RegistrarFacts::OPEN_REQUESTS)));
// The hold links to the affected request only on the account that owns it.
$accountLinks=static function(int $server)use($staff):array {
    $page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server])->assertSuccessful();
    $links=\Dom\HTMLDocument::createFromString($page->html(),LIBXML_NOERROR)->querySelectorAll('a[href]');
    return array_map(fn($a)=>$a->getAttribute('href'),iterator_to_array($links));
};
$holdUrl=\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices::requestUrl(['request'=>$held->id]);
expect($holdUrl!==null,'The held request has a staff page');
expect(in_array($holdUrl,$accountLinks((int)$silo->server_id),true),'The hold links to its request');
expect(!in_array($holdUrl,$accountLinks((int)$enom->server_id),true),'Other accounts do not link to the hold');
gc_collect_cycles();gc_mem_caches();
DB::table('domains_operations')->where('id',$held->id)->update(['state'=>'succeeded']);
same(['open'=>0,'staff'=>array_fill_keys(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource::NEEDS_STAFF,0),
    'statuses'=>array_fill_keys(\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::OPEN_REQUESTS,0)],
    \Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::requests($silo->server_id),'Finished requests leave the count');
DB::table('domains_operations')->where('id',$held->id)->update(['state'=>'uncertain']);
// Check balance: a failed read and the one-minute wait use the new toasts.
Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$enom->server_id])->callAction('checkBalance')->assertNotified(RegistrarAccount::BALANCE_UNCHECKED);
Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$enom->server_id])->callAction('checkBalance')->assertNotified('Wait a minute before checking again.');
// Pause orders, then the Resume orders button and dialog (runtime-worker covers the resume write on a full install).
Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])
    ->callAction(setupAction('processing',(int)$enom->server_id))->assertNotified();
same(false,(bool)Account::findOrFail($enom->id)->processing_enabled,'The switch needs no Reason or tick box');
// Without runtime acceptance the page refuses to resume and the account stays paused.
Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertSee($ordersOff)
    ->mountAction(setupAction('processing',(int)$enom->server_id))
    ->tap(fn($t)=>same(['Turn on registrar requests?',''],[$t->instance()->getMountedAction()->getModalHeading(),trim(strip_tags((string)$t->instance()->getMountedAction()->getModalDescription()))],'A TEST account spends nothing, so its turn-on dialog has no body'))
    ->callMountedAction()->assertHasNoActionErrors()->assertNotified("Couldn't save");
same(false,(bool)Account::findOrFail($enom->id)->processing_enabled,'A refused resume keeps orders paused');
// The dialog says that waiting work returns to the queue only when some waits.
$turnOn=static fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::turnOn(Account::findOrFail($enom->id));
DB::beginTransaction();$requests=DB::table('domains_operations')->where('server_id',$enom->server_id);
(clone $requests)->update(['state'=>'completed','safe_code'=>null]);same(null,$turnOn(),'With nothing waiting the TEST dialog stays empty');
(clone $requests)->limit(1)->update(['state'=>'queued']);expect($turnOn()!==null,'A queued request adds the waiting line');
(clone $requests)->update(['state'=>'held','safe_code'=>'processing']);expect($turnOn()!==null,'A paid order held while requests were off adds it too');
DB::rollBack();
Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>999999])->assertNotFound();
Livewire::actingAs(staffUser([]))->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertForbidden();
}

if ($registrarsPart === 'features') {
// Corrupt saved identity must leave both modes and credential repair reachable.
$savedIdentity=$enom->getRawOriginal('stable_identity');
$liveBinding=new AccountBinding('enom',(int)$enom->server_id,Environment::Live,$enom->stable_identity);
DB::table('domains_accounts')->where('id',$enom->id)->update(['stable_identity'=>'broken ciphertext']);
foreach(['test','live'] as $mode){
    DB::table('domains_accounts')->where('id',$enom->id)->update(['environment'=>$mode]);
    config(['domains.enom_identity.environment'=>$mode,'domains.enom_writes.registration'=>true,'domains.enom_live.renewal'=>true,'domains.enom_live.management'=>true]);
    $page=Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertSuccessful()
        ->assertActionVisible(setupAction('configure',(int)$enom->server_id));
    foreach(['live_renewal','live_management'] as $name){
        $page->assertActionDoesNotExist(setupAction($name,(int)$enom->server_id));
    }
    $page->assertSee('Restore the API connection first.');
    same(1,\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\BalanceForecast::for(Account::findOrFail($enom->id),$clock->now())['unknown'],'Unreadable identity keeps the due renewal cost unknown');
}
unset($page);gc_collect_cycles();gc_mem_caches();
// A live fingerprint must match the restored identity and live environment.
DB::table('domains_accounts')->where('id',$enom->id)->update(['stable_identity'=>$savedIdentity,'account_fingerprint'=>$liveBinding->fingerprint,
    'identity_fingerprint'=>hash('sha256',json_encode(['enom','live',$enom->stable_identity],JSON_THROW_ON_ERROR))]);
same(Environment::Live,\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::findOrFail($enom->id))->environment,'Healthy inverse uses a valid live binding');
same($liveBinding->fingerprint,\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::findOrFail($enom->id))->fingerprint,'Healthy inverse fingerprint matches live identity');
Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertSuccessful()->assertDontSee('Restore the API connection first.');
// No row names an internal setting, except Transfers, which names the deployment setting its switch needs.
$checklist=fn()=>array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup(Account::findOrFail($enom->id),['label'=>'Active','reason'=>null]),null,'label');
$noKeys=function()use($checklist,$enom){foreach([...array_values($checklist()),...array_merge(...array_values(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::system())),\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::runtime(Account::findOrFail($enom->id))] as $row){
    expect($row['label']==='Transfers (Experimental)'||!preg_match('/domains\.|_[a-z]+_|site config/',($row['cause']??'').' '.($row['help']??'')),'No setting name in '.$row['label'].': '.($row['cause']??'').' '.($row['help']??''));}};
$site='https://billing.example.com';config(['app.url'=>$site,'domains.enom_live.site'=>$site,'domains.enom_live.catalogue'=>false,'domains.enom_live.accounts'=>[]]);
same(['Not available yet',null],[$checklist()['Renewals']['value'],$checklist()['Renewals']['action']],'Live with no opt-in shows no switch');same(['Not available yet',null],[$checklist()['Transfers (Experimental)']['value'],$checklist()['Transfers (Experimental)']['action']],'Live transfers with no deployment approval or saved opt-in show no switch');$noKeys();
config(['domains.enom_live.catalogue'=>true]);$noKeys();
config(['domains.enom_live.accounts'=>[$enom->stable_identity=>['fingerprint'=>$liveBinding->fingerprint]]]);DB::table('domains_accounts')->where('id',$enom->id)->update(['live_site'=>$site,'processing_enabled'=>false]);
// Verified Live credentials and a saved site do not replace current activation.
$bindings->configure((int)$enom->server_id,'enom',Environment::Live,['token'=>$enom->stable_identity]);
$liveEvidence=['fingerprint'=>$liveBinding->fingerprint,'site'=>$site,'confirmed_on'=>$clock->now()->format('Y-m-d'),
    'reference'=>'synthetic-live-orders','sha256'=>str_repeat('a',64),'currency'=>'USD','complete_history'=>true];
config(['domains.enom_live.accounts.'.$enom->stable_identity.'.evidence'=>$liveEvidence]);
$activationClass=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\EnomLiveActivation::class;
$assertOff=function(string $state)use($bindings,$enom,$liveBinding,$activationClass,$checklist):void {
    same('matched',$bindings->configurationStatus((int)$enom->server_id),$state.' approval keeps verified credentials and the saved site');
    expect(!$activationClass::current($liveBinding),$state.' approval is not current');
    $requests=$checklist()['Registrar requests'];
    same(['Off','processing'],[$requests['value'],$requests['action']],$state.' approval leaves requests off with the one switch');
    expect(trim((string)$requests['cause'])!=='',$state.' approval names what Off means or what blocks it');
};
$assertOff('Missing');gc_collect_cycles();gc_mem_caches();
$activation=App\Models\Server::findOrFail($enom->server_id)->settings()->firstOrNew(['key'=>$activationClass::KEY]);
$approve=static function(string $approvedSite)use($activation,$liveBinding):void {
    $activation->encrypted=true;$activation->type='string';$activation->value=json_encode(['fingerprint'=>$liveBinding->fingerprint,'environment'=>'live','login'=>'','site'=>$approvedSite,'evidence'=>str_repeat('0',64)],JSON_THROW_ON_ERROR);$activation->save();
};
$approve($site);expect($activationClass::current($liveBinding),'The saved approval names this account, mode, login and site');
config(['domains.enom_live.accounts.'.$enom->stable_identity.'.evidence.sha256'=>str_repeat('b',64)]);
expect($activationClass::current($liveBinding),'Changed proof alone never withdraws the approval');
// Each state of the page around the switch, by its keys: the head's tone, the switch, the link to this account's open requests and the failing System checks.
$tlds=\Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource::class;
Route::name('filament.admin.')->prefix($panel->getPath())->group(fn()=>$tlds::registerRoutes($panel));app('router')->getRoutes()->refreshNameLookups();
$tone=static fn(string $state)=>constant(\Paymenter\Extensions\Servers\Domains\Presentation\State::class.'::'.$state)->tone(\Paymenter\Extensions\Servers\Domains\Presentation\Reader::Staff)->value;
$switchPage=static function(?App\Models\User $staff=null)use($admin,$enom,$tlds):array {
    $page=Livewire::actingAs($staff??$admin)->test(RegistrarAccount::class,['account'=>$enom->server_id]);$html=$page->html();
    preg_match('/data-domains-tone="([a-z_-]+)"[^>]*data-domains-key="status"/',(string)$page->instance()->getSubheading(),$head);
    preg_match('/role="switch"[^>]*aria-checked="(true|false)"[^>]*aria-label="Registrar requests"/',$html,$switch);
    // The fixture moved the site address, so the link is compared from its path on.
    $link=e((string)strstr((string)RegistrarFacts::requestsUrl((int)$enom->server_id,RegistrarFacts::OPEN_REQUESTS),'/admin/'));
    return ['head'=>$head[1]??null,'switch'=>$switch[1]??null,'open'=>substr_count($html,$link)>0&&str_contains($html,'aria-label="'.($open=RegistrarFacts::requests((int)$enom->server_id)['open']).' open registrar '.($open===1?'request':'requests').'"'),
        'notice'=>str_contains($html,'sales-cause'),'choose'=>str_contains($html,e((string)strstr($tlds::getUrl('index',['account'=>$enom->server_id]),'/admin/'))),
        'checks'=>array_column($page->instance()->checks()['failing'],'label'),'id'=>str_contains($html,AccountBindings::binding(Account::findOrFail($enom->id))->fingerprint)];
};
$savedOn=static fn(bool $on)=>DB::table('domains_accounts')->where('id',$enom->id)->update(['processing_enabled'=>$on]);
$shown=static fn(array $page)=>[$page['head'],$page['switch'],$page['open'],$page['id']];
$savedOn(true);$on=$switchPage();same([$tone('Active'),'true',true,true],$shown($on),'Live on: the head is Active, the switch is on and the count links to the requests');
expect(in_array('Transfers',$on['checks'],true),'An answer that says nothing about transfers is a failing System check, and requests stay on');
same([false,true,false],[$on['notice'],$on['choose'],$switchPage(staffUser([Staff::VIEW]))['choose']],'With no TLD selected the Sales section has no notice, and the TLDs row links to the list for staff who can set up sales');
expect(!str_contains(Livewire::actingAs($admin)->test(RegistrarHistory::class,['account'=>$enom->server_id])->html(),'registrar-status'),'With no TLD selected the History tab adds no notice either');
$history=['timezone'=>'America/Los_Angeles','lag'=>60,'retention'=>86400];config(['domains.enom_live.accounts.'.$enom->stable_identity.'.evidence.history.transfer'=>$history]);
expect(!in_array('Transfers',$switchPage()['checks'],true),'With the transfer answer the check goes');
$entry='domains.enom_live.accounts.'.$enom->stable_identity;$saved=config($entry);config(['domains.enom_live.transfer'=>true,$entry.'.daily_spend_limit_usd'=>'25.00']);
$money=static fn(bool $answered)=>$activationClass::charges(Account::findOrFail($enom->id),$answered);
expect($money(true)!==$money(false),'The charge line names transfers only when the recorded reply covers them');config(['domains.enom_live.transfer'=>null,$entry=>$saved]);
config(['domains.enom_live.accounts.'.$enom->stable_identity.'.evidence'=>$liveEvidence]);
$savedOn(false);same([$tone('OrdersPaused'),'false',true,true],$shown($switchPage()),'Live off: the head says requests are off and the count still links');
$savedOn(true);$approve('https://elsewhere.example.invalid');$reads=$switchPage();
same([$tone('OrdersPaused'),'false',true,true],$shown($reads),'Saved on but reading off shows as off');
Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertActionExists(TestAction::make('processing_'.$enom->server_id)->schemaComponent('sheet','content'));
$activation->delete();same([$tone('OrdersPaused'),'false',true,true],$shown($switchPage()),'Never turned on: off, with the Live account ID to copy');
$stops=$activationClass::problems(Account::findOrFail($enom->id),$activationClass::features($liveBinding));
expect(in_array(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveActivation::LIMITS,$stops,true),'Missing daily limits stop the switch with the site admin\'s step');
$siteOff=array_map(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveActivation::siteOff(...),['catalogue','registration','management','renewal','transfer']);
same([1,3],[count(array_unique(array_slice($siteOff,0,3))),count(array_unique($siteOff))],'A Live feature the site has not turned on is asked for by name: sales, renewals or transfers');
same($stops[0],\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::turnOn(Account::findOrFail($enom->id)),'A stopped turn-on dialog gives the first reason alone, with no money line');
$listed=config('domains.enom_live.accounts');config(['domains.enom_live.accounts'=>[]]);$unlisted=$switchPage();
same(['false',true,['Site setup']],[$unlisted['switch'],$unlisted['id'],array_values(array_intersect(['Transfers','Site setup'],$unlisted['checks']))],'An account outside the site\'s list stays off, shows its ID, fails Site setup and has no answer check');
expect(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::turnOn(Account::findOrFail($enom->id))!==$stops[0],'An unlisted account asks to be added, not for limits alone');
config(['domains.enom_live.accounts'=>$listed]);$savedOn(false);$approve($site);
$approve('https://elsewhere.example.invalid');$assertOff('Another site\'s');gc_collect_cycles();gc_mem_caches();$activation->delete();
same(['Off',null],[$checklist()['Renewals']['value'],$checklist()['Renewals']['action']],'A Live feature has no switch before requests are approved');
same($checklist()['Renewals']['cause'],$checklist()['DNS, nameservers and contacts']['cause'],'Before requests are on, the DNS row gives the same first step as the Renewals row');
$page=Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertSee($checklist()['Renewals']['cause'])
    ->assertSee('Managed domains waiting')->assertSee('Open domain')->assertDontSee('attention while this is off')->assertActionDoesNotExist(setupAction('live_renewal',(int)$enom->server_id));
\Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions::setup((int)$enom->server_id,$page->instance()->reviewStamp,'live_renewal')->getActionFunction()([],$page->instance());
same(0,App\Models\Server::findOrFail($enom->server_id)->settings()->where('key','domains_enom_live_renewal')->count(),'A Live switch with empty form data creates no acceptance');
unset($page);gc_collect_cycles();gc_mem_caches();
// A copy of another site. The switch row and Site setup name the first site. A row the copy stops keeps its word alone, and Balance its time, with nothing to press.
$attempted=json_encode(['source'=>'manual','attempted_at'=>$clock->now()->getTimestamp(),'last_error_code'=>'configuration_unavailable','amount'=>null,'currency'=>null,'read_at'=>null],JSON_THROW_ON_ERROR);
DB::table('domains_accounts')->where('id',$enom->id)->update(['balance_observation'=>$attempted]);
$rowParts=static function()use($admin,$enom):array {
    \Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads::end();$page=Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id]);$parts=[];
    foreach(explode('wire:partial="schema-component::content.',$page->html()) as $part){$parts[(string)strtok($part,'"')]=$part;}
    $setup=collect($page->instance()->checks()['failing'])->firstWhere('label','Site setup');
    return [$parts,(string)($setup['cause']??'')];
};
$line=static fn(array $parts,string $key)=>preg_match('/data-piece="sub">([^<]*)</',$parts[$key]??'',$m)?trim($m[1]):null;
[$own]=$rowParts();
DB::table('domains_accounts')->where('id',$enom->id)->update(['live_site'=>'https://first.example.invalid']);[$copy,$setup]=$rowParts();
expect(str_contains($copy['sheet.account.switch-orders']??'','first.example.invalid')&&str_contains($setup,'first.example.invalid'),'On a copy the switch row and Site setup name the first site');
config(['domains.enom_live.accounts'=>[]]);[$bare,$bareSetup]=$rowParts();config(['domains.enom_live.accounts'=>$listed]);
expect(str_contains($bare['sheet.account.switch-orders']??'','first.example.invalid')&&str_contains($bareSetup,'first.example.invalid'),'A copy that lists no Live account still names the first site in both rows');unset($bare);
same([],array_values(array_filter(['sheet.account.row-api-connection','sheet.account.row-api-calls','sheet.sales.row-transfers-experimental','sheet.renewal.row-renewals','sheet.renewal.switch-dns','sheet.usage.balance'],
    static fn(string $key)=>!isset($copy[$key])||str_contains($copy[$key],'<button')||($key!=='sheet.usage.balance'&&$line($copy,$key)!==null))),'On a copy each stopped row shows its word alone, with nothing to press');
expect($line($copy,'sheet.usage.balance')!==null&&$line($copy,'sheet.usage.balance')!==$line($own,'sheet.usage.balance')&&str_ends_with((string)$line($own,'sheet.usage.balance'),(string)$line($copy,'sheet.usage.balance')),
    'On a copy Balance keeps the time of its last attempt and drops the step');
expect(!str_contains($copy['sheet.account.row-api-user']??'<button','<button'),'On a copy the API user has no Edit');
DB::table('domains_accounts')->where('id',$enom->id)->update(['live_site'=>$site,'balance_observation'=>null]);unset($own,$copy);gc_collect_cycles();gc_mem_caches();
DB::table('domains_accounts')->where('id',$enom->id)->update(['environment'=>'test','live_site'=>null,'account_fingerprint'=>(new AccountBinding('enom',(int)$enom->server_id,Environment::Test,$enom->stable_identity))->fingerprint,
    'identity_fingerprint'=>hash('sha256',json_encode(['enom','test',$enom->stable_identity],JSON_THROW_ON_ERROR))]);
$bindings->configure((int)$enom->server_id,'enom',Environment::Test,['token'=>$enom->stable_identity]);
config(['domains.enom_identity.environment'=>'test','domains.enom_writes.renewal'=>true,'domains.enom_catalogue.enabled'=>false]);$noKeys();
same('Not available yet',$checklist()['Transfers (Experimental)']['value'],'TEST site off shows no switch');
config(['domains.enom_catalogue.enabled'=>true,'domains.enom_writes.transfer'=>true]);$noKeys();
same(['Off','test_transfer'],[$checklist()['Transfers (Experimental)']['value'],$checklist()['Transfers (Experimental)']['action']],'TEST transfers get a real switch once the site allows them');
// Ready Off shapes explain the pause and retain the existing turn-on actions.
config(['domains.enom_writes.management'=>true]);
$offRows=$checklist();
// DNS, nameservers and contacts reaches customers, so its switch asks first, as Orders and Renewals do.
$popups=(new ReflectionClassConstant(\Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions::class,'POPUPS'))->getValue();
same(['DNS, nameservers and contacts','DNS, nameservers and contacts'],[$popups['test_management']??null,$popups['live_management']??null],'The DNS, nameservers and contacts switch asks first');
foreach(['Renewals'=>'test_renewal','DNS, nameservers and contacts'=>'test_management','Registrar requests'=>'processing'] as $label=>$action){
    same(['Off',$action],[$offRows[$label]['value'],$offRows[$label]['action']],$label.' keeps its switch');
    expect($label==='Renewals'||trim($offRows[$label]['cause']??'')!=='',$label.' explains the pause');
    // The row stays one plain line; System checks lists the managed domains that wait.
    same([null,1],[$offRows[$label]['tone'],$offRows[$label]['paused']['count']??null],$label.' leaves its managed domain to System checks');
}
// The rows already say Off. Staff who can turn DNS on read what Transfers says, who turned it off. Staff who can't read whom to ask.
$acting=Auth::user();$dnsLine=static function(App\Models\User $as)use($checklist):array {Auth::login($as);$rows=$checklist();return [$rows['DNS, nameservers and contacts']['cause'],$rows['Transfers (Experimental)']['cause']];};
[$mine,$transfers]=$dnsLine($admin);[$theirs]=$dnsLine(staffUser([Staff::VIEW]));$acting===null?Auth::logout():Auth::login($acting);
same([true,true],[$mine===$transfers,trim((string)$theirs)!==''&&$theirs!==$mine],'An Off DNS switch names who turned it off, or whom to ask');
$pausedChecks=\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::pausedChecks($offRows);
same(1,count($pausedChecks),'One System checks row covers every Off switch');$waiting=$pausedChecks[0];
same(['1','warning','Open domain'],[$waiting['value'],$waiting['tone'],$waiting['buttons'][0]->getLabel()],'System checks names the waiting domain and the Off switches');
expect(str_ends_with((string)$waiting['buttons'][0]->getUrl(),'/'.Domain::where('server_id',$enom->server_id)->sole()->id),'The paused domain links to its page');
// One Off switch reads as a plural name, and several domains link to the account's list.
$oneOff=\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::pausedChecks([['label'=>'Renewals','paused'=>['count'=>2,'domain'=>null,'server'=>(int)$enom->server_id]]])[0];
same(['2','Renewals are off.','View domains'],[$oneOff['value'],$oneOff['cause'],$oneOff['buttons'][0]->getLabel()],'One Off switch says Renewals are off');unset($pausedChecks,$waiting,$oneOff);
same('Not available yet',$siloRows()['Renewals']['value'],'Legacy NameSilo cannot enable renewal billing without sending');
$siloLive=App\Models\Server::create(['name'=>'Synthetic Live NameSilo','extension'=>'Domains','type'=>'server','enabled'=>true]);
$siloLiveReview=new StaffSettingsReview($admin->id,(int)$siloLive->id,null,'configure',
    StaffSettingsReview::ticket($admin->id,(int)$siloLive->id,null,'configure',StaffSettingsReview::stamp((int)$siloLive->id,null)),
    'Synthetic Live NameSilo account setup');
$bindings->configure((int)$siloLive->id,'namesilo',Environment::Live,['token'=>'synthetic-live-namesilo-orders'],$siloLiveReview);
same('matched',$bindings->configurationStatus((int)$siloLive->id),'A Live NameSilo account no site has bound can be set up');
$siloLiveRows=array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup(Account::where('server_id',$siloLive->id)->sole(),['label'=>'Active','reason'=>null]),null,'label');
same(['Off','processing'],[$siloLiveRows['Registrar requests']['value'],$siloLiveRows['Registrar requests']['action']],'Live NameSilo uses the same switch');
foreach(['invoices','customer credit','Auto Pay','paid renewals'] as $effect){expect(str_contains($offRows['Renewals']['help'],$effect),'Renewals explains '.$effect);}
$testBinding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::findOrFail($enom->id));
$review=new StaffSettingsReview($admin->id,(int)$enom->server_id,null,'test_renewal',StaffSettingsReview::ticket($admin->id,(int)$enom->server_id,null,'test_renewal',StaffSettingsReview::stamp((int)$enom->server_id,null)),'Approve test renewal setup');
(new Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts($testBinding))->review('renewal',$review,['accept'=>true,'verified'=>true]);
fixtureRules((int)$enom->server_id,['late_renewal'=>true]);
expect(!isset($checklist()['Late renewal']),'An account that can renew late says nothing about the site switch');
fixtureRules((int)$enom->server_id,['late_renewal'=>false]);
// Managed domains wait on the account's own switches alone; the summary counts them once.
$domain=Domain::where('server_id',$enom->server_id)->sole();
Domain::create(['server_id'=>$domain->server_id,'registrar_key'=>'enom','account_fingerprint'=>Account::findOrFail($enom->id)->account_fingerprint,
    'domain'=>'registrars-future.com','sld'=>'registrars-future','tld'=>'com','user_id'=>$domain->user_id,'service_id'=>990001,'status'=>'active','billing_managed'=>true,
    'provider_expires_at'=>$clock->now()->modify('+200 days')->format('Y-m-d')]);
$orders=$checklist()['Registrar requests'];$listUrl=Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource::getUrl('index',['filters'=>['server_id'=>['value'=>(string)$enom->server_id]]]);
same(['Off',2],[$orders['value'],$orders['paused']['count']??null],'Orders counts every managed domain');
$waiting=\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::pausedChecks([$orders])[0];
same(['2',$listUrl],[$waiting['value'],$waiting['buttons'][0]->getUrl()],'The check links the account list');
unset($orders,$waiting);


// Completed render cases retain cyclic Filament schemas; release them before the action cases.
unset($page,$offRows);gc_collect_cycles();gc_mem_caches();
}

if ($registrarsPart === 'dns') {
// Real Livewire actions prove permissions, reviewed settings persistence and audit together.

// Retired account defaults have no field; the site owns new-domain DNS.
// The full fixture installation already owns the DNS-template schemas.
// Global pricing saves reload Paymenter settings; keep this branding fixture in the same persisted source.
App\Models\Setting::updateOrCreate(['key'=>'company_name','settingable_type'=>null,'settingable_id'=>null],['type'=>'string','encrypted'=>false,'value'=>'Example Hosting']);
config(['settings.company_name'=>'Example Hosting','app.name'=>'Generic app']);
$template=DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Models\DnsTemplate::create(['name'=>'Shared registration DNS','enabled'=>true,
    'nameservers'=>['ns1.provider.example','ns2.provider.example'],
    'edited_by'=>$admin->id,'reason'=>'Synthetic registration template']));
$action=TestAction::make('new_domain_dns_'.$enom->server_id)->schemaComponent('sheet','content');
Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertActionDoesNotExist($action);
Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertActionDoesNotExist($action)->assertDontSee('None: keep registrar defaults');

}

$nativeSuccessful=true;echo "Registrars ".$registrarsPart." checks passed\n";
