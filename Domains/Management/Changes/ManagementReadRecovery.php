<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
/** Twenty fast observations, then paced reads forever. No dispatch authority. */
final class ManagementReadRecovery
{
    public static function reads(Operation $op): array
    { return $op->managementAttempt()?->allReads() ?? []; }
    public static function latest(Operation $op): array
    { $reads=self::reads($op);return $reads?end($reads):[]; }
}
