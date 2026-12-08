<?php
// Native package fixture; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/notification-fixture.php';
require_once __DIR__.'/fixture-origin.php';
// Deliberately no tests/bootstrap.php: its source-tree autoloader would mask missing ZIP files.
require_once __DIR__.'/default-rule.php';
require_once __DIR__.'/accounts.php';
require_once __DIR__.'/catalogue-columns.php';
function expect(bool $ok,string $message): void {if(!$ok){throw new RuntimeException($message);}}
function same(mixed $expected,mixed $actual,string $message): void {expect($expected===$actual,$message);}
$nativeSuccessful=false;
register_shutdown_function(static function()use(&$nativeSuccessful):void {if(!$nativeSuccessful){exit(1);}});
$fixture=(string)getenv('PAYMENTER_TEST_FIXTURE');
expect($fixture!==''&&realpath($fixture)===$fixture&&is_file($fixture.'/.domains-fixture.json')&&!file_exists($fixture.'/.env'),'Disposable pristine fixture required');
$marker=json_decode(file_get_contents($fixture.'/.domains-fixture.json'),true,8,JSON_THROW_ON_ERROR);
same('252cafa9d7fb10e5bf9b7185ad0718ed9a16c4d2',$marker['commit']??null,'Pinned Paymenter source');
same('89c94866efab3e702f619098d8fc172d8279a577bba5077fd31e3921d880e6a4',hash_file('sha256',$fixture.'/composer.lock'),'Pinned native dependency lock');
foreach(['APP_ENV'=>'testing','APP_KEY'=>'base64:'.base64_encode(str_repeat('t',32)),
    'APP_URL'=>'http://domains-tests.invalid','DB_CONNECTION'=>'sqlite','DB_DATABASE'=>getenv('PACKAGE_DATABASE'),
    'CACHE_STORE'=>'array','QUEUE_CONNECTION'=>'sync','SESSION_DRIVER'=>'array','MAIL_MAILER'=>'array','TELEMETRY_ENABLED'=>'false'] as $key=>$value){
    putenv($key.'='.$value);$_ENV[$key]=$_SERVER[$key]=$value;
}
$loader=require $fixture.'/vendor/autoload.php';
$loader->addPsr4('App\\',$fixture.'/app/',true);
// Replace Composer's worker path: a missing installed class must stay missing.
$loader->setPsr4('Paymenter\\Extensions\\',$fixture.'/extensions/');
// Schema checks need table names, not a scan of every SQLite page for table sizes.
Illuminate\Database\Connection::resolverFor('sqlite', static fn ($pdo, $database, $prefix, $config) =>
    new class($pdo, $database, $prefix, $config) extends Illuminate\Database\SQLiteConnection {
        protected function getDefaultSchemaGrammar()
        {
            return new class($this) extends Illuminate\Database\Schema\Grammars\SQLiteGrammar {
                public function compileDbstatExists() { return 'select 0 as enabled'; }
            };
        }
    });
$app=require $fixture.'/bootstrap/app.php';
// Retained fixture databases keep real cross-process commits. WAL avoids rewriting the
// rollback journal for every migration. These process-restart tests do not simulate power loss.
$app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
    static fn()=>config(['database.connections.sqlite.journal_mode'=>'WAL','database.connections.sqlite.synchronous'=>'NORMAL']));
$packagePhase=(string)getenv('PACKAGE_PHASE');
$renewalGroup=str_starts_with($packagePhase,'enom-test-renewal-group-');
$registrationGroup=str_starts_with($packagePhase,'enom-test-registration-group-');
$transferGroup=str_starts_with($packagePhase,'enom-test-transfer-group-');
if($renewalGroup||$registrationGroup||$transferGroup||in_array($packagePhase,[
    'enom-test-transfer','enom-test-transfer-restart','enom-test-management',
    'enom-test-management-restart','enom-test-registration','enom-test-renewal','enom-test-renewal-restart',
    'enom-test-renewal-race-issue','enom-test-renewal-race-admit','enom-test-renewal-race-verify'],true)){
    $registration=$renewalGroup||$registrationGroup||$transferGroup||in_array($packagePhase,[
        'enom-test-transfer','enom-test-management','enom-test-registration','enom-test-renewal'],true);
    $transfer=$transferGroup||in_array($packagePhase,['enom-test-transfer','enom-test-transfer-restart'],true);
    $app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
        static fn()=>config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,
            'domains.enom_writes.registration'=>$registration,'domains.enom_writes.transfer'=>$transfer,
            'domains.enom_writes.management'=>$packagePhase==='enom-test-management-restart',
            'domains.enom_writes.renewal'=>str_starts_with($packagePhase,'enom-test-renewal-')]));
}
if($transferGroup){
    $app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class,static function()use($app):void {
        require_once __DIR__.'/enom-transfer-readers.php';
        [$clock,,$rdap]=enomTransferReaders();
        $app->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
        $app->instance(Paymenter\Extensions\Servers\Domains\Services\Rdap::class,$rdap);
        $app->instance(Paymenter\Extensions\Servers\Domains\Services\TransferPrecheck::class,new Paymenter\Extensions\Servers\Domains\Services\TransferPrecheck($rdap));
    });
}
if(in_array($packagePhase,['catalogue','catalogue-retained'],true)){
    $app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
        static fn()=>config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true]));
}
if(getenv('PACKAGE_PHASE')==='enom-live'){
    $app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class,static fn()=>config(['domains.enom_identity.environment'=>'live','app.url'=>'https://billing.example.com']));
}
// Ordinary fixture cache flushes release synthetic worker slots, not the send allowance.
$app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
    static fn()=>config(['cache.limiter'=>'domains-test','cache.stores.domains-test'=>str_starts_with($packagePhase,'enom-test-cap-')?config('cache.stores.database'):[...config('cache.stores.database'),'table'=>'fixture_limiter_cache']]));
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['hashing.bcrypt.rounds'=>4,'audit.enabled'=>false,'settings.mail_disabled'=>true,
    'settings.default_currency'=>'USD','settings.tax_enabled'=>false,'settings.theme'=>'default']);
same('sqlite',config('database.default'),'No database sockets');
same(getenv('PACKAGE_DATABASE'),config('database.connections.sqlite.database'),'Scratch database only');
same('wal',Illuminate\Support\Facades\DB::scalar('PRAGMA journal_mode'),'Retained fixture uses a real WAL database');
same(1,(int)Illuminate\Support\Facades\DB::scalar('PRAGMA synchronous'),'Retained fixture synchronizes checkpoints');
Illuminate\Support\Facades\Http::preventStrayRequests();
// The first boot of a scratch database migrates it. Later phases reuse its committed history,
// so the command runs again only when a migration is pending and would otherwise be a no-op.
$migrator=app('migrator');
if(!$migrator->repositoryExists()||array_diff(array_keys($migrator->getMigrationFiles([...$migrator->paths(),database_path('migrations')])),$migrator->getRepository()->getRan())!==[]){
    Illuminate\Support\Facades\Artisan::call('migrate',['--force'=>true]);
}
unset($migrator);
// Keep non-cap phases isolated across process restarts, as with the former array store.
if(!str_starts_with($packagePhase,'enom-test-cap-')){
    Illuminate\Support\Facades\DB::statement('CREATE TEMP TABLE fixture_limiter_cache (key VARCHAR(255) PRIMARY KEY, value TEXT NOT NULL, expiration INTEGER NOT NULL)');
}
