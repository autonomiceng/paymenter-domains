<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Operations\Work;

use Paymenter\Extensions\Servers\Domains\Installation\{Baseline, TableSchema};

final class RuntimeSchema extends TableSchema
{
    protected static function definitions(): array
    { return Baseline\RuntimeSchema::definitions(); }
}
