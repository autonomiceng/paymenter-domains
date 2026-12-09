<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
/** Twenty fast observations, then paced reads forever. No dispatch authority. */
final class ManagementReadRecovery
{
    public static function exhausted(array $a): bool
    { return ($a['management_observation_attempts']??0)>=20||count($a['management_reads']??[])>=20; }
    public static function last(array $a): ?\DateTimeImmutable
    {
        $reads=$a['management_reads']??[];$read=$reads?end($reads):[];
        $at=$a['management_read_at']??$read['at']??$a['dispatch_attempted_at']??null;
        return is_string($at)?new \DateTimeImmutable($at):null;
    }
    public static function reads(Operation $op): array
    { return [...($op->attempt['management_reads']??[]),...(isset($op->attempt['management_recovery_read'])?[$op->attempt['management_recovery_read']]:[])]; }
    public static function latest(Operation $op): array
    { $reads=self::reads($op);return $reads?end($reads):[]; }
}
