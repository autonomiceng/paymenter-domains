<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Holding\Identity;

use Paymenter\Extensions\Servers\Domains\Installation\{Baseline, TableSchema};

final class UserDeletionSchema extends TableSchema
{
    public const TABLE='domains_user_deletions';

    protected static function definitions(): array
    { return Baseline\UserDeletionSchema::definitions(); }
}
