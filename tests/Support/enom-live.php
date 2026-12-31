<?php
// Installed live deployment, socket-free cURL; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/enom-wire.php';require_once __DIR__.'/staff-tlds.php';require_once __DIR__.'/native-commerce.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use App\Models\{Currency,Server};
use Illuminate\Support\Facades\{Auth,Cache,DB,Queue};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Action, Environment, Query,
};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationWork;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation,Tld};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts,StepKey};
use Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{Environment as WireEnvironment, ReadCommand};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLiveCalls, EnomPurchaseSend, EnomSendRefused};
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
$clock=new class implements Clock {
    public DateTimeImmutable $at;
    public function __construct(){$this->at=new DateTimeImmutable('2026-10-21T12:00:00Z');}
    public function now():DateTimeImmutable{return $this->at;}
};
app()->instance(Clock::class,$clock);Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
$session=app('session')->driver();$session->start();app('request')->setLaravelSession($session);app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
$hot=storage_path('framework/domains-assets-hot');file_put_contents($hot,'http://assets.example.test');app(Illuminate\Foundation\Vite::class)->useHotFile($hot);
require_once app_path('Classes/helpers.php');tldPanel();
$rdap=new \Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap(static function(string $url):array{$path=parse_url($url,PHP_URL_PATH);$data=str_ends_with($path,'dns.json')?['services'=>[[['com'],['https://rdap.example.com/']]]]:['objectClassName'=>'domain','ldhName'=>basename($path),'status'=>['active'],'events'=>[['eventAction'=>'registration','eventDate'=>'2020-01-01T00:00:00Z'],['eventAction'=>'expiration','eventDate'=>'2027-10-21T00:00:00Z']]];return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];});
app()->instance(Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck::class,new Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck($rdap));
$staff=staffUser([...array_keys(Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::permissions()),'admin.invoices.update']);Auth::setUser($staff);
Currency::firstOrCreate(['code'=>'USD'],['name'=>'US Dollar','format'=>'1,000.00','prefix'=>'$','suffix'=>'']);
$server=Server::create(['name'=>'Synthetic live registration','type'=>'server','extension'=>'Domains','enabled'=>true]);
(new Paymenter\Extensions\Servers\Domains\Domains)->boot();
$reply=static function(array $p)use($clock):string {
    same(0,DB::transactionLevel(),'Every physical request outside financial locks');
    same('https://reseller.enom.com/interface.asp',$GLOBALS['enomWire']['options'][CURLOPT_URL],'live endpoint only');
    $command=$p['Command'];$name=($p['SLD']??'').'.'.($p['TLD']??'com');
    if($command==='Check'&&($GLOBALS['advanceDuringPreflight']??false)){unset($GLOBALS['advanceDuringPreflight']);$clock->at=$clock->at->modify('+1 second');}
    if(isset($GLOBALS['testRegisteredName'])){$name=$GLOBALS['testRegisteredName'];}
    $bill=$clock->now()->setTimezone(new DateTimeZone('America/Los_Angeles'))->format('n/j/Y g:i:s A');
    $body=match($command){
        'GetBalance'=>'<AvailableBalance>100.00</AvailableBalance>',
        'GetTLDList'=>'<TLDList><TLD>com</TLD></TLDList>',
        'GetTLDDetails'=>'<TLDs><TLD><TLD>com</TLD><Registration><Minimum>1</Minimum><Maximum>1</Maximum><Unit>year</Unit><DNSRequired>false</DNSRequired></Registration><ExtAttributes>false</ExtAttributes><Renewal><AutoRenewOnly>false</AutoRenewOnly></Renewal></TLD></TLDs>',
        'GetExtAttributes'=>'<ResponseCount>0</ResponseCount>',
        'PE_GetProductPrice'=>'<ProductPrice><ProductEnabled>true</ProductEnabled><Price>10.0000</Price></ProductPrice>',
        'Check'=>'<Domains><Domain><Name>'.$name.'</Name><RRPCode>'.(($GLOBALS['testTransferQuery']??false)?'211':(($GLOBALS['testNameUnavailable']??false)?'211':'210')).'</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP>'.(($GLOBALS['testTransferQuery']??false)?'<Properties><Transferable>true</Transferable></Properties>':'').'</Domain></Domains>',
        'Purchase'=>'<RRPCode>200</RRPCode><OrderID>1234</OrderID><ExpirationDate>2027-10-21</ExpirationDate>',
        'GetDomainInfo'=>'<GetDomainInfo><DomainName DomainNameID="456">'.$name.'</DomainName><Status><Belongs-To>live-uid</Belongs-To><Expiration>2027-10-21</Expiration></Status></GetDomainInfo>',
        'GetDomainExp'=>'<ExpirationDate>2027-10-21</ExpirationDate>',
        'GetDNS'=>'<dns>ns1.provider.example</dns><dns>ns2.provider.example</dns>',
        'GetRenew'=>'<RenewName>0</RenewName>','GetRegLock'=>'<Reg-Lock>1</Reg-Lock>',
        'GetWPPSInfo'=>'<GetWPPSInfo><WPPSAllowed>1</WPPSAllowed><WPPSExists>0</WPPSExists><WPPSEnabled>0</WPPSEnabled></GetWPPSInfo>',
        'GetOrderDetail'=>'<Order><OrderID>1234</OrderID><Result>true</Result><OrderBillAmount>$10.00</OrderBillAmount><BillDate>'.$bill.'</BillDate><OrderDetail><Description>'.$name.'</Description><ProductType>Register</ProductType><Quantity>1</Quantity><Status>Successful</Status><OrderStatus>Closed</OrderStatus><AmountPaid>10.00</AmountPaid><ExpiryDateTime>2027-10-21</ExpiryDateTime></OrderDetail></Order>',
        default=>throw new LogicException('Unreviewed live command '.$command),
    };
    return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$body.'</interface-response>';
};
resetWire(['reply'=>$reply]);
$settings=app(StaffSettingsWrites::class);$bindings=app(AccountBindings::class);$ports=app(RuntimePorts::class);
expect($settings->connectionAvailable(),'Installed live phase boots staff connection checks');
$write=static function(string $action,array $data=[],?int $tld=null)use($settings,$staff,$server):void {
    Auth::setUser($staff);$r=new Review($staff->id,$server->id,$tld,$action,Review::ticket($staff->id,$server->id,$tld,$action,Review::stamp($server->id,$tld)),'Review synthetic live registration');
    $settings->run($r,$data);
};
$write('configure',['registrar'=>'enom','environment'=>'live','uid'=>'live-uid','token'=>'LIVE-SECRET-TOKEN']);
$a=Account::where('server_id',$server->id)->sole();$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($a);
$deny=static function(callable $work):void {try{$work();throw new LogicException('Expected refusal');}catch(DomainException){}};
$actions=['catalogue','registration','renewal','management'];
foreach($actions as $action){same(false,Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive::enabled($binding,$action),'An account the site list does not name has no Live action');}
$accountConfig=['fingerprint'=>$binding->fingerprint,'daily_call_cap'=>1000,'daily_spend_limit_usd'=>'100.00'];
config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig]]);
foreach($actions as $action){expect(EnomLive::enabled($binding,$action),'Its entry gives a listed account every Live action');}
config(['domains.enom_live.catalogue'=>false,'domains.enom_live.registration'=>false]);expect(EnomLive::enabled($binding,'registration'),'No site setting turns a listed account’s registrations off');config(['domains.enom_live'=>['accounts'=>['live-uid'=>$accountConfig]]]);
expect($ports->accepted($a->fresh()),'Valid live composition is available');
// Exercise the private wire independently of the engine's earlier guards.
callsAs(CallConsumer::Staff);
$reflection=new ReflectionClass(Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory::class);$wire=$reflection->newInstanceWithoutConstructor();$credentialReads=0;
$reflection->getConstructor()->invoke($wire,$binding,static function()use(&$credentialReads):array {$credentialReads++;return ['uid'=>'live-uid','token'=>'LIVE-SECRET-TOKEN'];});
$exchange=static fn(string $role)=>(new ReflectionMethod($wire,'exchange'))->invoke($wire,$role);
$typedRefusal=static function(callable $work):void {try{$work();throw new LogicException('Expected typed pre-send refusal');}catch(EnomSendRefused){}};
$wireBefore=count($GLOBALS['enomWire']['forms']);
$listed=config('domains.enom_live.accounts');config(['domains.enom_live.accounts'=>[]]);foreach([['management','GetBalance'],['registration','ModifyNS'],['renewal','Extend'],['management','SetRegLock']] as [$role,$command]){
    $beforeCredentials=$credentialReads;
    $typedRefusal(fn()=>$exchange($role)(WireEnvironment::Live->origin(),$command,[],25000));same($beforeCredentials,$credentialReads,'An unlisted account refuses before credentials');
}config(['domains.enom_live.accounts'=>$listed]);
foreach(['renewal'=>'Extend','management'=>'SetRegLock'] as $role=>$command){$typedRefusal(fn()=>$exchange($role)(WireEnvironment::Live->origin(),$command,[],25000));}
config(['domains.enom_live.accounts'=>['live-uid'=>[...$accountConfig,'daily_call_cap'=>0]]]);
$typedRefusal(fn()=>Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter::transport()->send(Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Environment::Live,Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Balance,[],'live-uid','LIVE-SECRET-TOKEN',25000));
config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig]]);same('',EnomLiveCalls::read('unbound-live-uid',ReadCommand::Balance, CallConsumer::Staff),'A login no list names keeps the balance read that checks its key');
$typedRefusal(fn()=>EnomLiveCalls::read('unbound-live-uid',ReadCommand::Info, CallConsumer::Staff));
// A listed login no account holds yet: its first check is on this Live site and takes a call of the limit the list sets. Zero sends nothing.
$firstCheck=static fn(int $limit)=>config(['domains.enom_live.accounts.first-live-uid'=>[...$accountConfig,'daily_call_cap'=>$limit]]);
$counters=Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema::TABLE;$counted=DB::table($counters)->pluck('account');
$firstCheck(0);$typedRefusal(fn()=>EnomLiveCalls::read('first-live-uid',ReadCommand::Balance, CallConsumer::Staff));
$firstCheck(1);
same(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations::day(),EnomLiveCalls::read('first-live-uid',ReadCommand::Balance, CallConsumer::Staff),'The first check takes one call of the login’s daily limit');
$typedRefusal(fn()=>EnomLiveCalls::read('first-live-uid',ReadCommand::Balance, CallConsumer::Staff));config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig]]);
same(1,DB::table($counters)->whereNotIn('account',$counted)->delete(),'The first check leaves one counter, for its own login');
// A listed login an account holds reads under its entry too.
$heldCalls=static fn():int=>(new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations(new Paymenter\Extensions\Servers\Domains\Registrars\Enom\EnomLiveReservationPolicy))->usage($binding)['used'];
$heldBefore=$heldCalls();
same(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations::day(),EnomLiveCalls::read('live-uid',ReadCommand::Balance, CallConsumer::Staff),'A listed login reads under its entry');
same($heldBefore+1,$heldCalls(),'That read takes one call of its daily limit');
same($wireBefore,count($GLOBALS['enomWire']['forms']),'Physical guards send no fake requests');

// The LIVE reservation is booked before the guard, but expires if UTC rolls after timeout configuration.
$readTransport = Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter::transport();
$usage = static fn () => (new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations(
    new Paymenter\Extensions\Servers\Domains\Registrars\Enom\EnomLiveReservationPolicy))->usage($binding)['used'];
$used = $usage();
$oldTime = $clock->at;
$optionsApplied = 0;
$guardCalls = 0;
config(['domains.provider_send_guard' => static function () use (&$guardCalls, $usage, $used): void {
    ++$guardCalls;
    same($used + 1, $usage(), 'LIVE read admission precedes the send guard');
}]);
resetWire(['configure' => static function () use (&$optionsApplied, $clock): void {
    if (++$optionsApplied === 2) { $clock->at = $clock->at->modify('+1 day'); }
}]);
try {
    $typedRefusal(fn () => $readTransport->send(Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Environment::Live,
        Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Balance, [], 'live-uid', 'LIVE-SECRET-TOKEN', 25000));
    same([1, 2, [], 1], [$guardCalls, $optionsApplied, $GLOBALS['enomWire']['forms'], $GLOBALS['enomWire']['closed']],
        'A reservation that expires after timeout configuration never enters cURL');
} finally {
    config(['domains.provider_send_guard' => null]);
    $clock->at = $oldTime;
    resetWire(['reply' => $reply]);
}
same($used + 1, $usage(), 'The expired reservation remains booked on its original UTC day');

$before=count($GLOBALS['enomWire']['forms']);
foreach([null,'http://billing.example.com'] as $site){
    config(['app.url'=>$site]);expect(!$ports->accepted($a->fresh()),'A site with no HTTPS address refuses composition');
    $deny(fn()=>EnomLiveCalls::reserve($binding, CallConsumer::Staff));
}
config(['app.url'=>'https://billing.example.com']);
DB::table('domains_accounts')->where('server_id',$server->id)->update(['live_site'=>'https://copied.example.com']);expect(!$ports->accepted($a->fresh()),'Retained site must match deployment');$deny(fn()=>EnomLiveCalls::reserve($binding, CallConsumer::Staff));DB::table('domains_accounts')->where('server_id',$server->id)->update(['live_site'=>'https://billing.example.com']);
// Once an account is tied to its site, a copy of the site under another address composes nothing.
config(['app.url'=>'https://copied.example.com']);expect(!$ports->accepted($a->fresh()),'Copied application URL refuses live composition');$deny(fn()=>EnomLiveCalls::reserve($binding, CallConsumer::Staff));config(['app.url'=>'https://billing.example.com']);
config(['domains.enom_live.accounts'=>['live-uid'=>[...$accountConfig,'fingerprint'=>str_repeat('f',64)]]]);
expect(!$ports->accepted($a->fresh()),'Wrong account binding refuses composition');
config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig]]);
try{EnomLive::account(new AccountBinding('enom',$server->id,Environment::Test,'live-uid'));throw new LogicException('TEST account must be refused live');}catch(DomainException $error){same('Live Enom account required.',$error->getMessage(),'TEST environment refused before account resolution');}
foreach([[$binding,'https://resellertest.enom.com/interface.asp'],[new AccountBinding('enom',$server->id,Environment::Test,'live-uid'),WireEnvironment::Live->origin()]] as [$routeBinding,$route]){expect(!Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory::acceptsRegistrationProtocol($routeBinding,['batch_route'=>true,'route'=>$route,'interval_seconds'=>25]),'Crossed TEST/LIVE route refuses compiled protocol');}
// The site's mode is the one gate between Test and Live: on a Test site this listed Live account composes and sends nothing.
config(['domains.enom_identity.environment'=>'test']);expect(!$ports->accepted($a->fresh()),'A Live account on a Test site composes nothing');
foreach($actions as $action){expect(!EnomLive::enabled($binding,$action),'A Live account on a Test site has no Live action');}
$deny(fn()=>EnomLiveCalls::reserve($binding, CallConsumer::Staff));config(['domains.enom_identity.environment'=>'live']);expect($ports->accepted($a->fresh()),'Back on its Live site it composes again');
// A retained TEST identity cannot be rebound through a different live server.
$testServer=Server::create(['name'=>'Retained TEST','type'=>'server','extension'=>'Domains','enabled'=>true]);
Account::withVerifiedBindingWrite(fn()=>Account::create(['server_id'=>$testServer->id,'registrar_key'=>'enom','environment'=>'test','stable_identity'=>'live-uid']));
expect(!$ports->accepted($a->fresh()),'Same TEST UID on another server refuses live');
$deny(fn()=>Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCalls::reserve($binding, CallConsumer::Staff));
// Remove this synthetic conflicting row directly; production bindings are retained.
DB::table('domains_accounts')->where('server_id',$testServer->id)->delete();
same($before,count($GLOBALS['enomWire']['forms']),'Binding refusals send nothing');
$write('probe');
require_once __DIR__.'/installed-offer-evidence.php';
$tld=installedOfferEvidence($binding,$clock);
$write('acceptance',['sell'=>['terms'=>['com'=>['longest'=>1,'transfer'=>false]]]]);
expect(!(new Accounts($binding))->featureAccepted('renewal'),'Before requests are approved a Live account takes no renewals');
saveDefaultRule(['mode'=>'markup_percent','markup'=>'30.00','round_up'=>'none']);
$listed=config('domains.enom_live.accounts');config(['domains.enom_live.accounts'=>[]]);$before=count($GLOBALS['enomWire']['forms']);
$offerPorts=new \Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferPorts($bindings,$clock);
$deny(fn()=>$offerPorts->feed($binding));same($before,count($GLOBALS['enomWire']['forms']),'An account the site list does not name refuses feed construction before send');config(['domains.enom_live.accounts'=>$listed]);
$write('tld_settings',['enabled'=>true,'register'=>true,'transfer'=>false,'renew'=>true,'min_years'=>1,'max_years'=>1,'verified'=>true],$tld->id);
$write('tld_settings',['retained_annual_retail'=>'13.00'],$tld->id);
$write('publish',[],$tld->id);$write('seller',['seller'=>(string)$server->id,'register'=>true,'transfer'=>false],$tld->id);
Illuminate\Support\Facades\Schema::create('cache',static function($t):void {$t->string('key')->primary();$t->mediumText('value');$t->integer('expiration')->index();});
Illuminate\Support\Facades\Schema::create('cache_locks',static function($t):void {$t->string('key')->primary();$t->string('owner');$t->integer('expiration');});
config(['cache.default'=>'database','session.driver'=>'database','queue.default'=>'database','queue.connections.database.retry_after'=>900]);Queue::fake();
$front=app(Storefront::class);$offerCalls=count($GLOBALS['enomWire']['forms']);
same([],$front->endings(),'Before requests are on there are no Live registration offers');
same('held',$front->check(placeholderComFixtureName('before-activate-search-placeholder.com'))['status'],'Before requests are on search has no buy action');
same($offerCalls,count($GLOBALS['enomWire']['forms']),'Public search with requests off makes no provider request');
require __DIR__.'/enom-live-activation.php';
$observations=app(ObservationWork::class);$q=DB::table('domains_accounts')->where('server_id',$server->id);$work=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($q->value('offer_work'));$work['feed_due']=$clock->now()->getTimestamp()+86400;$work['credential_revision']=$bindings->offerCredentialRevision($binding);$work['catalogue_generation']=\Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation::generation();$q->update(['offer_work'=>json_encode($work,JSON_THROW_ON_ERROR)]);$before=count($GLOBALS['enomWire']['forms']);$observations->tick();same($before,count($GLOBALS['enomWire']['forms']),'Not-due active catalogue keeps this financial turn off wire');same(null,DB::table('domains_accounts')->where('server_id',$server->id)->value('offer_feed_failure'),'No spurious automatic catalogue failure');
$listed=config('domains.enom_live.accounts');config(['domains.enom_live.accounts'=>[]]);$observations->tick();same($before,count($GLOBALS['enomWire']['forms']),'An unlisted account sends no scheduled refresh');same(null,DB::table('domains_accounts')->where('server_id',$server->id)->value('offer_feed_failure'),'An unlisted account creates no false failure');config(['domains.enom_live.accounts'=>$listed]);
$accountPage=Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$server->id])
    ->assertSee(['Live account ID',$binding->fingerprint])->assertDontSee('LIVE-SECRET-TOKEN');
same(['Registrar requests'=>true,'New sales'=>true],panelSwitches($accountPage->html()),'The account page has two switches, both on');
$accountHtml=new DOMDocument();@$accountHtml->loadHTML($accountPage->html());
$copy=(new DOMXPath($accountHtml))->query('//*[@data-copy and normalize-space(.)="Copy"]')->item(0);
expect($binding->fingerprint===$copy?->getAttribute('data-copy'),'Copy uses the displayed Live account ID');
expect('window.navigator.clipboard.writeText($el.dataset.copy)'===$copy?->getAttribute('x-on:click'),'The complete clipboard call survives HTML parsing');
$user=commerceUser();$user->update(['email'=>'live-owner@example.com']);
foreach(['address'=>'1 Synthetic Street','city'=>'Seattle','state'=>'WA','zip'=>'98101','country'=>'US','phone'=>'(206) 555-0100'] as $key=>$value){$user->properties()->create(['key'=>$key,'name'=>$key,'value'=>$value]);}
$write('publish',[],$tld->id);$product=app(NativeCatalogue::class)->product($tld,'register');$worker=app(RuntimeWork::class);
$new=static function(string $name,bool $pay=true)use($user,$product):Operation {
    $cart=commerceCart($user);commerceAdd($cart,$product,$name);commerceCheckout($user,$cart)->assertHasNoErrors();
    $op=Domain::where('domain',$name)->sole()->operations()->sole();
    if($pay){App\Helpers\ExtensionHelper::addPayment($op->invoice_id,null,$op->amount);}
    return $op->fresh();
};
// A retained cart must not create payable debt after staff turn requests off: the switch stops registrations.
$front=app(Storefront::class);expect($front->endings()!==[],'With requests on, registration appears in public offers');
$activeSelection=$front->offer('com','register',1)['selection'];
$notSelling=commerceCart($user);commerceAdd($notSelling,$product,placeholderComFixtureName('live-unselected-placeholder.com'));
$write('processing',['enabled'=>false,'confirmed'=>true]);
same([],$front->endings(),'Requests off removes even warm public offers');
try{DB::transaction(fn()=>CallerRouting::resolve(AcquisitionOffers::class)->admit([$activeSelection]));throw new LogicException('Locked registration admission must refuse');}
catch(DomainException $e){same('No current offer price.',$e->getMessage(),'Active locked admission refuses the withdrawn offer');}
$debtBefore=[App\Models\Order::count(),App\Models\Invoice::count(),Operation::count()];
$refusedCheckout=commerceCheckout($user,$notSelling);
same($debtBefore,[App\Models\Order::count(),App\Models\Invoice::count(),Operation::count()],'Requests off creates no order, invoice or bound operation');
$refusedCheckout->assertDispatched('notify',fn($event,$params)=>$params[0]['type']==='error');
$write('processing',['enabled'=>true,'confirmed'=>true]);$write('publish',[],$tld->id);
// Registration has no answer of its own at send time: only a missing approval stops a saved On.
foreach(['before_activate'] as $missing){
    $cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName('live-'.str_replace('_','-',$missing).'-placeholder.com'));
    $receiptRow=$server->settings()->where('key',\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveApproval::KEY)->sole();
    $receiptRow->delete();
    $debtBefore=[App\Models\Order::count(),App\Models\Invoice::count(),Operation::count()];
    $blockedCheckout=commerceCheckout($user,$cart);
    same($debtBefore,[App\Models\Order::count(),App\Models\Invoice::count(),Operation::count()],$missing.' creates no invoice or bound operation');
    $blockedCheckout->assertDispatched('notify',fn($event,$params)=>$params[0]['type']==='error');
    try{$front->offer('com','register',1);throw new LogicException('Direct offer must refuse');}catch(DomainException){}
    same('held',$front->check(placeholderComFixtureName('search-'.str_replace('_','-',$missing).'-placeholder.com'))['status'],$missing.' search has no buy action');
    try{DB::transaction(fn()=>CallerRouting::resolve(AcquisitionOffers::class)->admit([$activeSelection]));throw new LogicException('Locked admission must refuse');}catch(DomainException){}
    $receiptRow->exists=false;$receiptRow->save();
}
$preview=commerceCart($user);commerceAdd($preview,$product,placeholderComFixtureName('live-preview-placeholder.com'));$orders=App\Models\Order::count();$invoices=App\Models\Invoice::count();$listed=config('domains.enom_live.accounts');config(['domains.enom_live.accounts'=>[]]);
commerceCheckout($user,$preview)->assertDispatched('notify',fn($event,$params)=>$params[0]['type']==='error');
same([$orders,$invoices],[App\Models\Order::count(),App\Models\Invoice::count()],'Live preview-only checkout creates no native debt');config(['domains.enom_live.accounts'=>$listed]);
$pendingSale=$new(placeholderComFixtureName('live-pay-gate-placeholder.com'),false);
App\Models\Credit::updateOrCreate(['user_id'=>$user->id,'currency_code'=>'USD'],['amount'=>'500.00']);
// A cached successful name check cannot authorize payment after the approval stops naming the account.
app(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::class)->stop(App\Models\Invoice::findOrFail($pendingSale->invoice_id));
$paymentBefore=[(string)App\Models\Credit::where('user_id',$user->id)->value('amount'),App\Models\InvoiceTransaction::where('invoice_id',$pendingSale->invoice_id)->count(),App\Models\Invoice::findOrFail($pendingSale->invoice_id)->status];
$approval=$server->settings()->where('key',\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveApproval::KEY)->sole();$approval->delete();
$paymentNotice=app(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::class)->stop(App\Models\Invoice::findOrFail($pendingSale->invoice_id));
expect($paymentNotice!==null,'An account that reads off must stop payment on an already issued registration invoice');
$paymentWait=$pendingSale->fresh()->only(['state','safe_code']);$pendingSale->update(['state'=>'held']);expect(app(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::class)->stop(App\Models\Invoice::findOrFail($pendingSale->invoice_id))!==null,'An unsent held invoice also refuses payment');
$payCalls=count($GLOBALS['enomWire']['forms']);
Livewire::actingAs($user)->test(App\Livewire\Invoices\Show::class,['invoice'=>App\Models\Invoice::findOrFail($pendingSale->invoice_id)])->set('selectedMethod','credit')->call('processPayment')
    ->assertDispatched('notify',fn($event,$params)=>$params[0]===['message'=>'Domains can’t be ordered right now. Please try again later.','type'=>'error']);
same($paymentBefore,[(string)App\Models\Credit::where('user_id',$user->id)->value('amount'),App\Models\InvoiceTransaction::where('invoice_id',$pendingSale->invoice_id)->count(),App\Models\Invoice::findOrFail($pendingSale->invoice_id)->status],'Refused payment keeps credit and invoice unchanged');
same($payCalls,count($GLOBALS['enomWire']['forms']),'Local payment refusal makes no provider request');
$approval->exists=false;$approval->save();
$pendingSale->update($paymentWait);same(null,app(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::class)->stop(App\Models\Invoice::findOrFail($pendingSale->invoice_id)),'Restored acceptance lets the unchanged unpaid invoice proceed');
$unpaid=$new(placeholderComFixtureName('live-unpaid-placeholder.com'),false);$before=count($GLOBALS['enomWire']['forms']);$worker->operation($unpaid->id);
same($before,count($GLOBALS['enomWire']['forms']),'Live unpaid invoice refuses before send');
$blocked=$new(placeholderComFixtureName('live-off-placeholder.com'));$listed=config('domains.enom_live.accounts');config(['domains.enom_live.accounts'=>[]]);$before=count($GLOBALS['enomWire']['forms']);$worker->operation($blocked->id);same($before,count($GLOBALS['enomWire']['forms']),'An unlisted account sends no request');expect(!isset(($blocked->fresh()->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']),'An unlisted account leaves the attempt unsealed');config(['domains.enom_live.accounts'=>$listed]);
$op=$new(placeholderComFixtureName('live-paid-placeholder.com'));$before=count($GLOBALS['enomWire']['forms']);$unsealed=null;
// While the claim reads its preflight it is unsealed: with its account off the site list it grants no recovery composition.
$GLOBALS['enomWire']['during']=static function(array $p)use($op,$ports,$a,&$unsealed):void{
    if($p['Command']!=='Check'||$unsealed!==null){return;}
    $facts=$op->fresh()->acquisitionAttemptFacts();
    $listed=config('domains.enom_live.accounts');config(['domains.enom_live.accounts'=>[]]);
    $unsealed=[$facts!==null&&!$facts->released,$facts?->sealed(),$ports->accepted($a->fresh())];config(['domains.enom_live.accounts'=>$listed]);
};
$worker->operation($op->id);$GLOBALS['enomWire']['during']=null;
same([true,false,false],$unsealed,'An unsealed unresolved operation grants no recovery composition');same('pending',$op->fresh()->state,'Live registration acknowledged: '.json_encode([$op->fresh()->state,$op->fresh()->safe_code]));
same(['Check','PE_GetProductPrice','GetBalance','Purchase'],array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command'),'Identical registration preflight and single send');
$GLOBALS['testRegisteredName']=$op->domain->domain;Cache::flush();$worker->operation($op->id);
same('succeeded',$op->fresh()->state,'Live registration confirmed by original charge and full-term expiry');
same(['ns1.provider.example','ns2.provider.example'],$op->domain->fresh()->observation['nameservers']['nameservers']??null,'Nameservers are read during ownership reconciliation');
same('10.00',$op->fresh()->cost['actual']['amount'],'Live registration actual USD charge');
$before=count($GLOBALS['enomWire']['forms']);$worker->operation($op->id);same($before,count($GLOBALS['enomWire']['forms']),'Duplicate live registration worker sends nothing');
$listed=config('domains.enom_live.accounts');config(['domains.enom_live.accounts'=>[]]);expect(!$ports->accepted($a->fresh()),'Finished sealed operations grant no recovery composition');config(['domains.enom_live.accounts'=>$listed]);
unset($GLOBALS['testRegisteredName']);
$liveTable=Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema::TABLE;
same(10000000,(int)DB::table($liveTable)->value('spend_micros'),'One admitted registration reserves ten USD exactly');
// Limits refuse before both the fake wire and the durable seal.
foreach(['calls','spend'] as $limit){
    Cache::flush();$clock->at=$clock->at->modify('+61 seconds');Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
    $blocked=$new(placeholderComFixtureName('live-'.$limit.'-placeholder.com'));$used=(int)DB::table($liveTable)->value('used');
    config(['domains.enom_live.accounts'=>['live-uid'=>[...$accountConfig,'daily_call_cap'=>$limit==='calls'?$used+3:1000,'daily_spend_limit_usd'=>$limit==='spend'?'10.00':'100.00']]]);
    $before=count($GLOBALS['enomWire']['forms']);$worker->operation($blocked->id);
    same('held',$blocked->fresh()->state,'Live limit holds unsent work');same([],array_values(array_filter(array_slice($GLOBALS['enomWire']['forms'],$before),fn($p)=>$p['Command']==='Purchase')),'Live limit sends no Purchase');
    expect(!isset(($blocked->fresh()->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']),'Limit precedes durable seal');
    config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig]]);
}
// Management uses the same engine, pre-seal reservation and retained read-only recovery.
$d=$op->domain()->firstOrFail();$engine=$ports->managementEngine($binding);$driver=$ports->management($binding);
$ask=static fn(bool $locked)=>$engine->request($user,$d->id,'lock',['locked'=>$locked],bin2hex(random_bytes(32)),$driver);
$listed=config('domains.enom_live.accounts');config(['domains.enom_live.accounts'=>[]]);$before=count($GLOBALS['enomWire']['forms']);$deny(fn()=>$ask(false));same($before,count($GLOBALS['enomWire']['forms']),'An unlisted account refuses even a cached engine');config(['domains.enom_live.accounts'=>$listed]);
// Changes have no switch of their own: Registrar requests off refuses one before any call, and on again asks nothing else.
DB::table('domains_accounts')->where('server_id',$server->id)->update(['processing_enabled'=>false]);$before=count($GLOBALS['enomWire']['forms']);$deny(fn()=>$ask(false));
same($before,count($GLOBALS['enomWire']['forms']),'Registrar requests off refuses a Live change before any call');DB::table('domains_accounts')->where('server_id',$server->id)->update(['processing_enabled'=>true]);
$s=(object)['locked'=>true,'fault'=>''];
$manageReply=static function(array $p)use($s,$d,$reply):string {
    same('https://reseller.enom.com/interface.asp',$GLOBALS['enomWire']['options'][CURLOPT_URL],'Live management endpoint');
    if($p['Command']===$s->fault){return 'malformed';}
    if($p['Command']==='SetRegLock'){$s->locked=$p['UnlockRegistrar']==='0';}
    $body=match($p['Command']){
        'GetDomainInfo'=>'<GetDomainInfo><DomainName DomainNameID="456">'.$d->domain.'</DomainName><Status><Belongs-To>live-uid</Belongs-To><Expiration>2027-10-21</Expiration></Status></GetDomainInfo>',
        'SetRenew','SetRegLock'=>'','GetRegLock'=>'<Reg-Lock>'.(int)$s->locked.'</Reg-Lock>',default=>null,
    };return $body===null?$reply($p):'<interface-response><Command>'.$p['Command'].'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$body.'</interface-response>';
};
// A correction uses the paid registration's budget, even though it is a management change.
foreach (['preparation' => 0, 'reservation' => 1, 'readback' => 2] as $phase => $available) {
    Cache::flush();
    resetWire(['reply' => $manageReply]);
    $correction = $engine->request($user, $d->id, 'auto_renew_off', [], bin2hex(random_bytes(32)), $driver, correction: $op->operation_key);
    $used = (int) DB::table($liveTable)->value('used');
    config(['domains.enom_live.accounts.live-uid.daily_call_cap' => $used + $available]);
    $worker->operation($correction->id);
    $correction->refresh();
    $commands = array_column($GLOBALS['enomWire']['forms'], 'Command');
    same(array_slice(['GetDomainInfo', 'SetRenew'], 0, $available), $commands, 'Correction stops at '.$phase);
    config(['domains.enom_live.accounts.live-uid' => $accountConfig]);
    if ($phase === 'readback') {
        same('uncertain', $correction->state, 'A read limit after the write leaves the result unconfirmed');
    } else {
        same(['rejected', 'enom_test_management_call_cap', 'over_limit', false], [$correction->state, $correction->safe_code,
            $correction->policy['send_refusal'] ?? null, $correction->managementAttempt()->sealed()],
            'A daily limit at '.$phase.' closes the unsent correction with its cause');
    }
    Cache::flush();
    resetWire(['reply' => $manageReply]);
    $worker->operation($correction->id);
    expect(!in_array('SetRenew', array_column($GLOBALS['enomWire']['forms'], 'Command'), true), 'No repeat after '.$phase);
}
Cache::flush();resetWire(['reply'=>$manageReply]);$change=$ask(false);$used=(int)DB::table($liveTable)->value('used');
config(['domains.enom_live.accounts'=>['live-uid'=>[...$accountConfig,'daily_call_cap'=>$used+1]]]);$worker->operation($change->id);
same('rejected',$change->fresh()->state,'Management cap ends the change it stopped');
same(false,OperationAttempts::latest((int)$change->id,StepKey::management())?->sealed(),'Management cap refuses before seal');
same(['GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Management cap sends no mutation');
config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig]]);
Cache::flush();resetWire(['reply'=>$manageReply]);$change=$ask(false);$GLOBALS['enomWire']['during']=static function(array $p)use($s):void {if($p['Command']==='SetRegLock'){$s->fault='GetRegLock';}};$worker->operation($change->id);same('uncertain',$change->fresh()->state,'Partial live management readback stays uncertain');
$s->fault='';Cache::flush();resetWire(['reply'=>$manageReply]);$worker->operation($change->id);
same('succeeded',$change->fresh()->state,'Retained read-only reconciliation completes the change');expect(!in_array('SetRegLock',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Reconciliation never repeats mutation');
$before=count($GLOBALS['enomWire']['forms']);$worker->operation($change->id);same($before,count($GLOBALS['enomWire']['forms']),'Duplicate management completion sends nothing');
// A paid renewal uses the same native invoice, two assessments and captured-order reconciliation.
$clock->at=new DateTimeImmutable('2027-09-30T12:00:00Z');Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());Cache::flush();
fixtureRules($server, ['early_renewal'=>true]);
Auth::setUser($staff);installedRenewalFacts($binding,$clock->now(),$clock->now()->modify('+30 days'));
$billing=new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling($bindings,app(Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard::class),$clock,catalogue: $GLOBALS['caps']??null);
$listed=config('domains.enom_live.accounts');
config(['domains.enom_live.accounts'=>['live-uid'=>[...$accountConfig,'daily_spend_limit_usd'=>null]]]);try{$billing->invoice($op->domain_id,$user);throw new LogicException('An account with no spend limit refuses a new Live invoice');}catch(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $e){same(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::ProcessingOff,$e->reason,'A renewal its account could not send is never invoiced');}
config(['domains.enom_live.accounts'=>[]]);try{$billing->invoice($op->domain_id,$user);throw new LogicException('An unlisted account refuses a new Live invoice');}catch(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $e){same(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::ProcessingOff,$e->reason,'Live off the site list gets no new invoice: its requests read off');}config(['domains.enom_live.accounts'=>$listed]);
// A Live holding on a TEST site never sends either.
config(['domains.enom_identity.environment'=>'test']);try{$billing->invoice($op->domain_id,$user);throw new LogicException('Other environment refuses a new Live invoice');}catch(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $e){same(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::ProcessingOff,$e->reason,'Live holding on a TEST site reads off and gets no new invoice');}config(['domains.enom_identity.environment'=>'live']);
// Renewals follow Registrar requests and have no dated answer of their own at invoice time: it is checked when requests turn on.
$requests=static fn(bool $on)=>\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server->id)->update(['processing_enabled'=>$on]);
$requests(false);$debts=App\Models\Invoice::count();
try{$billing->invoice($op->domain_id,$user);throw new LogicException('Requests off must not create debt');}catch(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $e){same(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::ProcessingOff,$e->reason,'Registrar requests off: no new renewal invoice');}
same($debts,App\Models\Invoice::count(),'Requests off creates no renewal invoice');$requests(true);
$invoice=$billing->invoice($op->domain_id,$user);same($invoice->id,$billing->invoice($op->domain_id,$user)->id,'Duplicate renewal reuses native invoice');
$renew=Operation::where('invoice_id',$invoice->id)->sole();App\Helpers\ExtensionHelper::addPayment($invoice->id,null,$renew->amount);
$state=(object)['name'=>$op->domain->domain,'after'=>false,'bill'=>''];
$renewReply=static function(array $p)use($state,$clock):string {
    same(0,DB::transactionLevel(),'Live renewal outside financial locks');same('https://reseller.enom.com/interface.asp',$GLOBALS['enomWire']['options'][CURLOPT_URL],'Live renewal endpoint');
    $body=match($p['Command']){
        'GetDomainInfo'=>'<GetDomainInfo><DomainName DomainNameID="456">'.$state->name.'</DomainName><Status><Belongs-To>live-uid</Belongs-To><Expiration>'.($state->after?'2028-10-21':'10/21/2027 5:00:00 AM').'</Expiration></Status></GetDomainInfo>',
        'GetExtendInfo'=>'<Expiration>10/21/2027</Expiration><Price>10.00</Price><RegistrarHold>False</RegistrarHold><MaxExtension>8</MaxExtension>',
        'Check'=>'<Domains><Domain><Name>'.$state->name.'</Name><RRPCode>211</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP><Prices><Currency/><Renewal>10.00</Renewal></Prices></Domain></Domains>',
        'GetRenew'=>'<RenewName>0</RenewName>','GetBalance'=>'<AvailableBalance>100.00</AvailableBalance>',
        'Extend'=>'<RRPCode>200</RRPCode><OrderID>9002</OrderID>',
        'GetDomainExp'=>'<ExpirationDate>2028-10-21</ExpirationDate>',
        'GetOrderDetail'=>'<Order><OrderID>9002</OrderID><Result>true</Result><OrderBillAmount>$10.00</OrderBillAmount><BillDate>'.$state->bill.'</BillDate><OrderDetail><Description>'.$state->name.'</Description><ProductType>Renew</ProductType><Quantity>1</Quantity><Status>Successful</Status><OrderStatus>Closed</OrderStatus><AmountPaid>10.00</AmountPaid><ExpiryDateTime>2028-10-21</ExpiryDateTime></OrderDetail></Order>',
        default=>throw new LogicException('Unexpected live renewal command '.$p['Command']),
    };return '<interface-response><Command>'.$p['Command'].'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$body.'</interface-response>';
};
resetWire(['reply'=>$renewReply]);Cache::flush();
// First the day's requests run out, then the next day's spend. Neither limit is raised: only the next UTC day lets the renewal go.
$limited=static fn():array=>[$renew->fresh()->state,$renew->fresh()->safe_code,\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($renew->fresh())->unsealed(),count(array_filter($GLOBALS['enomWire']['forms'],fn($p)=>$p['Command']==='Extend'))];
$nextDay=static function()use($clock):void {$clock->at=$clock->at->modify('+1 day');Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());Cache::flush();};
$usedToday=static fn():int=>(int)DB::table($liveTable)->where('day',EnomPurchaseSend::day())->value('used');
while($usedToday()<20){EnomLiveCalls::reserve($binding, CallConsumer::Staff);}
config(['domains.enom_live.accounts'=>['live-uid'=>[...$accountConfig,'daily_call_cap'=>20]]]);resetWire(['reply'=>$renewReply]);Cache::flush();$worker->operation($renew->id);
same(['queued','renewal_rate_limited',true,0],$limited(),'A Live renewal stopped by our limit goes back in the queue, unsealed');
$revision=$renew->fresh()->transition_revision;$worker->operation($renew->id);same($revision,$renew->fresh()->transition_revision,'It waits for its next try');same([],$GLOBALS['enomWire']['forms'],'Nothing is sent once the limit is reached');
$nextDay();config(['domains.enom_live.accounts'=>['live-uid'=>[...$accountConfig,'daily_call_cap'=>20,'daily_spend_limit_usd'=>null]]]);Cache::flush();$worker->operation($renew->id);same('queued',$renew->fresh()->state,'A paid renewal waits for a readable spend limit, with nothing for staff to release');
config(['domains.enom_live.accounts'=>['live-uid'=>[...$accountConfig,'daily_call_cap'=>20]]]);EnomLiveCalls::reserve($binding, CallConsumer::Staff, new Paymenter\Extensions\Servers\Domains\Data\Money('95.00','USD'));Cache::flush();$worker->operation($renew->id);
same(['queued','renewal_rate_limited',true,0],$limited(),'A Live renewal over the rest of the day’s spend limit goes back in the queue, unsealed');$revision=$renew->fresh()->transition_revision;$worker->operation($renew->id);same($revision,$renew->fresh()->transition_revision,'It waits for its next try after the spend limit too');
$nextDay();$worker->operation($renew->id);
same('pending',$renew->fresh()->state,'Live renewal acknowledged');same(1,count(array_filter($GLOBALS['enomWire']['forms'],fn($p)=>$p['Command']==='Extend')),'One live Extend');
same(10000000,(int)DB::table($liveTable)->where('day',EnomPurchaseSend::day())->value('spend_micros'),'Renewal reserves exact admitted USD cost on its UTC day');
$state->after=true;$state->bill=(\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($renew->fresh())->sentAt())->setTimezone(new DateTimeZone('America/Los_Angeles'))->format('n/j/Y g:i:s A');
Cache::flush();$worker->operation($renew->id);same('succeeded',$renew->fresh()->state,'Live renewal confirmed by original charge and full-year expiry');
same('2028-10-21',$renew->domain()->firstOrFail()->provider_expires_at->format('Y-m-d'),'Live expiry advances one year');
$before=count($GLOBALS['enomWire']['forms']);$worker->operation($renew->id);same($before,count($GLOBALS['enomWire']['forms']),'Duplicate completed renewal sends nothing');
// Invalid limits retain usage, and a UTC rollover cannot reuse a reserved mutation.
$used=(int)DB::table($liveTable)->where('day',EnomPurchaseSend::day())->value('used');
foreach([['daily_call_cap'=>'1000'],['daily_call_cap'=>-1],['daily_spend_limit_usd'=>10.0],['daily_spend_limit_usd'=>'-1.00'],['daily_spend_limit_usd'=>'0.0000001']] as $invalid){config(['domains.enom_live.accounts'=>['live-uid'=>[...$accountConfig,...$invalid]]]);$deny(fn()=>EnomLiveCalls::reserve($binding, CallConsumer::Staff));}
config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig]]);same($used,(int)DB::table($liveTable)->where('day',EnomPurchaseSend::day())->value('used'),'Invalid limits never consume a new unit');
$day=EnomPurchaseSend::day();$at=$clock->at;
Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomWriteSend::run($binding,'renewal',$renew->id,static function()use($binding,$clock,$deny):void {
    Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomWriteSend::reserve($binding,'renewal',new Paymenter\Extensions\Servers\Domains\Data\Money('0.000001','USD'));
    $clock->at=$clock->at->modify('+1 day');$deny(fn()=>Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomWriteSend::prepare($binding,'renewal'));
});
$clock->at=$at;same(10000001,(int)DB::table($liveTable)->where('day',$day)->value('spend_micros'),'Unsent reservation retains one exact USD millionth');
require __DIR__.'/enom-live-balances.php';
file_put_contents($receipt,json_encode(retained(),JSON_THROW_ON_ERROR));
echo "Installed live registration, renewal, separate acceptance and pre-send limits passed without sockets.\n";
