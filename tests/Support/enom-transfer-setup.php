<?php
// Native Enom account and catalogue for transfer and Live Purchase tests.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\{Currency,Server};
use Illuminate\Support\Facades\{Auth,Cache,DB,Queue};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Tld};
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, EnomLiveActivation};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;

$transferEnvironment ??= 'test';
$live = $transferEnvironment === 'live';
$withTransfer = !isset($purchaseReply);
if ($live) {
    require dirname(__DIR__).'/native-app.php';
    config(['domains.enom_identity.environment'=>'live','app.url'=>'https://billing.example.com']);
    (new Installation)->install();
}
require __DIR__.'/enom-wire.php';require_once __DIR__.'/staff-tlds.php';require_once __DIR__.'/native-commerce.php';
if ($withTransfer) {
    require_once __DIR__.'/enom-transfer-readers.php';
    [$clock,$rdapMode,$rdap] = enomTransferReaders();
} else {
    $clock = new class implements Clock {
        public DateTimeImmutable $at;
        public function __construct() { $this->at = new DateTimeImmutable('2026-10-22T00:10:00Z'); }
        public function now(): DateTimeImmutable { return $this->at; }
    };
    $purchaseRdapCalls = 0;
    $rdap = new Rdap(static function () use (&$purchaseRdapCalls): never {
        ++$purchaseRdapCalls;
        throw new LogicException('Purchase fixture does not use RDAP');
    });
}
app()->instance(Clock::class,$clock);\Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::reset();Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
app()->instance(\Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap::class,$rdap);
app()->instance(\Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck::class,new \Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck($rdap));
$session=app('session')->driver();$session->start();app('request')->setLaravelSession($session);app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
$hot=storage_path('framework/domains-assets-hot');file_put_contents($hot,'http://assets.example.test');app(Illuminate\Foundation\Vite::class)->useHotFile($hot);require_once app_path('Classes/helpers.php');tldPanel();
// Fresh install's contract inspected these adapters before this fixture supplied its offline RDAP.
if(!isset($resumeTransfer)){foreach([
    \Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility::class,
    \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission::class,
    \Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding::class,
    \Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class,
] as $adapter){app()->forgetInstance($adapter);}}
$staff=isset($resumeTransfer)?App\Models\User::findOrFail($resumeTransfer['staff']):staffUser([...array_keys(Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::permissions()),'admin.invoices.update']);Auth::setUser($staff);
Currency::firstOrCreate(['code'=>'USD'],['name'=>'US Dollar','format'=>'1,000.00','prefix'=>'$','suffix'=>'']);
$scenario = $withTransfer ? 'transfer' : 'Purchase';
$server=isset($resumeTransfer)?Server::findOrFail($resumeTransfer['server']):Server::create(['name'=>$withTransfer?'Synthetic TEST transfer':'Synthetic Live Purchase','type'=>'server','extension'=>'Domains','enabled'=>true]);(new Paymenter\Extensions\Servers\Domains\Domains)->boot();
$transferUid=$live?'live-uid':'test-uid';
if ($withTransfer) {
    $transferState=(object)['name'=>'setup.example.com','bill'=>'','pending'=>true,'charge'=>true,'environment'=>$transferEnvironment,'uid'=>$transferUid];
    require __DIR__.'/enom-transfer-wire.php';
    $scenarioReply = $transferReply;
    config(['domains.enom_test_sends_per_day'=>1000,'domains.enom_test_sends_per_minute'=>100000]);
} else {
    $scenarioReply = $purchaseReply;
}
$setupReply=static function(array $p)use($scenarioReply):string {
    $body=match($p['Command']){
        'GetTLDList'=>'<TLDList><TLD>com</TLD></TLDList>',
        'GetTLDDetails'=>'<TLDs><TLD><TLD>com</TLD><Registration><Minimum>1</Minimum><Maximum>1</Maximum><Unit>year</Unit><DNSRequired>false</DNSRequired></Registration><ExtAttributes>false</ExtAttributes><Renewal><AutoRenewOnly>false</AutoRenewOnly></Renewal></TLD></TLDs>',
        'GetExtAttributes'=>'<ResponseCount>0</ResponseCount>',default=>null,
    };return $body===null?$scenarioReply($p):'<interface-response><Command>'.$p['Command'].'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$body.'</interface-response>';
};
resetWire(['reply'=>$setupReply]);
$reason = $withTransfer ? 'Review synthetic TEST transfer' : 'Review synthetic Live Purchase';
$settings=app(StaffSettingsWrites::class);$write=static function(string $action,array $data=[],?int $tld=null)use($settings,$staff,$server,$reason):void{Auth::setUser($staff);$r=new Review($staff->id,$server->id,$tld,$action,Review::ticket($staff->id,$server->id,$tld,$action,Review::stamp($server->id,$tld)),$reason);$settings->run($r,$data);};
if(!isset($resumeTransfer)){$write('configure',['registrar'=>'enom','environment'=>$transferEnvironment,'uid'=>$transferUid,'token'=>'TEST-SECRET-TOKEN']);}$a=Account::where('server_id',$server->id)->sole();$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($a);
if ($live) {
    $site = 'https://billing.example.com';
    app(AccountBindings::class)->confirmLiveSite($server->id,$site);
    config(['domains.enom_live.site'=>$site,'domains.enom_live.accounts'=>['live-uid'=>['fingerprint'=>$binding->fingerprint,'daily_call_cap'=>1000,'daily_spend_limit_usd'=>'100.00']],'domains.enom_live.catalogue'=>true]);
    if ($withTransfer) {
        expect(!EnomTestTransfer::enabled($binding),'Live transfer defaults off despite Live catalogue and TEST opt-in');
        foreach ([false,'true',1,null] as $off) {
            config(['domains.enom_live.transfer'=>$off]);
            expect(!EnomTestTransfer::enabled($binding),'Live transfer requires boolean true');
        }
        config(['domains.enom_live.transfer'=>true]);
        expect(EnomTestTransfer::enabled($binding),'Live transfer has independent deployment authority');
    }
    config(['domains.enom_live.renewal'=>true]);
}
require_once __DIR__.'/installed-offer-evidence.php';
if(!isset($resumeTransfer)){
$write('probe');
// Transfer watches use seven days of independent synthetic prices and registry support.
$tld=installedOfferEvidence($binding,$clock,$withTransfer,$withTransfer ? 7 : 1);
if($transferEnvironment==='test'){config(['domains.enom_writes.renewal'=>true]);$write('test_renewal',['accept'=>true,'verified'=>true]);}
$write('acceptance',['sell'=>['terms'=>['com'=>['longest'=>1,'transfer'=>$withTransfer]]]]);
// Default pricing is a business-wide setting, so Paymenter reloads its settings after the next request; keep the shop currency in the table as a real install does.
App\Models\Setting::create(['key'=>'default_currency','value'=>'USD']);
saveDefaultRule(['mode'=>'markup_percent','markup'=>'30.00','round_up'=>'none']);
$write('tld_settings',['retained_annual_retail'=>'13.00'],$tld->id);
$write('tld_settings',['enabled'=>true,'register'=>true,'transfer'=>$withTransfer,'renew'=>true,'min_years'=>1,'max_years'=>1,'verified'=>true],$tld->id);$write('publish',[],$tld->id);$write('seller',['seller'=>(string)$server->id,'register'=>true,'transfer'=>$withTransfer],$tld->id);
if($transferEnvironment==='test'){$server->settings()->create(['key'=>'domains_transfer_endings','value'=>'com']);}$transferProduct=null;
Illuminate\Support\Facades\Schema::create('cache',static function($t):void{$t->string('key')->primary();$t->mediumText('value');$t->integer('expiration')->index();});Illuminate\Support\Facades\Schema::create('cache_locks',static function($t):void{$t->string('key')->primary();$t->string('owner');$t->integer('expiration');});
config(['cache.default'=>'database','session.driver'=>'database','queue.default'=>'database','queue.connections.database.retry_after'=>900]);Queue::fake();if($transferEnvironment==='test'){$write('processing',['enabled'=>true,'confirmed'=>true]);}
$user=commerceUser();$user->update(['email'=>($withTransfer ? 'transfer' : 'purchase').'-owner@example.com']);foreach(['address'=>'1 Synthetic Street','city'=>'Seattle','state'=>'WA','zip'=>'98101','country'=>'US','phone'=>'(206) 555-0100'] as $key=>$value){$user->properties()->create(['key'=>$key,'name'=>$key,'value'=>$value]);}
}else{$tld=Tld::findOrFail($resumeTransfer['tld']);$user=App\Models\User::findOrFail($resumeTransfer['user']);}
config(['cache.default'=>'database','session.driver'=>'database','queue.default'=>'database','queue.connections.database.retry_after'=>900]);Queue::fake();

foreach(['operation','domain','retirement','retirement_review','refused','funds_wait','closed_credit','renewal_credit','registrar_balance','price_sync'] as $kind){fixtureScan($kind,(int)$server->id,0,$clock->now()->getTimestamp()+3600);}

if ($live) {
    // Reviewed history is synthetic and independent of any order or transfer pilot.
    $features = ['registration','renewal',...($withTransfer ? ['transfer'] : [])];
    $history = array_fill_keys($features,['timezone'=>'America/Los_Angeles','lag'=>0,'retention'=>86400]);
    $evidence = ['fingerprint'=>$binding->fingerprint,'site'=>$site,'confirmed_on'=>'2026-10-20',
        'reference'=>'OFFLINE synthetic '.$scenario.' answer','sha256'=>hash('sha256','OFFLINE answer'),
        'currency'=>'USD','complete_history'=>true,'history'=>$history];
    config(['domains.enom_live.accounts.live-uid.evidence'=>$evidence,'domains.support_url'=>'https://support.example.com']);
    \Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at'=>$clock->now()->getTimestamp()]);
    if ($withTransfer) {
        same(true,EnomLiveActivation::defaults($a->fresh())['transfer'],'Unreviewed Enom activation includes transfers');
        expect(!EnomTestTransfer::accepted($binding)&&!$a->fresh()->processing_enabled,'Proposed defaults do not activate transfers or Orders');
        $activate = static fn () => $write('activate',['registration'=>false,'renewal'=>true,'management'=>false,'transfer'=>true,'confirmed'=>true]);
    }
    $reset = static function () use ($server,$setupReply): void {
        Cache::flush();
        DB::table('domains_read_budgets')->where('server_id',$server->id)->delete();
        resetWire(['reply'=>$setupReply]);
    };
}
