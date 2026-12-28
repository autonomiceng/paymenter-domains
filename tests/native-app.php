<?php
// Adapted from Enom tests/enom-native-app.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
if (class_exists(FixtureSetup::class, false)) { $nativeSetup = new FixtureSetup; }
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/Support/business-choices.php';
require_once __DIR__.'/Support/notification-fixture.php';
require_once __DIR__.'/Support/fixture-origin.php';
require_once __DIR__.'/Support/accounts.php';
require_once __DIR__.'/Support/paymenter-pin.php';
// Laravel may render an uncaught exception with status zero; require explicit suite completion.
$nativeSuccessful = false;
register_shutdown_function(static function () use (&$nativeSuccessful): void { if (!$nativeSuccessful) { exit(1); } });

$fixture = (string) getenv('PAYMENTER_TEST_FIXTURE');
expect($fixture !== '' && realpath($fixture) === $fixture && !file_exists($fixture.'/.env')
    && !file_exists($fixture.'/bootstrap/cache/config.php'), 'Runner-created clean fixture required');
$marker = json_decode(file_get_contents($fixture.'/.domains-fixture.json'), true, 8, JSON_THROW_ON_ERROR);
same(paymenterPin()['PAYMENTER_COMMIT'], $marker['commit'] ?? null, 'Pinned Paymenter source');
same(paymenterPin()['PAYMENTER_LOCK_SHA256'],
    hash_file('sha256', $fixture.'/composer.lock'), 'Pinned native dependency lock');
foreach (['APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('t', 32)),
    'APP_URL' => 'http://domains-tests.invalid', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
    'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array',
    'MAIL_MAILER' => 'array', 'TELEMETRY_ENABLED' => 'false'] as $key => $value) {
    putenv($key.'='.$value); $_ENV[$key] = $_SERVER[$key] = $value;
}
$loader = require $fixture.'/vendor/autoload.php';
require_once __DIR__.'/Support/fixture-clock.php';
require_once __DIR__.'/Support/fixture-random.php';
nativeFixtureClock();
// A shared optimized vendor class map wins over PSR-4. Rebind only verified App classes
// in memory so native closures and models originate in this fixture, without mutating vendor.
$fixtureClasses = [];
foreach ($loader->getClassMap() as $class => $unused) {
    if (str_starts_with($class, 'App\\')) {
        $path = $fixture.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($path)) { $fixtureClasses[$class] = $path; }
    }
}
$loader->addClassMap($fixtureClasses);
$loader->addPsr4('App\\', $fixture.'/app/', true);
$loader->addPsr4('Paymenter\\Extensions\\Servers\\Domains\\', dirname(__DIR__).'/Domains/', true);
// Table listings on SQLite with dbstat sum every page for a size no code reads. Fresh installation lists
// tables twice per migration, about two seconds per test; list them without sizes.
Illuminate\Database\Connection::resolverFor('sqlite', static fn ($pdo, $database, $prefix, $config) =>
    new class($pdo, $database, $prefix, $config) extends Illuminate\Database\SQLiteConnection {
        private array $kept = [];
        private ?PDO $keptFor = null;
        private ?PDOStatement $schema = null;
        private ?int $keptSchema = null;
        // Preparing a repeated read costs more than running it on these small databases. A kept statement would still
        // name the old columns after a schema change, so a new schema version drops them all.
        public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
        {
            return $this->run($query, $bindings, function ($query, $bindings) use ($useReadPdo, $fetchUsing) {
                if ($this->pretending()) { return []; }
                $pdo = $this->getPdoForSelect($useReadPdo);
                if ($this->keptFor !== $pdo) { $this->keptFor = $pdo; $this->schema = $pdo->prepare('PRAGMA schema_version'); $this->keptSchema = null; }
                $this->schema->execute();
                $version = (int) $this->schema->fetchAll(PDO::FETCH_COLUMN)[0];
                if ($this->keptSchema !== $version) { $this->kept = []; $this->keptSchema = $version; }
                $statement = $this->prepared($this->kept[$query] ??= $pdo->prepare($query));
                $this->bindValues($statement, $this->prepareBindings($bindings));
                $statement->execute();
                return $statement->fetchAll(...$fetchUsing);
            });
        }
        protected function getDefaultSchemaGrammar()
        {
            return new class($this) extends Illuminate\Database\Schema\Grammars\SQLiteGrammar {
                public function compileDbstatExists() { return 'select 0 as enabled'; }
            };
        }
    });
$app = require $fixture.'/bootstrap/app.php';
require_once __DIR__.'/Support/after-response-jobs.php';
nativeRunAfterResponseJobsOnce($app);
// Ordinary fixture cache flushes release synthetic worker slots, not the send allowance.
$app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
    // Paymenter ships without this development package's error recorders, which keep every query of the process.
    static fn()=>config(['ignition.recorders'=>[],'cache.limiter'=>'domains-test','cache.stores.domains-test'=>[...config('cache.stores.database'),'table'=>'fixture_limiter_cache']]));
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
// Our code may not read a column its query left out: the null would pass for an answer. The host's own code is not ours to hold to that.
Illuminate\Database\Eloquent\Model::preventAccessingMissingAttributes();
Illuminate\Database\Eloquent\Model::handleMissingAttributeViolationUsing(static function (Illuminate\Database\Eloquent\Model $model, string $key): void {
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20) as $frame) {
        $file = $frame['file'] ?? ''; if ($file === '' || $file === __FILE__ || str_contains($file, '/vendor/')) { continue; }
        if (str_starts_with($file, dirname(__DIR__).'/Domains/')) { throw new Illuminate\Database\Eloquent\MissingAttributeException($model, $key); }
        return;
    }
});
config(['hashing.bcrypt.rounds' => 4, 'audit.enabled' => false, 'settings.mail_disabled' => true,
    'settings.default_currency' => 'USD', 'settings.tax_enabled' => false, 'settings.theme' => 'default']);
same('sqlite', config('database.default'), 'Native database isolation');
same(':memory:', config('database.connections.sqlite.database'), 'Native database is memory only');
Illuminate\Support\Facades\Http::preventStrayRequests();
// Order and payment tests keep native invoice events, attachment storage and notifications.
if (!($renderInvoicePdf ?? false)) {
    require_once __DIR__.'/Support/synthetic-invoice-attachment.php';
}
$snapshot = (string)getenv('PAYMENTER_TEST_DATABASE');
if ($snapshot !== '') {
    $sql = file_get_contents($snapshot);
    same((string)getenv('PAYMENTER_TEST_DATABASE_SHA256'), hash('sha256', $sql), 'Migrated fixture snapshot retains admitted bytes');
    Illuminate\Support\Facades\DB::connection()->getPdo()->exec($sql);
    NativeFixtureRandom::resumeSnapshot($sql);
    // Migration boot normally initializes the grammar before tests build schema inspectors.
    Illuminate\Support\Facades\DB::connection()->useDefaultSchemaGrammar();
    // foreignIdFor() boots models during migration, while fixture auditing is disabled.
    // Restore that same observer setup before a case changes its audit configuration.
    expect(preg_match('/^-- booted-models: (.+)$/m', $sql, $models) === 1, 'Snapshot records migration model boot order');
    foreach (json_decode($models[1], true, 512, JSON_THROW_ON_ERROR) as $model) {
        expect(is_subclass_of($model, Illuminate\Database\Eloquent\Model::class), 'Snapshot model is an Eloquent model');
        new $model;
    }
    if (class_exists(FixtureSetup::class, false)) { FixtureSetup::$replays++; }
} else {
    Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
    if (class_exists(FixtureSetup::class, false)) { FixtureSetup::$migrations++; }
}
$pdo=Illuminate\Support\Facades\DB::connection()->getPdo();
$pdo->exec('CREATE TABLE IF NOT EXISTS fixture_limiter_cache (key VARCHAR(255) PRIMARY KEY, value TEXT NOT NULL, expiration INTEGER NOT NULL)');
$GLOBALS['nativeFixtureDatabase']=['pdo'=>$pdo,'changes'=>(int)$pdo->query('SELECT total_changes()')->fetchColumn(),
    'schema'=>(int)$pdo->query('PRAGMA schema_version')->fetchColumn()];
// A file that compares exact case effects across processes and binds no FakeClock keeps the boot instant throughout.
if (!($nativeFixedClock ?? false)) { nativeFixtureClockFollow(); }
unset($nativeSetup);
