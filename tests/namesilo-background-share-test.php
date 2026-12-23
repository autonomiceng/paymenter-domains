<?php
// Native fixture: the installed TEST reader, admitted wire, daily ledger and holding scheduler decide what background reads may send.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/Support/namesilo-test-activation.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
use App\Models\{Category,Order,Product,Service};
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{Environment,RequestBudget,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\BackgroundReads;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LiveReservations};
function curl_init(): object {return new \stdClass;}
function curl_setopt_array($h,array $options): bool {$GLOBALS['shareOptions']=array_replace($GLOBALS['shareOptions']??[],$options);return true;}
function curl_getinfo($h,int $option): int {return 200;}
function curl_close($h): void {}
function curl_exec($h): bool {
    $o=$GLOBALS['shareOptions'];$command=basename(parse_url($o[CURLOPT_URL],PHP_URL_PATH));$GLOBALS['shareSent'][]=$command;
    // An owned, active domain, so a refresh goes on to read its contacts and records.
    $reply=['code'=>300,'detail'=>'success']+match($command){
        'getAccountBalance'=>['balance'=>'123.45'],
        'getDomainInfo'=>['created'=>'2026-01-01','expires'=>'2027-12-17','status'=>'Active','locked'=>'Yes','private'=>'No','auto_renew'=>'No',
            'nameservers'=>[['nameserver'=>'ns1.example.net'],['nameserver'=>'ns2.example.net']],
            'contact_ids'=>['registrant'=>'1','administrative'=>'1','technical'=>'1','billing'=>'1']],
        'contactList'=>['contact'=>['contact_id'=>'1','first_name'=>'Synthetic','last_name'=>'Person','company'=>'','address'=>'1 Example Street',
            'address2'=>'','city'=>'Portland','state'=>'OR','zip'=>'97201','country'=>'US','email'=>'synthetic@example.com','phone'=>'+1.5035550123']],
        'dnsListRecords'=>['resource_record'=>[]],
        'dnsSecListRecords'=>['ds_record'=>[]],
        default=>[]};
    $body=json_encode(['request'=>['operation'=>$command],'reply'=>$reply]);
    return ($o[CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
}
// A cap of 10 leaves background reads 5 calls of each UTC day.
config(['domains.namesilo_test.daily_call_cap'=>10]);
$clock = new \Paymenter\Extensions\Servers\Domains\Tests\FakeClock(app(Clock::class)->now());
app()->instance(Clock::class, $clock);
$ledger=new LiveReservations(new TestReservationPolicy,Environment::Test);$GLOBALS['shareSent']=[];
$reader=app(AccountBindings::class)->reader($binding->serverId);
$balance=static fn()=>$reader->balance(new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(5),$clock));
// One purchased holding with its native service and record reads on, so a refresh reads ownership, then its records.
$server->settings()->updateOrCreate(['key'=>'domains_dns_tools'],['value'=>'1']);
$tld=Tld::create(['server_id'=>$server->id,'registrar_key'=>'namesilo','account_fingerprint'=>$binding->fingerprint,'tld'=>'com']);
$product=Product::create(['name'=>'Synthetic .com','slug'=>NativeCatalogue::slug($tld,'register'),'server_id'=>$server->id,'hidden'=>true,
    'category_id'=>Category::firstOrCreate(['slug'=>'domains'],['name'=>'Domains','description'=>'Domains'])->id,'allow_quantity'=>'separated']);
foreach(['domains_catalogue'=>'1','domains_tld_id'=>(string)$tld->id,'domains_action'=>'register','domains_registrar'=>'namesilo'] as $key=>$value){
    $product->settings()->create(['key'=>$key,'value'=>$value,'type'=>'string','encrypted'=>false]);
}
$plan=$product->plans()->create(['name'=>'1 year','type'=>'recurring','billing_period'=>1,'billing_unit'=>'year']);
$order=Order::create(['user_id'=>$staff->id,'currency_code'=>'USD']);
$service=Service::withoutEvents(static function()use($staff,$order,$product,$plan):Service {
    $s=Service::create(['user_id'=>$staff->id,'order_id'=>$order->id,'product_id'=>$product->id,'plan_id'=>$plan->id,'quantity'=>1,'price'=>'10.00','currency_code'=>'USD','status'=>'active']);
    $s->properties()->create(['key'=>'domain','value'=>'reserve-share-placeholder.com']);return $s;
});
$d=Domain::create(['server_id'=>$server->id,'registrar_key'=>'namesilo','account_fingerprint'=>$binding->fingerprint,'user_id'=>$staff->id,
    'service_id'=>$service->id,'domain'=>'reserve-share-placeholder.com','sld'=>'reserve-share-placeholder','tld'=>'com','status'=>'active','provenance'=>'purchased','provider_expires_at'=>'2027-12-17','confirmed_revision'=>1,
    'snapshot'=>['checkout'=>['user_id'=>$staff->id,'service_id'=>$service->id,'order_id'=>$order->id,'product_id'=>$product->id,
        'annual_plan_id'=>$plan->id,'name'=>'reserve-share-placeholder.com','action'=>'register']]]);
$turn=static fn()=>app(HoldingObservationWork::class)->turn((object)['server_id'=>$server->id,'account_fingerprint'=>$binding->fingerprint],static fn()=>null);
$work=static fn()=>HoldingObservationWork::current($d->fresh())->sole();
for($i=0;$i<5;$i++){$ledger->reserve($binding);}
same('read_deferred',$turn(),'A due refresh waits once background reads used their share');
same([[],0],[$GLOBALS['shareSent'],(int)$work()->tries],'Waiting sends nothing and is not a failed read');
// With one call left, the refresh reads ownership, then waits at its first records read instead of failing.
DB::table('domains_enom_live_calls')->update(['used'=>4]);$due=(int)$work()->due_at;
same('read_deferred',$turn(),'A refresh that reaches the share partway through waits');
same(['getDomainInfo'],$GLOBALS['shareSent'],'Only the ownership read was sent');
same([0,$due],[(int)$work()->tries,(int)$work()->due_at],'The refresh keeps its tries and due time');
$observation=$d->fresh()->observation??[];
same([false,false,false],[isset($observation['record_hold']),isset($observation['record_failure']),isset($observation['records'])],'No hold, failure or partial records are saved');
// The share runs out after the turn's check and before the first read: the ownership read waits too, with no failure saved.
DB::table('domains_enom_live_calls')->update(['used'=>4]);DB::table('domains_observation_work')->update(['lease_until'=>0]);$GLOBALS['shareSent']=[];
$raced=false;$race=static function()use(&$raced):void {
    if(!$raced&&DB::table('domains_observation_work')->whereNotNull('claim')->exists()){DB::table('domains_enom_live_calls')->update(['used'=>5]);$raced=true;}
};
same('read_deferred',app(HoldingObservationWork::class)->turn((object)['server_id'=>$server->id,'account_fingerprint'=>$binding->fingerprint],$race),'A refresh refused at its first read waits');
same([true,[],0,$due],[$raced,$GLOBALS['shareSent'],(int)$work()->tries,(int)$work()->due_at],'Nothing is sent and the refresh keeps its tries and due time');
$observation=$d->fresh()->observation??[];
same([false,false],[isset($observation['record_hold']),isset($observation['record_failure'])],'No hold or failure is saved');
// The same scope holds every background send, and reads outside it keep the rest of the cap.
DB::table('domains_enom_live_calls')->update(['used'=>4]);$GLOBALS['shareSent']=[];
$deferred=false;
try{BackgroundReads::run($binding,static function()use($balance):void {$balance();$balance();});}catch(\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred){$deferred=true;}
same([true,['getAccountBalance']],[$deferred,$GLOBALS['shareSent']],'A background read group stops sending at the share and waits');
same(5,$ledger->usage($binding)['used'],'The refused read reserves nothing');
// Checkout, staff Sync now and renewals read outside the background scope.
$balance();
same(['getAccountBalance','getAccountBalance'],$GLOBALS['shareSent'],'A read outside the background scope still sends');
same(6,$ledger->usage($binding)['used'],'Other work spends the half background reads left');
// Two first observations on the same account use the same contact profile.
Schema::create('cache', static function ($table): void {
    $table->string('key')->primary(); $table->mediumText('value'); $table->integer('expiration');
});
$clock->instant = $clock->now()->modify('+1 day');
$otherService = $service->replicate();
Service::withoutEvents(fn () => $otherService->save());
$otherName = 'reserve-share-other.com';
Service::withoutEvents(fn () => $otherService->properties()->create(['key'=>'domain', 'value'=>$otherName]));
$other = $d->replicate(['observation', 'last_synced_at']);
$other->fill(['service_id'=>$otherService->id, 'domain'=>$otherName, 'sld'=>'reserve-share-other',
    'snapshot'=>['checkout'=>array_replace($d->snapshot['checkout'], ['service_id'=>$otherService->id, 'name'=>$otherName])]])->save();
config(['domains.namesilo_test.daily_call_cap'=>20]);
$GLOBALS['shareSent'] = [];
$turn();
$clock->instant = $clock->now()->modify('+1 minute');
$turn();
same([
    ['getDomainInfo', 'dnsListRecords', 'dnsSecListRecords', 'listRegisteredNameServers', 'contactList',
        'getDomainInfo', 'dnsListRecords', 'dnsSecListRecords', 'listRegisteredNameServers'], 'Synthetic',
], [$GLOBALS['shareSent'], $other->fresh()->observation['records']['settings']['contacts']['facts']['contacts']['registrant']['first_name'] ?? null],
    'A second background holding gets the same contact facts without another call');
$nativeSuccessful=true;
