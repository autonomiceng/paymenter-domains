<?php
// Synthetic installed bindings and wire only; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\StatusRead;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\AdmittedRegistrarDriver;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Action, AttemptEvidence, Environment, Query, RequestBudget, RequestContext, RequestOrigin,
    SendState, TransferStatus,
};
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Operations\ExecutionRecord;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, LiveReservations, LocalAccountEnrollment,
};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarFactories;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
expect(method_exists(AccountBindings::class,'nameSiloRuntimeReaderFactory'),'Installed NameSilo needs an admitted runtime reader factory');
function hrtime(bool $number=false): int {return 0;}
function curl_init(): object {return new \stdClass;}
function curl_setopt_array($h,array $options): bool {$GLOBALS['runtimeWire']['options']=array_replace($GLOBALS['runtimeWire']['options'],$options);return true;}
function curl_getinfo($h,int $option): int {return 200;}
function curl_close($h): void {}
function curl_exec($h): bool {
    same(0,DB::transactionLevel(),'Every physical runtime read is outside locks');
    $o=$GLOBALS['runtimeWire']['options'];$url=parse_url($o[CURLOPT_URL]);parse_str($url['query'],$params);
    same('www.namesilo.com',$url['host'],'Live reader never selects another origin');
    $command=basename($url['path']);$GLOBALS['runtimeWire']['calls'][]=[$url['path'],$params];
    expect(!in_array($command,['registerDomain','renewDomain','transferDomain','contactAdd','removeAutoRenewal'],true),'Read runtime cannot mutate');
    if($GLOBALS['runtimeWire']['fail']){throw new \RuntimeException($o[CURLOPT_URL]);}
    $data=['request'=>['operation'=>$command]]+$GLOBALS['runtimeWire']['fixtures'][$command];
    $body=json_encode($data,JSON_THROW_ON_ERROR);
    return ($o[CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
}
ini_set('zend.exception_ignore_args','0');(new Installation)->install();
$clock=new FakeClock(new \DateTimeImmutable('2026-11-02T12:00:00Z'));
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
config(['app.url'=>'https://billing.example.com','domains.namesilo_account.environment'=>'live',
    'domains.namesilo_sandbox_enrollment.enabled'=>false,'domains.namesilo_live.site'=>'https://billing.example.com','domains.namesilo_live.catalogue'=>true]);
$registry=new RegistrarRegistry;expect(RegistrarFactories::bootstrap($registry),'Local enrollment composition available');
$bindings=new AccountBindings($registry);app()->instance(AccountBindings::class,$bindings);
$server=Server::create(['name'=>'Synthetic runtime','type'=>'server','extension'=>'Domains','enabled'=>true]);
$identity=LocalAccountEnrollment::PREFIX.'runtime-account';
$account=Account::withVerifiedBindingWrite(fn()=>Account::create(['server_id'=>$server->id,'registrar_key'=>'namesilo','environment'=>'live','stable_identity'=>$identity]));
Account::withVerifiedBindingWrite(fn()=>$account->update(['live_site'=>'https://billing.example.com']));
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account);$credentials=['api_key'=>'placeholder-runtime-key'];
$facts=LocalAccountEnrollment::facts($binding,$identity,$credentials);
$save=static function(string $key,string $value)use($server):void {
    $setting=$server->settings()->firstOrNew(['key'=>$key]);$setting->encrypted=true;$setting->type='string';$setting->value=$value;$setting->save();
};
$store=static function(array $credentials,array $facts)use($save,$binding):void {
    $save('domains_credentials',json_encode($credentials,JSON_THROW_ON_ERROR));
    $save('domains_verified_credentials',hash_hmac('sha256',$binding->fingerprint.json_encode($credentials,JSON_THROW_ON_ERROR),(string)config('app.key')));
    $save(LocalAccountEnrollment::KEY,json_encode($facts,JSON_THROW_ON_ERROR));
};
$store($credentials,$facts);
config(['domains.namesilo_live.accounts'=>[$identity=>['fingerprint'=>$binding->fingerprint,'currency'=>'USD','balance_funding'=>true,'daily_call_cap'=>100,'daily_spend_limit_usd'=>'20.00']]]);

// Keep synthetic money as decimal strings, including while constructing the fake wire envelope.
$GLOBALS['runtimeWire']=['calls'=>[],'options'=>[],'fail'=>false,'fixtures'=>[
    'getPrices'=>['reply'=>['code'=>300,'detail'=>'success','com'=>['registration'=>'12.34','transfer'=>'12.35','renew'=>'12.36'],'net'=>['registration'=>'13.34','transfer'=>'13.35','renew'=>'13.36']]],
    'getAccountBalance'=>['reply'=>['code'=>300,'detail'=>'success','balance'=>'123.45']],
    'checkRegisterAvailability'=>['reply'=>['code'=>300,'detail'=>'success','available'=>[['domain'=>'example.com','price'=>'12.34','premium'=>0,'duration'=>1]]]],
    'getDomainInfo'=>['reply'=>['code'=>300,'detail'=>'success','created'=>'2026-01-01','expires'=>'2027-01-01','status'=>'Active','locked'=>'Yes','private'=>'No','auto_renew'=>'No',
        'nameservers'=>[['nameserver'=>'ns1.example.net','position'=>1],['nameserver'=>'ns2.example.net','position'=>2]],'contact_ids'=>['registrant'=>'123','administrative'=>'123','technical'=>'123','billing'=>'123']]],
]];
$context=static fn(RequestOrigin $origin=RequestOrigin::Background,int $budget=10)=>new RequestContext($binding,$origin,$clock->now()->modify('+240 seconds'),new RequestBudget($budget),$clock,stopOnReadFailure:true);
$deny=static function(callable $work):void {
    $before=count($GLOBALS['runtimeWire']['calls']);$refused=false;
    try{$work();}catch(\Throwable $e){$refused=true;expect(!str_contains($e->getMessage().$e->getTraceAsString(),'placeholder-runtime-key'),'Refusal redacts key');same(null,$e->getPrevious(),'No unsafe chained error');}
    expect($refused,'Unadmitted runtime read refused');same($before,count($GLOBALS['runtimeWire']['calls']),'Refusal cannot send or fall back');
};
$deny(fn()=>$bindings->reader($server->id));
$factory=$bindings->nameSiloRuntimeReaderFactory($binding,$clock);$deny(fn()=>$factory($binding));
$accepted=true;$revision=$facts['credential_revision'];
// Capture controls by reference so revocation applies to already-created readers.
$accept=static function(AccountBinding $b,string $r)use(&$accepted,&$revision,$binding):bool{return $accepted&&$b->matches($binding)&&$r===$revision;};
$factory=$bindings->nameSiloRuntimeReaderFactory($binding,$clock,$accept);
same([], $GLOBALS['runtimeWire']['calls'],'Factory construction performs no provider work');
$registry->registerBoundReader($binding,$factory);
$deny(fn()=>$registry->registerBoundReader($binding,$factory));
$reader=$bindings->reader($server->id);
expect(!$reader instanceof AdmittedRegistrarDriver,'Reader factory exposes no writer');
same([], $GLOBALS['runtimeWire']['calls'],'Creating a runtime reader performs no provider work');
$usage=fn()=>(new LiveReservations(new NameSiloLiveReservationPolicy))->usage($binding);
$balance=$bindings->reader($server->id,true)->balance($context(RequestOrigin::Interactive));
same('123.45',$balance->evidence()->balance?->amount,'Balance-only callers also use the admitted transport');
same('/api/getAccountBalance',$GLOBALS['runtimeWire']['calls'][0][0],'Interactive reads use api');
$domain=$reader->readDomain('example.com',$context())->evidence()->domain;
same('example.com',$domain?->name,'Daily reader retains exact holding');same(true,$domain?->owned,'Daily reader retains ownership');
same('/apibatch/getDomainInfo',$GLOBALS['runtimeWire']['calls'][1][0],'Daily reads use apibatch');
same(null,$reader->quote(new Query('example.com',Action::Register,1),$context())->evidence()->quote?->cost->amount,'Live quotes stay closed until active Live capability is implemented; TEST catalogue coverage is namesilo-test-catalogue-test');
same(['used'=>2,'spend_micros'=>0],$usage(),'Each physical read counted once, no spend');
// A provider price cannot borrow annual acceptance from a different ending.
$before=count($GLOBALS['runtimeWire']['calls']);$beforeUsage=$usage();
$refused=$reader->quote(new Query('example.net',Action::Register,1),$context());
same(['rejected','definitely_unsent',null,0],[$refused->disposition->value,$refused->sendState->value,$refused->evidence()->quote?->cost->amount,count($GLOBALS['runtimeWire']['calls'])-$before],
    'Unaccepted ending must refuse its quote without a wire call');
same($beforeUsage,$usage(),'An unaccepted ending consumes no durable call');
$before=count($GLOBALS['runtimeWire']['calls']);
$reader->quote(new Query('example.com',Action::Register,2),$context());
same($before,count($GLOBALS['runtimeWire']['calls']),'No invented multi-year reads');
// Pending transfer polling uses the existing short path, never replaying the paid transfer.
$GLOBALS['runtimeWire']['fixtures']['checkTransferStatus']=['request'=>['operation'=>'checkTransferStatus'],'reply'=>['code'=>300,'detail'=>'success','date'=>'2026-11-02','status'=>'Pending at Registry','message'=>'synthetic pending']];
$attempt=new AttemptEvidence($binding,new Query('example.com',Action::Transfer,1),'runtime-transfer',1,ExecutionRecord::RecordedNull,SendState::PossiblySent,$clock->now()->modify('-1 minute'),$clock->now());
$polled=$reader->reconcile($attempt, $context(), StatusRead::Poll);
same(TransferStatus::Pending,$polled->result()->evidence()->transfer,'Existing pending transfer vocabulary retained');
same($before+1,count($GLOBALS['runtimeWire']['calls']),'Pending poll is one physical status read');
$before=count($GLOBALS['runtimeWire']['calls']);$beforeUsage=$usage();
$balances=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\RegistrarBalances($bindings,$clock,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock));
$balances->daily($account);
same($before+1,count($GLOBALS['runtimeWire']['calls']),'Existing daily worker uses the installed reader');
same('/apibatch/getAccountBalance',end($GLOBALS['runtimeWire']['calls'])[0],'Daily balance uses batch route');
same($beforeUsage['used']+1,$usage()['used'],'Daily worker consumes one durable physical call');
$balances->daily($account);same($before+1,count($GLOBALS['runtimeWire']['calls']),'Existing daily due claim prevents duplicate reads');
$ports=new RuntimePorts;expect(!$ports->registered($account)&&!$ports->accepted($account),'Read installation installs no acquisition, renewal or management runtime');
same(false,$account->fresh()->processing_enabled,'Read installation does not activate processing');
$accepted=false;$deny(fn()=>$reader->balance($context()));$deny(fn()=>$bindings->reader($server->id));$accepted=true;
config(['domains.namesilo_live.catalogue'=>false]);$deny(fn()=>$reader->balance($context()));config(['domains.namesilo_live.catalogue'=>true]);
config(['app.url'=>'https://copied.example.com']);$deny(fn()=>$reader->balance($context()));config(['app.url'=>'https://billing.example.com']);
$server->update(['enabled'=>false]);$deny(fn()=>$reader->balance($context()));$server->update(['enabled'=>true]);
$wrong=new AccountBinding('namesilo',$binding->serverId+1,Environment::Live,LocalAccountEnrollment::PREFIX.'other');
$deny(fn()=>$factory($wrong));
// Rotation invalidates cached readers and the external revision-specific acceptance, preserving budget lineage.
$beforeUsage=$usage();$old=$credentials;$credentials=['api_key'=>'placeholder-rotated-key'];$facts=LocalAccountEnrollment::facts($binding,$identity,$credentials);$store($credentials,$facts);
$deny(fn()=>$reader->balance($context()));$deny(fn()=>$bindings->reader($server->id));
$revision=$facts['credential_revision'];$reader=$bindings->reader($server->id);$reader->balance($context());
same($beforeUsage['used']+1,$usage()['used'],'Accepted rotation retains the same durable call ledger');
same('placeholder-rotated-key',end($GLOBALS['runtimeWire']['calls'])[1]['key'],'New read uses freshly validated key');
$setting=$server->settings()->where('key','domains_credentials')->sole();$setting->value=json_encode($old,JSON_THROW_ON_ERROR);$setting->save();
$deny(fn()=>$reader->balance($context()));$store($credentials,$facts);
// The cached port cannot exceed the durable daily call cap.
$beforeUsage=$usage();config(['domains.namesilo_live.accounts.'.$identity.'.daily_call_cap'=>$beforeUsage['used']]);
$deny(fn()=>$reader->balance($context()));same($beforeUsage,$usage(),'Cap refusal cannot consume another call');
config(['domains.namesilo_live.accounts.'.$identity.'.daily_call_cap'=>100]);
// NameSilo answers a refused key with its own code. After one such reply every read stops before it is sent, except one balance read a day.
$balanceReply=$GLOBALS['runtimeWire']['fixtures']['getAccountBalance']['reply'];$GLOBALS['runtimeWire']['fixtures']['getAccountBalance']['reply']=['code'=>110,'detail'=>'Invalid API Key'];
$limited=static fn()=>new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+240 seconds'),new RequestBudget(10),$clock,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock),stopOnReadFailure:true);
$sent=static function(callable $work):int {$before=count($GLOBALS['runtimeWire']['calls']);try{$work();}catch(\Throwable){}return count($GLOBALS['runtimeWire']['calls'])-$before;};
same([1,0,0],[$sent(fn()=>$reader->balance($limited())),$sent(fn()=>$reader->balance($limited())),$sent(fn()=>$reader->readDomain('example.com',$limited()))],'A refused key stops the next reads');
$clock->instant=$clock->instant->modify('+1 day');
same([1,0],[$sent(fn()=>$balances->daily($account)),$sent(fn()=>$balances->daily($account))],'One balance read a day tries the key again');
$clock->instant=$clock->instant->modify('+1 day');$GLOBALS['runtimeWire']['fixtures']['getAccountBalance']['reply']=$balanceReply;
same([1,1],[$sent(fn()=>$balances->daily($account)),$sent(fn()=>$reader->readDomain('example.com',$limited()))],'A daily read the registrar accepts ends the pause');
// A transport timeout remains unresolved and counted, without fallback or a retry.
$GLOBALS['runtimeWire']['fail']=true;$before=count($GLOBALS['runtimeWire']['calls']);$beforeUsage=$usage();
$denyTimeout=false;try{$reader->balance($context());}catch(\Throwable $e){$denyTimeout=true;expect(!str_contains($e->getMessage().$e->getTraceAsString(),'placeholder-rotated-key'),'Timeout redacts rotated key');}
expect($denyTimeout,'Timeout remains unknown');same($before+1,count($GLOBALS['runtimeWire']['calls']),'Lost reply has exactly one physical attempt');same($beforeUsage['used']+1,$usage()['used'],'Lost reply retains its call');
echo "Installed NameSilo read factories enforce admission, revision-safe reads, accounting and shared polling.\n";$nativeSuccessful=true;
