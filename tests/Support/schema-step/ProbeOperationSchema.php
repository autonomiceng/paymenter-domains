<?php
// Test-only current shape for the probe schema step: operations gain one optional column. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Installation;

use Illuminate\Database\Schema\Blueprint;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;

final class ProbeOperationSchema extends TableSchema
{
    protected static function definitions(): array
    {
        $definitions = \Closure::bind(static fn (): array => OperationSchema::definitions(), null, OperationSchema::class)();
        $operations = $definitions['domains_operations'];
        $definitions['domains_operations'] = static function (Blueprint $t) use ($operations): void {
            $operations($t);
            $t->string('probe_note', 64)->nullable();
        };
        return $definitions;
    }
}
