<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Installation;

use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;

/** Holdings, registrar accounts, complimentary customers and site-wide choices. */
final class FoundationSchema extends TableSchema
{
    protected static function definitions(): array
    { return Baseline\FoundationSchema::definitions(); }

    /**
     * Fixtures and commerce install the holding, operation and allocation schemas in one call. The inventories
     * are checked together before any table is created.
     */
    public static function install(): void
    {
        self::requireWhole([...self::tables(), ...OperationSchema::tables()], Installer::recovering());
        parent::install();
        OperationSchema::install();
    }
}
