<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Audit;

use Paymenter\Extensions\Servers\Domains\Installation\{Baseline, TableSchema};

final class EventSchema extends TableSchema
{
    protected static function definitions(): array
    { return Baseline\EventSchema::definitions(); }
}
