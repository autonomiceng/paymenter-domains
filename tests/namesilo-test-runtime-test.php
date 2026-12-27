<?php
// Native fixture exercises real enrollment, staff review and installed composition, which a unit cannot prove.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/Support/namesilo-test-activation.php';
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{Environment,RequestBudget,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, CallReservations};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CallRefused;
function curl_init(): object {return new \stdClass;}
function curl_setopt_array($h,array $options): bool {$GLOBALS['testRuntimeOptions']=array_replace($GLOBALS['testRuntimeOptions']??[],$options);return true;}
function curl_getinfo($h,int $option): int {return 200;}
function curl_close($h): void {}
function curl_exec($h): bool {
    $o=$GLOBALS['testRuntimeOptions'];$url=parse_url($o[CURLOPT_URL]);
    same('ote.namesilo.com',$url['host'],'Installed TEST transport never selects Live');
    $command = basename($url['path']);
    $data = match ($command) {
        'getAccountBalance' => ['balance'=>'123.45'],
        'listDomains' => ['domains'=>null,'pager'=>['page'=>1,'pageSize'=>100,'total'=>0]],
    };
    same('/apibatch/'.$command,$url['path'],'Runtime reads use their declared batch route');
    same(0,\Illuminate\Support\Facades\DB::transactionLevel(),'Physical TEST reads stay outside locks');
    $GLOBALS['testRuntimeCalls']=($GLOBALS['testRuntimeCalls']??0)+1;
    $body=json_encode(['request'=>['operation'=>$command],'reply'=>['code'=>300,'detail'=>'success']+$data]);
    return ($o[CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
}
$binding=AccountBindings::binding($account->fresh());$ports=app(RuntimePorts::class);
expect($ports->accepted($account->fresh()),'Installed composition includes genuine acquisition, renewal and management engines');
same(['register'=>true,'transfer'=>true],(new \ReflectionMethod($ports,'composition'))->invoke($ports,$account->fresh())['acquisition']->gates(),'TEST acquisition gates are installed');
// One management class carries DNS records beside DS, and refresh reads the records it edits.
same(\Paymenter\Extensions\Servers\Domains\Data\Support::Supported,$ports->management($binding)->capabilities()->get('dns')->support,'TEST runtime offers DNS record changes');
same(['dns'=>'supported','ds'=>'supported'],array_intersect_key($ports->observationReader($binding)->observationCapabilities()['families'],['dns'=>1,'ds'=>1]),'TEST runtime refresh reads DNS and DS records');
same(null,$GLOBALS['testRuntimeCalls']??null,'Local activation and composition never send');
$bindings=app(AccountBindings::class);$clock=app(Clock::class);
expect($bindings->adoptionReader($binding,$clock) instanceof \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\NameSiloAdoptionReader,'NameSilo import reader is registered');
$reader=$bindings->reader($binding->serverId);
$context=static fn()=>new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(5),$clock);
same('123.45',$reader->balance($context())->evidence()->balance?->amount,'Installed TEST reader returns exact normalized funds');same(1,$GLOBALS['testRuntimeCalls'],'Built-in read factory reaches the admitted TEST wire');
// The demo setup command connects a fresh server the same reviewed way, with one read of the key.
config(['domains.enom_identity.environment'=>'test']);
$fresh=\App\Models\Server::create(['name'=>'Synthetic console account','type'=>'server','extension'=>'Domains','enabled'=>true]);
$console=(require __DIR__.'/Support/demo-console.php')();
$enroll=static function(string $key) use ($fresh,$staff,$console): array {
    $command=$console->find('domains:test-enroll');
    $input=new \Symfony\Component\Console\Input\ArrayInput(['server'=>(string)$fresh->id,'--staff'=>$staff->email]);
    $stream=fopen('php://memory','r+');fwrite($stream,json_encode(['api_key'=>$key]));rewind($stream);$input->setStream($stream);
    $output=new \Symfony\Component\Console\Output\BufferedOutput;$before=$GLOBALS['enrollmentCalls'];$exit=$command->run($input,$output);
    $text=$output->fetch();expect(!str_contains($text,$key),'The setup command never prints the key');
    return [$exit,$GLOBALS['enrollmentCalls']-$before,$text];
};
[$exit,$reads,$text]=$enroll('wrong-key');same([1,1],[$exit,$reads],'A refused key costs one read');
expect(str_contains($text,'Registrar refused the key')&&!\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$fresh->id)->exists(),'A refused key is named and saves nothing');
same([0,1],array_slice($enroll('synthetic-console-key'),0,2),'A fresh server connects with one read');
$connected=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$fresh->id)->sole();
same([true,true,false],[\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LocalAccountEnrollment::enrolled($connected),$bindings->configurationAvailable($fresh->id),$connected->processing_enabled],'The account is connected directly with Registrar requests off');
same([0,0],array_slice($enroll('synthetic-console-key'),0,2),'The same key again sends nothing');
same([1,0],array_slice($enroll('synthetic-other-key'),0,2),'A different key refuses before any read');
config(['domains.enom_identity.environment'=>null]);
$ledger=new CallReservations(new TestReservationPolicy,Environment::Test);
same(1,$ledger->usage($binding)['used'],'TEST reads reserve their separate daily budget');
same([],app(\Paymenter\Extensions\Servers\Domains\Holding\Adoption\ImportInventory::class)->scan($binding->serverId),'Installed import reader accepts a complete empty list');
same(2,$ledger->usage($binding)['used'],'Account list reserves one batch read');
$refuses=static function(callable $work,string $type=\Throwable::class):void {try{$work();}catch(\Throwable $e){if($e instanceof $type){return;}throw $e;}throw new \RuntimeException('Expected refusal.');};
$refuses(fn()=>(new CallReservations(new TestReservationPolicy))->usage($binding));
config(['domains.namesilo_account.environment'=>null]);
expect(!$ports->accepted($account->fresh()),'Deployment withdrawal closes existing TEST composition');
$before=$GLOBALS['testRuntimeCalls'];$reader->balance($context());same($before,$GLOBALS['testRuntimeCalls'],'Existing readers cannot bypass withdrawal');
config(['domains.namesilo_account.environment'=>'test']);
// Changes have no switch of their own: their writer asks nothing beyond Registrar requests, and reads go on while it is off.
$exchange=(new \ReflectionProperty(\Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::class,'exchange'))->getValue($ports->management($binding))->getValue();
$guard=(new \ReflectionProperty(\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\AdmittedTransport::class,'credentials'))->getValue((new \ReflectionFunction($exchange))->getClosureThis())->getValue();
expect(is_array($guard(true)),'With Registrar requests on the Test writer for changes asks nothing else');
$writes->run($review('processing'),['enabled'=>false,'confirmed'=>true]);
expect(!$account->fresh()->processing_enabled,'Reviewed Orders Off remains available');
$refuses(fn()=>$guard(true),\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible::class);expect(is_array($guard(false)),'Registrar requests off refuses a Test change and keeps reads');
config(['cache.default'=>'array']);
$refuses(fn()=>$writes->run($review('processing'),['enabled'=>true,'confirmed'=>true]));
expect(!$account->fresh()->processing_enabled,'Orders cannot bypass the shared-worker prerequisite');
config(['cache.default'=>'database']);
expect($ports->accepted($account->fresh()),'Processing pause preserves the read and reconciliation runtime');
$refuses(fn()=>(new AdmittedTransport($binding,static fn()=>['api_key'=>'synthetic-ote-key']))->exchange()('https://www.namesilo.com/apibatch','getAccountBalance',[],1000),CallRefused::class);
same($before,$GLOBALS['testRuntimeCalls'],'A TEST handle cannot select a Live origin');
$writes->run($review('configure'),['registrar'=>'namesilo','environment'=>Environment::Test->value,'credentials'=>['api_key'=>'synthetic-rotated-key']]);
$reader->balance($context());same($before,$GLOBALS['testRuntimeCalls'],'Previously constructed readers refuse a credential rotation');
same('OK',\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::runtime($account->fresh())['value'],'Fresh authenticated key can compose a new TEST runtime');
config(['domains.namesilo_account.environment'=>'live']);
expect(!$ports->accepted($account->fresh()),'Changing deployment to Live cannot reuse TEST authority');
same($before,$GLOBALS['testRuntimeCalls'],'All refusal checks are socket free');
$nativeSuccessful=true;
