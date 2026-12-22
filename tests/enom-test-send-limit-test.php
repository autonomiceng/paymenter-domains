<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
require_once __DIR__.'/Support/accounts.php';
use App\Models\Server;
use Illuminate\Support\Facades\{DB,Event,RateLimiter};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\ProviderSendGuard as SendGuard;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{ApiCallLimits,EnomLive,EnomLiveCallSchema};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestSendLimit as Limit;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLiveCalls,EnomTestCallLimit,EnomTestCalls};
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
(new Installation)->install();(new Installation)->install();
$clock=new FakeClock(new DateTimeImmutable('2026-10-28T23:59:30Z'));app()->instance(Clock::class,$clock);
function admits(string $uid,string $command='GetBalance'): bool { try{Limit::admit(Environment::Test,$uid,$command);return true;}catch(EnomTestCallLimit){return false;} }
$t0=$clock->instant;$uid='Synthetic-UID';

same(['day'=>1000,'minute'=>60],Limit::limits(),'Defaults: 1000 per 24-hour window, 60 per minute');
same(hash('sha256','synthetic-uid'),Limit::account($uid),'Account key is the lower-cased UID hash LIVE uses');
config(['domains.enom_test_sends_per_day'=>5,'domains.enom_test_sends_per_minute'=>3]);
$generation=EnomTestCalls::refusalGeneration();
same([true,true,true,false],[admits($uid),admits($uid),admits($uid,'Purchase'),admits($uid)],'Fourth send in one minute is refused');
expect(EnomTestCalls::refusedSince($generation),'A refusal is the typed definitely-unsent path');
// The published contract recognises the refusal typed, wrapped, or replaced after its mark, and nothing else.
$mark=SendGuard::mark();try{Limit::admit(Environment::Test,$uid,'GetBalance');}catch(EnomTestCallLimit $refused){}
same([1,true,true,true,false,false],[SendGuard::CONTRACT,SendGuard::refusedBeforeSend($refused),SendGuard::refusedBeforeSend(new RuntimeException('Wrapped',0,$refused)),
    SendGuard::refusedBeforeSend(new RuntimeException('Replaced'),$mark),SendGuard::refusedBeforeSend(new RuntimeException('Replaced'),SendGuard::mark()),
    SendGuard::refusedBeforeSend(new RuntimeException('Other'))],'Send guard contract names refusals before sending');
same(3,Limit::usage($uid)['day'],'Refusals record no attempt');
$clock->instant=$t0->modify('+61 seconds');Carbon\Carbon::setTestNow($clock->instant);RateLimiter::clear('domains.enom_test.'.Limit::account($uid).':minute');
same([true,true,false],[admits($uid),admits($uid),admits($uid)],'Day ceiling still holds in the next minute');
same(['day'=>5,'day_limit'=>5,'minute'=>2,'minute_limit'=>3,'catalogue'=>0,'catalogue_limit'=>1],Limit::usage($uid),'Usage reports both windows and our catalogue share');
expect(str_contains(Limit::facts($uid),'5 of 5'),'Facts show the window count');
// The existing native fixture covers saved bindings and shared counters; a unit test cannot.
fixtureAccount(1,'enom',$uid);
foreach([0=>$uid,1=>'other-uid'] as $server=>$submittedUid){
    $notice=SettingsActions::refusal(new EnomTestCallLimit,'configure',['uid'=>$submittedUid],$server);
    expect(str_contains($notice,'5 of 5')&&str_contains($notice,'2 of 3')&&str_contains($notice,'Limit reached'),
        'Connect refusal uses submitted login usage for a new account and the saved login for an existing account');
}
same(['day'=>0,'day_limit'=>5,'minute'=>0,'minute_limit'=>3,'catalogue'=>0,'catalogue_limit'=>1],Limit::usage('other-uid'),'Accounts are counted apart');
same([true,true],[admits('OTHER-UID'),admits('other-uid')],'Another login has its own limit');
same(2,Limit::usage('Other-Uid')['day'],'UID case aliases share one limit');
RateLimiter::clear('domains.enom_test.'.Limit::account($uid).':day');RateLimiter::clear('domains.enom_test.'.Limit::account($uid).':minute');
foreach([0,'5',-1,100001,1.5,null,true] as $bad){
    foreach(['domains.enom_test_sends_per_day','domains.enom_test_sends_per_minute'] as $key){
        $saved=config($key);config([$key=>$bad]);
        same(false,admits('fresh-uid'),'Setting '.$key.'='.var_export($bad,true).' refuses');
        expect(str_contains(Limit::facts('fresh-uid'),$bad===0?'is 0':'invalid'),'Facts explain the setting '.var_export($bad,true));
        config([$key=>$saved]);
    }
}
config(['domains.enom_test_sends_per_day'=>100000,'domains.enom_test_sends_per_minute'=>100000]);same(true,admits('fresh-uid'),'Upper bound is allowed');
config(['domains.enom_test_sends_per_day'=>5,'domains.enom_test_sends_per_minute'=>3]);
Limit::admit(Environment::Live,$uid,'Purchase');same(0,Limit::usage($uid)['day'],'LIVE sends are not counted here');
DB::transaction(function(){same(false,admits('fresh-uid'),'Refused inside an outer transaction, so a rollback cannot refund it');});
$fault=true;Event::listen(\Illuminate\Cache\Events\RetrievingKey::class,static function($e)use(&$fault){if($fault&&str_starts_with($e->key,'domains.enom_test.')){throw new RuntimeException('Synthetic cache error');}});
try{Limit::admit(Environment::Test,'fresh-uid','Check');throw new LogicException('A cache error must refuse');}catch(EnomTestCallLimit $error){same('unreadable',$error->reason,'Cache failure refuses as unreadable');}
expect(str_contains(Limit::facts('fresh-uid'),"Couldn't read"),'Facts report an unreadable count');$fault=false;
// Memcached reports a timeout as null, which Repository::get otherwise substitutes with zero.
if(!class_exists('Memcached')){class Memcached {const RES_SUCCESS=0,RES_NOTFOUND=16,RES_TIMEOUT=31;}}
$dayKey='domains.enom_test.'.Limit::account('cache-fault-uid').':day';
$client=new class($dayKey) {
    public array $values;public int $code=Memcached::RES_SUCCESS;public bool $fault=true;
    public function __construct(private string $key){$this->values=[$key=>5,$key.':timer'=>time()+86400];}
    public function get($key){if($this->fault&&$key===$this->key){$this->code=Memcached::RES_TIMEOUT;return false;}$this->code=array_key_exists($key,$this->values)?Memcached::RES_SUCCESS:Memcached::RES_NOTFOUND;return $this->values[$key]??false;}
    public function getResultCode(){return $this->code;}
    public function add($key,$value,$ttl){if(isset($this->values[$key])){return false;}$this->values[$key]=$value;return true;}
    public function increment($key,$amount){return $this->values[$key]+=$amount;}
};
$store=new class($client) extends \Illuminate\Cache\MemcachedStore {public function __construct($client){$this->memcached=$client;$this->prefix='';}};
$repository=new \Illuminate\Cache\Repository($store);$real=RateLimiter::getFacadeRoot();
app('cache')->extend('synthetic-memcached',fn()=>$repository);
config(['cache.limiter'=>'failed-counter','cache.stores.failed-counter'=>['driver'=>'synthetic-memcached']]);
RateLimiter::swap(new \Illuminate\Cache\RateLimiter($repository));
try{Limit::admit(Environment::Test,'cache-fault-uid','Check');throw new LogicException('A silent cache timeout must never admit at the exhausted cap');}catch(EnomTestCallLimit $error){same('unreadable',$error->reason,'Silent read fault refuses as unreadable');}
same(null,Limit::usage('cache-fault-uid')['day'],'A silent read fault reports unknown usage');
$client->fault=false;same(5,Limit::usage('cache-fault-uid')['day'],'The intact exhausted count was not reset or incremented by the read fault');
same(false,admits('cache-fault-uid'),'A readable exhausted count still refuses');
same(true,admits('cache-miss-uid'),'A genuine missing key starts a window');
RateLimiter::swap($real);config(['cache.limiter'=>'domains-test']);
same(false,admits(''),'An empty UID refuses');
echo "Enom TEST send limit: day, minute, accounts, settings, LIVE, transactions and cache errors passed.\n";

// Native fixture is required: reviewed native settings, permissions, shared login counts and atomic audit.
require_once __DIR__.'/Support/staff-tlds.php';
$staff=staffUser(['admin.domains.view','admin.domains.manage-policy',Review::permission('configure')]);
$server=Server::findOrFail(1);$account=Account::where('server_id',1)->sole();
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account);
$review=static function(?string $stamp=null)use($staff): Review {
    return new Review($staff->id,1,null,'call_limits',Review::ticket($staff->id,1,null,'call_limits',$stamp??Review::stamp(1,null)),'Adjust our runaway guard');
};
$write=static fn($r,$day,$minute=3)=>ApiCallLimits::save($r,['day'=>$day,'minute'=>$minute]);
same([true,true],[admits($uid),admits($uid)],'Seed current usage before lowering the guard');
$before=\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\ApiCallLimits::usage($binding);
// Real encrypted credential binding; synthetic verifier performs no provider I/O.
$allowanceRegistry=new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$allowanceRegistry->register('enom',['uid','token'],new class implements \Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier {
 public function verify(Environment $environment,array $credentials):string{return $credentials['uid'];}
},static fn()=>throw new LogicException('Allowance never resolves a provider'));
$allowanceBindings=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($allowanceRegistry);
$allowanceBindings->configure(1,'enom',Environment::Test,['uid'=>$uid,'token'=>'synthetic-allowance-token']);
// Feed allowance needs the TEST catalogue on; without it every allowance reads 0.
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true]);
$offerPorts=new \Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferPorts($allowanceBindings,$clock);
$allowance=fn()=>$offerPorts->allowance($binding,\Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background);
$stale=$review();$changed=$review();$write($changed,2,2);
same(['used'=>$before['used'],'limit'=>2],\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\ApiCallLimits::usage($binding),'Sync capacity sees the saved cap immediately');
same(['day'=>2,'minute'=>2],Limit::limits($uid),'Physical guard reads the same saved limits');
same(0,$allowance(),'Reduced cap immediately closes active feed allowance');
same(false,admits($uid),'Lowering below usage refuses further sends');
same(5,Limit::usage('other-uid')['day_limit'],'Another login keeps the config default');
same(2,Limit::usage(strtoupper($uid))['day_limit'],'UID case aliases share the saved cap');
tldRefusal(fn()=>$write($stale,10),'Settings changed. Reload this page.');
tldRefusal(fn()=>$write($changed,10),'Settings changed. Reload this page.');
$rows=Review::historyRows($server);$audit=end($rows);
same($staff->id,$audit['actor_id'],'Switch log records the staff member');expect(isset($audit['at']),'Switch log records when');
same(['day'=>5,'minute'=>3],$audit['before']['call_limits'],'Switch log records old effective limits');
same(['day'=>2,'minute'=>2],$audit['after']['call_limits'],'Switch log records new limits');
foreach([0,-1,100001,'1.5',true,'1e3'] as $bad){
    try{$write($review(),$bad);expect(false,'Invalid cap accepted');}catch(DomainException){}
    same(2,Limit::usage($uid)['day_limit'],'Invalid edit leaves the guard intact');
}
$denied=$review();$staff->role->update(['permissions'=>['admin.domains.view','admin.domains.manage-policy']]);
tldRefusal(fn()=>$write($denied,10),'Current staff permissions required.');
same(2,Limit::usage($uid)['day_limit'],'Revoked settings permission refuses the edit');

// The same override feeds Live readers and its atomic reservation guard, without touching reserved spend.
$staff->role->update(['permissions'=>['admin.domains.view','admin.domains.manage-policy',Review::permission('configure')]]);
$write($review(),100,3);
same(1,$allowance(),'Minute ceiling still limits the raised daily allowance');
// Our catalogue share counts catalogue sends only: other work at thirty percent leaves it open.
RateLimiter::increment('domains.enom_test.'.Limit::account($uid).':day',86400,28);
same(70,ApiCallLimits::usage($binding)['limit']-ApiCallLimits::usage($binding)['used'],'Daily cap still has room at thirty percent used');
same(1,$allowance(),'Active feed keeps its minute-bound room at thirty percent used by other work');
// Unknown usage still closes the execution guard, but it must not be presented as a measured zero.
$fault=true;
same(null,\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\ApiCallLimits::usage($binding),'Unreadable send storage makes usage unknown');
same(0,$allowance(),'Unknown usage keeps active feed allowance closed');
$fault=false;
$write($review(),200,3);
RateLimiter::clear('domains.enom_test.'.Limit::account($uid).':minute');same(3,$allowance(),'Raised daily cap still honors the saved minute allowance');
config(['app.url'=>'https://billing.example.test','domains.enom_live.site'=>'https://billing.example.test','domains.enom_identity.environment'=>'live']);
$liveServer=Server::create(['name'=>'Synthetic live cap','type'=>'server','extension'=>'Domains','enabled'=>true]);
$live=Account::withVerifiedBindingWrite(static fn()=>Account::create(['server_id'=>$liveServer->id,'registrar_key'=>'enom','environment'=>'live','stable_identity'=>'live-cap-uid']));
Account::withVerifiedBindingWrite(fn()=>$live->update(['live_site'=>'https://billing.example.test']));
$liveBinding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($live);
config(['domains.enom_live.accounts'=>['live-cap-uid'=>['fingerprint'=>$liveBinding->fingerprint,'daily_call_cap'=>6,'daily_spend_limit_usd'=>'25.00']]]);
EnomLiveCalls::reserve($liveBinding);
EnomLiveCalls::reserve($liveBinding);
// Missing, zero and invalid Live limits need a settings fix, not a promise that midnight restores calls.
foreach([null,0,'invalid'] as $badCap){
    config(['domains.enom_live.accounts.live-cap-uid.daily_call_cap'=>$badCap]);
    $facts=\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::calls($live);
    same('Our saved daily call limit is missing or 0. Ask your site admin to set a limit above 0 using Edit on API calls.',
        $facts['sub'],'An unusable Live call limit names the settings fix instead of waiting for reset');
    try{EnomLiveCalls::reserve($liveBinding);expect(false,'Unusable Live cap allowed a call');}catch(EnomTestCallLimit){}
}
config(['domains.enom_live.accounts.live-cap-uid.daily_call_cap'=>6]);
$liveReview=new Review($staff->id,$liveServer->id,null,'call_limits',Review::ticket($staff->id,$liveServer->id,null,'call_limits',Review::stamp($liveServer->id,null)),'Adjust our Live runaway guard');
$write($liveReview,1);
same(['used'=>2,'limit'=>1],\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\ApiCallLimits::usage($liveBinding),'Live sync capacity uses the same saved cap immediately');
same('Limit reached. Further calls wait until the count resets.',
    \Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::calls($live)['sub'],'A positive exhausted Live limit still explains the count reset');
try{EnomLiveCalls::reserve($liveBinding);expect(false,'Live send exceeded lowered cap');}catch(EnomTestCallLimit){}
same('25.00',EnomLive::account($liveBinding)['daily_spend_limit_usd'],'Daily spend is unchanged');
same(2,(int)DB::table(EnomLiveCallSchema::TABLE)->value('used'),'Lowering never resets reservations');
echo "Reviewed per-login call cap writes, stale pages, audit and TEST/Live sync/send readers passed.\n";
$nativeSuccessful=true;
