<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
// A send-limit refusal proves a write unsent only while its scope is armed and not consumed.
// Management runs here through the production exchange; renewal is in enom-test-renewal-guards-test.php.
declare(strict_types=1);
$useFundedRegistration = true;
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/enom-wire.php';
require __DIR__.'/Support/WireLimit.php';
set_exception_handler(static function (Throwable $error): never {fwrite(STDERR,$error::class.': '.$error->getMessage()."\n".$error->getTraceAsString()."\n");exit(1);});
\Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire();
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{EnomTestManagement, WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestSendLimit;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCallLimit;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
app()->instance(Clock::class,$clock);
// The holding is made under the default policy; the TEST policy applies only to the runs.
[$d,$original]=$holding(fundedRegistrationFixtureName());$binding=$original->capabilities()->binding;
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.management'=>true,
    'domains.enom_test_sends_per_day'=>1000,'domains.enom_test_sends_per_minute'=>100000]);
$setting=$product->server->settings()->firstOrNew(['key'=>EnomTestManagement::KEY]);$setting->encrypted=true;$setting->type='string';
$setting->value=json_encode(['fingerprint'=>$binding->fingerprint,'feature'=>'management','version'=>1]);$setting->save();
app()->instance(Runtime::class,new Runtime);app()->instance(ReadLimiter::class,new WireLimit(1000));
$factory=RuntimeFactory::make($binding,$bindings,$clock,new WriteFeatures(management:true),new WriteAcceptance($binding,catalogue: $GLOBALS['caps']??null),new RenewalAcceptance($binding),
    new TransferPrecheck(new Rdap(static fn()=>null)),static fn()=>['uid'=>'account-enom','token'=>'synthetic-offline-token'],managementAccepted:true,testManagement:true);
['management'=>$engine,'management_protocol'=>$driver]=$factory();
$reset=static function()use($exchange):void {
    Cache::flush();
    resetWire(['reply'=>static function(array $form)use($exchange):string {
        $command=$form['Command'];unset($form['Command'],$form['UID'],$form['PW'],$form['ResponseType']);
        return $exchange('https://resellertest.enom.com/interface.asp',$command,$form,25000);
    }]);
};
$commands=static fn():array=>array_column($GLOBALS['enomWire']['forms'],'Command');
$sends=static fn():int=>EnomTestSendLimit::usage('account-enom')['day'];
$recent=static fn():int=>EnomTestSendLimit::usage('account-enom')['day'];
$ask=static fn(string $action,array $payload)=>$engine->request($user,$d->id,$action,$payload,bin2hex(random_bytes(32)),$driver);

// (a) The limit refuses the write itself: armed and not consumed, so the write is proven unsent.
$reset();$op=$ask('nameservers',['nameservers'=>['ns3.example.com','ns4.example.com']]);
config(['domains.enom_test_sends_per_day'=>$recent()+1]);$before=$sends();$op=$engine->run($op->id,$driver)->fresh();
same(['GetDomainInfo'],$commands(),'The refused write never reaches cURL');same($before+1,$sends(),'Only the preparation read is counted');
same(['rejected','enom_test_management_call_cap',true,true],[$op->state,$op->safe_code,$op->completed_at!==null,is_string($op->policy['send_refusal']??null)],'A limit refusal before the write ends the change and keeps its cause');
same([true,'definitely_unsent',true],[$op->managementAttempt()->sealed(),$op->managementAttempt()->sendState()?->value,$op->managementAttempt()->testUnsent],'The sealed write keeps durable unsent proof');
expect(ManagementEvidence::idle($op),'A proven unsent write does not block the owner');
config(['domains.enom_test_sends_per_day'=>1000]);
$reset();$retry=$ask('nameservers',['nameservers'=>['ns3.example.com','ns4.example.com']]);
same([true,'succeeded',['rejected','enom_test_management_call_cap']],[$retry->id!==$op->id,$engine->run($retry->id,$driver)->state,[$op->fresh()->state,$op->fresh()->safe_code]],'The owner saves the same change again, and the ended one stays as it ended');same(1,count(array_keys($commands(),'ModifyNS')),'The retry sends the write once');
same(['ns3.example.com','ns4.example.com'],$state->ns,'The provider holds the requested nameservers');

// (b) The write was sent, then the same run's next send is refused: consumed is sticky, so never unsent.
$reset();$op=$ask('lock',['locked'=>false]);
config(['domains.enom_test_sends_per_day'=>$recent()+2]);$op=$engine->run($op->id,$driver)->fresh();
same(['GetDomainInfo','SetRegLock'],$commands(),'The write is sent and the following read is refused');
same(['uncertain',true,'possibly_sent'],[$op->state,$op->managementAttempt()->sealed(),$op->managementAttempt()->sendState()?->value],'A refusal after a sent write stays uncertain');
expect(!$op->managementAttempt()->testUnsent&&!ManagementEvidence::idle($op),'A sent write never gets unsent proof');
$engine->run($op->id,$driver);same(['GetDomainInfo','SetRegLock'],$commands(),'An uncertain write is never resent');
config(['domains.enom_test_sends_per_day'=>1000]);$reset();
same('succeeded',$engine->reconcile($op->id,$driver)->state,'Reads alone confirm the sent write');expect(!in_array('SetRegLock',$commands(),true),'Confirmation never resends');

// (b) A typed refusal raised after the write was handed to cURL is also never unsent.
$reset();$op=$ask('lock',['locked'=>true]);
$GLOBALS['enomWire']['during']=static function(array $form):void {if($form['Command']==='SetRegLock'){throw new EnomTestCallLimit;}};
$op=$engine->run($op->id,$driver)->fresh();
same(['uncertain','possibly_sent'],[$op->state,$op->managementAttempt()->sendState()?->value],'A refusal after cURL received the write stays uncertain');
expect(!$op->managementAttempt()->testUnsent,'The consumed scope gives no unsent marker');same(1,count(array_keys($commands(),'SetRegLock')),'One write, no resend');
// (c) Our own database fails at the last check before an Email code request: nothing was sent, so the owner can ask again.
$reset();$state->locked=true;same('succeeded',$engine->reconcile($op->id,$driver)->state,'Reads settle the open change first');$broken=false;
DB::connection()->beforeExecuting(static function(string $sql)use(&$broken):void {if($broken){$broken=false;throw new QueryException('sqlite',$sql,[],new PDOException('Synthetic lock timeout'));}});
$failBefore=static function(string $write)use(&$broken):void {config(['domains.provider_send_guard'=>static function($registrar,$environment,$command)use($write,&$broken):void {if($command===$write){$broken=true;}}]);};
$logged=[];app('events')->listen(Illuminate\Log\Events\MessageLogged::class,static function($event)use(&$logged):void {$logged[]=[$event->context['operation_id']??null,$event->context['exception_class']??null];});
$reset();$failBefore('SynchAuthInfo');$op=$ask('auth_code_email',[]);$op=$engine->run($op->id,$driver)->fresh();
same([['GetDomainInfo'],false,'rejected',true],[$commands(),$broken,$op->state,$op->managementAttempt()->testUnsent],'A database error before the email request ends it as proven unsent');
expect(ManagementEvidence::idle($op)&&in_array([$op->id,QueryException::class],$logged,true),'It does not block the owner, and the cause is logged');
// No wait: an email that never left does not start the ten minutes between emails.
config(['domains.provider_send_guard'=>null]);$reset();
$GLOBALS['enomWire']['during']=static function(array $form):void {if($form['Command']==='SynchAuthInfo'){throw new QueryException('sqlite','select 1',[],new PDOException('Synthetic lock timeout'));}};
$again=$ask('auth_code_email',[]);$engine->run($again->id,$driver);$engine->run($again->id,$driver);$again->refresh();
same([1,'uncertain','possibly_sent'],[count(array_keys($commands(),'SynchAuthInfo')),$again->state,$again->managementAttempt()->sendState()?->value],'The next request is sent once, and the same error after the send never repeats it');
app()->offsetUnset(Runtime::class);
echo "Send-limit refusals: management write unsent only before cURL; after a sent write, uncertain and never resent.\n";
$nativeSuccessful=true;
