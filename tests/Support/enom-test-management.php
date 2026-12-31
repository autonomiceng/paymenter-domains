<?php
// Installed owner management composition, offline only; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Setup checkout has finished; discard its cyclic forms before the native management assertions.
$automaticManagementGc=gc_enabled();gc_collect_cycles();gc_mem_caches();gc_disable();
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts,CallConsumer};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Presentation\DsState;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ManagementInput;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
$nativeSuccessful=false;$d=Domain::where('domain','paid-test-placeholder.com')->sole();$clock->at=new DateTimeImmutable('2026-10-22T01:00:00Z');
config(['domains.enom_test_sends_per_day'=>1000,'domains.enom_test_sends_per_minute'=>100000]);
$recentSends=static fn():int=>TestReservationPolicy::usage('test-uid')['day'];
// Changes have no switch of their own. With Registrar requests off the owner is offered none and a request is refused.
$write('processing',['enabled'=>false,'confirmed'=>true]);$offPorts=new RuntimePorts;$offEngine=$offPorts->managementEngine($binding);$offDriver=$offPorts->management($binding);Auth::setUser($user);same([],app(OwnedDomains::class)->present($d)->management,'Registrar requests off offers no owner management');try{$offEngine->request($user,$d->id,'lock',['locked'=>false],hash('sha256','off'),$offDriver);throw new LogicException('Registrar requests off must refuse owner requests');}catch(DomainException){}$write('processing',['enabled'=>true,'confirmed'=>true]);
foreach(['live','',null] as $env){config(['domains.enom_identity.environment'=>$env]);expect(!(new Accounts($binding))->featureEnabled('management'),'TEST management refuses live/unset identity');}
config(['domains.enom_identity.environment'=>'test']);
expect((new Accounts($binding))->featureAccepted('management'),'On a Test site a Test account sends changes with nothing saved for them');
$ports=new RuntimePorts;expect($ports->recordDiscoveryAccepted($a),'Automatic inventory asks nothing beyond the composed runtime');$engine=$ports->managementEngine($binding);$driver=$ports->management($binding);
$s=(object)['ns'=>['ns1.example.com','ns2.example.com'],'locked'=>true,'dns'=>[],'fault'=>'','owner'=>'test-uid','id'=>'456'];require __DIR__.'/enom-management-wire.php';
$reset=static function()use($clock,$server,$manageReply):void {Cache::flush();DB::table('domains_read_budgets')->where('server_id',$server->id)->delete();resetWire(['reply'=>$manageReply]);};
$ask=static fn(string $action,array $payload)=>$engine->request($user,$d->id,$action,$payload,bin2hex(random_bytes(32)),$driver);
$run=static function($op)use($clock):void{(new RuntimeWork($clock,new RuntimePorts))->operation($op->id);};
$money=static fn()=>array_map(static fn($t)=>DB::table($t)->orderBy('id')->get()->map(static fn($v)=>(array)$v)->all(),['invoices','invoice_items','invoice_transactions','credits']);$beforeMoney=$money();
foreach(['domains.enom_identity.environment'=>'live'] as $key=>$disabled){
    $prior=config($key);config([$key=>$disabled]);try{$ask('lock',['locked'=>false]);throw new LogicException('Cached engine must recheck current TEST gates');}catch(DomainException){}config([$key=>$prior]);
}
try{$ask('auto_renew_off',[]);throw new LogicException('Uncomposed action remains closed');}catch(DomainException){}
$reset();Auth::setUser($user);$owners=app(OwnedDomains::class);
$dto=$owners->present($d->fresh());expect(isset($dto->management['nameservers'],$dto->management['lock'],$dto->management['contacts']),'Supported owner forms offered');expect(!isset($dto->management['dns'],$dto->management['srv'],$dto->management['ds'],$dto->management['privacy_purchase']),'DNS requires inventory and uncomposed actions are absent');
Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$server->id])->assertDontSee('TEST-SECRET-TOKEN');
same([],$GLOBALS['enomWire']['forms'],'Owner and staff page views make zero calls');
$op=$ask('nameservers',['nameservers'=>['ns3.example.com','ns4.example.com']]);$nonce=substr($op->operation_key,strrpos($op->operation_key,':')+1);
same($op->id,$engine->request($user,$d->id,'nameservers',['nameservers'=>['ns3.example.com','ns4.example.com']],$nonce,$driver)->id,'Duplicate owner intent returns same operation');
$run($op);same('succeeded',$op->fresh()->state,'Nameservers need verified readback');same(['GetDomainInfo','ModifyNS','GetDomainInfo','GetDNS'],array_column($GLOBALS['enomWire']['forms'],'Command'),'One NS write with preparation and readback');
$run($op);same(4,count($GLOBALS['enomWire']['forms']),'Duplicate worker does not resend');
$reset();$op=$ask('lock',['locked'=>true]);$write('processing',['enabled'=>false,'confirmed'=>true]);$run($op);same('queued',$op->fresh()->state,'Registrar requests off leaves a queued change unsent');same([],$GLOBALS['enomWire']['forms'],'A queued change makes no provider request while requests are off');$write('processing',['enabled'=>true,'confirmed'=>true]);$run($op);same('succeeded',$op->fresh()->state,'Requests on again sends the queued change, with nothing else asked');
$reset();$op=$ask('lock',['locked'=>false]);$GLOBALS['enomWire']['during']=static function($p)use($write):void{if($p['Command']==='GetDomainInfo'){$write('processing',['enabled'=>false,'confirmed'=>true]);}};$run($op);same('held',$op->fresh()->state,'Requests turned off during preparation refuse the seal');same(['GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Turning requests off during preparation makes zero writes');$write('processing',['enabled'=>true,'confirmed'=>true]);$engine->retire($user,$op->id);
$reset();$op=$ask('lock',['locked'=>false]);$run($op);same('succeeded',$op->fresh()->state,'Registrar lock readback');same(['GetDomainInfo','SetRegLock','GetDomainInfo','GetRegLock'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Exactly one lock write');
$reset();$contact=$owners->operation($d)->payload['contacts']['registrant'];$op=$ask('contacts',['role'=>'all','contact'=>['phone'=>'+1.2065550100']+$contact]);$run($op);same('succeeded',$op->fresh()->state,'Contact edit confirmed by readback');same(['GetDomainInfo','Contacts','GetDomainInfo','GetContacts'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Exactly one contact write');same('+1.2065550100',SavedContacts::contacts($d->fresh())['auxbilling']['phone'],'Confirmed edit reaches the saved details');
$reset();$op=$ask('contacts',['role'=>'tech','contact'=>['phone'=>'+1.2065550101']+$contact]);$run($op);same('succeeded',$op->fresh()->state,'One-role edit confirmed by readback');
$reset();$op=$ask('lock',['locked'=>true]);config(['domains.enom_test_sends_per_day'=>$recentSends()+1]);$run($op);
same(['rejected','enom_test_management_call_cap'],[$op->fresh()->state,$op->fresh()->safe_code],'Limit refusal before the write ends the change');same(['GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Limit refusal sends zero writes');
same([true,'definitely_unsent',true],[$op->fresh()->managementAttempt()->sealed(),$op->fresh()->managementAttempt()->sendState()?->value,$op->fresh()->managementAttempt()->testUnsent],'Refusal at send time keeps the seal and proves the write unsent');expect(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence::idle($op->fresh()),'Proven unsent write unblocks the owner');Auth::setUser($user);same('err',domainHistory($d,Reader::Customer)[0]['tone'],'Owner sees definitely-unsent cap change as not applied');
config(['domains.enom_test_sends_per_day'=>1000]);$reset();$op=$ask('lock',['locked'=>true]);$run($op);same('succeeded',$op->fresh()->state,'Fresh request after the unsent cap can succeed');
$reset();$op=$ask('lock',['locked'=>false]);$GLOBALS['enomWire']['during']=static function($p):void{if($p['Command']==='GetDomainInfo'){$GLOBALS['enomWire']['configure']=static function():void{$GLOBALS['enomWire']['nanoseconds']=30000000000;};}};$run($op);
same(['rejected','enom_test_management_call_cap'],[$op->fresh()->state,$op->fresh()->safe_code],'Sealed deadline refusal is definitely unsent without counter refusal');same(true,$op->fresh()->managementAttempt()->sealed(),'Deadline refusal retains seal');same(true,$op->fresh()->managementAttempt()->testUnsent,'Unconsumed reservation is durable proof');same(['GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Sealed deadline sends zero writes');expect(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence::idle($op->fresh()),'Proven sealed unsent request unblocks owner');
$reset();$desired=!$s->locked;$op=$ask('lock',['locked'=>$desired]);$GLOBALS['enomWire']['during']=static function($p)use($s,$desired):void{if($p['Command']==='SetRegLock'){$s->locked=$desired;throw new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused;}};$run($op);same('uncertain',$op->fresh()->state,'Consumed reservation never proves typed failure unsent');expect(!$op->fresh()->managementAttempt()->testUnsent,'Sent write cannot acquire unsent marker');$reset();$run($op);same('succeeded',$op->fresh()->state,'Consumed failure recovers through reads only');expect(!in_array('SetRegLock',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Consumed failure is never resent');
$reset();$op=$ask('lock',['locked'=>false]);$s->owner='foreign';$run($op);same('held',$op->fresh()->state,'Stale provider ownership holds before mutation');same(['GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Foreign owner no write');$s->owner='test-uid';$engine->retire($user,$op->id);
$reset();$op=$ask('nameservers',['nameservers'=>['ns5.example.com','ns6.example.com']]);$s->id='999';$run($op);same('held',$op->fresh()->state,'Provider domain identity drift holds');same(['GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Wrong ID sends no write');$s->id='456';$engine->retire($user,$op->id);
$reset();
// The observer singleton may predate the fixture clock; rebuild it so records carry the test clock's time.
app()->forgetInstance(DomainObservation::class);
same('refreshed',app(DomainObservation::class)->run($d->id),'Accepted initial inventory runs through installed observer');
same([],array_intersect(['GetHosts','GetDomainSRVHosts'],array_column($GLOBALS['enomWire']['forms'],'Command')),'Other nameservers answer, so sync skips the saved lists');
app(DomainObservation::class)->savedDns($d->fresh(),CallConsumer::CustomerManagement);
expect(isset(OwnerRecords::forDomain($d->fresh())['dns']),'Complete current inventory authorizes DNS form');
$reset();$op=$ask('dns',['records'=>[['name'=>'@','type'=>'TXT','address'=>'stale replacement','mx_pref'=>10]],'preimage_digest'=>ManagementInput::digest([['name'=>'@','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10]])]);$run($op);same('held',$op->fresh()->state,'Stale DNS preimage holds');same(['GetDomainInfo','GetHosts'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Stale records send zero writes');$engine->retire($user,$op->id);
$reset();$op=$ask('lock',['locked'=>true]);Cache::put('domains-write-slot:'.$binding->fingerprint,true,25);$run($op);same('queued',$op->fresh()->state,'Rate hold leaves queued intent');same([],$GLOBALS['enomWire']['forms'],'Rate hold sends zero requests');$reset();$run($op);same('succeeded',$op->fresh()->state,'Fresh rate admission succeeds once');
$reset();$records=[['name'=>'@','type'=>'TXT','address'=>' exact TXT bytes ','mx_pref'=>10]];$op=$ask('dns',['records'=>$records,'preimage_digest'=>ManagementInput::digest([])]);$run($op);
same('succeeded',$op->fresh()->state,'DNS full replacement confirmed');same(['GetDomainInfo','GetHosts','SetHosts','GetDomainInfo','GetHosts'],array_column($GLOBALS['enomWire']['forms'],'Command'),'DNS preimage, one write and readback');same(' exact TXT bytes ',$op->fresh()->managementAttempt()->reads[0]['facts']['records'][0]['address'],'TXT bytes retained');
$reset();$op=$ask('srv',['records'=>[['service'=>'sip','protocol'=>'tcp','target'=>'sip.example.com.','priority'=>1,'weight'=>2,'port'=>443]],'preimage_digest'=>ManagementInput::digest([],'srv')]);$run($op);same('succeeded',$op->fresh()->state,'SRV full replacement confirmed');same(['GetDomainInfo','GetDomainSRVHosts','SetDomainSRVHosts','GetDomainInfo','GetDomainSRVHosts'],array_column($GLOBALS['enomWire']['forms'],'Command'),'One SRV write with exact preimage and readback');
$tuple=['algorithm'=>13,'digest'=>str_repeat('AB',32),'digest_type'=>2,'key_tag'=>123];
foreach(['ds_add'=>['GetDNS','AddDnsSec'],'ds_delete'=>['DeleteDnsSec']] as $action=>$commands){$reset();$op=$ask($action,['ds'=>$tuple]);$run($op);same('succeeded',$op->fresh()->state,'DS tuple readback confirmed');same(['GetDomainInfo',...$commands,'GetDomainInfo','GetDnsSec'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Nameservers read before an add, one DS write and verified presence/absence');}
// A list read minutes ago opens the editor again without a read, so what protects the zone is the full read right before a write.
$reset();$s->fault='GetHosts';app(DomainObservation::class)->savedDns($d->fresh(),CallConsumer::CustomerManagement);$list=OwnerRecords::forDomain($d->fresh())['dns']??[];
same([[],1],[$GLOBALS['enomWire']['forms'],count($list)],'A recent complete list opens the editor without a read');
$zone=$s->dns;$other=['name'=>'mail','type'=>'A','address'=>'192.0.2.9','mx_pref'=>10];
foreach(['an unreadable list'=>['GetHosts',$zone],'a record added elsewhere'=>['',[...$zone,$other]],'a record deleted elsewhere'=>['',[]]] as $now=>[$fault,$rows]){
    $reset();$s->fault=$fault;$s->dns=$rows;$op=$ask('dns',['records'=>[...$list,['name'=>'www','type'=>'A','address'=>'192.0.2.8','mx_pref'=>10]],'preimage_digest'=>ManagementInput::digest($list)]);$run($op);
    same(['held',['GetDomainInfo','GetHosts'],$rows],[$op->fresh()->state,array_column($GLOBALS['enomWire']['forms'],'Command'),$s->dns],'A save from the recent list writes nothing over '.$now);$engine->retire($user,$op->id);
}
$s->dns=$zone;$s->fault='GetHosts';$reset();app(DomainObservation::class)->savedDns($d->fresh(),CallConsumer::CustomerManagement,fresh:true);
expect(in_array('GetHosts',array_column($GLOBALS['enomWire']['forms'],'Command'),true)&&!isset(OwnerRecords::forDomain($d->fresh())['dns']),'Partial inventory removes destructive DNS editor');$s->fault='';
$reset();$op=$ask('lock',['locked'=>false]);$GLOBALS['enomWire']['during']=static function($p)use($s):void{if($p['Command']==='SetRegLock'){$s->fault='GetRegLock';}};$run($op);
same('uncertain',$op->fresh()->state,'Partial readback never claims success');Auth::setUser($user);expect($owners->present($d->fresh())->management['lock']['progress']['pending'],'Uncertain peer shows the stored pending control');same(null,(new Refunds($clock))->creditRejected($op->id),'Uncertain management has no credit');
$reset();$s->fault='GetRegLock';$run($op);expect(!in_array('SetRegLock',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Uncertain worker only reads');same('uncertain',$op->fresh()->state,'Bad readback remains uncertain');
$s->fault='';$write('processing',['enabled'=>false,'confirmed'=>true]);$reset();$run($op);same('succeeded',$op->fresh()->state,'Registrar requests off still confirms a sent change by reading');expect(!in_array('SetRegLock',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Reconciliation with requests off never writes');
$write('processing',['enabled'=>true,'confirmed'=>true]);$reset();$email=$ask('auth_code_email',[]);$run($email);same(['succeeded','auth_email_accepted'],[$email->fresh()->state,$email->fresh()->safe_code],'Deployed runtime accepts an email request');same(['GetDomainInfo','GetContacts','SynchAuthInfo','GetDomainInfo'],array_column($GLOBALS['enomWire']['forms'],'Command'),'One email command through the physical deployed transport');
// The DS record above went less than a day ago, so a switch waits until that day is over.
$until=DsState::nameserversWait($d->fresh());expect($until instanceof DateTimeImmutable,'A switch waits for the day after the DS record');$clock->at=$until;
$reset();$op=$ask('nameservers',['nameservers'=>['ns7.example.com','ns8.example.com']]);
$GLOBALS['enomWire']['during']=static function($p):void {if($p['Command']==='ModifyNS'){$GLOBALS['enomWire']['timeout']=true;}};$run($op);same('uncertain',$op->fresh()->state,'Lost write reply stays uncertain');same(1,count(array_filter($GLOBALS['enomWire']['forms'],static fn($p)=>$p['Command']==='ModifyNS')),'One lost-reply write');
same($beforeMoney,$money(),'All management and uncertainty preserve native money');expect(!str_contains(json_encode($op->fresh()),'TEST-SECRET-TOKEN'),'Model serialization redacts secrets');
file_put_contents($receipt.'.management',json_encode(['operation'=>$op->id,'money'=>$money()],JSON_THROW_ON_ERROR));
if($automaticManagementGc){gc_enable();}
$nativeSuccessful=true;echo "Installed TEST management acceptance, cap, inventory and uncertain readback passed.\n";
