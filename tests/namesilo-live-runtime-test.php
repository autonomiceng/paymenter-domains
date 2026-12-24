<?php
// Synthetic installed Live composition only; no provider access or activation proof.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/site-dns-default.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts,Context,Edit,Intent,Projection,Query as OfferQuery};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferPorts;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Models\DnsTemplate;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\StatusRead;
use App\Models\{Credit, Role, Server, Service};
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Operations\{ExecutionRecord, OperationFailure, OperationRefused, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, AccountReadBudget, LiveActivation, LiveReservations, LocalAccountEnrollment, RegistrarBalances,
};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactStepRetries;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Action, AttemptEvidence, Environment, Money, Query, RequestBudget, RequestContext,
    RequestOrigin, SendState, TransferStatus,
};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, ProfileAttempt};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LiveReservationLimit, LoginRefused};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestHoldReasons, StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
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
require __DIR__.'/Support/namesilo-registration-fixture.php';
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
// Report both missing installation seams on the base, before testing their retained guards.
$missing=[];
if(!$ports->registered($account)||!$ports->accepted($account)){$missing[]='Built-in Live runtime must compose the existing engines before activation';}
try{$reader=$bindings->reader($server->id);}catch(\Throwable){$missing[]='Built-in Live enrollment must install its admitted holding reader';}
expect($missing===[],implode('; ',$missing));
same([], $GLOBALS['liveCalls'],'Composition and readiness are local');
same(['register'=>false,'transfer'=>false],$ports->acquisitionGates($account),'Deployment flags alone cannot grant acquisition');
expect(!$account->fresh()->processing_enabled,'Composition cannot enable processing');
expect(!$reader instanceof \Paymenter\Extensions\Servers\Domains\Contracts\AdmittedRegistrarDriver,'Reader exposes no writer');
$context=static fn()=>new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(10),$clock,stopOnReadFailure:true);
$usage=fn()=>(new LiveReservations(new NameSiloLiveReservationPolicy))->usage($binding);
same('123.45',$bindings->reader($server->id,true)->balance($context())->evidence()->balance?->amount,'Balance-only entry uses admitted reader');
same(true,$reader->readDomain('example.com',$context())->evidence()->domain?->owned,'Installed holding reads normalize ownership');
$attempt=new AttemptEvidence($binding,new Query('example.com',Action::Transfer,1),'live-runtime-transfer',1,ExecutionRecord::RecordedNull,SendState::PossiblySent,$clock->now()->modify('-1 minute'),$clock->now());
same(TransferStatus::Pending,$reader->reconcile($attempt, $context(), StatusRead::Poll)->result()->evidence()->transfer,'Installed pending poll uses existing status adapter');
same(['used'=>3,'spend_micros'=>0],$usage(),'Read and poll attempts share the existing durable ledger');
$balances=new RegistrarBalances($bindings,$clock,new AccountReadBudget($clock));$balances->daily($account);$balances->daily($account);
same(4,count($GLOBALS['liveCalls']),'Daily balance due claim sends once');
same(4,$usage()['used'],'Daily worker uses admitted accounting');
$composition=static fn()=>(new \ReflectionMethod(RuntimePorts::class,'composition'))->invoke($ports,$account);
$initial=$composition();
foreach(RuntimePorts::TYPES as $key=>$type){expect($initial[$key] instanceof $type,'Real shared runtime port: '.$key);}
expect($ports->dedicatedObservationReader($binding) instanceof ObservationReader,'Dedicated read-only observation is installed');
expect($ports->observationReader($binding)->bindsTo($binding),'Observation reader has the same immutable account');
$engine=new LiveActivation(new ActivationEvidence);
$receipt=static function(bool $approved=true)use($save,$engine,$binding,$server):void {$approved?$save(LiveActivation::KEY,$engine->receiptFor($binding)):$server->settings()->where('key',LiveActivation::KEY)->delete();};
$receipt();
foreach(['renewal','transfer','management'] as $feature){$save('domains_namesilo_'.$feature,['fingerprint'=>$binding->fingerprint,'enabled'=>true]);}
expect($engine->current($binding),'Synthetic receipt models local activation only');
expect(Offers::salesFeature($binding,'register',false),'Live catalogue recognizes the accepted registration choice');
same(['register'=>true,'transfer'=>true],$ports->acquisitionGates($account),'Current receipt and feature choices enable the installed acquisition gates');
// Even a receipt for this deployment cannot supply its missing contact-creation capability.
config(['domains.namesilo_live.management'=>false]);$receipt();
expect($engine->current($binding),'Contact prerequisite test uses a current receipt, not a stale deployment');
same(['register'=>false,'transfer'=>false],$ports->acquisitionGates($account),'Acquisitions close before checkout when deployment contact creation is Off');
config(['domains.namesilo_live.management'=>true]);$receipt();
$cached=$composition();$features=(new \ReflectionProperty($cached['renewal'],'features'))->getValue($cached['renewal']);
expect($features->renewal&&$features->management,'Current reviewed renewal and management choices reach the shared engines');
$deny=static function(callable $work):void {
    $before=count($GLOBALS['liveCalls']);$refused=false;
    try{$work();}catch(\Throwable $e){$refused=true;expect(!str_contains($e->getMessage().$e->getTraceAsString(),'placeholder-live-key'),'Refusal redacts credentials');}
    expect($refused,'Stale or unadmitted handle must refuse');same($before,count($GLOBALS['liveCalls']),'Refusal performs no physical send');
};
$accepted=(new \ReflectionProperty($cached['renewal'],'accepted'))->getValue($cached['renewal']);
$accepted->requireCurrent($binding);
// Each retained engine also has to honor later withdrawals, without rebuilding its objects.
$save('domains_namesilo_renewal',['fingerprint'=>$binding->fingerprint,'enabled'=>false]);
$deny(fn()=>$accepted->requireCurrent($binding));
$save('domains_namesilo_renewal',['fingerprint'=>$binding->fingerprint,'enabled'=>true]);
$cached=$composition();
$accepted=(new \ReflectionProperty($cached['renewal'],'accepted'))->getValue($cached['renewal']);$accepted->requireCurrent($binding);
$exchange=(new \ReflectionProperty(\Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::class,'exchange'))->getValue($cached['management_protocol'])->getValue();
$transport=(new \ReflectionFunction($exchange))->getClosureThis();
$credentialCheck=(new \ReflectionProperty(AdmittedTransport::class,'credentials'))->getValue($transport)->getValue();
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
expect(is_array($credentialCheck(true)),'Current receipt and Orders On pass the final local credential guard');
$receipt(false);
expect(!Offers::salesFeature($binding,'register',false),'Withdrawing the approval closes catalogue sales');
same(['register'=>false,'transfer'=>false],$ports->acquisitionGates($account),'An account without its approval has every acquisition gate closed');
$deny(fn()=>$credentialCheck(true));
$receipt();
// The same installed Live account can publish the complete price list without per-ending configuration.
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
foreach(range(1,10) as $years){
    $sale=$catalogue->readOffers(new OfferQuery($binding,['com'],'register',$years),Context::Public)[0];
    expect($sale->available,'Live .com registration for '.$years.' years. '.$sale->reason);
}
// Exercise the installed transports with armed grants. The guard hook runs after credentials and cURL setup.
$profilesFor=static function()use($composition) {
    $runtime=$composition();
    $registration=(new \ReflectionProperty($runtime['acquisition'],'registration'))->getValue($runtime['acquisition']);
    return (new \ReflectionProperty($registration,'profiles'))->getValue($registration);
};
$liveTransport=static function()use($composition):AdmittedTransport {
    $runtime=$composition();
    $exchange=(new \ReflectionProperty(\Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::class,'exchange'))
        ->getValue($runtime['management_protocol'])->getValue();
    return (new \ReflectionFunction($exchange))->getClosureThis();
};
$purchaseParams=['domain'=>'example.com','auto_renew'=>0,'private'=>0];
$toggleFeature=static fn(string $feature)=>static fn(bool $on)=>$save('domains_namesilo_'.$feature,['fingerprint'=>$binding->fingerprint,'enabled'=>$on]);
$contactParams=['fn'=>'Synthetic','ln'=>'Contact'];
$finalCheck=false;$queryCount=0;$withdrawOn=null;$withdraw=null;
DB::listen(static function($query)use(&$finalCheck,&$queryCount,&$withdrawOn,&$withdraw):void {
    if($finalCheck&&str_starts_with($query->sql,'select')&&in_array(LocalAccountEnrollment::KEY,$query->bindings,true)
        &&++$queryCount===$withdrawOn){
        $finalCheck=false;$withdraw(false);
    }
});
$GLOBALS['finishFinalCheck']=static function()use(&$finalCheck):void {$finalCheck=false;};
$send=static function(string $feature,string $command,array $params,?Money $cost,callable $hook)use($liveTransport):array {
    $sendTransport=$liveTransport();$grant=$sendTransport->reservation;$before=count($GLOBALS['liveCalls']);$refused=false;
    config(['domains.provider_send_guard'=>static function($provider,$env,$wireCommand)use($command,$hook):void {
        if($wireCommand===$command){$hook();}
    }]);
    try {
        $unconsumed=$grant->run($feature,77,static function()use($grant,$sendTransport,$command,$params,$cost,&$refused):bool {
            $grant->reserve($command,$params,$cost);
            try {($sendTransport->exchange())('https://www.namesilo.com/apibatch',$command,$params,25000);}
            catch (LiveReservationLimit) {$refused=true;}
            return $grant->unconsumed(77);
        });
    } finally {config(['domains.provider_send_guard'=>null]);}
    return [$refused,$unconsumed,count($GLOBALS['liveCalls'])-$before];
};
$arm=static function()use(&$finalCheck,&$queryCount):void {$queryCount=0;$finalCheck=true;};
$results=[];
foreach ([
    'registration'=>['registerDomain',$purchaseParams+['years'=>1],$receipt,new Money('1.00','USD')],
    'transfer'=>['transferDomain',$purchaseParams,$toggleFeature('transfer'),new Money('1.00','USD')],
    'management'=>['contactAdd',$contactParams,$toggleFeature('management'),null],
] as $feature=>[$command,$params,$toggle,$cost]) {
    if($feature==='management'){$toggleFeature('transfer')(false);}
    // Measure the last credential query on this route, then withdraw there during a fresh final check.
    same([false,false,1],$send($feature,$command,$params,$cost,$arm),'Current '.$feature.' reaches the wire');
    $finalCheck=false;expect($queryCount>0,'Final credential queries ran for '.$feature);
    $withdrawOn=$queryCount;$withdraw=$toggle;
    $results[$feature.' during final check']=$send($feature,$command,$params,$cost,$arm);
    $finalCheck=false;same($withdrawOn,$queryCount,'Withdrawal ran during the final credential query for '.$feature);
    $withdrawOn=null;$toggle(true);
    if($feature==='management'){$toggleFeature('transfer')(true);}
}
$claims=new OperationClaims($bindings,$clock,$caps);
$staff=commerceUser();
$staff->update(['role_id'=>Role::create(['name'=>'Purchase returns','permissions'=>[
    'admin.domains.view','admin.domains.manage','admin.invoices.update',
    StaffOperationReview::permission('refund'),StaffOperationReview::permission('release'),
]])->id]);
Auth::login($staff);
$staffOperations=new StaffOperations($clock);

// Staff should be directed to the site switch before retrying a paid registration.
require_once __DIR__.'/Support/fixture-checkpoint.php';
$restore = nativeFixtureCheckpoint();
$registrationId = $orders['register']['allowed'];
$before = count($GLOBALS['liveCalls']);
try {
    config(['domains.namesilo_live.management' => false]);
    (new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock, $ports))->operation($registrationId);
    $held = Operation::findOrFail($registrationId);
    same(['held', 'write_disabled'], [$held->state, $held->safe_code], 'Worker saves a no-send hold');
    expect(RequestOffers::relevant('release', $held), 'Staff can otherwise release this held purchase');
    expect(RequestHoldReasons::releaseBlocked($held) !== null, 'Release is blocked until Live Management is on');
    config(['domains.namesilo_live.management' => true]);
    same(null, RequestHoldReasons::releaseBlocked($held->fresh()), 'Restoring Live Management removes that block');
    same($before, count($GLOBALS['liveCalls']), 'The hold and guidance made no registrar requests');
} finally {
    config(['domains.namesilo_live.management' => true]);
    $restore();
}

// A failed query is our own database, never an answer about the account or its contact: the paid order stays unsent with no hold, and the next worker buys it.
$GLOBALS['liveProfileReply']=$profileReply;$broken=null;$restore=nativeRegistrarCheckpoint($clock,$registration);
DB::connection()->beforeExecuting(static function(string $sql)use(&$broken):void {
    if($broken===null||$broken[1]!==null&&!in_array($broken[1],$GLOBALS['liveCalls'],true)||array_diff($broken[0],array_map(
        static fn(array $frame):string=>basename($frame['file']??'','.php'),debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)))!==[]){return;}
    $broken=null;throw new \Illuminate\Database\QueryException('sqlite',$sql,[],new \PDOException('Synthetic lock timeout'));
});
$forward=static function(int $seconds)use($clock):void {$clock->instant=$clock->now()->modify('+'.$seconds.' seconds');
    \Carbon\Carbon::setTestNow($clock->instant);\Carbon\CarbonImmutable::setTestNow($clock->instant);};
foreach(['register receipt'=>[['LiveActivation','WriteAcceptance'],null],'register contact send'=>[['ProfileContactOperations','AdmittedTransport'],null],
    'register contact read'=>[['ProfileContactOperations','AdmittedTransport'],'contactAdd'],'transfer switch'=>[['NameSiloFeatureSettings','AdmittedTransport'],null],
    'transfer contact send'=>[['ProfileContactOperations','AdmittedTransport'],null]] as $case=>$fault){
    [$action]=explode(' ',$case);$op=Operation::findOrFail($orders[$action]['allowed']);
    DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
    $op->update(['payload'=>[...$op->payload,'nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);
    $forward(60);$GLOBALS['liveCalls']=[];$broken=$fault;$thrown=null;
    $run=static fn()=>(new \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($op->id))->handle(app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class));
    $sent=static fn(string $command):int=>count(array_keys($GLOBALS['liveCalls'],$command,true));
    try{$run();}catch(\Throwable $error){$thrown=$error::class;}
    $op->refresh();same([\Illuminate\Database\QueryException::class,null,false,null,0],[$thrown,$broken,$op->state==='held',$op->safe_code,$sent($action.'Domain')],
        'A database error at the '.$case.' leaves the paid order unsent and unheld');
    $forward(361);$run();same([1,1],[$sent('contactAdd'),$sent($action.'Domain')],'The next worker adds one contact and buys once');
    $restore();
}

// NameSilo refuses this server's address on a write. The pause starts and names the address.
$op=Operation::findOrFail($orders['register']['allowed']);DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
$op->update(['payload'=>[...$op->payload,'nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);
$GLOBALS['liveCalls']=[];$GLOBALS['liveRefused']=113;
for($i=0;$i<2;$i++){$forward(361);(new \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($op->id))->handle(app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class));}
same([['contactAdd'],LoginRefused::ADDRESS.' 192.0.2.10'],[$GLOBALS['liveCalls'],AccountReadBudget::loginRefused($server->id)],'A refused write pauses the account after one call');
$GLOBALS['liveRefused']=null;$restore();
// A refused key stops a paid registration and a paid renewal. A new key for the account sends each once, after staff turn requests on again.
$run=static function(string $name)use(&$waiting,$forward):void {$forward(361);(new \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($waiting[$name]))->handle(app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class));};
$expires=null;$ordered=null;
$GLOBALS['liveReplies']=[
    'getDomainInfo'=>static function()use($clock,$registration,&$expires):array {return ['created'=>$clock->now()->format('Y-m-d'),'expires'=>$expires,'status'=>'Active','locked'=>'Yes','private'=>'No','auto_renew'=>'No',
        'nameservers'=>[['nameserver'=>'ns1.provider.example','position'=>1],['nameserver'=>'ns2.provider.example','position'=>2]],
        'contact_ids'=>array_fill_keys(['billing','technical','registrant','administrative'],(string)$registration->id)];},
    'listOrders'=>static function()use(&$ordered):array {return ['order'=>[['order_number'=>'901','order_date'=>$ordered[0]]]];},
    'orderDetails'=>static function()use(&$ordered):array {return ['order_number'=>'901','order_date'=>$ordered[0],'total'=>'6.00','order_details'=>[['description'=>$ordered[1].' - registration','years_qty'=>'1','status'=>'Processed','subtotal'=>'6.00']]];},
];
foreach(['allowed','lost'] as $scenario){$op=Operation::findOrFail($orders['register'][$scenario]);$op->update(['payload'=>[...$op->payload,'nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);}
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances::save(new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance($binding,'UTC',60,86400,'namesilo_registration_v1'));
require_once __DIR__.'/Support/staff-panel.php';
$review=static function()use($server):\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview {
    $class=\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::class;$actor=staffUser(['admin.domains.view','admin.domains.manage-policy',$class::permission('configure')]);
    return new $class($actor->id,$server->id,null,'configure',$class::ticket($actor->id,$server->id,null,'configure',$class::stamp($server->id,null)),'Replace the refused key');
};
$waiting=['first'=>$orders['register']['allowed'],'registration'=>$orders['register']['lost']];
$GLOBALS['liveCalls']=[];$run('first');$op=Operation::findOrFail($waiting['first']);$held=$op->domain;
$expires=$clock->now()->modify('+1 year')->format('Y-m-d');$ordered=[$clock->now()->modify('+1 second')->format('Y-m-d H:i:s'),$held->domain];
$run('first');same('succeeded',$op->fresh()->state,'The Live domain to renew is registered');
fixtureRules($server, ['scheduled_invoices'=>true, 'early_renewal'=>true]);
$bill=(new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling($bindings,app(\Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard::class),$clock,catalogue:$GLOBALS['caps']??null))->invoice($held->id,$user);
$waiting['renewal']=Operation::where('invoice_id',$bill->id)->sole()->id;\App\Helpers\ExtensionHelper::addPayment($bill->id,null,$bill->fresh()->total);
$GLOBALS['liveCalls']=[];$GLOBALS['liveRefused']=110;$run('renewal');$run('registration');
same(1,count($GLOBALS['liveCalls']),'After one refused read nothing more is sent');
$GLOBALS['liveRefused']=null;$GLOBALS['liveExpectedKey']='placeholder-repaired-key';$GLOBALS['liveCalls']=[];
$repair=new RegistrarRegistry;$repair->register('namesilo',['api_key'],new AccountVerifier,static fn()=>throw new \LogicException('Saving a key reads no domain'),
    authenticator:new class implements \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator {public function authenticate(Environment $environment,#[\SensitiveParameter] array $credentials): void {}});
$newKey=static function(string $key)use($repair,$server,$review):string {
    try{(new AccountBindings($repair))->configure($server->id,'namesilo',Environment::Live,['api_key'=>$key],$review());return 'saved';}catch(\DomainException $e){return $e->getMessage();}
};
// A new key is checked with one read of the newest verified domain the account holds. No answer and a key for another account save nothing.
$old=$bindings->credentialRevision($binding);
$GLOBALS['liveFail']=true;same([AccountBindings::KEY_UNANSWERED,$old],[$newKey('placeholder-repaired-key'),$bindings->credentialRevision($binding)],'No answer saves nothing');unset($GLOBALS['liveFail']);
$GLOBALS['liveRefused']=200;same([AccountBindings::KEY_ELSEWHERE,$old],[$newKey('placeholder-repaired-key'),$bindings->credentialRevision($binding)],'A key for another account is refused and the old key stays');$GLOBALS['liveRefused']=null;
foreach([AccountBindings::KEY_ELSEWHERE,AccountBindings::KEY_UNANSWERED] as $said){same($said,\Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions::refusal(new \DomainException($said),'configure'),'Staff read the key refusal as it is written');}
$title=static fn(string $said)=>\Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions::refused(new \DomainException($said),'configure',[],0,null)->getTitle();
same([true,true],[$title(AccountBindings::KEY_ELSEWHERE)===$title(AccountBindings::KEY_UNANSWERED),$title(AccountBindings::KEY_UNANSWERED)!==$title('Another refusal.')],'A refused key has one title of its own');
same(['getDomainInfo','getDomainInfo'],$GLOBALS['liveCalls'],'Each check is one read');
// With nothing held yet the key is saved unread, and the approval keeps naming the old key.
$synced=$held->fresh()->last_synced_at;DB::table('domains_domains')->where('id',$held->id)->update(['last_synced_at'=>null]);$GLOBALS['liveCalls']=[];
same(['saved',[]],[$newKey('placeholder-repaired-key'),$GLOBALS['liveCalls']],'A first key has no domain to read');
DB::table('domains_domains')->where('id',$held->id)->update(['last_synced_at'=>$synced]);
// So both paid requests wait until staff turn requests on again with the real switch.
$sent=static function():array {$count=array_count_values($GLOBALS['liveCalls']);return [$count['registerDomain']??0,$count['renewDomain']??0];};
for($i=0;$i<2;$i++){$run('registration');$run('renewal');}
same([[0,0],false],[$sent(),$account->fresh()->processing_enabled],'A new key sends nothing while requests read off');
// What staff see to before turning on: the worker has run and prices are synced.
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at'=>$clock->now()->getTimestamp()]);
$revision=$catalogue->readOffers(new OfferQuery($binding,['com'],'register'),Context::Staff)[0]->revision;
foreach((new OfferPorts($bindings,$clock))->feed($binding)->prices($context()) as $row){$revision=$catalogue->apply($row,$revision);}
$workers=['cache.default'=>'database','cache.stores.database.driver'=>'database','session.driver'=>'database','queue.default'=>'database',
    'queue.connections.database.driver'=>'database','queue.connections.database.retry_after'=>900];$before=array_map(config(...),array_combine(array_keys($workers),array_keys($workers)));config($workers);
$actor=staffUser(array_keys(\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::permissions()));$class=\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::class;
(new \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites($bindings,true))->run(new $class($actor->id,$server->id,null,'processing',
    $class::ticket($actor->id,$server->id,null,'processing',$class::stamp($server->id,null)),'Turn requests on again'),['enabled'=>true,'confirmed'=>true],$clock->now());
config($before);
for($i=0;$i<4;$i++){$run('registration');$run('renewal');}
same([1,1],$sent(),'Off and on again sends the paid registration and renewal once each: '.json_encode([$GLOBALS['liveCalls'],Operation::whereIn('id',$waiting)->get(['state','safe_code'])]));
$approvedLogin=$bindings->credentialRevision($binding);
// A key that holds the newest domain keeps requests on: the approval follows it and staff approve nothing again.
$GLOBALS['liveExpectedKey']='placeholder-held-key';$GLOBALS['liveCalls']=[];
same(['saved',['getDomainInfo'],true],[$newKey('placeholder-held-key'),$GLOBALS['liveCalls'],$account->fresh()->processing_enabled],'A key that holds the newest domain keeps requests on after one read');
// A domain a sync reported missing proves nothing about a key: it may sit in the key’s own account now. With no other
// domain to read, the key is saved unread and requests read off until staff turn them on again.
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::failPrimary($held->fresh(),$clock->now(),'domain_not_in_account');
expect(\Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks::suspected($held->fresh()),'The sync’s missing report opens the departure review');
$GLOBALS['liveExpectedKey']='placeholder-moved-key';$GLOBALS['liveCalls']=[];
same(['saved',[],false],[$newKey('placeholder-moved-key'),$GLOBALS['liveCalls'],$account->fresh()->processing_enabled],'A domain reported missing never carries the approval to a new key');
// History keeps which login was approved, and a later key change doesn't rewrite it.
$approval=collect(\Paymenter\Extensions\Servers\Domains\Audit\Audit::recent($server->id,'staff_settings'))->last(static fn(array $e):bool=>($e['reason']??null)==='Turn requests on again'&&($e['phase']??null)==='completed');
same([$approvedLogin,true],[$approval['after']['live_activation']['login']??null,$approvedLogin!==$bindings->credentialRevision($binding)],'The approval’s History entry names the login that was approved after the key changes');
$GLOBALS['liveExpectedKey']='placeholder-live-key';unset($GLOBALS['liveReplies']);$restore();

$creditMinor=static fn():int=>PricingRule::minor((string)(Credit::where('user_id',$user->id)
    ->where('currency_code','USD')->value('amount')??'0.00'));
$refundTicket=static fn(Operation $op):string=>StaffOperationReview::ticket(
    $staff->id,$op->domain_id,$op->id,'refund',StaffOperationReview::stamp($op,$op->domain),$clock);
$cancel=static fn(Operation $op,string $ticket)=>$staffOperations->run(
    $staff,$op->domain_id,$op->id,'refund',$ticket,'Customer requested cancellation');
$closedResults=$expectedClosures=[];
$GLOBALS['liveProfileReply']=$profileReply;
foreach($orders as $action=>$scenarios){
    $parent=$action==='register'?$receipt:$toggleFeature('transfer');
    // Acquisition contacts accept the parent action with staff Management Off. Transfers can be off alone; registrations stop only with the switch.
    $other=$action==='register'?$toggleFeature('transfer'):static fn(bool $on=true)=>null;
    $other(false);$toggleFeature('management')(false);
    foreach($scenarios as $scenario=>$id){
        $profiles=$profilesFor();$claim=$claims->claim($id);
        expect($claim!==null,'A funded '.$action.' receives its installed parent claim');
        $before=count($GLOBALS['liveCalls']);$held=null;
        config(['domains.provider_send_guard'=>static function($provider,$env,$command)use($arm):void {if($command==='contactAdd'){$arm();}}]);
        $GLOBALS['liveFail']=$scenario==='lost';
        try{$profiles->prepare($claim[0],$context());}catch(WriteHeld $error){$held=$error->reason;}
        finally{$finalCheck=false;unset($GLOBALS['liveFail']);config(['domains.provider_send_guard'=>null]);}
        $row=ProfileAttempt::load($id);
        $physical=array_slice($GLOBALS['liveCalls'],$before);
        if($scenario==='allowed'){
            same([null,'verified',['contactAdd','contactList']],[$held,$row->state(),$physical],'Funded '.$action.' uses its own acceptance for contact creation: '.json_encode([$held,$row->state(),$physical]));
            expect($queryCount>0,'Acquisition contact ran final credential queries');
            $withdrawOn=$queryCount;$withdraw=$parent;
            continue;
        }
        if($scenario==='withdrawn'){
            same($withdrawOn,$queryCount,'Withdrawal ran during the final credential query for '.$action.' contact');
            $results[$action.' contact during final check']=[$held,$row->state(),$row->facts->sendState->value,$physical];
            $withdrawOn=null;
            $parent(true);
        }else{
            same(['uncertain','possibly_sent',['contactAdd']],[$row->state(),$row->facts->sendState->value,$physical],
                'A lost reply after consuming the contact grant leaves the contact unresolved');
        }
        expect($row->dispatched(),'Both contact outcomes retain the spent contact grant');
        $op=$claims->finish($claim[0],holdReason:$held);
        same(['held','contact_profile_proof_required',false],[$op->state,$op->safe_code,$op->acquisitionAttemptFacts()?->sealed()],
            'The contact failure holds the funded purchase without sealing it');
        expect(!RequestOffers::relevant('release',$op)&&!ContactStepRetries::readmit($op->id,$clock),
            'A terminal contact cannot be readmitted after acceptance is restored');
        $creditBefore=$creditMinor();$refusal=null;
        if($scenario==='lost'){
            // Once NameSilo shows the domain, the purchase may have gone through: no close and no return.
            $op->domain->update(['provider_domain_id'=>'synthetic-provider-id']);
            try{$cancel($op->fresh(),$refundTicket($op->fresh()));}catch(OperationRefused $e){$refusal=$e->reason;}
            same([false,OperationFailure::ProviderEvidence,'held',0],[RequestOffers::relevant('refund',$op->fresh()),$refusal,$op->fresh()->state,$creditMinor()-$creditBefore],
                'Staff cannot close or return payment once the purchase may have been sent');
            $op->domain->update(['provider_domain_id'=>null]);$op->refresh();$refusal=null;
        }
        // A possibly sent contact with no purchase sent bought nothing, so staff can close and return payment once.
        $offered=RequestOffers::relevant('refund',$op);$ticket=$refundTicket($op);
        try{$cancel($op,$ticket);}catch(OperationRefused $e){$refusal=$e->reason;}
        $current=$op->fresh();
        if($refusal===null){
            try{$cancel($current,$ticket);throw new \LogicException('A completed cancellation ticket cannot replay');}
            catch(StaffReviewRefused){}
        }
        $return=\MoneyFacts::returnOf($current)??[];
        $closedResults[$action.' '.$scenario]=[$offered,$refusal?->value,$current->state,$current->domain->status,
            Service::findOrFail($current->service_id)->status,$return['minor']??null,$return['currency']??null,
            $return['to']??null,$creditMinor()-$creditBefore,array_key_exists('epp',$current->payload)];
        $expectedClosures[$action.' '.$scenario]=[true,null,'rejected',$action==='register'?'registration_rejected':'transfer_rejected',
            Service::STATUS_CANCELLED,PricingRule::minor($op->amount),'USD','account_credit',PricingRule::minor($op->amount),false];
        same($physical,array_slice($GLOBALS['liveCalls'],$before),'Staff disposition and retry checks make no extra registrar calls');
        same([$row->state(),$row->facts->token->attemptId,$row->facts->sendState],[ProfileAttempt::load($id)->state(),ProfileAttempt::load($id)->facts->token->attemptId,ProfileAttempt::load($id)->facts->sendState],'Staff disposition retains the original contact evidence');
    }
    $parent(true);$other(true);$toggleFeature('management')(true);
}
unset($GLOBALS['liveProfileReply']);$GLOBALS['finishFinalCheck']=null;
$expected=array_fill_keys([
    'registration during final check','transfer during final check','management during final check',
],[true,true,0]);
$expected+=array_fill_keys(['register contact during final check','transfer contact during final check'],
    ['contact_profile_proof_required','unsent','definitely_unsent',[]]);
same($expectedClosures,$closedResults,'Each funded purchase that was never sent allows one exact staff return');
same($expected,$results,'Live withdrawal leaves grants unconsumed and contacts definitely unsent: '.json_encode($results));
$toggleFeature('transfer')(false);
same(TransferStatus::Pending,$reader->reconcile($attempt, $context(), StatusRead::Poll)->result()->evidence()->transfer,'Transfer withdrawal retains bound recovery polling');
$toggleFeature('transfer')(true);
// Use the engine's real request authority with a synthetic holding snapshot.
$guarded=$composition();
$owner=77;$domain=new \Paymenter\Extensions\Servers\Domains\Models\Domain(['user_id'=>$owner,'status'=>'active']);
$holding=['domain'=>$domain,'account'=>$account->fresh(),'server'=>$server,'staff'=>null,'service'=>new \App\Models\Service(['user_id'=>$owner,'status'=>'active']),'user'=>(new \App\Models\User)->forceFill(['id'=>$owner]),'cancel'=>collect()];
$authority=new \ReflectionMethod($guarded['management'],'authority');
foreach(['lock','privacy_enable','glue_add'] as $action){
    $authority->invoke($guarded['management'],$holding,$owner,$action,$guarded['management_protocol'],null,true);
}
$save('domains_namesilo_management',['fingerprint'=>$binding->fingerprint,'enabled'=>false]);
foreach(['lock','privacy_enable','glue_add'] as $action){
    $deny(fn()=>$authority->invoke($guarded['management'],$holding,$owner,$action,$guarded['management_protocol'],null,true));
}
$save('domains_namesilo_management',['fingerprint'=>$binding->fingerprint,'enabled'=>true]);
$server->settings()->where('key',LiveActivation::KEY)->delete();
$deny(fn()=>$authority->invoke($guarded['management'],$holding,$owner,'lock',$guarded['management_protocol'],null,true));
$receipt();DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
$cached=$composition();$accepted=(new \ReflectionProperty($cached['renewal'],'accepted'))->getValue($cached['renewal']);$accepted->requireCurrent($binding);
$server->settings()->where('key',LiveActivation::KEY)->delete();
$deny(fn()=>$accepted->requireCurrent($binding));same(['register'=>false,'transfer'=>false],$ports->acquisitionGates($account),'Receipt withdrawal closes writes but preserves recovery composition');
same('123.45',$reader->balance($context())->evidence()->balance?->amount,'Receipt withdrawal retains admitted read-only recovery');
$receipt();
config(['domains.namesilo_live.runtime_revision'=>'OFFLINE-v2']);
$deny(fn()=>$reader->balance($context()));$deny(fn()=>$accepted->requireCurrent($binding));
// The approval names the account, mode, key and site. A new runtime revision stops what was built under the old one and needs no new approval.
same(['register'=>true,'transfer'=>true],$ports->acquisitionGates($account),'A new runtime revision keeps the approval');
config(['domains.namesilo_live.runtime_revision'=>'OFFLINE-v1']);
foreach(['domains.namesilo_live.catalogue','domains.namesilo_live.accounts.'.$identity.'.balance_funding'] as $key){
    config([$key=>false]);expect(!$ports->accepted($account),'Withdrawn admission closes automatic runtime');$deny(fn()=>$reader->balance($context()));config([$key=>true]);
}
config(['app.url'=>'https://copied.example.com']);expect(!$ports->accepted($account),'Copied site cannot reuse Live runtime');$deny(fn()=>$reader->balance($context()));config(['app.url'=>'https://billing.example.com']);
$server->update(['enabled'=>false]);expect(!$ports->accepted($account),'Disabled server cannot compose Live runtime');$deny(fn()=>$reader->balance($context()));$server->update(['enabled'=>true]);
$wrong=new AccountBinding('namesilo',$binding->serverId+1,Environment::Live,LocalAccountEnrollment::PREFIX.'other');
$factory=LiveRuntime::factory($binding);$deny(fn()=>$factory($wrong));
// A cached writer cannot bypass processing Off, even when every feature and receipt is current.
// Call the final credential guard directly so the reservation policy cannot mask this refusal.
$cached=$composition();
$exchange=(new \ReflectionProperty(\Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::class,'exchange'))->getValue($cached['management_protocol'])->getValue();
$transport=(new \ReflectionFunction($exchange))->getClosureThis();
$credentialCheck=(new \ReflectionProperty(AdmittedTransport::class,'credentials'))->getValue($transport)->getValue();
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
expect(is_array($credentialCheck(true)),'Current cached credentials allow writes with Orders On');
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
expect(is_array($credentialCheck(false)),'Orders Off retains current read credentials');
$processingRefused=false;
try{$credentialCheck(true);}catch(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $e){
    same(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::ProcessingOff,$e->reason,'Final credential guard refuses Orders Off');
    $processingRefused=true;
}
expect($processingRefused,'Final credential guard requires processing independently of reservation policy');
$exchange=(new \ReflectionProperty(\Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::class,'exchange'))->getValue($cached['management_protocol'])->getValue();
$deny(fn()=>$exchange('https://www.namesilo.com/apibatch','domainLock',['domain'=>'example.com'],1000));
$before=$usage();$GLOBALS['liveExpectedKey']='placeholder-rotated-key';$store(['api_key'=>'placeholder-rotated-key']);
$deny(fn()=>$reader->balance($context()));$deny(fn()=>$accepted->requireCurrent($binding));$deny(fn()=>$factory($binding));
expect($ports->accepted($account),'Newly authenticated revision can compose read-only recovery');
same(['register'=>false,'transfer'=>false],$ports->acquisitionGates($account),'The approval names the old key, so a key saved around the key check reads off');
$fresh=$bindings->reader($server->id);$fresh->balance($context());
same($before['used']+1,$usage()['used'],'Credential rotation preserves daily ledger lineage');
// A lost read is counted and remains unresolved; no retry or write fallback is installed.
$GLOBALS['liveFail']=true;$before=$usage();$calls=count($GLOBALS['liveCalls']);
$denyFailure=false;try{$fresh->balance($context());}catch(\Throwable){$denyFailure=true;}
expect($denyFailure,'Lost reply remains unresolved');same($calls+1,count($GLOBALS['liveCalls']),'Lost reply sends once');same($before['used']+1,$usage()['used'],'Lost reply retains physical call accounting');
$GLOBALS['liveFail']=false;
$everyQueryFails(static fn()=>$bindings->reader($server->id)->balance(new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(10),$clock)));
echo "Installed NameSilo Live composition preserves shared engines, receipts, revisions and read accounting.\n";
$nativeSuccessful=true;
