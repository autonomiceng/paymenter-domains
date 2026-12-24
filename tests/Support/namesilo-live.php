<?php
// The installed Live composition with synthetic replies: no provider access.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require_once __DIR__.'/site-dns-default.php';
require_once __DIR__.'/fixture-checkpoint.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts, Context, Edit, Intent, Projection, Query as OfferQuery};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferPorts;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Models\DnsTemplate;
use App\Models\{Role, Server};
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LiveActivation, LocalAccountEnrollment};
use Paymenter\Extensions\Servers\Domains\Data\{Environment, RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarFactories;
function curl_init(): object {return (object)['options'=>[]];}
function curl_setopt_array($h,array $options): bool {$h->options=array_replace($h->options,$options);return true;}
function curl_getinfo($h,int $option): int {return 200;}
function curl_close($h): void {}
function curl_exec($h): bool {
    same(0,DB::transactionLevel(),'Installed Live wire stays outside database locks');
    $o=$h->options;$url=parse_url($o[CURLOPT_URL]);parse_str($url['query'],$p);
    $command=basename($url['path']);$GLOBALS['liveCalls'][]=$command;
    same($GLOBALS['liveExpectedKey'],$p['key']??null,'Each physical request uses the current synthetic credential');
    same('www.namesilo.com',$url['host'],'Live composition uses the fixed Live origin');
    // Staff wait for the balance when turning requests on and for the domain read when saving a key; every other call here is background work.
    expect(str_starts_with($url['path'],'/apibatch/')||in_array($command,['getAccountBalance','getDomainInfo'],true)&&str_starts_with($url['path'],'/api/'),'Daily reads declare background routing');
    $GLOBALS['finishFinalCheck']?->__invoke();
    if($code=$GLOBALS['liveRefused']??null){return ($o[CURLOPT_WRITEFUNCTION])($h,json_encode(['request'=>['operation'=>$command,'ip'=>'192.0.2.10'],'reply'=>['code'=>$code,'detail'=>'Synthetic refusal']]))>0;}
    if($GLOBALS['liveFail']??false){throw new \RuntimeException('Synthetic lost reply');}
    if(in_array($command,['contactAdd','contactList'],true)&&isset($GLOBALS['liveProfileReply'])){
        unset($p['key'],$p['version'],$p['type']);
        $body=($GLOBALS['liveProfileReply'])('https://ote.namesilo.com/apibatch',$command,$p,25000);
        return ($o[CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
    }
    $reply=isset($GLOBALS['liveReplies'][$command])?$GLOBALS['liveReplies'][$command]():match($command){
        'registerDomain','transferDomain','contactAdd'=>[],
        'renewDomain'=>['domain'=>$p['domain'],'order_amount'=>'8.00'],
        'checkRegisterAvailability','checkTransferAvailability'=>['available'=>[['domain'=>$p['domains'],'price'=>$command==='checkRegisterAvailability'?'6.00':'7.00','premium'=>0]]],
        'getPrices'=>['com'=>['registration'=>'6.00','renew'=>'8.00','transfer'=>'7.00']],
        'getAccountBalance'=>['balance'=>'123.45'],
        'getDomainInfo'=>['created'=>'2026-01-01','expires'=>'2027-01-01','status'=>'Active','locked'=>'Yes','private'=>'No','auto_renew'=>'No',
            'nameservers'=>[['nameserver'=>'ns1.example.net','position'=>1],['nameserver'=>'ns2.example.net','position'=>2]]],
        'checkTransferStatus'=>['date'=>'2026-11-02','status'=>'Pending at Registry','message'=>'synthetic pending'],
    };
    $body=json_encode(['request'=>['operation'=>$command],'reply'=>['code'=>300,'detail'=>'success',...$reply]],JSON_THROW_ON_ERROR);
    return ($o[CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
}
(new Installation)->install();$installedFixture=true;$fixtureEnvironment=Environment::Live;
config(['app.url'=>'https://billing.example.com']);
require __DIR__.'/namesilo-registration-fixture.php';
$profileReply=$exchange;$registration->mode='300';
\Carbon\Carbon::setTestNow($clock->now());\Carbon\CarbonImmutable::setTestNow($clock->now());
// The fixture's approved account gets this Live site's switches and limits before the paid requests.
config(['domains.namesilo_account.environment'=>'live','domains.namesilo_live'=>['site'=>'https://billing.example.com','catalogue'=>true,'registration'=>true,'transfer'=>true,'management'=>true,
    'runtime_revision'=>'OFFLINE-v1','accounts'=>[['fingerprint'=>$binding->fingerprint,'currency'=>'USD','balance_funding'=>true,'daily_call_cap'=>100,'daily_spend_limit_usd'=>'40.00']]]]);
Server::findOrFail($binding->serverId)->settings()->create(['key'=>'domains_namesilo_transfer','type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$binding->fingerprint,'enabled'=>true])]);
$orders=[];
foreach(['register','transfer'] as $action){
    foreach($action==='register'?['allowed','withdrawn','lost']:['allowed','withdrawn'] as $scenario){
        $cart=commerceCart($user);
        commerceAdd($cart,$native->product($tlds[1],$action),placeholderComFixtureName('live-'.$action.'-'.$scenario.'-placeholder.com'));
        commerceCheckout($user,$cart)->assertHasNoErrors();
        $op=Domain::latest('id')->firstOrFail()->operations()->sole();
        DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'paid']);
        \App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'succeeded']);
        if($action==='transfer'){
            $request=\Illuminate\Http\Request::create('/internal-transfer-input','POST',['transfer_code'=>'SyntheticOnly']);
            $request->setUserResolver(fn()=>$user);$transfers->submitCode($request,$op->id);
        }
        $orders[$action][$scenario]=$op->id;
    }
}
// Turned off again: everything below starts from an account nobody has turned on with the saved key.
Server::findOrFail($binding->serverId)->settings()->whereIn('key',[LiveActivation::KEY,'domains_namesilo_transfer'])->delete();
config(['domains.namesilo_account.environment'=>'live','domains.namesilo_sandbox_enrollment.enabled'=>false]);
$registry=new RegistrarRegistry;expect(RegistrarFactories::bootstrap($registry),'Built-in local enrollment registered');
$bindings=new AccountBindings($registry);app()->instance(AccountBindings::class,$bindings);
// The installed readers staff use (price readiness at turn-on) must hold the Live bindings too.
\Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::reset();\Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::resolve(CallerPorts::class);
$server=Server::findOrFail($binding->serverId);$account=Account::where('server_id',$server->id)->sole();
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);$account->refresh();
$identity=$account->stable_identity;$credentials=['api_key'=>'placeholder-live-key'];
$GLOBALS['liveExpectedKey']=$credentials['api_key'];
$save=static function(string $key,array|string $value)use($server):void {
    $server->settings()->updateOrCreate(['key'=>$key],['encrypted'=>true,'type'=>'string','value'=>is_array($value)?json_encode($value,JSON_THROW_ON_ERROR):$value]);
};
$store=static function(array $credentials)use($save,$binding,$identity):void {
    $save('domains_credentials',$credentials);
    $save('domains_verified_credentials',hash_hmac('sha256',$binding->fingerprint.json_encode($credentials,JSON_THROW_ON_ERROR),(string)config('app.key')));
    $save(LocalAccountEnrollment::KEY,LocalAccountEnrollment::facts($binding,$identity,$credentials));
};
$store($credentials);
$history=['timezone'=>'UTC','lag'=>60,'retention'=>86400];
$evidence=['fingerprint'=>$binding->fingerprint,'site'=>'https://billing.example.com','confirmed_on'=>'2026-10-10',
    'reference'=>'OFFLINE synthetic answer','sha256'=>hash('sha256','OFFLINE synthetic answer'),'currency'=>'USD','complete_history'=>true,
    'history'=>['registration'=>$history,'renewal'=>$history,'transfer'=>$history],
    'portal_controls'=>['reject_invalid_contacts'=>true,'restore_disabled'=>true,'auto_replenishment_disabled'=>true]];
config(['domains.namesilo_live'=>['site'=>'https://billing.example.com','catalogue'=>true,'registration'=>true,'transfer'=>true,'renewal'=>true,'management'=>true,
    'runtime_revision'=>'OFFLINE-v1','accounts'=>[$identity=>['fingerprint'=>$binding->fingerprint,'currency'=>'USD','balance_funding'=>true,
        'daily_call_cap'=>100,'daily_spend_limit_usd'=>'40.00','evidence'=>$evidence]]]]);
$GLOBALS['liveCalls']=[];$GLOBALS['finishFinalCheck']=null;$ports=new RuntimePorts;app()->instance(RuntimePorts::class,$ports);
$context=static fn()=>new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(10),$clock,stopOnReadFailure:true);
$composition=static fn()=>(new \ReflectionMethod(RuntimePorts::class,'composition'))->invoke($ports,$account);
$engine=new LiveActivation(new ActivationEvidence);
$receipt=static function(bool $approved=true)use($save,$engine,$binding,$server):void {$approved?$save(LiveActivation::KEY,$engine->receiptFor($binding)):$server->settings()->where('key',LiveActivation::KEY)->delete();};
$toggleFeature=static fn(string $feature)=>static fn(bool $on)=>$save('domains_namesilo_'.$feature,['fingerprint'=>$binding->fingerprint,'enabled'=>$on]);
// Staff turned requests on with this key, and every feature is on.
$turnOn=static function()use($receipt,$toggleFeature):void {$receipt();foreach(['renewal','transfer','management'] as $feature){$toggleFeature($feature)(true);}};
// The account's price list, .com for up to ten years and the nameservers a new domain gets.
$publishPrices=static function()use($user,$native,$clock,$bindings,$binding,$context):CallerPorts {
    $template=DB::transaction(fn()=>DnsTemplate::create(['name'=>'Synthetic defaults','enabled'=>true,
        'nameservers'=>['ns1.provider.example','ns2.provider.example'],'edited_by'=>$user->id,'reason'=>'Test registration']));
    siteDnsFixture($template->id);
    $clock->instant=$clock->now()->modify('+1 second');
    $catalogue=new CallerPorts(new Projection($native),$clock,$bindings,static fn()=>null,
        static fn($b,$action)=>Offers::salesFeature($b,$action,false));
    $revision=$catalogue->readOffers(new OfferQuery($binding,['com'],'register'),Context::Staff)[0]->revision;
    $feed=(new OfferPorts($bindings,$clock))->feed($binding);
    foreach($feed->prices($context()) as $row){$revision=$catalogue->apply($row,$revision);}
    $catalogue->apply(Edit::override($binding,'com',new Intent(sell:true,longest:10,transfers:true)),$revision);
    return $catalogue;
};
$staff=commerceUser();
$staff->update(['role_id'=>Role::create(['name'=>'Purchase returns','permissions'=>[
    'admin.domains.view','admin.domains.manage','admin.invoices.update',
    StaffOperationReview::permission('refund'),StaffOperationReview::permission('release'),
]])->id]);
Auth::login($staff);
