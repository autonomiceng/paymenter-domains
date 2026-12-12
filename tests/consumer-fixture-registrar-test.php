<?php
// A consumer's synthetic registrar and staged send counts load only through the fixture adapter, only in memory. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
require_once __DIR__.'/Support/ConsumerFixtures.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Capabilities,Disposition,DriverResult,Environment,Evidence,ResultReason,SendState};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Services\FoundationSchema;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestSendLimit;
use Paymenter\Extensions\Servers\Domains\Tests\{ConsumerFixtures as Fixtures,FakeRegistrar};
$verifier=new class implements AccountVerifier {
    public function verify(Environment $environment,#[SensitiveParameter] array $credentials): string
    { if($environment!==Environment::Test||$credentials!==['api_key'=>'synthetic-only']){throw new DomainException('Synthetic only.');} return 'synthetic-account'; }
};
$driver=static fn(AccountBinding $b,array $c)=>new FakeRegistrar($b,new Capabilities($b,[]),new DriverResult($b,Disposition::Accepted,SendState::Sent,ResultReason::Acknowledged,new Evidence));
// A database on disk could be a site's: refused before anything is registered.
$disk=tempnam(getenv('TMPDIR')?:sys_get_temp_dir(),'fixture-registrar-');config(['database.connections.disk'=>['driver'=>'sqlite','database'=>$disk,'prefix'=>'']]);
DB::setDefaultConnection('disk');
try{Fixtures::registerRegistrar('namesilo',['api_key'],$verifier,$driver);expect(false,'A database on disk refuses the synthetic registrar');}
catch(DomainException $e){expect(str_contains($e->getMessage(),'in-memory SQLite'),'The refusal names the in-memory requirement');}
try{Fixtures::recordEnomTestSends('fixture-uid',1,new DateTimeImmutable);expect(false,'A database on disk refuses staged sends');}
catch(DomainException $e){expect(str_contains($e->getMessage(),'in-memory SQLite'),'The send refusal names the in-memory requirement');}
finally{DB::setDefaultConnection('sqlite');DB::purge('disk');unlink($disk);}
expect(!app()->bound(RegistrarRegistry::class)||!in_array('namesilo',app(RegistrarRegistry::class)->keys(),true),'Nothing was registered by the refused call');
Fixtures::registerRegistrar('namesilo',['api_key'],$verifier,$driver);
$registry=app(RegistrarRegistry::class);
[$binding,$identity]=$registry->verify('namesilo',7,Environment::Test,['api_key'=>'synthetic-only']);
same(['synthetic-account',true],[$identity,$registry->reader($binding,['api_key'=>'synthetic-only'])->binding()->matches($binding)],'The registered verifier and driver serve the synthetic account');
// The holding read refuses on disk too, so a site cannot read demo holdings through the fixture.
$disk=tempnam(getenv('TMPDIR')?:sys_get_temp_dir(),'fixture-registrar-');config(['database.connections.disk'=>['driver'=>'sqlite','database'=>$disk,'prefix'=>'']]);
DB::setDefaultConnection('disk');
try{Fixtures::demoHolding($binding,'demo.example');expect(false,'A database on disk refuses the synthetic holding read');}
catch(DomainException $e){expect(str_contains($e->getMessage(),'in-memory SQLite'),'The holding read names the in-memory requirement');}
finally{DB::setDefaultConnection('sqlite');DB::purge('disk');unlink($disk);}
// Staged sends go through the real limiter: usage reads them back, and sends two minutes ago leave only the day count.
FoundationSchema::install();
$usage=static fn():array=>array_intersect_key(EnomTestSendLimit::usage('fixture-uid'),['day'=>0,'minute'=>0]);
Fixtures::recordEnomTestSends('fixture-uid',3,new DateTimeImmutable('-2 minutes'));
same(['day'=>3,'minute'=>0],$usage(),'Sends two minutes ago count for the day, not this minute');
same(['day'=>5,'minute'=>2],Fixtures::recordEnomTestSends('fixture-uid',2,new DateTimeImmutable),'Sends now count for both');
config([EnomTestSendLimit::PER_MINUTE=>2]);
try{Fixtures::recordEnomTestSends('fixture-uid',1,new DateTimeImmutable);expect(false,'The real limit refuses a send over it');}
catch(DomainException $e){expect(str_contains($e->getMessage(),EnomTestSendLimit::PER_MINUTE),'The over-limit refusal names the setting to raise');}
same(['day'=>5,'minute'=>2],$usage(),'A refused send is not counted');
$artisan=Illuminate\Support\Facades\Artisan::class;
$artisan::registerCommand(new Paymenter\Extensions\Servers\Domains\Console\TestFacts);
same(1,$artisan::call('domains:test-facts'),'Site facts refuse outside TEST');
config(['domains.enom_identity.environment'=>'test']);
same(0,$artisan::call('domains:test-facts'),'Site facts read before the first server exists');
same(['account'=>null,'accounts'=>[],'configuration'=>null,'catalogue'=>'absent','local_enrollment'=>false,'enom_usage'=>null],
    json_decode(trim($artisan::output()),true,16,JSON_THROW_ON_ERROR),'Empty site facts');
same(1,$artisan::call('domains:test-facts',['server'=>999]),'Unknown named server refuses');
$server=App\Models\Server::withoutEvents(fn()=>App\Models\Server::create(['name'=>'Synthetic','extension'=>'Domains','type'=>'server','enabled'=>true]));
$account=Paymenter\Extensions\Servers\Domains\Models\Account::class;
$account::withVerifiedBindingWrite(fn()=>$account::create(['server_id'=>$server->id,'registrar_key'=>'namesilo','environment'=>'test','stable_identity'=>'synthetic-account']));
same(0,$artisan::call('domains:test-facts',['server'=>$server->id]),'Facts read without provider requests');
$facts=json_decode(trim($artisan::output()),true,16,JSON_THROW_ON_ERROR);
same([false,null,true,false],[$facts['account']['synthetic'],$facts['account']['endpoint'],$facts['account']['domain_reads'],$facts['account']['balance_only']],'Synthetic reader is not a certified TEST endpoint');
expect($facts['account']['synthetic_hint'] && !str_contains(json_encode($facts),'synthetic-account'),'Operator hint does not disclose saved identity');
$local=App\Models\Server::withoutEvents(fn()=>App\Models\Server::create(['name'=>'Local fixture','extension'=>'Domains','type'=>'server','enabled'=>true]));
$enrollment=Fixtures::seedAccount($local->id,'local_enrollment',['identity'=>'local-account-enrollment:'.str_repeat('a',64),'api_key'=>'fixture-key']);
expect(strlen($enrollment['credential_revision'])===32,'Local account scenario supplies the opaque facts revision');
same(0,$artisan::call('domains:test-facts',['server'=>$server->id]),'Account inventory reads retained enrollment');
$facts=json_decode(trim($artisan::output()),true,16,JSON_THROW_ON_ERROR);
expect($facts['local_enrollment'] && count($facts['accounts'])===2,'Local enrollment is retained in site facts');
// Register-only saved-work path reconstructs declared production reader composition, never its transports.
app()->offsetUnset(RegistrarRegistry::class);
app()->offsetUnset(Paymenter\Extensions\Servers\Domains\Services\AccountBindings::class);
config(['domains.namesilo_account.environment'=>'test']);
same(0,$artisan::call('domains:test-facts',['server'=>$local->id]),'Saved-work reads the declared composition');
$facts=json_decode(trim($artisan::output()),true,16,JSON_THROW_ON_ERROR);
same(['https://ote.namesilo.com','matched','namesilo_test_facts_missing'],[$facts['account']['endpoint'],$facts['configuration'],$facts['account']['configuration']],'Missing facts refuse independently from matching local credentials');
app(RegistrarRegistry::class)->registerBoundReader(Fixtures::binding($local->id),$driver);
same(0,$artisan::call('domains:test-facts',['server'=>$local->id]),'Saved-work reads overridden composition');
$facts=json_decode(trim($artisan::output()),true,16,JSON_THROW_ON_ERROR);
same(null,$facts['account']['endpoint'],'Bound reader override cannot claim the declared endpoint');
DB::table('extensions')->where('id',$server->id)->update(['enabled'=>false]);
same(0,$artisan::call('domains:test-facts',['server'=>$local->id]),'Enabled anchor can observe a disabled retained account');
$facts=json_decode(trim($artisan::output()),true,16,JSON_THROW_ON_ERROR);
same('server_disabled',$facts['accounts'][0]['configuration'],'Disabled retained account is not lost from the inventory');
DB::table('extensions')->where('id',$local->id)->update(['enabled'=>false]);
same(0,$artisan::call('domains:test-facts'),'Site facts read without any enabled server');
$facts=json_decode(trim($artisan::output()),true,16,JSON_THROW_ON_ERROR);
same(['server_disabled','server_disabled'],array_column($facts['accounts'],'configuration'),'Disabled accounts remain in site facts');
same(1,$artisan::call('domains:test-facts',['server'=>$local->id]),'Disabled named server refuses');
// The override for NameSilo must not hide another account's declared TEST reader.
$enom = App\Models\Server::withoutEvents(fn()=>App\Models\Server::create(['name'=>'Enom test','extension'=>'Domains','type'=>'server','enabled'=>true]));
Fixtures::seedAccount($enom->id, 'test_enom', ['identity'=>'test-reader']);
$origin = static function () use ($artisan, $enom): ?string {
    same(0, $artisan::call('domains:test-facts', ['server'=>$enom->id]), 'Read the Enom binding');
    return json_decode(trim($artisan::output()), true, 16, JSON_THROW_ON_ERROR)['account']['endpoint'];
};
same('https://resellertest.enom.com/interface.asp', $origin(), 'Another binding override leaves Enom TEST visible');
$never = static fn()=>throw new LogicException('Reading facts cannot open a provider transport');
foreach ([Environment::Live, null] as $declared) {
    $untrusted = new RegistrarRegistry;
    $untrusted->register('enom', ['token'], $verifier, $never, $never, readerEnvironment:$declared);
    app()->instance(RegistrarRegistry::class, $untrusted);
    same(null, $origin(), 'A live or undeclared reader pair supplies no TEST origin');
}
DB::table('extensions')->where('id', $enom->id)->delete();
same(0, $artisan::call('domains:test-facts'), 'Orphaned account remains visible');
$orphan = collect(json_decode($artisan::output(), true, 16, JSON_THROW_ON_ERROR)['accounts'])->sole('server_id', $enom->id);
same('server_unavailable', $orphan['configuration'], 'A missing server cannot match');
echo "Consumer fixture registrar passed.\n";$nativeSuccessful=true;
