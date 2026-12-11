<?php
// A schema step that stops after its committed DDL, then a restart, on a disposable MariaDB; no registrar calls.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/mariadb-bootstrap.php';
use Illuminate\Support\Facades\{Artisan,DB,Schema};
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Installation\{Registry,Verification};

same(getenv('DB_SOCKET'), DB::connection()->getConfig('unix_socket'), 'Resolved socket belongs to this disposable fixture');
$database = DB::connection()->getDatabaseName();
same(getenv('DB_DATABASE'), $database, 'Resolved database belongs to this disposable fixture');
$phase = (string) getenv('SCHEMA_STEP_PHASE');
$prefix = (string) getenv('SCHEMA_PREFIX');
$step = '2026_12_31_000001_add_domains_probe_note';
if ($phase === 'install') {
    Artisan::call('migrate', ['--force' => true]);
    // Upstream's invoice-number migration uses unprefixed SQL: build native tables, then give them the fixture prefix.
    if ($prefix !== '') { foreach (Schema::getTableListing($database, false) as $name) { Schema::rename($name, $prefix.$name); } }
}
config(['database.connections.mysql.prefix' => $prefix]);
DB::purge('mysql'); Schema::clearResolvedInstance('db.schema');
$entry = new Domains([]);
same(realpath(getenv('DOMAINS_SCHEMA_PACKAGE') ?: dirname(__DIR__, 2).'/Domains').'/Domains.php', (new ReflectionClass($entry))->getFileName(), 'This phase loads its own package');
$steps = static fn (): array => array_values(array_filter(DB::table('migrations')->orderBy('id')->pluck('migration')->all(), static fn ($name) => str_contains($name, 'domains')));
$proof = ['complete' => true, 'prefix' => DB::connection()->getTablePrefix()];
if ($phase === 'install') {
    $entry->installed();
    same([Registry::BASELINE], $steps(), 'The current package records only its baseline');
    DB::table('domains_public_read_pool')->insert(['scope' => 'dns', 'active' => '[]', 'used' => 3, 'window_at' => 100]);
} elseif ($phase === 'stopped') {
    try { $entry->upgraded('0.1.0'); throw new LogicException('The probe step must stop'); }
    catch (RuntimeException $error) { same('Probe step stopped after its DDL.', $error->getMessage(), 'The step stops after its DDL'); }
    expect(Schema::hasColumn('domains_operations', 'probe_note'), 'MariaDB committed the stopped step\'s DDL');
    same([Registry::BASELINE], $steps(), 'The stopped step is not recorded');
} elseif ($phase === 'restart') {
    try { $entry->upgraded('0.1.0'); throw new LogicException('The restart must stop'); }
    catch (DomainException $error) { expect(str_contains($error->getMessage(), 'restore the backup taken before it'), 'The stop names its recovery'); }
    same([Registry::BASELINE], $steps(), 'A stopped restart records nothing');
    expect(!Verification::current(), 'Checkout stays closed while the step is pending');
    // Stands in for restoring the backup taken before the upgrade.
    Schema::table('domains_operations', static fn ($t) => $t->dropColumn('probe_note'));
    $entry->upgraded('0.1.0');
    same([Registry::BASELINE, $step], $steps(), 'The upgrade after the restore records its step');
    expect(Verification::current() && Schema::hasColumn('domains_operations', 'probe_note'), 'The upgraded schema is verified');
    same(3, (int) DB::table('domains_public_read_pool')->where('scope', 'dns')->value('used'), 'Retained rows survive the upgrade');
    $proof += ['committed_step_refused' => true, 'resumed_after_restore' => true];
} else { throw new LogicException('Unknown schema step phase'); }
echo json_encode($proof)."\n";
$nativeSuccessful = true;
