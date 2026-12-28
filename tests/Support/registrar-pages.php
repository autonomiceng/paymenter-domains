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
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, BalanceReads, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts,StaffSettingsReview};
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
$note=$cell('note',$enom->server_id)->getState();
expect(str_starts_with($note,\Paymenter\Extensions\Servers\Domains\Presentation\State::LowBalance->label())&&str_contains($note,'.com'),'Low balance leads the note, then the TLD that is not for sale: '.$note);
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
// The account page is not found for another id and refused to staff without Domains access.
Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>999999])->assertNotFound();
Livewire::actingAs(staffUser([]))->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertForbidden();
// Release the completed table before building the account forms.
unset($list,$rows,$cell);gc_collect_cycles();gc_mem_caches();
}

if ($registrarsPart === 'features') {
// Corrupt saved identity must leave both modes and credential repair reachable.
$savedIdentity=$enom->getRawOriginal('stable_identity');
$liveBinding=new AccountBinding('enom',(int)$enom->server_id,Environment::Live,$enom->stable_identity);
DB::table('domains_accounts')->where('id',$enom->id)->update(['stable_identity'=>'broken ciphertext']);
foreach(['test','live'] as $mode){
    DB::table('domains_accounts')->where('id',$enom->id)->update(['environment'=>$mode]);
    config(['domains.enom_identity.environment'=>$mode]);
    $page=Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertSuccessful()
        ->assertActionVisible(setupAction('configure',(int)$enom->server_id));
    same(1,\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\BalanceForecast::for(Account::findOrFail($enom->id),$clock->now())['unknown'],'Unreadable identity keeps the due renewal cost unknown');
}
unset($page);gc_collect_cycles();gc_mem_caches();
// A live fingerprint must match the restored identity and live environment.
DB::table('domains_accounts')->where('id',$enom->id)->update(['stable_identity'=>$savedIdentity,'account_fingerprint'=>$liveBinding->fingerprint,
    'identity_fingerprint'=>hash('sha256',json_encode(['enom','live',$enom->stable_identity],JSON_THROW_ON_ERROR))]);
same(Environment::Live,\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::findOrFail($enom->id))->environment,'Healthy inverse uses a valid live binding');
same($liveBinding->fingerprint,\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::findOrFail($enom->id))->fingerprint,'Healthy inverse fingerprint matches live identity');
Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertSuccessful()->assertDontSee('Restore the API connection first.');
// A row names a setting only where the server's owner must set it, and then says so. Staff have a control for everything else.
$checklist=fn()=>array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup(Account::findOrFail($enom->id),['label'=>'Active','reason'=>null]),null,'label');
$noKeys=function()use($checklist,$enom){foreach([...array_values($checklist()),...array_merge(...array_values(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::system())),\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::runtime(Account::findOrFail($enom->id))] as $row){
    expect(!preg_match('/domains\.|_[a-z]+_|site config/',preg_replace('/(?:Set|Add|Check) [^.]*domains\.[a-z_.]+ in the server config\b/','',($row['cause']??'')).' '.($row['help']??'')),'No setting name in '.$row['label'].': '.($row['cause']??'').' '.($row['help']??''));}};
$site='https://billing.example.com';config(['app.url'=>$site,'domains.enom_live.accounts'=>[]]);
$noKeys();
$noKeys();
config(['domains.enom_live.accounts'=>[$enom->stable_identity=>['fingerprint'=>$liveBinding->fingerprint,'daily_call_cap'=>1000,'daily_spend_limit_usd'=>'25.00']]]);DB::table('domains_accounts')->where('id',$enom->id)->update(['live_site'=>$site,'processing_enabled'=>false]);
// Verified Live credentials and a saved site do not replace current activation.
$bindings->configure((int)$enom->server_id,'enom',Environment::Live,['token'=>$enom->stable_identity]);
$liveEvidence=['fingerprint'=>$liveBinding->fingerprint,'site'=>$site,'confirmed_on'=>$clock->now()->format('Y-m-d'),
    'reference'=>'synthetic-live-orders','sha256'=>str_repeat('a',64),'currency'=>'USD','complete_history'=>true];
config(['domains.enom_live.accounts.'.$enom->stable_identity.'.evidence'=>$liveEvidence]);
$activationClass=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveApproval::class;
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
$answer='domains.enom_live.accounts.'.$enom->stable_identity.'.evidence';$recorded=config($answer);config([$answer=>null]);
expect(in_array('Transfers',$switchPage()['checks'],true),'With the whole answer gone while requests are on, the check says why no transfer goes out');config([$answer=>$recorded]);
$money=static fn(bool $answered)=>$activationClass::charges(Account::findOrFail($enom->id),$answered);
expect($money(true)!==$money(false),'The charge line names transfers only when the recorded reply covers them');
config(['domains.enom_live.accounts.'.$enom->stable_identity.'.evidence'=>$liveEvidence]);
$savedOn(false);same([$tone('OrdersPaused'),'false',true,true],$shown($switchPage()),'Live off: the head says requests are off and the count still links');
$savedOn(true);$approve('https://elsewhere.example.invalid');$reads=$switchPage();
same([$tone('OrdersPaused'),'false',true,true],$shown($reads),'Saved on but reading off shows as off');
Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])->assertActionExists(TestAction::make('processing_'.$enom->server_id)->schemaComponent('sheet','content'));
$activation->delete();same([$tone('OrdersPaused'),'false',true,true],$shown($switchPage()),'Never turned on: off, with the Live account ID to copy');
$limit='domains.enom_live.accounts.'.$enom->stable_identity.'.daily_spend_limit_usd';config([$limit=>null]);
$stops=$activationClass::problems(Account::findOrFail($enom->id),$activationClass::features($liveBinding));
expect(in_array(\Paymenter\Extensions\Servers\Domains\Registrars\Contract\SiteSettingMissing::limits('enom')->getMessage(),$stops,true),'Missing daily limits stop the switch with what is missing and where it is set');
same($stops[0],\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::turnOn(Account::findOrFail($enom->id)),'A stopped turn-on dialog gives the first reason alone, with no money line');
config([$limit=>'25.00']);$listed=config('domains.enom_live.accounts');config(['domains.enom_live.accounts'=>[]]);$unlisted=$switchPage();
same(['false',true,['Site setup']],[$unlisted['switch'],$unlisted['id'],array_values(array_intersect(['Transfers','Site setup'],$unlisted['checks']))],'An account outside the site\'s list stays off, shows its ID, fails Site setup and has no answer check');
expect(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::turnOn(Account::findOrFail($enom->id))!==$stops[0],'An unlisted account asks to be added, not for limits alone');
config(['domains.enom_live.accounts'=>$listed]);$savedOn(false);$approve($site);
$approve('https://elsewhere.example.invalid');$assertOff('Another site\'s');gc_collect_cycles();gc_mem_caches();$activation->delete();
$page=Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id])
    ->assertSee('Managed domains waiting')->assertSee('Open domain')->assertDontSee('attention while this is off');
unset($page);gc_collect_cycles();gc_mem_caches();
// A copy of another site. The switch row and Site setup name the first site. A row the copy stops keeps its word alone, and Balance its time, with nothing to press.
$attempted=json_encode(['source'=>'manual','attempted_at'=>$clock->now()->getTimestamp(),'last_error_code'=>'configuration_unavailable','amount'=>null,'currency'=>null,'read_at'=>null],JSON_THROW_ON_ERROR);
DB::table('domains_accounts')->where('id',$enom->id)->update(['balance_observation'=>$attempted]);
$rowParts=static function()use($admin,$enom):array {
    \Paymenter\Extensions\Servers\Domains\Support\AccountPageReads::end();$page=Livewire::actingAs($admin)->test(RegistrarAccount::class,['account'=>$enom->server_id]);$parts=[];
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
same([],array_values(array_filter(['sheet.api.row-api-connection','sheet.api.row-api-calls','sheet.usage.balance'],
    static fn(string $key)=>!isset($copy[$key])||str_contains($copy[$key],'<button')||($key!=='sheet.usage.balance'&&$line($copy,$key)!==null))),'On a copy each stopped row shows its word alone, with nothing to press');
expect($line($copy,'sheet.usage.balance')!==null&&$line($copy,'sheet.usage.balance')!==$line($own,'sheet.usage.balance')&&str_ends_with((string)$line($own,'sheet.usage.balance'),(string)$line($copy,'sheet.usage.balance')),
    'On a copy Balance keeps the time of its last attempt and drops the step');
expect(!str_contains($copy['sheet.api.row-api-credentials']??'<button','<button'),'On a copy the API credentials have no Edit');
DB::table('domains_accounts')->where('id',$enom->id)->update(['live_site'=>$site,'balance_observation'=>null]);unset($own,$copy);gc_collect_cycles();gc_mem_caches();
DB::table('domains_accounts')->where('id',$enom->id)->update(['environment'=>'test','live_site'=>null,'account_fingerprint'=>(new AccountBinding('enom',(int)$enom->server_id,Environment::Test,$enom->stable_identity))->fingerprint,
    'identity_fingerprint'=>hash('sha256',json_encode(['enom','test',$enom->stable_identity],JSON_THROW_ON_ERROR))]);
$bindings->configure((int)$enom->server_id,'enom',Environment::Test,['token'=>$enom->stable_identity]);
config(['domains.enom_identity.environment'=>null]);$noKeys();
config(['domains.enom_identity.environment'=>'test']);$noKeys();
// Registrations can't be off by site config: a site that still carries the old settings shows the same page and keeps the same gate.
$plain=$checklist();config(['domains.enom_writes.registration'=>false,'domains.enom_catalogue.enabled'=>false]);
same(json_encode($plain),json_encode($checklist()),'On a Test site the old site settings change nothing on the page');
expect(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSales::enabled(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::findOrFail($enom->id))),'On a Test site no site setting turns registrations off');
config(['domains.enom_writes'=>null,'domains.enom_catalogue'=>null]);unset($plain);
// Ready Off shapes explain the pause and retain the existing turn-on actions.
$offRows=$checklist();
$label='Registrar requests';
same(['Off','processing'],[$offRows[$label]['value'],$offRows[$label]['action']],$label.' keeps its switch');
expect(trim($offRows[$label]['cause']??'')!=='',$label.' explains the pause');
// The row stays one plain line; System checks lists the managed domains that wait.
same([null,1],[$offRows[$label]['tone'],$offRows[$label]['paused']['count']??null],$label.' leaves its managed domain to System checks');
$pausedChecks=\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::pausedChecks($offRows);
same(1,count($pausedChecks),'One System checks row covers the Off switch');$waiting=$pausedChecks[0];
same(['1','warning','Open domain'],[$waiting['value'],$waiting['tone'],$waiting['buttons'][0]->getLabel()],'System checks names the waiting domain and the Off switches');
expect(str_ends_with((string)$waiting['buttons'][0]->getUrl(),'/'.Domain::where('server_id',$enom->server_id)->sole()->id),'The paused domain links to its page');
unset($pausedChecks,$waiting);
$siloLive=App\Models\Server::create(['name'=>'Synthetic Live NameSilo','extension'=>'Domains','type'=>'server','enabled'=>true]);
$siloLiveReview=new StaffSettingsReview($admin->id,(int)$siloLive->id,null,'configure',
    StaffSettingsReview::ticket($admin->id,(int)$siloLive->id,null,'configure',StaffSettingsReview::stamp((int)$siloLive->id,null)),
    'Synthetic Live NameSilo account setup');
$bindings->configure((int)$siloLive->id,'namesilo',Environment::Live,['token'=>'synthetic-live-namesilo-orders'],$siloLiveReview);
same('matched',$bindings->configurationStatus((int)$siloLive->id),'A Live NameSilo account no site has bound can be set up');
$siloLiveRows=array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup(Account::where('server_id',$siloLive->id)->sole(),['label'=>'Active','reason'=>null]),null,'label');
same(['Off','processing'],[$siloLiveRows['Registrar requests']['value'],$siloLiveRows['Registrar requests']['action']],'Live NameSilo uses the same switch');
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

$nativeSuccessful=true;echo "Registrars ".$registrarsPart." checks passed\n";
