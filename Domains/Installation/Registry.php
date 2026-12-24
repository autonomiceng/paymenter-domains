<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Installation;

use Paymenter\Extensions\Servers\Domains\Audit\EventSchema;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PriceSchema;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferSchema;
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplatesSchema;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{NativeIntentSchema, UserDeletionSchema};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\PublicQuotaSchema;

/** Current and historical table definitions in migration order, and the identity of their code. */
final class Registry
{
    public const BASELINE = '2026_11_23_000001_create_domains_schema';
    /** Install order. Each feature owns its definition; this list owns order and the complete table inventory. */
    public const SCHEMAS = [
        FoundationSchema::class,
        OperationSchema::class,
        OfferSchema::class,
        PriceSchema::class,
        ObservationSchema::class,
        ReminderSchema::class,
        RuntimeSchema::class,
        EventSchema::class,
        DnsTemplatesSchema::class,
        NativeIntentSchema::class,
        PublicQuotaSchema::class,
        UserDeletionSchema::class,
        EnomLiveCallSchema::class,
    ];
    /** November 2026 launch definitions. The baseline seeds no rows. Ship later changes as new SchemaChange migrations. */
    public const BASELINE_SCHEMAS = [
        Baseline\FoundationSchema::class,
        Baseline\OperationSchema::class,
        Baseline\OfferSchema::class,
        Baseline\PriceSchema::class,
        Baseline\ObservationSchema::class,
        Baseline\ReminderSchema::class,
        Baseline\RuntimeSchema::class,
        Baseline\EventSchema::class,
        Baseline\DnsTemplatesSchema::class,
        Baseline\NativeIntentSchema::class,
        Baseline\PublicQuotaSchema::class,
        Baseline\UserDeletionSchema::class,
        Baseline\EnomLiveCallSchema::class,
    ];

    /** Domains tables present on the connection, without the connection prefix. */
    public static function tables(): array
    {
        $prefix = DB::connection()->getTablePrefix(); $tables = [];
        foreach (Schema::getTableListing(null, false) as $table) {
            if (str_starts_with($table, $prefix.'domains_')) { $tables[] = substr($table, strlen($prefix)); }
        }
        sort($tables); return $tables;
    }

    public static function expectedTables(): array
    { return array_keys(self::current()); }

    /** Whether every Domains table is there. Paymenter runs the extension's hooks while an install or update is unfinished,
     * so what must work or explain itself then asks this. A yes is kept for the request; the install may finish within one. */
    public static function installed(): bool
    {
        $request = request()->attributes;
        if (!$request->has(__METHOD__) && !array_diff(self::expectedTables(), self::tables())) { $request->set(__METHOD__, true); }
        return $request->has(__METHOD__);
    }

    /** This package's Domains migrations in run order, baseline first: name => path. */
    public static function migrations(): array
    {
        $files = app(Migrator::class)->getMigrationFiles([dirname(__DIR__).'/database/migrations']);
        if (array_key_first($files) !== self::BASELINE) { throw new \RuntimeException('The Domains baseline migration must run first.'); }
        foreach (array_keys($files) as $name) {
            // History checks find Domains migrations by this word among every other package's migrations.
            if (!str_contains(strtolower($name), 'domains')) { throw new \RuntimeException('A Domains migration name must contain "domains": '.$name); }
        }
        return $files;
    }

    /** @return array<string, class-string<TableSchema>> Each current table and the schema class that defines it, by table name. */
    public static function current(): array
    { return self::owners(self::SCHEMAS); }

    /**
     * The tables a fresh install of these recorded migrations leaves: the baseline shape, then each later
     * migration's own definitions of the tables it creates or changes.
     * @param list<string> $history a prefix of migrations()
     * @return array<string, class-string<TableSchema>>
     */
    public static function shape(array $history): array
    {
        $owners = self::owners(self::BASELINE_SCHEMAS); $files = self::migrations();
        foreach (array_slice($history, 1) as $name) {
            $step = require ($files[$name] ?? throw new \RuntimeException('Unknown Domains migration: '.$name));
            $owners = array_replace($owners, self::owners($step->schemas()));
        }
        ksort($owners); return $owners;
    }

    private static function owners(array $schemas): array
    {
        $owners = [];
        foreach ($schemas as $schema) { foreach ($schema::tables() as $table) { $owners[$table] = $schema; } }
        ksort($owners); return $owners;
    }

    /** Identify the shipped package, or the schema definitions when installing directly from source. */
    public static function version(): string
    {
        $root = dirname(__DIR__);
        if (is_file($root.'/manifest.json')) {
            return hash_file('sha256', $root.'/manifest.json') ?: throw new \RuntimeException('Cannot read the Domains package manifest.');
        }

        $files = array_values(self::migrations());
        $classes = [self::class, Verification::class, TableSchema::class, SchemaVerifier::class, SchemaChange::class, ...self::SCHEMAS, ...self::BASELINE_SCHEMAS];
        foreach (array_unique($classes) as $class) {
            $files[] = (new \ReflectionClass($class))->getFileName();
        }
        $hash = hash_init('sha256');
        foreach ($files as $file) {
            if (!hash_update_file($hash, $file)) {
                throw new \RuntimeException('Cannot read the Domains schema definition.');
            }
        }
        return hash_final($hash);
    }
}
