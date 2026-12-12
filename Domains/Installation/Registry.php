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
use Paymenter\Extensions\Servers\Domains\Services\{FoundationSchema,NativeIntentSchema,ObservationSchema,
    RuntimeSchema,
    UserDeletionSchema};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\PublicQuotaSchema;

/** The one ordered list of feature-owned table definitions and the identity of the code that defines them. */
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
    /**
     * The shape the baseline migration creates. Until the launch release it is the current shape. At launch it is
     * frozen (docs/release-runbook.md); after that a change to SCHEMAS ships as a SchemaChange migration.
     */
    public const BASELINE_SCHEMAS = self::SCHEMAS;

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
