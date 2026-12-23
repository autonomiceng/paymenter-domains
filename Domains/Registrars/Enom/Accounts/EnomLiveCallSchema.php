<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;

use Paymenter\Extensions\Servers\Domains\Installation\{Baseline, TableSchema};

final class EnomLiveCallSchema extends TableSchema
{
    public const TABLE = 'domains_enom_live_calls';

    protected static function definitions(): array
    { return Baseline\EnomLiveCallSchema::definitions(); }
}
