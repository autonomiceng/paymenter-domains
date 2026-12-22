<?php
// Enom 444f31c TransferOrders precheck scenarios; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, Environment, Query, RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
extract(commerceFixture(true)); $calls=0; $status=200;
$rdap=new Rdap(static function($url)use(&$calls,&$status){$calls++;same(0,Illuminate\Support\Facades\DB::transactionLevel(),'RDAP outside locks');
    return ['status'=>str_contains($url,'dns.json')?200:$status,'body'=>json_encode(str_contains($url,'dns.json')
        ?['services'=>[[['com'],['https://rdap.example.com/']]]]
        :['objectClassName'=>'domain','ldhName'=>'example.com','status'=>['active'],'events'=>[
            ['eventAction'=>'registration','eventDate'=>'2020-01-01T00:00:00Z'],['eventAction'=>'expiration','eventDate'=>'2027-01-01T00:00:00Z']]])];});
$eligibility=activeFixtureEligibility($bindings,$clock, $offers,new TransferPrecheck($rdap));
$s=$offers->selection('com','transfer',1);$server=App\Models\Server::find($s->serverId);
commerceReject(fn()=>$eligibility->observe('example.com',$s,[1]));same(0,$calls,'No lookup without explicit allowlist');
$server->settings()->create(['key'=>'domains_transfer_endings','value'=>'com']);
// Worker preflight builds an internal selection without a public cart receipt.
// Retired registry columns cannot supply or veto its current typed provider facts.
Illuminate\Support\Facades\DB::table('domains_tlds')->where('id',$tlds[0]->id)->update(['registry_fields'=>null]);
$workerSelection=new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\SaleSelection('com',$s->serverId,$s->registrar,$s->fingerprint,0,'transfer',1,'USD',0,0);
same([60,60],TransferPrecheck::rules($workerSelection),'Worker preflight uses current typed registry facts without a cart receipt');
same([60,60],Illuminate\Support\Facades\DB::transaction(fn()=>TransferPrecheck::rules($workerSelection,true)),'Seal rules use the same locked current facts');
$foreignSelection=new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\SaleSelection('com',$s->serverId,$s->registrar,str_repeat('f',64),0,'transfer',1,'USD',0,0);
commerceReject(fn()=>TransferPrecheck::rules($foreignSelection));
$beforeFactsClock=$clock->instant;$clock->instant=$clock->instant->modify('+2 days');commerceReject(fn()=>TransferPrecheck::rules($workerSelection));$clock->instant=$beforeFactsClock;

$token=$eligibility->observe('example.com',$s,[1]);same($s->serverId,$eligibility->require($token,'example.com',[1])->serverId,'Accepted transfer receipt');
same(2,$calls,'One bootstrap plus one domain read');
foreach([['example.net',$s,[1]],['example.com',$s,[2]]]as[$name,$selection,$identity]){commerceReject(fn()=>$eligibility->require($token,$name,$identity));}
$status=404;commerceReject(fn()=>$eligibility->observe('example.com',$s,[1]));
$status=503;$unknown=$eligibility->observe('example.com',$s,[1]);expect(is_string($unknown),'Unknown RDAP stays advisory with registrar proof');$status=200;
foreach([null,true]as$premium){$reads->premium=$premium;commerceReject(fn()=>$eligibility->observe('example.com',$s,[1]));}$reads->premium=false;
$reads->available=false;commerceReject(fn()=>$eligibility->observe('example.com',$s,[1]));$reads->available=true;
$setting=$server->settings()->create(['key'=>'domains_transfer_creation_lock_days','value'=>'366']);
commerceReject(fn()=>$eligibility->observe('example.com',$s,[1]));$setting->update(['value'=>'30']);
commerceReject(fn()=>$eligibility->require($token,'example.com',[1]));$setting->update(['value'=>'60']);
$server->settings()->where('key','domains_transfer_endings')->update(['value'=>'net']);commerceReject(fn()=>$eligibility->require($token,'example.com',[1]));
$server->settings()->where('key','domains_transfer_endings')->update(['value'=>'com']);
$registry=static function(?array $schema)use($ports,$tlds,$clock):void {
    $clock->instant=$clock->instant->modify("+1 second");
    $t=$tlds[0]->fresh();$b=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$t->server_id)->sole());
    $f=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::facts($t->catalogue_facts);$q=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($b,['com'],'register');
    $ports->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FactsObserved($b,'com',new \Paymenter\Extensions\Servers\Domains\Catalogue\Facts(...array_replace(get_object_vars($f),['registryFields'=>$schema,'observedAt'=>$clock->now()]))),$ports->readOffers($q,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
};
// Each facts change advances the offer revision; select fresh so only the schema can refuse.
foreach([null,[['name'=>'unaccepted']]]as$schema){$registry($schema);commerceReject(fn()=>$eligibility->observe('example.com',$offers->selection('com','transfer',1),[1]));}$registry([]);$s=$offers->selection('com','transfer',1);
foreach(['example.net','sub.example.com','xn--abc.com']as$name){commerceReject(fn()=>$eligibility->observe($name,$s,[1]));}
$ns=App\Models\Server::find($tlds[1]->server_id);
activeFixtureSeller($fixturePorts,'com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->value('revision'),$ns->id,true,true);$nsSelection=$offers->selection('com','transfer',1);
same([60,60],TransferPrecheck::rules($nsSelection),'NameSilo seller offer needs no Enom-only fallback acceptance');
$nsEndings=$ns->settings()->create(['key'=>'domains_transfer_endings','value'=>'net']);
commerceReject(fn()=>TransferPrecheck::rules($nsSelection));
$nsEndings->update(['value'=>'com']);
$wire=new class implements Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\DeadlineTransport {
    public function send($environment,$context,$request,#[SensitiveParameter] string $apiKey): Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\TransportResponse {throw new LogicException('Deadline required');}
    public function sendWithin($environment,$context,$request,#[SensitiveParameter] string $apiKey,int $timeoutMs): Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\TransportResponse {
        return new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\TransportResponse(200,json_encode(['request'=>['operation'=>$request->command],'reply'=>['code'=>300,'detail'=>'success','available'=>[['domain'=>'example.com','price'=>'12.34','premium'=>0]]]]));
    }
};
$nsBinding=new AccountBinding('namesilo',$ns->id,Environment::Test,'account-namesilo');
$nsDriver=new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Driver(new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Client($nsBinding,'synthetic',$wire));
$nsContext=new RequestContext($nsBinding,RequestOrigin::Interactive,$now->modify('+25 seconds'),new RequestBudget(3),$clock);
same(false,$nsDriver->availability(new Query('example.com',Action::Transfer,1),$nsContext)->evidence()->premium,'Synthetic NameSilo reply carries premium=0');
same(false,(new TransferPrecheck($rdap))->check('example.com',$nsSelection,$nsDriver,$nsContext)['rdap_unchecked'],'Explicit NameSilo ordinary transfer evidence accepted');
$reads->premium=null; commerceReject(fn()=>$eligibility->observe('example.com',$nsSelection,[1])); $reads->premium=false;
$budget=new RequestBudget(1);$context=new RequestContext(new AccountBinding('enom',1,Environment::Test,'synthetic'),RequestOrigin::Interactive,$now->modify('+25 seconds'),$budget,$clock);
$bounded=0;$fresh=new Rdap(static function()use(&$bounded){$bounded++;return ['status'=>200,'body'=>'{"services":[[["com"],["https://rdap.example.com/"]]]}'];});
$r=$fresh->precheck('example.com',60,60,$now,$context);same(1,$bounded,'Neutral budget prevents second wire call');expect($r['warning']!==null,'Exhausted lookup stays unknown');
$clock->instant=$now; $timeouts=[];
$context=new RequestContext($context->binding,RequestOrigin::Interactive,$now->modify('+250 milliseconds'),new RequestBudget(2),$clock);
$fresh=new Rdap(static function($url,$timeout)use(&$timeouts,$clock){$timeouts[]=$timeout;$clock->instant=$clock->instant->modify('+1 second');return ['status'=>200,'body'=>'{"services":[[["com"],["https://rdap.example.com/"]]]}'];});
$r=$fresh->precheck('example.com',60,60,$now,$context);same([250],$timeouts,'Remaining deadline caps transport and prevents second lookup');expect($r['warning']!==null,'Expired lookup remains unknown');
echo "Transfer precheck, allowlist, neutral eligibility, registry and budget refusals passed.\n";$nativeSuccessful=true;
