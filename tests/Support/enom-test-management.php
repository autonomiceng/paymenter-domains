<?php
// Installed owner management composition, offline only; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Setup checkout has finished; discard its cyclic forms before the native management assertions.
$automaticManagementGc=gc_enabled();gc_collect_cycles();gc_mem_caches();gc_disable();
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\EnomTestManagement as Policy;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestRegistration, EnomTestSendLimit};
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Presentation\DsState;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ManagementInput;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
$nativeSuccessful=false;$d=Domain::where('domain','paid-test-placeholder.com')->sole();$clock->at=new DateTimeImmutable('2026-10-22T01:00:00Z');
config(['domains.enom_test_sends_per_day'=>1000,'domains.enom_test_sends_per_minute'=>100000]);
$recentSends=static fn():int=>EnomTestSendLimit::usage('test-uid')['day'];
$offPorts=new RuntimePorts;$offEngine=$offPorts->managementEngine($binding);$offDriver=$offPorts->management($binding);Auth::setUser($user);same([],app(OwnedDomains::class)->present($d)->management,'Registration alone offers no owner management');try{$offEngine->request($user,$d->id,'lock',['locked'=>false],hash('sha256','off'),$offDriver);throw new LogicException('Management off must refuse owner requests');}catch(DomainException){}
foreach(['live','',null] as $env){config(['domains.enom_identity.environment'=>$env]);expect(!Policy::enabled($binding),'TEST management refuses live/unset identity');}
config(['domains.enom_identity.environment'=>'test']);
expect(!Policy::accepted($binding),'Management acceptance defaults closed');
try{$write('test_management',['accept'=>true]);throw new LogicException('Independent review required');}catch(DomainException){}
$managementAction=setupAction('test_management',$server->id);
Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$server->id])->mountAction($managementAction)->callMountedAction()->assertHasNoActionErrors();expect(Policy::accepted($binding),'Audited visible TEST management action saves acceptance');
$saved=$server->settings()->where('key',Policy::KEY)->sole();expect($saved->encrypted,'Acceptance encrypted');
$value=$saved->value;same(['fingerprint'=>$binding->fingerprint,'feature'=>'management','version'=>1],json_decode($value,true),'Staff approval stores account-level consent without command details');$saved->value=str_replace($binding->fingerprint,str_repeat('0',64),$value);$saved->save();expect(!Policy::accepted($binding),'Exact fingerprint bound');$saved->value=$value;$saved->save();
$saved->encrypted=false;$saved->value=$value;$saved->save();expect(!Policy::accepted($binding),'Plain acceptance refused');$saved->encrypted=true;$saved->value=$value;$saved->save();
$saved->value=json_encode(['fingerprint'=>$binding->fingerprint,'feature'=>'management','version'=>2]);$saved->save();expect(!Policy::accepted($binding),'Unknown consent version refused');$saved->value=$value;$saved->save();
$ports=new RuntimePorts;$custom=new RuntimePorts;$custom->register($binding->fingerprint,EnomTestRegistration::factory($binding));$write('test_management',['accept'=>false]);expect(!$ports->recordDiscoveryAccepted($a)&&$custom->recordDiscoveryAccepted($a),'Automatic inventory needs acceptance; explicit composition retains its predicate');$write('test_management',['accept'=>true,'verified'=>true]);$engine=$ports->managementEngine($binding);$driver=$ports->management($binding);
$s=(object)['ns'=>['ns1.example.com','ns2.example.com'],'locked'=>true,'dns'=>[],'fault'=>'','owner'=>'test-uid','id'=>'456'];require __DIR__.'/enom-management-wire.php';
$reset=static function()use($clock,$server,$manageReply):void {Cache::flush();DB::table('domains_read_budgets')->where('server_id',$server->id)->delete();resetWire(['reply'=>$manageReply]);};
$ask=static fn(string $action,array $payload)=>$engine->request($user,$d->id,$action,$payload,bin2hex(random_bytes(32)),$driver);
$run=static function($op)use($clock):void{(new RuntimeWork($clock,new RuntimePorts))->operation($op->id);};
$money=static fn()=>array_map(static fn($t)=>DB::table($t)->orderBy('id')->get()->map(static fn($v)=>(array)$v)->all(),['invoices','invoice_items','invoice_transactions','credits']);$beforeMoney=$money();
foreach(['domains.enom_identity.environment'=>'live'] as $key=>$disabled){
    $prior=config($key);config([$key=>$disabled]);try{$ask('lock',['locked'=>false]);throw new LogicException('Cached engine must recheck current TEST gates');}catch(DomainException){}config([$key=>$prior]);
}
$write('test_management',['accept'=>false]);$write('test_management',['accept'=>true,'verified'=>true]);try{$ask('auto_renew_off',[]);throw new LogicException('Uncomposed action remains closed');}catch(DomainException){}$write('test_management',['accept'=>true,'verified'=>true]);
$reset();Auth::setUser($user);$owners=app(OwnedDomains::class);
$dto=$owners->present($d->fresh());expect(isset($dto->management['nameservers'],$dto->management['lock'],$dto->management['contacts']),'Supported owner forms offered');expect(!isset($dto->management['dns'],$dto->management['srv'],$dto->management['ds'],$dto->management['privacy_purchase']),'DNS requires inventory and uncomposed actions are absent');
Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$server->id])->assertDontSee('TEST-SECRET-TOKEN');
same([],$GLOBALS['enomWire']['forms'],'Owner and staff page views make zero calls');
$op=$ask('nameservers',['nameservers'=>['ns3.example.com','ns4.example.com']]);$nonce=substr($op->operation_key,strrpos($op->operation_key,':')+1);
same($op->id,$engine->request($user,$d->id,'nameservers',['nameservers'=>['ns3.example.com','ns4.example.com']],$nonce,$driver)->id,'Duplicate owner intent returns same operation');
$run($op);same('succeeded',$op->fresh()->state,'Nameservers need verified readback');same(['GetDomainInfo','ModifyNS','GetDomainInfo','GetDNS'],array_column($GLOBALS['enomWire']['forms'],'Command'),'One NS write with preparation and readback');
$run($op);same(4,count($GLOBALS['enomWire']['forms']),'Duplicate worker does not resend');
$reset();$op=$ask('lock',['locked'=>true]);$write('test_management',['accept'=>false]);$run($op);same('queued',$op->fresh()->state,'Revoked queued request remains unsent');same([],$GLOBALS['enomWire']['forms'],'Queued revocation makes no provider request');$write('test_management',['accept'=>true,'verified'=>true]);$run($op);same('succeeded',$op->fresh()->state,'Restored acceptance permits queued request');
$reset();$op=$ask('lock',['locked'=>false]);$GLOBALS['enomWire']['during']=static function($p)use($write):void{if($p['Command']==='GetDomainInfo'){$write('test_management',['accept'=>false]);}};$run($op);same('held',$op->fresh()->state,'Revocation during preparation refuses seal');same(['GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Preparation revocation makes zero writes');$write('test_management',['accept'=>true,'verified'=>true]);$engine->retire($user,$op->id);
$reset();$op=$ask('lock',['locked'=>false]);$run($op);same('succeeded',$op->fresh()->state,'Registrar lock readback');same(['GetDomainInfo','SetRegLock','GetDomainInfo','GetRegLock'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Exactly one lock write');
$reset();$contact=$owners->operation($d)->payload['contacts']['registrant'];$op=$ask('contacts',['role'=>'all','contact'=>['phone'=>'+1.2065550100']+$contact]);$run($op);same('succeeded',$op->fresh()->state,'Contact edit confirmed by readback');same(['GetDomainInfo','Contacts','GetDomainInfo','GetContacts'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Exactly one contact write');same('+1.2065550100',OwnedDomains::contacts($d->fresh())['auxbilling']['phone'],'Confirmed edit reaches the saved details');
$reset();$op=$ask('contacts',['role'=>'tech','contact'=>['phone'=>'+1.2065550101']+$contact]);$run($op);same('succeeded',$op->fresh()->state,'One-role edit confirmed by readback');
$reset();$op=$ask('lock',['locked'=>true]);config(['domains.enom_test_sends_per_day'=>$recentSends()+1]);$run($op);
same(['rejected','enom_test_management_call_cap'],[$op->fresh()->state,$op->fresh()->safe_code],'Limit refusal before the write ends the change');same(['GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Limit refusal sends zero writes');
same([true,'definitely_unsent',true],[$op->fresh()->managementAttempt()->sealed(),$op->fresh()->managementAttempt()->sendState()?->value,$op->fresh()->managementAttempt()->testUnsent],'Refusal at send time keeps the seal and proves the write unsent');expect(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence::idle($op->fresh()),'Proven unsent write unblocks the owner');Auth::setUser($user);same('err',domainHistory($d,Reader::Customer)[0]['tone'],'Owner sees definitely-unsent cap change as not applied');
config(['domains.enom_test_sends_per_day'=>1000]);$reset();$op=$ask('lock',['locked'=>true]);$run($op);same('succeeded',$op->fresh()->state,'Fresh request after the unsent cap can succeed');
$reset();$op=$ask('lock',['locked'=>false]);$GLOBALS['enomWire']['during']=static function($p):void{if($p['Command']==='GetDomainInfo'){$GLOBALS['enomWire']['configure']=static function():void{$GLOBALS['enomWire']['nanoseconds']=30000000000;};}};$run($op);
same(['rejected','enom_test_management_call_cap'],[$op->fresh()->state,$op->fresh()->safe_code],'Sealed deadline refusal is definitely unsent without counter refusal');same(true,$op->fresh()->managementAttempt()->sealed(),'Deadline refusal retains seal');same(true,$op->fresh()->managementAttempt()->testUnsent,'Unconsumed reservation is durable proof');same(['GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Sealed deadline sends zero writes');expect(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence::idle($op->fresh()),'Proven sealed unsent request unblocks owner');
$reset();$desired=!$s->locked;$op=$ask('lock',['locked'=>$desired]);$GLOBALS['enomWire']['during']=static function($p)use($s,$desired):void{if($p['Command']==='SetRegLock'){$s->locked=$desired;throw new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCallLimit;}};$run($op);same('uncertain',$op->fresh()->state,'Consumed reservation never proves typed failure unsent');expect(!$op->fresh()->managementAttempt()->testUnsent,'Sent write cannot acquire unsent marker');$reset();$run($op);same('succeeded',$op->fresh()->state,'Consumed failure recovers through reads only');expect(!in_array('SetRegLock',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Consumed failure is never resent');
$reset();$op=$ask('lock',['locked'=>false]);$s->owner='foreign';$run($op);same('held',$op->fresh()->state,'Stale provider ownership holds before mutation');same(['GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Foreign owner no write');$s->owner='test-uid';$engine->retire($user,$op->id);
$reset();$op=$ask('nameservers',['nameservers'=>['ns5.example.com','ns6.example.com']]);$s->id='999';$run($op);same('held',$op->fresh()->state,'Provider domain identity drift holds');same(['GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Wrong ID sends no write');$s->id='456';$engine->retire($user,$op->id);
$reset();
// The observer singleton may predate the fixture clock; rebuild it so records carry the test clock's time.
app()->forgetInstance(DomainObservation::class);
same('refreshed',app(DomainObservation::class)->run($d->id),'Accepted initial inventory runs through installed observer');expect(isset(OwnerRecords::forDomain($d->fresh())['dns']),'Complete current inventory authorizes DNS form');
$reset();$op=$ask('dns',['records'=>[['name'=>'@','type'=>'TXT','address'=>'stale replacement','mx_pref'=>10]],'preimage_digest'=>ManagementInput::digest([['name'=>'@','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10]])]);$run($op);same('held',$op->fresh()->state,'Stale DNS preimage holds');same(['GetDomainInfo','GetHosts'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Stale records send zero writes');$engine->retire($user,$op->id);
$reset();$op=$ask('lock',['locked'=>true]);Cache::put('domains-write-slot:'.$binding->fingerprint,true,25);$run($op);same('queued',$op->fresh()->state,'Rate hold leaves queued intent');same([],$GLOBALS['enomWire']['forms'],'Rate hold sends zero requests');$reset();$run($op);same('succeeded',$op->fresh()->state,'Fresh rate admission succeeds once');
$reset();$records=[['name'=>'@','type'=>'TXT','address'=>' exact TXT bytes ','mx_pref'=>10]];$op=$ask('dns',['records'=>$records,'preimage_digest'=>ManagementInput::digest([])]);$run($op);
same('succeeded',$op->fresh()->state,'DNS full replacement confirmed');same(['GetDomainInfo','GetHosts','SetHosts','GetDomainInfo','GetHosts'],array_column($GLOBALS['enomWire']['forms'],'Command'),'DNS preimage, one write and readback');same(' exact TXT bytes ',$op->fresh()->managementAttempt()->reads[0]['facts']['records'][0]['address'],'TXT bytes retained');
$reset();$op=$ask('srv',['records'=>[['service'=>'sip','protocol'=>'tcp','target'=>'sip.example.com.','priority'=>1,'weight'=>2,'port'=>443]],'preimage_digest'=>ManagementInput::digest([],'srv')]);$run($op);same('succeeded',$op->fresh()->state,'SRV full replacement confirmed');same(['GetDomainInfo','GetDomainSRVHosts','SetDomainSRVHosts','GetDomainInfo','GetDomainSRVHosts'],array_column($GLOBALS['enomWire']['forms'],'Command'),'One SRV write with exact preimage and readback');
$tuple=['algorithm'=>13,'digest'=>str_repeat('AB',32),'digest_type'=>2,'key_tag'=>123];
foreach(['ds_add'=>['GetDNS','AddDnsSec'],'ds_delete'=>['DeleteDnsSec']] as $action=>$commands){$reset();$op=$ask($action,['ds'=>$tuple]);$run($op);same('succeeded',$op->fresh()->state,'DS tuple readback confirmed');same(['GetDomainInfo',...$commands,'GetDomainInfo','GetDnsSec'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Nameservers read before an add, one DS write and verified presence/absence');}
$reset();$s->fault='GetHosts';app(DomainObservation::class)->run($d->id);expect(!isset(OwnerRecords::forDomain($d->fresh())['dns']),'Partial inventory removes destructive DNS editor');$s->fault='';
$reset();$op=$ask('lock',['locked'=>false]);$GLOBALS['enomWire']['during']=static function($p)use($s):void{if($p['Command']==='SetRegLock'){$s->fault='GetRegLock';}};$run($op);
same('uncertain',$op->fresh()->state,'Partial readback never claims success');Auth::setUser($user);expect($owners->present($d->fresh())->management['lock']['progress']['pending'],'Uncertain peer shows the stored pending control');same(null,(new Refunds($clock))->creditRejected($op->id),'Uncertain management has no credit');
$reset();$s->fault='GetRegLock';$run($op);expect(!in_array('SetRegLock',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Uncertain worker only reads');same('uncertain',$op->fresh()->state,'Bad readback remains uncertain');
$s->fault='';$write('test_management',['accept'=>false]);$reset();$run($op);same('succeeded',$op->fresh()->state,'Revoked acceptance permits retained read-only confirmation');expect(!in_array('SetRegLock',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Revoked reconciliation never writes');
$write('test_management',['accept'=>true,'verified'=>true]);$reset();$email=$ask('auth_code_email',[]);$run($email);same(['succeeded','auth_email_accepted'],[$email->fresh()->state,$email->fresh()->safe_code],'Deployed runtime accepts an email request');same(['GetDomainInfo','SynchAuthInfo','GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'One email command through the physical deployed transport');
// The DS record above went less than a day ago, so a switch waits until that day is over.
$until=DsState::nameserversWait($d->fresh());expect($until instanceof DateTimeImmutable,'A switch waits for the day after the DS record');$clock->at=$until;
$reset();$op=$ask('nameservers',['nameservers'=>['ns7.example.com','ns8.example.com']]);
$GLOBALS['enomWire']['during']=static function($p):void {if($p['Command']==='ModifyNS'){$GLOBALS['enomWire']['timeout']=true;}};$run($op);same('uncertain',$op->fresh()->state,'Lost write reply stays uncertain');same(1,count(array_filter($GLOBALS['enomWire']['forms'],static fn($p)=>$p['Command']==='ModifyNS')),'One lost-reply write');
same($beforeMoney,$money(),'All management and uncertainty preserve native money');expect(!str_contains(json_encode($op->fresh()),'TEST-SECRET-TOKEN'),'Model serialization redacts secrets');
file_put_contents($receipt.'.management',json_encode(['operation'=>$op->id,'money'=>$money()],JSON_THROW_ON_ERROR));
if($automaticManagementGc){gc_enable();}
$nativeSuccessful=true;echo "Installed TEST management acceptance, cap, inventory and uncertain readback passed.\n";
