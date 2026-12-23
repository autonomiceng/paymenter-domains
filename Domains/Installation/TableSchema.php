<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Installation;

use Illuminate\Support\Facades\Schema;

/**
 * A feature's table definitions; Registry orders them and Verification checks them. A feature returns its Baseline
 * class's definitions until it changes a table; then it writes its own in full and ships a SchemaChange.
 */
abstract class TableSchema
{
    abstract protected static function definitions(): array;

    public static function tables(): array
    {
        return array_keys(static::definitions());
    }

    public static function install(): void
    {
        $definitions = static::definitions();
        $owned = Installer::recovering();
        self::requireWhole(array_keys($definitions), $owned);
        foreach ($definitions as $table => $definition) {
            if (!Schema::hasTable($table)) {
                Schema::create($table, $definition);
            }
        }
        // The owning fresh install's baseline migration verifies every registered table once, after all are created.
        if (!$owned) {
            static::verify();
        }
    }

    /** Outside owned recovery, refuse a partial retained schema before creating any tables. */
    protected static function requireWhole(array $tables, bool $owned): void
    {
        $present = array_filter($tables, Schema::hasTable(...));
        if ($present && count($present) !== count($tables) && !$owned) {
            throw new \RuntimeException('Partial retained Domains schema.');
        }
    }

    public static function verify(): void
    {
        foreach (static::definitions() as $table => $definition) {
            SchemaVerifier::verify($table, $definition);
        }
    }

    public static function verifyTable(string $table): void
    { SchemaVerifier::verify($table, static::definitions()[$table] ?? throw new \LogicException('Unknown Domains table: '.$table)); }
}
