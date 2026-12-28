<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/adoption-confirm.php';
require_once __DIR__.'/Support/observation-work.php';
use Livewire\Livewire;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\AdoptDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Domain};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\{AdoptionCommit, AdoptionReader, ImportInventory};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Client, Driver, NameSiloAdoptionReader};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{DeadlineTransport, Environment as WireEnvironment, RegistrarRequest, RequestContext, TransportResponse};
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;

$render = isset($argv[1]) && is_dir($argv[1]);
$environment = $render ? Environment::Test : Environment::Live;
extract(adoptionCommitFixture($environment, nameSiloLocal:false));
if ($render) {
    require_once __DIR__.'/Support/staff-tlds.php';
    tldPanel();
} else { staffPanel(); }
app()->instance(AdoptionReader::class, $reader); app()->instance(AdoptionCommit::class, $commit); app()->instance(Clock::class, $clock);
app()->instance(AccountBindings::class, $bindings);
$ns = Account::where('registrar_key','namesilo')->sole()->server_id;
$enom = $binding->serverId;
$otherWire = new class implements DeadlineTransport {
    public bool $down = true;
    public int $calls = 0;
    public array $names = ['garden-placeholder.com'];
    public function send(WireEnvironment $e, RequestContext $c, RegistrarRequest $r, string $key): TransportResponse
    { throw new LogicException('Unbounded read'); }
    public function sendWithin(WireEnvironment $e, RequestContext $c, RegistrarRequest $r, string $key, int $timeout): TransportResponse
    {
        $this->calls++;
        if ($this->down) { throw new RuntimeException('PRIVATE'); }
        $reply = match ($r->command) {
            'listDomains' => ['domains'=>array_map(fn ($name) => ['domain'=>$name,'expires'=>'2027-04-12'],$this->names),
                'pager'=>['page'=>1,'pageSize'=>100,'total'=>count($this->names)]],
            'getDomainInfo' => ['created'=>'2022-04-12','expires'=>'2027-04-12','status'=>'Active','auto_renew'=>'No','private'=>'Yes',
                'locked'=>'Yes','nameservers'=>['nameserver'=>['NS1.EXAMPLE.NET','NS2.EXAMPLE.NET']]],
        };
        return new TransportResponse(200,json_encode(['request'=>['operation'=>$r->command],'reply'=>['code'=>300,'detail'=>'success']+$reply]));
    }
};
$registry->register('namesilo',['token'],new class implements AccountVerifier {
    public function verify(Environment $environment, array $credentials): string { return $credentials['token']; }
},fn () => throw new LogicException,adoptionReaderFactory:NameSiloAdoptionReader::factory(fn ($b)=>new Driver(new Client($b,'placeholder-import-key',$otherWire),clock:$clock)));
$bindings->configure($ns,'namesilo',$environment,['token'=>'account-namesilo']);
foreach ([$enom=>'Enom',$ns=>'NameSilo'] as $id=>$label) { App\Models\Server::whereKey($id)->update(['name'=>$label]); }
$list = static function (array $names) use ($wire): void {
    $rows = ''; $count = count($names);
    foreach ($names as $name) { $rows .= "<domain><sld>$name</sld><tld>com</tld><expiration-date>10/19/2027</expiration-date></domain>"; }
    $wire->payloads['GetDomains'] = "<GetDomains><tab>IOwn</tab><Result>True</Result><domain-list>$rows</domain-list>
        <StartPosition>1</StartPosition><EndPosition>$count</EndPosition><NextRecords>0</NextRecords><DomainCount>$count</DomainCount></GetDomains>";
};
$list(['example','studio-placeholder']);
$draw = fn ($user) => Livewire::actingAs($user)->test(AdoptDomain::class);
$open = fn ($user) => $draw($user)->call('scan')->call('scan');
$full = staffUser([...$permissions,'admin.orders.create','admin.services.create','admin.users.view']);
if ($render) {
    require_once __DIR__.'/Support/panel-render.php';
    require_once __DIR__.'/Support/render-artifacts.php';
    panelTheme(getenv('PAYMENTER_TEST_FIXTURE'));
    config(['domains.time_zone'=>'America/Los_Angeles']);
    DB::table('users')->where('id',$owner->id)->update(['first_name'=>'Mira','last_name'=>'Chen','email'=>'mira@example.com']);
    $states = getenv('DOMAINS_IMPORT_STATES');
    $capture = static function ($name, $page) use ($argv, $states): void {
        if (!$states || in_array($name, explode(',', $states), true)) { writePanelPage($argv[1].'/'.$name.'.html', $page); }
    };
    config(['domains.adoption.enabled'=>false]);
    $otherWire->down = false;
    $otherWire->names = ['garden-placeholder.com','studio-placeholder.com'];
    foreach (['paid','cancelled'] as $status) {
        $invoice = App\Models\Invoice::create(['user_id'=>$owner->id,'currency_code'=>'USD','status'=>$status]);
        App\Models\InvoiceItem::create(['invoice_id'=>$invoice->id,'reference_type'=>$service->getMorphClass(),'reference_id'=>$service->id,
            'description'=>'Historical registration','quantity'=>1,'price'=>'10.00']);
    }
    $preview = $open(staffUser([Staff::VIEW,Staff::ADOPT_PREVIEW,'admin.users.view']));
    $capture('existing-list',$preview);
    $otherWire->names = ['garden-placeholder.com'];
    $otherWire->down = true;
    $capture('existing',$preview->call('choose',$enom,'example.com'));
    $capture('preview',$preview->set('reason','Matched the original order.')->call('check')->assertSet('review.code','ready'));
    config(['domains.adoption.enabled'=>true,'domains.test_payments'=>true]);
    $capture('history',$open($full)->call('choose',$enom,'example.com')->set('reason','Matched the original order.')->call('check')->assertSet('review.code','ready'));
    DB::table('properties')->where('id',$property->id)->update(['key'=>'other']);
    DB::table('domains_prices')->where('action','renew')->update(['cost_enabled'=>null]);
    $offline = $open($full);
    $capture('offline', $offline);
    $capture('no-matches', $offline->set('domainSearch','absent.example'));
    $otherWire->down = false;
    $page = $draw($full); $capture('loading',$page);
    $capture('list',$page->call('scan')->call('scan'));
    $capture('choose',$page->call('choose',$ns,'garden-placeholder.com'));
    $page->set('customer',(string)$owner->id)->set('originalOrderDate','2022-04-12');
    $capture('check',$page);
    $page->set('reason','Matched the original order.')->call('check')->assertSet('review.code','ready');
    $capture('review',$page); $capture('priced',$page->set('standard',true));
    $show = fn () => $open($full)->call('choose',$enom,'example.com')->set('customer',(string)$owner->id)
        ->set('reason','Matched the original order.')->call('check')->assertSet('review.code','ready');
    config(['domains.test_payments'=>false]);
    $capture('blocked',$show());
    config(['domains.test_payments'=>true]);
    $capture('enom',$show());
    $capture('stopped',$show()->call('cancel')->set('stop',true)->call('check'));
    $wire->payloads['GetRenew'] = '<auto-renew>true</auto-renew>';
    $capture('refused',$open($full)->call('choose',$enom,'example.com')->set('customer',(string)$owner->id)
        ->set('reason','Matched the original order.')->call('check'));
    $wire->payloads['GetRenew'] = '<auto-renew>false</auto-renew>';
    App\Models\Server::whereKey($enom)->update(['name'=>'Enom annual registrations']);
    $capture('long',$show());
    App\Models\Server::whereKey($enom)->update(['name'=>'Enom']);
    foreach ($wire->payloads as $key => $body) { $wire->payloads[$key] = str_replace('10/19/2027','11/01/2026',$body); }
    $capture('window',$show());
    foreach ($wire->payloads as $key => $body) { $wire->payloads[$key] = str_replace('11/01/2026','10/25/2026',$body); }
    $late=$show(); $capture('cutoff',$late);
    $capture('result',$late->call('confirm')->assertSet('ticket',null));
    require dirname(__DIR__).'/Domains/routes/owned.php';
    app('router')->getRoutes()->refreshNameLookups();
    app()->instance(OwnedDomains::class, new OwnedDomains($clock, new OwnerPorts()));
    $capture('notice',Livewire::actingAs($full)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,
        ['record'=>$late->get('adoptedId')])->assertSuccessful());
    $viewer = staffUser([...$permissions, Staff::POLICY]);
    $capture('account',Livewire::actingAs($viewer)->test(\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$enom])->assertSuccessful());
    $list([]); $otherWire->names = [];
    $capture('empty',$open($full));
    $nativeSuccessful=true; return;
}
$draw(staffUser([Staff::VIEW]))->assertForbidden();
$draw(staffUser([Staff::ADOPT_PREVIEW]))->assertForbidden();
same([], $wire->calls, 'No discovery without view and preview');
$last = fn ($id) => ImportInventory::lastCheck(Account::where('server_id',$id)->sole());
same(null, $last($enom), 'No inventory known before a scan');
$first = $draw($staff)->assertSuccessful();
same([0,0], [count($wire->calls),$otherWire->calls], 'Opening the import page reads neither registrar');
$first->call('scan');
same([1,0], [count($wire->calls),$otherWire->calls], 'First load reads only Enom');
expect(isset($first->get('rows')[$enom]['studio-placeholder.com']), 'First list is available while another account is pending');
$first->call('choose',$enom,'studio-placeholder.com')->assertStatus(422);
$scoped=Livewire::actingAs($full)->withQueryParams(['account'=>(string)$enom])->test(AdoptDomain::class)->assertSuccessful();
same([$enom],array_keys($scoped->get('accounts')),'Import from a registrar opens that account alone');
$scoped->call('scan')->callAction('refreshList')->call('scan');
same([[$enom],0],[array_keys($scoped->get('rows')),$otherWire->calls],'Refresh stays on that account and never reads the other registrar');
Livewire::actingAs($full)->withQueryParams(['account'=>'0'])->test(AdoptDomain::class)->assertNotFound();
Livewire::withQueryParams([]);
config(['domains.adoption.enabled'=>false]);
$preview = $open(staffUser([Staff::VIEW,Staff::ADOPT_PREVIEW]))->assertSuccessful();
same($service->id,$preview->get('rows')[$enom]['example.com']['service'],'Preview finds a staged native service');
$preview->call('choose',$enom,'example.com')->set('reason','Verified customer')->call('check')->assertSet('review.code','ready')->call('confirm')->assertForbidden();
same(0, Domain::count(), 'Preview cannot confirm');
config(['domains.adoption.enabled'=>true]);
$used = static fn(): int => json_decode((string) DB::table('domains_read_budgets')->where('server_id', $enom)->value('leases'), true)[AccountReadBudget::BACKGROUND]['calls'] ?? 0; $listed = $used();
$page = $draw($staff)->call('scan');
$before = [count($wire->calls), $otherWire->calls];
$page->call('scan')->assertSuccessful()->assertDontSee($owner->email)->assertDontSee('PRIVATE');
same([$before[0], $before[1]+1], [count($wire->calls), $otherWire->calls], 'Second load reads only NameSilo');
expect(isset($page->get('accounts')[$ns]['error']), 'One account down');
same([2,null], [$last($enom)['count'],$last($ns)['count']], 'Count only actionable registrar rows, with no count on a failed scan');
same($service->id, $page->get('rows')[$enom]['example.com']['service'], 'import.list: Matching service on the other account is usable');
same($listed+1, $used(), 'List charged to the background reads');
$callsBeforeSearch = [count($wire->calls), $otherWire->calls];
$page->set('domainSearch','STUDIO')->assertSee('studio-placeholder.com')->assertDontSee('example.com');
$page->set('domainSearch','absent.example')->assertDontSee('studio-placeholder.com')->assertSee('NameSilo');
$page->set('domainSearch','')->assertSee('example.com');
same($callsBeforeSearch,[count($wire->calls), $otherWire->calls],'Filtering the loaded inventory never reads the registrar');
$otherWire->down = false; $calls = count($wire->calls);
$page->call('scan',$ns);
same($calls, count($wire->calls), 'Retry only the failed account');
expect(isset($page->get('rows')[$ns]['garden-placeholder.com']), 'Second account recovered');
$otherWire->names = ['garden-placeholder.com','STUDIO-PLACEHOLDER.com.'];
$page->call('scan',$ns);
foreach ([$ns,$enom] as $id) { expect($page->get('rows')[$id]['studio-placeholder.com']['problem'] !== null, 'Competing account claims blocked'); }
$otherWire->names = ['garden-placeholder.com'];
$inventory = app(\Paymenter\Extensions\Servers\Domains\Holding\Adoption\ImportInventory::class);
$accounts = $inventory->accounts();
$accounts[$ns]['names'] = ['example.com'=>'2027-10-20'];
$moved = $inventory->unmatched($accounts);
DB::table('services')->where('id',$service->id)->update(['status'=>'cancelled']);
$cancelled = $inventory->unmatched($inventory->accounts());
$conflict = $inventory->unmatched($accounts);
DB::table('services')->where('id',$service->id)->update(['status'=>$service->status]);
same([false,false,true,true], [isset($moved[$enom]['example.com']),isset($cancelled[$enom]['example.com']),
    isset($moved[$ns]['example.com']['problem']),isset($conflict[$ns]['example.com']['problem'])],
    'Moved and cancelled services still block conflicts without offering local checks');
$usage = DB::table('domains_read_budgets')->where('server_id',$enom);
$micros = app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimestamp()*1000000;
$usage->update(['window_at'=>$micros,'leases'=>json_encode([AccountReadBudget::BACKGROUND=>['route'=>AccountReadBudget::BACKGROUND,'until'=>$micros+60000000,'calls'=>60]])]);
$page->call('mountAction','refreshList')->assertSet('rows',[])->call('scan')->call('scan');
same($calls, count($wire->calls), 'Listing leaves checkout capacity untouched');
expect(isset($page->get('rows')[$ns]['garden-placeholder.com']), 'Refresh continues after the first account fails');
expect(isset($page->get('accounts')[$enom]['error']), 'Exhausted budget does not look empty');
same($service->id,$page->get('rows')[$enom]['example.com']['service'],'Can check an existing service without a list');
$usage->update(['used'=>1,'leases'=>'[]']);
same([], AdoptDomain::customerOptions($owner->email), 'No user access finds nothing by email');
same([], AdoptDomain::customerOptions($owner->first_name), 'No user access finds nothing by name');
same([$owner->id => 'Customer #'.$owner->id], AdoptDomain::customerOptions((string) $owner->id), 'ID lookup hides details');
// A local service can be reviewed even if the registrar's inventory omitted its name.
$list(['studio-placeholder']);
$withUsers = $open($full)->assertSee($owner->email);
expect(str_contains(AdoptDomain::customerOptions($owner->email)[$owner->id], $owner->email), 'User access finds the email');
$withUsers->call('mountAction',"choose{$ns}_0",[],['schemaComponent'=>"content.account$ns.notice-choose$ns-0.notice-choose$ns-0-actions"])
    ->assertSet('target.name','garden-placeholder.com')->assertDontSee('example.com')->set('customer',(string)$owner->id)->assertSee($owner->email)->set('reason','Matched order')
    ->set('originalOrderDate','2030-01-01')->call('check')->assertHasErrors('originalOrderDate')
    ->set('originalOrderDate','2025-02-29')->call('check')->assertHasErrors('originalOrderDate')
    ->set('originalOrderDate','2021-03-04')
    ->call('mountAction','check',[],['schemaComponent'=>"content.account$ns.importActions"])
    ->assertSet('review.code','ready')->assertSet('standard',false)->set('standard',true)->call('mountAction','cancel',[],['schemaComponent'=>'content.importActions'])
    ->assertSet('originalOrderDate','2021-03-04')->assertSet('reason','Matched order')->assertSet('customer',(string)$owner->id)->assertSet('ticket',null)->assertSet('standard',false);
Livewire::actingAs($staff);
$page->call('choose',$enom,'example.com')->set('originalOrderDate','2021-03-04')->call('check')->assertHasErrors(['reason','originalOrderDate'])->set('originalOrderDate',null);
$page->set('reason','<script>alert(1)</script> Verified native service')->set('stop',true)->call('check')->assertHasNoErrors()->assertSet('review.details.do_not_renew',true);
$html = $page->html(); $a = decrypt($page->get('ticket'));
expect(!str_contains($html, '<script>alert(1)</script>'), 'Entered reason is escaped in the staff review');
foreach ([AdoptionReader::digest($a), 'synthetic-secret', 'account-enom', 'provider_domain_id', 'account_fingerprint'] as $secret) { expect(!str_contains($html, $secret), 'Browser excludes private authority '.$secret); }
$clock->time = $clock->time->modify('+120 seconds');
$page->call('confirm')->assertSet('ticket',null);
same(0, Domain::count(), 'Stale submission rolls back');
$page->call('check')->assertSet('review.code','ready');
app()->instance(AdoptionCommit::class, new class {
    public function confirm(...$arguments): never { throw new RuntimeException('PRIVATE-confirmation-detail'); }
});
$page->call('confirm')->assertSee("can't tell if the import finished")->assertDontSee('PRIVATE-confirmation-detail');
app()->instance(AdoptionCommit::class, $commit);
app()->instance(AdoptionReader::class, new class {
    public function preview(...$arguments): never { throw new RuntimeException('PRIVATE-preview-detail'); }
});
$page->call('check')->assertDontSee('PRIVATE-preview-detail')->assertSet('ticket',null);
app()->instance(AdoptionReader::class, $reader);
$page->call('check')->assertSet('review.code','ready');
$calls = count($wire->calls); $money = scenarioMoney();
$page->call('mountAction','confirm',[],['schemaComponent'=>'content.importActions'])->assertHasNoErrors()->assertSet('ticket',null);
$d=Domain::sole();
same(1,$last($enom)['count'],'Import of an unlisted service leaves the other available name in the count');
same([$service->id,$d->id], [$d->service_id,$page->get('adoptedId')], 'Reuses the matching service');
expect(!isset($page->get('rows')[$enom]['example.com']), 'Completed domain removed');
same($calls+4, count($wire->calls), 'Confirmation checks registrar again'); same($money, scenarioMoney(), 'No money moves');
$observer=new DomainObservation($bindings,$clock,new AccountReadBudget($clock));
observationFixtureScheduler($observer,$clock,$fixturePorts)->tick(2);
same([$d->domain,true],[$d->fresh()->observation['facts']['name']??null,$d->fresh()->observation['facts']['owned']??null],'Ordinary discovery reads the holding imported by staff');
DB::table('roles')->where('id', $staff->role_id)->update(['permissions' => json_encode([Staff::VIEW])]); $page->call('$refresh')->assertForbidden();
$nativeSuccessful = true; echo "Native adoption page, stale refusal, safe browser state and permission rechecks passed\n";
