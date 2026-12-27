<?php
// Fresh offer install: first install, recovery after an interrupted install and refusals; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\Invoice;
use App\Models\Server;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Paymenter\Extensions\Servers\Domains\Catalogue\CallerPorts;
use Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting;
use Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities;
use Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferScheduler;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Registry;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Installation\Verification;
final class InitializationInterrupted extends RuntimeException {}
$cases = [];
$cases['install'] = static function () use (&$user, &$invoice, &$categoryId, &$productId, &$before, &$payload, &$job, &$entry, &$uninstalledRefused, &$receipt, &$unowned, &$refused): void {
    // A new Domains install may share Paymenter with unrelated customers and financial history.
    $user = User::create(['first_name'=>'Synthetic','last_name'=>'Owner','email'=>'fresh-owner@example.com','password'=>'test-password']);
    $invoice = Invoice::create(['user_id'=>$user->id,'currency_code'=>'USD','status'=>'paid']);
    $categoryId = DB::table('categories')->insertGetId(['name'=>'Synthetic hosting','slug'=>'synthetic-hosting']);
    $productId = DB::table('products')->insertGetId(['category_id'=>$categoryId,'name'=>'Unrelated hosting','slug'=>'hosting','stock'=>5]);
    $before = serialize([$user->fresh()->getAttributes(), $invoice->fresh()->getAttributes(), (array) DB::table('products')->where('id',$productId)->sole()]);
    $payload = json_encode(['displayName'=>'App\\Jobs\\SyntheticHosting']);
    $job = DB::table('jobs')->insertGetId(['queue'=>'default','payload'=>$payload,'attempts'=>0,'available_at'=>1,'created_at'=>1]);
    $entry = new Domains;
    Runtime::register(); $uninstalledRefused = false;
    try { Runtime::observations(); } catch (DomainException) { $uninstalledRefused = true; }
    expect($uninstalledRefused, 'A completely uninstalled database refuses executable routing before the intent exists');
    $entry->installed();
    same('active', CatalogueActivation::routeState()['state'], 'Proven-new installed extension selects active catalogue immediately');
    same(2, CatalogueActivation::generation(), 'Fresh intent and activation each own a generation');
    expect(Capabilities::routed() instanceof Capabilities, 'Installed capability port is active');
    expect(OfferScheduler::routed() instanceof OfferScheduler, 'Installed scheduler is active');
    same(OfferScheduler::routed(), Runtime::observations(), 'Runtime uses the active holding worker');
    expect(CallerRouting::resolve(CallerPorts::class) instanceof CallerPorts, 'Installed checkout/runtime port is active');
    same(0, DB::table('domains_accounts')->count(), 'Initialization creates no account or enabled processing');
    same(0, DB::table('domains_tlds')->count(), 'Initialization creates no catalogue');
    same(0, DB::table('domains_operations')->count(), 'Initialization sends no operation');
    same($before, serialize([$user->fresh()->getAttributes(), $invoice->fresh()->getAttributes(), (array) DB::table('products')->where('id',$productId)->sole()]), 'Unrelated ownership, money and hosting stock are unchanged');
    same($payload, DB::table('jobs')->where('id',$job)->value('payload'), 'Unrelated hosting work is unchanged');
    $receipt = CatalogueActivation::routeState();
    $server = Server::where('extension','Domains')->sole(); same(1, (int) $server->enabled, 'Installing adds the server Paymenter loads the extension through');
    $server->update(['name'=>'Our registrar','enabled'=>false]); $kept = $server->fresh()->getAttributes();
    $refused = false; try { $server->delete(); } catch (DomainException) { $refused = true; } expect($refused, 'A Domains server cannot be deleted, even before an account is connected');
    $entry->installed(); $entry->upgraded('0.1.0');
    same($kept, Server::where('extension','Domains')->sole()->getAttributes(), 'Installing again or upgrading keeps the existing server and adds none');
    same($receipt, CatalogueActivation::routeState(), 'Repeat lifecycle calls preserve the committed receipt');
    $unowned = (new ReflectionClass(\Paymenter\Extensions\Servers\Domains\Installation\Installer::class))->newInstanceWithoutConstructor();
    $refused = false;
    try { CatalogueActivation::initialize($unowned); } catch (LogicException) { $refused = true; }
    expect($refused, 'Activation requires the initializer that owns the durable intent');
    same($receipt, CatalogueActivation::routeState(), 'Unowned activation preserves the receipt');
};
$cases['recovery'] = static function () use (&$entry, &$commit, &$competing, &$interrupts, &$sql, &$pending, &$call, &$refused, &$intent, &$changed, &$row, &$extra, &$t, &$beforeTables, &$beforeMigrations, &$remaining, &$held, &$e, &$tables, &$columns, &$table): void {
    $entry = new Domains; $commit = false; $competing = false;
    $interrupts = ['create index "domains_domains_user_id_index"', 'create table "domains_operations"',
        'create table "domains_runtime_turns"',
        'create table "domains_events"', 'create table "domains_dns_templates"',
        'create table "domains_public_read_pool"'];
    DB::connection()->beforeExecuting(static function ($sql) use (&$interrupts, &$competing, $entry): void {
        if (!$interrupts || !str_starts_with($sql, $interrupts[0])) { return; }
        array_shift($interrupts);
        if (!$competing) {
            // The competing initializer waits out its whole lock timeout, on the framework clock instead of real time.
            Sleep::fake(syncWithCarbon: true);
            try { $entry->installed(); } catch (LockTimeoutException|DomainException) { $competing = true; }
            finally { Sleep::fake(false); nativeFixtureClockFollow(); }
        }
        throw new InitializationInterrupted('After first complete table, before the next DDL');
    });
    try { $entry->installed(); throw new LogicException('DDL interruption did not execute'); }
    catch (InitializationInterrupted) {}
    expect($competing, 'Competing initializers cannot acquire installation authority');
    $pending = static function (): void {
        foreach ([Runtime::observations(...), OfferScheduler::routed(...), Capabilities::routed(...)] as $call) {
            $refused = false;
            try { $call(); } catch (DomainException) { $refused = true; }
            expect($refused, 'Incomplete durable intent refuses executable routing and legacy work');
        }
    };
    $pending();
    $intent = Setting::where('key',CatalogueActivation::KEY)->sole()->value;
    $changed = json_decode($intent, true); $changed['generation']++;
    $row = Setting::where('key',CatalogueActivation::KEY)->sole(); $row->value = json_encode($changed); $row->save();
    $refused = false;
    try { $entry->installed(); } catch (DomainException) { $refused = true; } catch (InitializationInterrupted) {}
    expect($refused, 'Changed intent generation refuses before schema work');
    $row = Setting::where('key',CatalogueActivation::KEY)->sole(); $row->value = $intent; $row->save();
    // An original intent permits only package-owned partial progress, never restored foreign evidence.
    foreach (['schema','history'] as $extra) {
        if ($extra === 'schema') {
            Schema::create('domains_conversion_runs', static function (Blueprint $t): void { $t->id(); $t->string('state'); });
        } else { DB::table('migrations')->insert(['migration'=>'2000_01_01_000001_create_domains_retired','batch'=>1]); }
        $beforeTables = Schema::getTableListing(null,false);
        $beforeMigrations = DB::table('migrations')->orderBy('id')->get()->toJson();
        $remaining = $interrupts; $refused = false;
        try { $entry->installed(); } catch (DomainException) { $refused = true; } catch (InitializationInterrupted) {}
        expect($refused, 'Pending initialization refuses unexpected '.$extra.' before more DDL');
        same($remaining, $interrupts, 'Foreign evidence cannot advance package DDL');
        same($beforeTables, Schema::getTableListing(null,false), 'Unexpected empty schema is preserved');
        same($beforeMigrations, DB::table('migrations')->orderBy('id')->get()->toJson(), 'Unexpected migration history is preserved');
        same($intent, Setting::where('key',CatalogueActivation::KEY)->sole()->value, 'Foreign evidence cannot replace the original intent');
        $pending();
        if ($extra === 'schema') { Schema::drop('domains_conversion_runs'); }
        else { DB::table('migrations')->where('migration','2000_01_01_000001_create_domains_retired')->delete(); }
    }
    // An owned intent still cannot initialize over unexpected holding/credential evidence.
    DB::table('domains_domains')->insert(['service_id'=>91,'user_id'=>92,'server_id'=>93,'registrar_key'=>'enom',
        'account_fingerprint'=>str_repeat('a',64),'domain'=>'retained-placeholder.com','sld'=>'retained-placeholder','tld'=>'com','status'=>'active']);
    $held = DB::table('domains_domains')->get()->toJson();
    try { $entry->installed(); throw new LogicException('Retained holding unexpectedly activated'); }
    catch (DomainException) {}
    same($held, DB::table('domains_domains')->get()->toJson(), 'Refusal preserves unexpected holding evidence');
    DB::table('domains_domains')->delete();
    while ($interrupts) {
        try { $entry->installed(); throw new LogicException('DDL interruption did not execute'); }
        catch (InitializationInterrupted) {}
        $pending();
        same($intent, Setting::where('key',CatalogueActivation::KEY)->sole()->value, 'Every partial schema resumes only the original initialization intent');
    }
    // A malformed empty owned table fails the complete check inside the pending baseline migration.
    Schema::drop('domains_events');Schema::create('domains_events', static function (Blueprint $t): void { $t->id(); });
    $refused = false;
    try { $entry->installed(); } catch (RuntimeException $e) { $refused = $e->getMessage() === 'Retained Domains schema mismatch: domains_events'; }
    expect($refused, 'Malformed owned table refuses activation');
    expect(!DB::table('migrations')->where('migration', Registry::BASELINE)->exists(), 'Malformed table leaves the baseline migration pending');
    $pending();
    // After repair, the retry recreates the table; its interrupted index is resumed by the check that writes the record.
    Schema::drop('domains_events');
    $interrupts = ['create unique index "domains_events_notice_key_unique"'];
    try { $entry->installed(); throw new LogicException('Index interruption did not execute'); }
    catch (InitializationInterrupted) {}
    expect(!Schema::hasIndex('domains_events', ['notice_key']), 'Interrupted index stays missing until the owned retry');
    Setting::saving(static function (Setting $row) use (&$commit): void {
        if (!$commit || $row->key !== CatalogueActivation::KEY) { return; }
        $commit = false; throw new InitializationInterrupted('Before active-state commit');
    });
    $commit = true;
    try { $entry->installed(); throw new LogicException('Final commit interruption did not execute'); }
    catch (InitializationInterrupted) {}
    $pending();
    same($intent, Setting::where('key',CatalogueActivation::KEY)->sole()->value, 'DDL and failed activation retain the same durable intent');
    expect(Verification::current(), 'Recorded verification matches the shape its own check repaired');
    $entry->installed();
    same('active', CatalogueActivation::routeState()['state'], 'Retry resumes the proven partial install and commits checked activation');
    same(2, CatalogueActivation::generation(), 'Interrupted retries grant one activation generation');
    $entry->installed(); same(2, CatalogueActivation::generation(), 'Completed retry is idempotent');
    $tables=Registry::tables();
    expect(Verification::current(), 'Completed install keeps a current verification record');
    $columns=array_sum(array_map(fn($table)=>count(Schema::getColumnListing($table)),$tables));
    echo count($tables)." owned tables, ".$columns." columns\n";
};
$cases['refusal'] = static function () use (&$entry, &$legacy, &$why, &$categoryId, &$productId, &$product, &$refused, &$extensionId, &$extension, &$payload, &$jobId, &$failedId, &$attributes, &$row, &$before, &$table, &$files, &$t): void {
    $entry = new Domains;
    $legacy = static function (string $why): void {
        same('absent', CatalogueActivation::initializationState()['state'], $why.' cannot take the fresh shortcut');
        same(0, Setting::where('key',CatalogueActivation::KEY)->whereNull('settingable_type')->count(), $why.' cannot create an initialization intent');
    };
    // A native route is retained evidence even after its extension/ledger/settings were lost.
    $categoryId = DB::table('categories')->insertGetId(['name'=>'Synthetic retained','slug'=>'synthetic-retained']);
    $productId = DB::table('products')->insertGetId(['category_id'=>$categoryId,'name'=>'Retained domain',
        'slug'=>'domains-enom-s999-invalid-registration','server_id'=>null,'stock'=>5]);
    $product = (array) DB::table('products')->where('id',$productId)->sole();
    $refused = false;
    try { $entry->installed(); } catch (DomainException) { $refused = true; }
    expect($refused, 'Retained native Domains product refuses fresh initialization');
    $legacy('Retained native product');
    same($product, (array) DB::table('products')->where('id',$productId)->sole(), 'Native retained stock and identity are unchanged');
    expect(!Schema::hasTable('domains_accounts'), 'Native retained evidence refuses before Domains DDL');
    DB::table('products')->where('id',$productId)->delete();
    // Soft-deleted server identity is still durable installation history.
    $extensionId = DB::table('extensions')->insertGetId(['name'=>'Retained deleted Domains','type'=>'server',
        'extension'=>'Domains','enabled'=>false,'deleted_at'=>'2026-01-01 00:00:00']);
    $extension = (array) DB::table('extensions')->where('id',$extensionId)->sole();
    try { $entry->installed(); } catch (DomainException) {}
    $legacy('Deleted Domains server identity');
    same($extension, (array) DB::table('extensions')->where('id',$extensionId)->sole(), 'Deleted identity evidence is preserved');
    DB::table('extensions')->where('id',$extensionId)->delete();
    $payload = json_encode(['displayName'=>Paymenter\Extensions\Servers\Domains\Jobs\RunRuntime::class]);
    $jobId = DB::table('jobs')->insertGetId(['queue'=>'default','payload'=>$payload,'attempts'=>0,'available_at'=>1,'created_at'=>1]);
    try { $entry->installed(); } catch (DomainException) {}
    $legacy('Queued Domains work');
    same($payload, DB::table('jobs')->where('id',$jobId)->value('payload'), 'Queued work remains intact');
    DB::table('jobs')->where('id',$jobId)->delete();
    $failedId = DB::table('failed_jobs')->insertGetId(['uuid'=>'33333333-3333-4333-8333-333333333333','connection'=>'database','queue'=>'default','payload'=>$payload,'exception'=>'Synthetic failure']);
    try { $entry->installed(); } catch (DomainException) {}
    $legacy('Failed Domains work');
    same($payload, DB::table('failed_jobs')->where('id',$failedId)->value('payload'), 'Failed work remains intact');
    DB::table('failed_jobs')->where('id',$failedId)->delete();
    // Retained orphan settings include scoped rows whose key happens to match the global gate.
    foreach ([['key'=>'domains_catalogue_acceptance_orphan'],
        ['key'=>CatalogueActivation::KEY,'settingable_type'=>'server','settingable_id'=>999]] as $attributes) {
        $row = Setting::create([...$attributes,'type'=>'string','encrypted'=>true,'value'=>'synthetic retained evidence']);
        $before = (array) DB::table('settings')->where('id',$row->id)->sole();
        try { $entry->installed(); } catch (DomainException) {}
        $legacy('Orphan settings');
        same($before, (array) DB::table('settings')->where('id',$row->id)->sole(), 'Orphan evidence remains byte-for-byte intact');
        $row->delete();
        // The old installer may have installed a legacy empty schema; that is still retained, never fresh.
    }
    // Start a separate holding-only retained fixture in this synthetic database.
    foreach (array_reverse(Schema::getTableListing(null,false)) as $table) {
        if (str_starts_with($table,'domains_')) { Schema::drop($table); }
    }
    $files = app(Illuminate\Database\Migrations\Migrator::class)->getMigrationFiles([dirname(__DIR__).'/Domains/database/migrations']);
    DB::table('migrations')->whereIn('migration',array_keys($files))->delete();
    Schema::create('domains_domains', static function (Blueprint $t): void { $t->id(); $t->text('snapshot'); });
    DB::table('domains_domains')->insert(['snapshot'=>'synthetic retained holding']);
    try { $entry->installed(); throw new LogicException('Holding-only installation unexpectedly accepted'); }
    catch (DomainException) {}
    $legacy('Holding-only state');
    same('synthetic retained holding', DB::table('domains_domains')->sole()->snapshot, 'Holding-only evidence survives refusal');
    expect(!Schema::hasTable('domains_accounts'), 'Partial holding-only state is not silently completed');
    Schema::drop('domains_domains');
    // An unfamiliar recorded Domains migration is history too, even without current tables.
    DB::table('migrations')->insert(['migration'=>'2000_01_01_000001_create_domains_retired','batch'=>1]);
    try { $entry->installed(); } catch (DomainException) {}
    $legacy('Unfamiliar Domains migration history');
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
