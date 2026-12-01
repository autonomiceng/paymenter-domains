<?php
// Physical transport checks use synthetic cURL only. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/enom-wire.php';
require __DIR__.'/Support/enom-exchange.php';
require __DIR__.'/Support/provider-send-namesilo-wire.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{Environment, ReadCommand, ManagementCommand};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Services\{EnomTestCallLimit,EnomTestSendLimitSchema,EnomTestWriteReservation as Reservation};
$sends=static fn():int=>DB::table(EnomTestSendLimitSchema::SENDS)->count();
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Client as NameSiloClient;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{Environment as NsEnvironment,RequestContext as NsContext,RegistrarRequest};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment as AccountEnvironment, RequestBudget, RequestContext, RequestOrigin};
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
same(1,\Paymenter\Extensions\Servers\Domains\Services\ProviderSendGuard::CONTRACT,'Deployment capability contract');
$warnings=[];$logThrows=false;
\Illuminate\Support\Facades\Log::listen(static function($event)use(&$warnings,&$logThrows):void {
    $warnings[]=[$event->level,$event->message,$event->context];
    if($logThrows){throw new Error('PRIVATE-LOGGER-SENTINEL');}
});
$events=[];
$guard=static function(...$args)use(&$events,$clock):void {
    same(4,count($args),'Guard receives only registrar, environment, command and UTC instant');
    [$registrar,$environment,$command,$at]=$args;
    expect($at instanceof DateTimeImmutable,'Immutable wall-clock instant');
    same('UTC',$at->getTimezone()->getName(),'UTC regardless of site timezone');
    same($clock->now()->getTimestamp(),$at->getTimestamp(),'Guard uses the extension clock');
    $events[]=[$registrar,$environment,$command];
};
$clock->instant=$clock->instant->setTimezone(new DateTimeZone('Pacific/Auckland'));
config(['domains.provider_send_guard'=>$guard]);
foreach([Environment::Test,Environment::Live] as $env){
    foreach(ReadCommand::cases() as $named){
        $parameters=match($named){
            ReadCommand::Balance,ReadCommand::Tlds,ReadCommand::Expired=>[],
            ReadCommand::Order=>['OrderID'=>'123'],ReadCommand::Transfer=>['TransferOrderID'=>'123'],
            ReadCommand::Orders=>['BeginDate'=>'10/01/2026','EndDate'=>'10/02/2026','Start'=>1],
            ReadCommand::Transactions=>['StartDate'=>'10/01/2026','EndDate'=>'10/02/2026','StartPosition'=>1],
            ReadCommand::HostStatus=>['CheckNSName'=>'ns1.example.com'],
            ReadCommand::ProductPrice=>['TLD'=>'com','ProductType'=>10,'Years'=>1],
            ReadCommand::RetailPricing=>['TLDOnly'=>1,'Years'=>1],
            ReadCommand::DomainPricing=>['UseQtyEngine'=>1,'Years'=>1],
            ReadCommand::TldInfo,ReadCommand::Attributes=>['TLD'=>'com'],
            ReadCommand::Check=>['SLD'=>'example','TLD'=>'com','Version'=>2,'IncludePrice'=>1,'IncludeProperties'=>1,'IncludeEAP'=>1],
            default=>['SLD'=>'example','TLD'=>'com'],
        };
        resetWire(['chunks'=>[$purchaseReply]]);$events=[];ReadAdapter::transport()->send($env,$named,$parameters,'synthetic-uid','SYNTHETIC-TOKEN',25000);
        same([['enom',$env->value,$named->value]],$events,'Every named Enom read invokes guard once');
        same(1,count($GLOBALS['enomWire']['forms']),'Allowed Enom read sends once');
        if($named->bulkPricing()){
            same('Text',$GLOBALS['enomWire']['forms'][0]['ResponseType'],'Bulk requests use the documented cost-bearing format');
            if($env===Environment::Test){
                same(1,DB::table(EnomTestSendLimitSchema::SENDS)->where('command',$named->value)->count(),'Each bulk read is recorded in the normal TEST ledger');
            }
        }
    }
}
foreach(['registration'=>['Purchase','ModifyNS','GetDNS'],'transfer'=>['TP_CreateOrder'],'renewal'=>['Extend','UpdateExpiredDomains'],
    'management'=>array_merge(array_map(fn($c)=>$c->value,ManagementCommand::cases()),['GetDomainInfo','GetDNS','GetContacts','GetRegLock','GetWPPSInfo','GetRenew','GetHosts','GetDomainSRVHosts','GetDnsSec','CheckNSStatus','GetBalance','GetOrderDetail'])] as $role=>$commands){
    foreach($commands as $command){
        resetWire(['chunks'=>[$purchaseReply]]);$events=[];$exchange($wire,$role)($origin,$command,[],25000);
        same([['enom','test',$command]],$events,'Every runtime role and command invokes guard once');
        same(1,count($GLOBALS['enomWire']['forms']),'Allowed runtime exchange sends once');
    }
}
$requests=[RegistrarRequest::balance(),RegistrarRequest::prices(),RegistrarRequest::availability(['example.com'],false),
    RegistrarRequest::availability(['example.com'],true),RegistrarRequest::domainInfo('example.com'),
    RegistrarRequest::transferStatus('example.com'),RegistrarRequest::listOrders(),RegistrarRequest::orderDetails('123')];
foreach(NsEnvironment::cases() as $env){foreach(NsContext::cases() as $context){foreach($requests as $request){
    $events=[];$GLOBALS['nsGuardSends']=0;NameSiloClient::readTransport()->send($env,$context,$request,'SYNTHETIC-KEY');
    same([['namesilo',$env===NsEnvironment::Live?'live':'test',$request->command]],$events,'NameSilo environment uses neutral test/live names');
    same(1,$GLOBALS['nsGuardSends'],'Allowed NameSilo send once');
}}}
same([],$warnings,'Successful guard sends do not warn');
$refusal=static function(callable $send,string $registrar,string $command,string $reason,bool $typed=true)use(&$warnings,$purchaseReply):void {
    resetWire(['chunks'=>[$purchaseReply]]);$GLOBALS['nsGuardSends']=0;$warnings=[];$caught=null;
    try{$send();}catch(Throwable $error){$caught=$error;}
    expect($caught instanceof Throwable,'Guard failure must refuse the send');
    if($registrar==='enom'&&$typed){expect($caught instanceof EnomTestCallLimit,'Enom refusal remains definitely unsent');}
    same(null,$caught->getPrevious(),'Guard cause discarded');
    foreach(['PRIVATE-GUARD-SENTINEL','PRIVATE-CLOCK-SENTINEL','PRIVATE-LOGGER-SENTINEL'] as $private){
        expect(!str_contains((string)$caught,$private),'Private failure text discarded');
        expect(!str_contains(json_encode($warnings,JSON_THROW_ON_ERROR),$private),'Warning contains no private failure text');
    }
    same([0,0],[count($GLOBALS['enomWire']['forms']),$GLOBALS['nsGuardSends']],'Guard refusal sends nothing');
    same([['warning','Domains provider send guard refused.']],array_map(static fn($w)=>[$w[0],$w[1]],$warnings),'Refusal warning uses one fixed marker');
    same([['registrar'=>$registrar,'command'=>$command,'reason'=>$reason]],array_column($warnings,2),'Refusal warning has exact safe context');
};
foreach([false,true] as $logThrows){
    foreach([[static fn()=>throw new RuntimeException('PRIVATE-GUARD-SENTINEL'),'guard_threw'],
        [static fn()=>throw new Error('PRIVATE-GUARD-SENTINEL'),'guard_threw'],['invalid-callable','not_callable']] as [$denyGuard,$reason]){
        config(['domains.provider_send_guard'=>$denyGuard]);
        foreach([
            ['enom','GetBalance',fn()=>ReadAdapter::transport()->send(Environment::Test,ReadCommand::Balance,[],'synthetic-uid','SYNTHETIC-TOKEN',25000),true],
            ['enom','Purchase',fn()=>$exchange($wire,'registration')($origin,'Purchase',['Contact'=>'PRIVATE-REQUEST-SENTINEL'],25000),false],
            ['namesilo','getDomainInfo',fn()=>NameSiloClient::readTransport()->send(NsEnvironment::Sandbox,NsContext::Background,RegistrarRequest::domainInfo('example.com'),'SYNTHETIC-KEY'),true],
        ] as [$registrar,$command,$send,$typed]){$refusal($send,$registrar,$command,$reason,$typed);}
    }
    $clockCalls=0;$guardCalls=0;
    app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new class($clockCalls) implements \Paymenter\Extensions\Servers\Domains\Contracts\Clock {
        public function __construct(private int &$calls){}
        public function now(): DateTimeImmutable {++$this->calls;throw new Error('PRIVATE-CLOCK-SENTINEL');}
    });
    config(['domains.provider_send_guard'=>static function()use(&$guardCalls):void {++$guardCalls;}]);
    foreach(['enom','namesilo'] as $registrar){
        $refusal(fn()=>\Paymenter\Extensions\Servers\Domains\Services\ProviderSendGuard::beforeSend($registrar,'test','GetBalance'),$registrar,'GetBalance','clock_failed');
    }
    $refusal(fn()=>NameSiloClient::readTransport()->send(NsEnvironment::Sandbox,NsContext::Background,RegistrarRequest::balance(),'SYNTHETIC-KEY'),'namesilo','getAccountBalance','clock_failed');
    same(3,$clockCalls,'Clock failure tests reach the central guard clock stage');
    same(0,$guardCalls,'Clock failure never invokes the callback');
    app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
}
$logThrows=false;$warnings=[];
// Configuration lookup failures remain safe refusals, without a misleading reason warning.
$config=app('config');
app()->instance('config',new class($config->all()) extends \Illuminate\Config\Repository {
    public function get($key,$default=null){if($key==='domains.provider_send_guard'){throw new Error('PRIVATE-CONFIG-SENTINEL');}return parent::get($key,$default);}
});
try{
    foreach(['enom','namesilo'] as $registrar){
        $caught=null;
        try{\Paymenter\Extensions\Servers\Domains\Services\ProviderSendGuard::beforeSend($registrar,'test','GetBalance');}catch(Throwable $error){$caught=$error;}
        expect($caught instanceof Throwable,'Configuration lookup failure refuses safely');
        if($registrar==='enom'){expect($caught instanceof EnomTestCallLimit,'Configuration failure preserves typed Enom refusal');}
        same(null,$caught->getPrevious(),'Configuration failure discards its cause');
        expect(!str_contains((string)$caught,'PRIVATE-CONFIG-SENTINEL'),'Configuration failure text discarded');
    }
    same([],$warnings,'Configuration lookup failure does not invent a reason warning');
}finally{app()->instance('config',$config);}
foreach(['renewal'=>'Extend','management'=>'SetRegLock'] as $role=>$command){
    $used=$sends();$events=[];resetWire(['chunks'=>[$purchaseReply]]);
    config(['domains.provider_send_guard'=>static function($registrar,$environment,$named)use(&$events,$binding,$role):void {
        expect(Reservation::unconsumed($binding,$role,701),'Guard sees the prepared, unconsumed write reservation');
        $events[]=[$registrar,$environment,$named];throw new RuntimeException('PRIVATE-GUARD-SENTINEL');
    }]);
    $caught=null;
    try{Reservation::run($binding,$role,701,static function()use($binding,$role,$command,$exchange,$wire,$origin):void {
        Reservation::reserve($binding,$role);$exchange($wire,$role)($origin,$command,[],1000);
    });}catch(EnomTestCallLimit $error){$caught=$error;}
    expect($caught instanceof EnomTestCallLimit,$role.' reserved guard refusal is definitely unsent');
    same([['enom','test',$command]],$events,$role.' reserved write reaches the guard exactly once');
    same([],$GLOBALS['enomWire']['forms'],$role.' reserved guard refusal sends nothing');
    same($used,$sends(),$role.' a guard refusal comes before the send limit and records no attempt');
    expect(!Reservation::active($binding,$role),$role.' failed operation closes its reservation scope');
    // A later operation attempt must arm a new scope; it cannot inherit the refused attempt's scope.
    config(['domains.provider_send_guard'=>null]);$caught=null;
    try{Reservation::run($binding,$role,701,static fn()=>$exchange($wire,$role)($origin,$command,[],1000));}
    catch(EnomTestCallLimit $error){$caught=$error;}
    expect($caught instanceof EnomTestCallLimit,$role.' retry cannot reuse the refused attempt reservation');
    same([],$GLOBALS['enomWire']['forms'],$role.' unreserved retry sends nothing');
    same($used,$sends(),$role.' unreserved retry records no attempt');
    Reservation::run($binding,$role,701,static function()use($binding,$role,$command,$exchange,$wire,$origin):void {
        Reservation::reserve($binding,$role);$exchange($wire,$role)($origin,$command,[],1000);
        expect(!Reservation::unconsumed($binding,$role,701),'Successful send consumes its fresh reservation');
    });
    same(1,count($GLOBALS['enomWire']['forms']),$role.' freshly reserved retry sends exactly once');
    same($used+1,$sends(),$role.' the freshly armed retry records exactly one attempt');
}
$warnings=[];
foreach(['read'=>fn()=>ReadAdapter::transport()->send(Environment::Test,ReadCommand::Balance,[],'synthetic-uid','SYNTHETIC-TOKEN',1000),
    'runtime'=>fn()=>$exchange($wire,'registration')($origin,'Purchase',[],1000)] as $path=>$send){
    resetWire(['chunks'=>[$purchaseReply]]);$events=[];
    config(['domains.provider_send_guard'=>static function()use(&$events):void {$events[]='allowed';$GLOBALS['enomWire']['nanoseconds']+=250000000;}]);
    $send();same(['allowed'],$events,$path.' partial-budget guard ran');
    same([750,750],[$GLOBALS['enomWire']['options'][CURLOPT_CONNECTTIMEOUT_MS],$GLOBALS['enomWire']['options'][CURLOPT_TIMEOUT_MS]],$path.' guard time shortens both Enom timeouts');
    same(1,count($GLOBALS['enomWire']['forms']),$path.' partial remaining budget sends once');
    foreach([1000000000,1001000000] as $elapsed){
        resetWire(['chunks'=>[$purchaseReply]]);$events=[];$caught=null;
        config(['domains.provider_send_guard'=>static function()use(&$events,$elapsed):void {$events[]='expired';$GLOBALS['enomWire']['nanoseconds']+=$elapsed;}]);
        try{$send();}catch(Throwable $error){$caught=$error;}
        same(['expired'],$events,$path.' slow guard ran before deadline refusal');
        expect($caught!==null,$path.' guard cannot spend an expired Enom request budget');
        same([],$GLOBALS['enomWire']['forms'],$path.' expired Enom budget sends no bytes');
        same(1,$GLOBALS['enomWire']['closed'],$path.' expired budget closes the handle');
    }
}
same([],$warnings,'Enom deadline failures outside the guard do not warn');
config(['domains.provider_send_guard'=>null]);resetWire(['chunks'=>[$purchaseReply]]);$before=$sends();
ReadAdapter::transport()->send(Environment::Test,ReadCommand::Balance,[],'synthetic-uid','SYNTHETIC-TOKEN',25000);
$exchange($wire,'registration')($origin,'Purchase',[],25000);
$GLOBALS['nsGuardSends']=0;NameSiloClient::readTransport()->send(NsEnvironment::Sandbox,NsContext::Background,RegistrarRequest::balance(),'SYNTHETIC-KEY');
same([2,1],[count($GLOBALS['enomWire']['forms']),$GLOBALS['nsGuardSends']],'Null guard preserves all three physical senders');
same($before+2,$sends(),'Each Enom TEST send site records one attempt; NameSilo records none');
same([],$warnings,'Null guard does not warn');
$GLOBALS['nsGuardNanoseconds']=0;$GLOBALS['nsGuardSends']=0;
config(['domains.provider_send_guard'=>static function():void { $GLOBALS['nsGuardNanoseconds']+=250000000; }]);
NameSiloClient::readTransport()->sendWithin(NsEnvironment::Sandbox,NsContext::Interactive,RegistrarRequest::balance(),'SYNTHETIC-KEY',1000);
same([750,750],[$GLOBALS['nsGuardOptions'][CURLOPT_CONNECTTIMEOUT_MS],$GLOBALS['nsGuardOptions'][CURLOPT_TIMEOUT_MS]],'Guard time shortens both NameSilo timeouts');
same(1,$GLOBALS['nsGuardSends'],'Partial remaining budget still sends once');
$GLOBALS['nsGuardSends']=0;$expired=null;
config(['domains.provider_send_guard'=>static function():void { $GLOBALS['nsGuardNanoseconds']+=1000000000; }]);
try{NameSiloClient::readTransport()->sendWithin(NsEnvironment::Sandbox,NsContext::Background,RegistrarRequest::balance(),'SYNTHETIC-KEY',1000);}catch(RuntimeException $error){$expired=$error;}
expect($expired!==null,'Guard cannot spend an expired NameSilo request budget');
same(0,$GLOBALS['nsGuardSends'],'Expired NameSilo budget sends no bytes');
same([],$warnings,'NameSilo deadline failures outside the guard do not warn');
$binding = new AccountBinding('namesilo', 1, AccountEnvironment::Test, 'test-account');
$budget = new RequestBudget(1);
$context = new RequestContext($binding, RequestOrigin::Background, $clock->now()->modify('+1 second'), $budget, $clock);
(new NameSiloClient($binding, 'SYNTHETIC-KEY'))->read(RegistrarRequest::balance(), $context);
same([0, 0, 0, 0], [$GLOBALS['nsGuardSends'], $context->exchanges(), $context->failedExchanges(), $budget->remaining()],
    'The guard refusal uses local admission budget without counting a failed or physical request');
config(['domains.provider_send_guard'=>$guard]);
foreach([fn()=>ReadAdapter::transport()->send(Environment::Test,ReadCommand::Balance,[],'synthetic-uid','SYNTHETIC-TOKEN',1000),
    fn()=>$exchange($wire,'management')($origin,'GetBalance',[],1000),
    fn()=>NameSiloClient::readTransport()->send(NsEnvironment::Sandbox,NsContext::Background,RegistrarRequest::balance(),'SYNTHETIC-KEY')] as $index=>$send){
    resetWire(['execFail'=>true]);$caught=null;$warnings=[];$events=[];$GLOBALS['nsGuardSends']=0;
    $GLOBALS['nsGuardExecFail']=$index===2;
    try{
        try{$send();}catch(Throwable $error){$caught=$error;}
        expect($caught instanceof RuntimeException,'Transport failure fixture must fail after its send attempt');
        same([[$index===2?'namesilo':'enom','test',$index===2?'getAccountBalance':'GetBalance']],$events,'Failed exchange reaches the guard exactly once');
        same($index===2?[0,1]:[1,0],[count($GLOBALS['enomWire']['forms']),$GLOBALS['nsGuardSends']],'Failed exchange attempts exactly one physical send');
        same([],$warnings,'Transport failures outside the guard do not warn');
    }finally{$GLOBALS['nsGuardExecFail']=false;}
}
config(['domains.enom_test_sends_per_day'=>0]);resetWire(['chunks'=>[$purchaseReply]]);$caught=null;$before=$sends();
try{ReadAdapter::transport()->send(Environment::Test,ReadCommand::Balance,[],'synthetic-uid','SYNTHETIC-TOKEN',1000);}catch(EnomTestCallLimit $error){$caught=$error;}
expect($caught instanceof EnomTestCallLimit,'Send limit fixture must refuse');
same([],$GLOBALS['enomWire']['forms'],'Send limit refusal sends nothing');
same($before,$sends(),'Send limit refusal records no attempt');
same([],$warnings,'Send limit refusal outside the guard does not warn');
config(['domains.provider_send_guard'=>null,'domains.enom_test_sends_per_day'=>1000]);
echo "Deployment guard covers every physical registrar transport and command, refusal and null default.\n";
$nativeSuccessful=true;
