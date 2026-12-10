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
use Paymenter\Extensions\Servers\Domains\Services\{EnomTestSendLimit,FoundationSchema};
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
echo "Consumer fixture registrar passed.\n";$nativeSuccessful=true;
