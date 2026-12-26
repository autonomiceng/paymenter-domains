<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/accounts.php';

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Installation\{FoundationSchema, Registry};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation, Price, Tld};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;

// The extension lifecycle owns fresh-install authority through catalogue retirement.
(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->verify();

FoundationSchema::verify(); OperationSchema::verify();
same(1, DB::table('migrations')->where('migration', '2026_11_23_000001_create_domains_schema')->count(), 'Native migration history records the baseline once');
same([], array_intersect(Registry::shape([Registry::BASELINE]), Registry::current()),
    'Replaying the baseline never uses a current feature definition');
foreach (Schema::getTableListing() as $table) {
    if (!str_starts_with($table, 'domains_')) { continue; }
    foreach (Schema::getIndexes($table) as $index) {
        expect(strlen($index['name']) <= 64, 'Index fits MySQL identifier limit');
    }
}
$binding = fixtureAccount(1, 'enom', 'synthetic-account');
$account = Account::where('server_id', 1)->firstOrFail();
$domain = Domain::create($binding + ['id' => 41, 'service_id' => 51, 'user_id' => 61,
    'domain' => 'example.com', 'reservation_name' => 'example.com', 'sld' => 'example', 'tld' => 'com', 'status' => 'pending',
    'snapshot' => ['contact' => 'synthetic'], 'renewal_policy' => ['cap' => '10.00'], 'observation' => ['execution' => null]]);
// The issued native line is what the operation owes; the operation keeps only its keys.
DB::table('users')->insert(['id' => 61, 'email' => 'owner-61@example.test', 'password' => 'synthetic']);
DB::table('invoices')->insert(['id' => 81, 'user_id' => 61, 'currency_code' => 'USD', 'status' => 'pending']);
DB::table('invoice_items')->insert(['id' => 91, 'invoice_id' => 81, 'price' => '12.34', 'quantity' => 1, 'description' => 'Synthetic registration']);
// A complimentary line's price is the registrar cost, not a debt; nonbillable work owes nothing; a paid row needs its line.
foreach (['complimentary', 'non_billable_management'] as $basis) {
    same('0.00', (new Operation(['funding_basis' => $basis, 'invoice_id' => 81, 'invoice_item_id' => 91]))->amount, 'A '.$basis.' row owes zero');
}
$refused = false; try { (new Operation(['funding_basis' => 'paid_invoice', 'invoice_id' => 81, 'invoice_item_id' => 92]))->amount; } catch (DomainException) { $refused = true; }
same(true, $refused, 'A paid row without its line refuses');
$operation = Operation::create($binding + ['id' => 71, 'domain_id' => 41, 'service_id' => 51,
    'invoice_id' => 81, 'invoice_item_id' => 91, 'operation_key' => 'fixture:register', 'authority_generation' => 1,
    'action' => 'register', 'state' => 'uncertain',
    'payload' => ['epp' => 'synthetic-code'], 'policy' => ['refund' => null], 'cost' => ['amount' => '9.1234']]);
foreach (['snapshot', 'renewal_policy', 'observation'] as $field) {
    expect(!str_contains($domain->getRawOriginal($field), 'synthetic'), 'Encrypted domain field');
    expect(!array_key_exists($field, $domain->toArray()), 'Domain field hidden');
}
foreach (['payload', 'policy', 'cost'] as $field) {
    $raw = $operation->getRawOriginal($field);
    expect(is_string($raw) && !str_starts_with($raw, '{'), 'Encrypted operation field');
    expect(!array_key_exists($field, $operation->toArray()), 'Operation field hidden');
}
same('12.34', $operation->fresh()->amount, 'Amount is the exact native line price');
same(false, Schema::hasColumn('domains_operations', 'amount') || Schema::hasColumn('domains_operations', 'currency'), 'Operations store no amount or currency');
same(41, $operation->domain->id, 'ID-preserving relation');
same(71, $domain->operations()->first()->id, 'ID-preserving history');
expect(!str_contains($account->getRawOriginal('stable_identity'), 'synthetic'), 'Identity encrypted on first save');
same(false, $account->fresh()->processing_enabled, 'Processing defaults off');
$tld = Tld::create(tldColumns($binding + ['id' => 101, 'tld' => 'com']));
$priceData = $binding + ['tld' => 'com', 'action' => 'register', 'term' => 2, 'currency' => 'USD',
    'unit' => 'exact_term', 'source' => 'synthetic', 'observed_at' => '2026-10-18 00:00:00'];
$zone = date_default_timezone_get();
try {
    date_default_timezone_set('America/Los_Angeles');
    $until = new DateTimeImmutable('2026-10-18T16:00:00-08:00');
    $price = Price::create($priceData + ['fresh_until' => $until])->fresh();
    same([strtotime('2026-10-18 UTC'), $until->getTimestamp()], [$price->observed_at->getTimestamp(), $price->fresh_until->getTimestamp()],
        'Price observations and deadlines use UTC regardless of the app time zone');
} finally { date_default_timezone_set($zone); }
same(null, $price->fresh()->wholesale, 'Unknown is not zero');
$zero = Price::create(array_replace($priceData, ['term' => 1, 'wholesale' => '0']));
same('0.00000000', $zero->fresh()->wholesale, 'Known zero retained');
$rejectDuplicate = static function (string $table, array $row): void {
    try { DB::table($table)->insert($row); expect(false, 'Unique identity escaped: '.$table); }
    catch (QueryException) { /* expected */ }
};
$domainRow = $domain->getAttributes(); unset($domainRow['id']);
$rejectDuplicate('domains_domains', array_replace($domainRow, ['service_id' => 52, 'server_id' => 2, 'registrar_key' => 'namesilo']));
$rejectDuplicate('domains_domains', array_replace($domainRow, ['reservation_name' => null]));
$operationRow = $operation->getAttributes(); unset($operationRow['id']);
$rejectDuplicate('domains_operations', array_replace($operationRow, ['invoice_item_id' => null]));
$rejectDuplicate('domains_operations', array_replace($operationRow, ['operation_key' => 'different']));
$priceRow = $price->getAttributes(); unset($priceRow['id']);
$rejectDuplicate('domains_prices', $priceRow);
$tldRow = $tld->getAttributes(); unset($tldRow['id']);
$rejectDuplicate('domains_tlds', $tldRow);
$rejectDuplicate('domains_tlds', array_replace($tldRow, ['registrar_key' => 'namesilo']));
$accountRow = $account->getAttributes(); unset($accountRow['id']);
$rejectDuplicate('domains_accounts', array_replace($accountRow, ['server_id' => 2, 'account_fingerprint' => str_repeat('c', 64)]));
// Released history can coexist without weakening the non-null global identity.
DB::table('domains_domains')->insert(array_replace($domain->getAttributes(), ['id' => 42, 'service_id' => 52, 'reservation_name' => null]));
DB::table('domains_domains')->insert(array_replace($domain->getAttributes(), ['id' => 43, 'service_id' => 53, 'reservation_name' => null]));
$before = [];
foreach (['domains_domains', 'domains_operations', 'domains_tlds', 'domains_prices', 'domains_accounts'] as $table) {
    $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
}
$entry = new Domains([]);
$entry->uninstalled();
$entry->installed();
FoundationSchema::verify(); OperationSchema::verify();
same(1, DB::table('migrations')->where('migration', '2026_11_23_000001_create_domains_schema')->count(), 'Native migration history records the baseline once');
foreach ($before as $table => $rows) { same($rows, DB::table($table)->orderBy('id')->get()->toJson(), 'Reinstall retains bytes: '.$table); }
$operationTables = OperationSchema::tables();
same($operationTables, array_values(array_intersect($operationTables, Registry::expectedTables())), 'The table inventory lists the operation tables');
// Nullable time columns without a default are the declaration MariaDB never initializes or updates implicitly.
$timeColumns = [];
foreach ($operationTables as $table) {
    foreach (Schema::getColumns($table) as $column) {
        if ($column['type_name'] === 'datetime') { $timeColumns[$table.'.'.$column['name']] = [$column['nullable'], $column['default']]; }
    }
}
same(array_fill_keys([
    'domains_operations.completed_at', 'domains_operations.created_at', 'domains_operations.updated_at', 'domains_operation_attempts.claimed_at', 'domains_operation_attempts.claim_until', 'domains_operation_attempts.released_at',
    'domains_operation_attempts.sealed_at', 'domains_operation_attempts.dispatch_until', 'domains_operation_attempts.grant_consumed_at',
    'domains_operation_attempts.read_until', 'domains_operation_evidence.observed_at', 'domains_operation_evidence.recorded_at'], [true, null]),
    $timeColumns, 'Operation time columns are nullable with no default');
// Steps cannot outlive their operation, and an operation with steps is kept.
$ownedRows = static fn (): array => [DB::table(OperationSchema::STEPS)->count(), DB::table(OperationSchema::EVIDENCE)->count()];
try { DB::table(OperationSchema::STEPS)->insert(['operation_id' => 999999, 'step_type' => 'renew', 'sequence' => 1]); expect(false, 'Step without operation accepted'); }
catch (QueryException) { same([0, 0], $ownedRows(), 'Orphan step refused'); }
$stepId = DB::table(OperationSchema::STEPS)->insertGetId(['operation_id' => 71, 'step_type' => 'renew', 'sequence' => 1]);
try { DB::table('domains_operations')->where('id', 71)->delete(); expect(false, 'Operation with a step deleted'); }
catch (QueryException) { same(1, DB::table('domains_operations')->where('id', 71)->count(), 'Restrictive step reference keeps the operation'); }
DB::table(OperationSchema::STEPS)->where('id', $stepId)->delete();
// A missing reservation index fails closed; verification never repairs retained history.
Schema::table('domains_domains', static fn (Blueprint $t) => $t->dropUnique(['reservation_name']));
app(Illuminate\Database\Migrations\Migrator::class)->run([dirname(__DIR__).'/Domains/database/migrations']);
try { FoundationSchema::verify(); expect(false, 'Missing reservation unique index accepted after native migration skip'); }
catch (RuntimeException $e) { expect(str_contains($e->getMessage(), 'schema mismatch'), 'Schema refusal'); }
Schema::table('domains_domains', static fn (Blueprint $t) => $t->unique('reservation_name'));
Schema::drop('domains_operations');
try { FoundationSchema::install(); expect(false, 'Partial retained installation accepted'); }
catch (RuntimeException $e) { expect(str_contains($e->getMessage(), 'Partial retained'), 'Partial installation refusal'); }
expect(!Schema::hasTable('domains_operations'), 'Missing history was not silently recreated');
// A prefixed connection installs and keeps the debt identity.
$connection = DB::getDefaultConnection();
$schema = Schema::getFacadeRoot();
config(['database.connections.prefixed' => array_replace(config('database.connections.sqlite'), ['prefix' => 'fixture_'])]);
DB::setDefaultConnection('prefixed');
Schema::swap(DB::connection()->getSchemaBuilder());
try {
    FoundationSchema::install();
    FoundationSchema::verify(); OperationSchema::verify();
    DB::table('domains_operations')->insert($operationRow);
    $rejectDuplicate('domains_operations',array_replace($operationRow,['operation_key'=>'other-key']));
} finally {
    Schema::swap($schema);
    DB::setDefaultConnection($connection);
    DB::purge('prefixed');
}
echo "Domains schema: retained IDs, exact values, encryption, uniqueness and reinstall guards passed.\n";
$nativeSuccessful = true;
