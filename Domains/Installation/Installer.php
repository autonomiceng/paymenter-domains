<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Installation;

use App\Models\{NotificationTemplate,Server,Setting};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting,CatalogueActivation,OfferState,Writer};
use Paymenter\Extensions\Servers\Domains\Services\{OperationClaims,Runtime,SiteDnsDefault};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIdentity;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderTemplates;

/**
 * The extension lifecycle owns new-install authority; schema maintenance alone never grants it.
 * No destructive rollback or automatic adoption of retained history.
 */
final class Installer
{
    public const CONTRACT = 'b26d0544921d372ee9ed0041440ef72ee6dbfa7dc98983684b7feb219d605675';
    public const MESSAGE = 'Domains catalogue activation is missing or incompatible. Verify the installation before processing.';
    public const STAFF = 'Ask your site admin to verify the Domains installation, then try again.';
    public const LEGACY_ACTIVE='Pause processing on every legacy Enom server before installing or enabling Domains.';

    private static ?self $owner = null;
    private static bool $upgrading = false;
    private function __construct(private readonly string $intent, private readonly string $manifest) {}

    public static function legacy(): void
    {
        foreach (Server::where('extension','Enom')->get() as $server) {
            // Server extensions boot even when their native enabled switch is off.
            $value = $server->settings()->where('key','operations_enabled')->first()?->value;
            if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) { throw new \DomainException(self::LEGACY_ACTIVE); }
        }
    }

    public static function requireCompatible(): void
    {
        try {
            $state = CatalogueActivation::initializationState();
            if ($state['state'] === 'active' && hash_equals(self::CONTRACT, $state['contract'])) { return; }
            if ($state['state'] === 'initializing') { return; }
            if ($state['state'] === 'absent' && $state['generation'] === 0 && self::uninstalled()) { return; }
        } catch (\DomainException) { /* A damaged receipt cannot authorize replacement or migration. */ }
        throw new \DomainException(self::MESSAGE);
    }

    /** Install fresh, or verify and refresh retained data; never adopt history without its installation record. */
    public static function install(): void
    {
        OperationClaims::outside(); self::legacy();
        if (self::uninstalled()) { Runtime::register(); self::installFresh(); SiteDnsDefault::ensure(); return; }
        self::requireCompatible();
        self::retained();
        SiteDnsDefault::ensure();
        CallerRouting::resolve(Writer::class)?->republishRetailRule();
    }

    /** The native lifecycle entry: create durable intent, migrate and activate, or hand over to the retained path. */
    public static function installFresh(): void
    {
        OperationClaims::outside(); self::requireCompatible(); self::legacy();
        Cache::lock('domains-fresh-installation', 60)->block(5, static function (): void {
            self::connectionLock('domains-install-', self::run(...));
        });
    }

    /** MariaDB DDL commits transactions. A connection lock survives both DDL and cache TTL expiry. */
    private static function connectionLock(string $scope, \Closure $work): void
    {
        $connection = DB::connection();
        $mysql = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);
        $lock = hash('sha256', $scope.$connection->getDatabaseName());
        if ($mysql && (int) $connection->selectOne('SELECT GET_LOCK(?, 0) AS owned', [$lock], false)->owned !== 1) {
            throw new \DomainException('Another Domains initializer is running. Retry installation.');
        }
        try { $work(); }
        finally { if ($mysql) { $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock], false); } }
    }

    /** Advisory bootstrap check; only the locked lifecycle proof may create initialization authority. */
    public static function uninstalled(): bool
    {
        if (Registry::tables() !== [] || self::history()) { return false; }
        try { self::empty(true); return true; } catch (\DomainException) { return false; }
    }

    /** Partial DDL is repairable only inside the owning lifecycle invocation, never by retained installers. */
    public static function recovering(): bool
    { if (self::$owner === null) { return false; } self::$owner->check(); return true; }

    /** True only while this installer runs pending migrations after their history and tables were checked. */
    public static function upgrading(): bool
    { return self::$upgrading; }

    /** Capability check: only the current lifecycle invocation can complete its proven durable intent. */
    public function check(bool $complete = false): array
    {
        if (self::$owner !== $this) { throw new \LogicException('Owned initialization required.'); }
        $state = CatalogueActivation::initializationState();
        if ($state['state'] !== 'initializing' || $state['generation'] !== 1 || $state['intent'] !== $this->intent || $state['manifest'] !== $this->manifest) {
            throw new \DomainException('Domains initialization intent changed.');
        }
        self::progress($complete); self::empty();
        if ($complete) { self::work(); }
        if ($complete && (self::manifest() !== $this->manifest
            || array_diff(array_keys(Registry::migrations()), DB::table('migrations')->orderBy('id')->lockForUpdate()->pluck('migration')->all()))) {
            throw new \DomainException('Domains initialization source or migration history changed.');
        }
        return $state;
    }

    private static function retained(): void
    {
        Cache::lock('domains-installation', 60)->block(5, static function (): void {
            if (!DB::table('migrations')->where('migration', Registry::BASELINE)->exists()) {
                throw new \DomainException('Retained Domains data has no installation record.');
            }
            self::connectionLock('domains-retained-install-', static function (): void { self::migrate(); Verification::run(); });
            ReminderTemplates::ensure();
        });
    }

    private static function run(): void
    {
        $manifest = self::manifest();
        $owner = DB::transaction(static function () use ($manifest): ?self {
            // Lock the global settings range before proving absence or creating the durable intent.
            Setting::orderBy('id')->lockForUpdate()->get();
            $rows = self::activation()->lockForUpdate()->get();
            if ($rows->isNotEmpty()) {
                $state = CatalogueActivation::initializationState();
                if ($state['state'] !== 'initializing') { return null; }
                if ($state['manifest'] !== $manifest) { throw new \DomainException('Domains initialization package changed. Restore the initializing package.'); }
                return new self($state['intent'], $manifest);
            }
            if (self::history() || Registry::tables() !== []) { return null; } // Existing installations require their own receipt.
            self::empty(true);
            $intent = bin2hex(random_bytes(16));
            $row = new Setting; $row->forceFill(['key'=>CatalogueActivation::KEY,'type'=>'string','encrypted'=>true,
                'value'=>OfferState::json(['state'=>'initializing','generation'=>1,'intent'=>$intent,'manifest'=>$manifest])])->save();
            return new self($intent, $manifest);
        });
        if ($owner === null) { self::install(); return; }
        self::$owner = $owner;
        try {
            $owner->check();
            // The baseline migration checks every table before Laravel records it, so a retry after repair can recreate one.
            self::migrate();
            Verification::finish(); ReminderTemplates::ensure();
            CatalogueActivation::initialize($owner);
        } finally { self::$owner = null; CallerRouting::reset(); }
    }

    /**
     * Run this package's pending migrations in order, each recorded only after its own check. The recorded history
     * must be an exact prefix of the package's list and the tables the shape that prefix leaves; otherwise nothing runs.
     */
    private static function migrate(): void
    {
        $files = Registry::migrations();
        $ran = array_values(array_filter(DB::table('migrations')->orderBy('id')->pluck('migration')->all(),
            static fn ($name) => str_contains(strtolower($name), 'domains')));
        if ($ran !== array_slice(array_keys($files), 0, count($ran))) {
            throw new \DomainException('Domains migration history does not match this package. Keep processing paused, then upload the package that recorded it or restore the backup taken with that package.');
        }
        $pending = array_slice($files, count($ran));
        if ($pending === []) { return; }
        if ($ran !== []) {
            try { Verification::check(history: $ran); }
            catch (\RuntimeException $e) {
                throw new \DomainException('Domains tables differ from the shape their recorded migrations leave, so the upgrade did not start. If an earlier upgrade stopped part way, restore the backup taken before it and upload this package again.', 0, $e);
            }
        }
        self::$upgrading = true;
        try { foreach ($pending as $path) { app(Migrator::class)->runPending([$path], ['force'=>true]); } }
        finally { self::$upgrading = false; }
    }

    private static function activation(): Builder
    { return Setting::whereNull('settingable_type')->whereNull('settingable_id')->where('key', CatalogueActivation::KEY); }

    private static function history(): bool
    {
        $ran = app(Migrator::class)->getRepository()->getRan();
        return array_intersect($ran, array_keys(Registry::migrations())) !== []
            || array_filter($ran, static fn ($name) => str_contains(strtolower($name),'domains')) !== [];
    }

    private static function manifest(): string
    {
        $root = dirname(__DIR__); $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files['Domains/'.substr($file->getPathname(),strlen($root)+1)] = hash_file('sha256',$file->getPathname());
            }
        }
        ksort($files);
        if (is_file($root.'/manifest.json')) {
            $package = json_decode(file_get_contents($root.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            $members = $package['members'] ?? null;
            if (!is_array($members)) { throw new \DomainException('Invalid Domains package manifest.'); }
            $expected = array_filter($members, static fn ($path) => str_ends_with($path, '.php'), ARRAY_FILTER_USE_KEY);
            ksort($expected);
            if ($expected !== $files) { throw new \DomainException('Installed Domains PHP files differ from the package manifest.'); }
        }
        return hash('sha256', OfferState::json($files));
    }

    private static function empty(bool $new = false): void
    {
        // Native plans/services route through these products even without extension storage.
        DB::table('products')->orderBy('id')->lockForUpdate()->chunk(250, static function ($rows): void {
            if (NativeIdentity::productRows($rows->map(static fn ($row) => (array) $row)->all())) {
                throw new \DomainException('Retained native Domains identity refuses fresh initialization.');
            }
        });
        if (DB::table('extensions')->where('extension','Domains')->lockForUpdate()->exists()
            || Setting::where('key','like','domains%')->where(static fn ($q) => $q->whereNotIn('key',[CatalogueActivation::KEY,...($new?[]:[Verification::KEY])])
                ->orWhereNotNull('settingable_type')->orWhereNotNull('settingable_id'))->exists()
            || $new && NotificationTemplate::where('key','like','domains%')->exists()) {
            throw new \DomainException('Retained Domains settings or identity refuse fresh initialization. Restore and verify installation history.');
        }
        if ($new) { self::work(); }
        foreach (Registry::tables() as $table) {
            if (DB::table($table)->lockForUpdate()->exists()) {
                throw new \DomainException('Domains initialization is no longer empty. Keep it paused and investigate.');
            }
        }
    }

    private static function work(): void
    {
        $namespace = 'Paymenter\\Extensions\\Servers\\Domains\\';
        $escaped = str_replace('\\', '\\\\', $namespace);
        foreach (['jobs','failed_jobs'] as $table) {
            DB::table($table)->orderBy('id')->lockForUpdate()->chunk(250, static function ($rows) use ($namespace, $escaped): void {
                foreach ($rows as $row) {
                    if (stripos($row->payload,$namespace) !== false || stripos($row->payload,$escaped) !== false) {
                        throw new \DomainException('Retained Domains queued work refuses fresh initialization. Preserve it and restore installation history.');
                    }
                }
            });
        }
    }

    /** The source-bound package owns only this storage, not every empty domains_* table. */
    private static function progress(bool $complete): void
    {
        $expected = array_keys(Registry::migrations());
        $ran = DB::table('migrations')->orderBy('id')->lockForUpdate()->pluck('migration')->all();
        $extra = array_filter($ran, static fn ($name) => str_contains(strtolower($name),'domains') && !in_array($name,$expected,true));
        $tables = Registry::tables();
        $allowed = Registry::expectedTables();
        if (array_diff($tables, $allowed) || ($complete && $tables !== $allowed) || $extra) {
            throw new \DomainException('Unexpected Domains schema or migration history refuses initialization. Preserve it and investigate.');
        }
    }
}
