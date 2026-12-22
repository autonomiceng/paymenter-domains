<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront;

use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RestoreCost;
use Paymenter\Extensions\Servers\Domains\Models\SalesPolicy;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules;

/** The price list's facts about expired domains, read per registrar account and never per TLD. */
final class AfterExpiry
{
    /** @param list<string> $endings @return array{fees: array<string, ?string>, emails: array{days: ?string, undated: bool}} */
    public static function read(array $endings): array
    {
        $sellers = SalesPolicy::whereIn('tld', $endings)->pluck('server_id', 'tld');
        $servers = $sellers->filter()->unique()->values()->all();
        $fees = RestoreCost::fees($servers);
        $shown = static fn (?int $server) => ($fee = $fees[$server] ?? null) === null ? null : MoneyDisplay::charge($fee);
        return ['fees' => $sellers->map($shown)->all(), 'emails' => self::emails($servers)];
    }

    /** The days every account sends on, so the line is true for each TLD. Undated when all send but share no days. @return array{days: ?string, undated: bool} */
    private static function emails(array $servers): array
    {
        $before = $after = [];
        foreach ($servers as $server) {
            $schedule = ReminderSchedules::read($server);
            $before[] = $schedule?->enabled ? ReminderSchedules::storedDays($schedule->before_days) ?? [] : [];
            $after[] = $schedule?->enabled ? ReminderSchedules::storedDays($schedule->after_days) ?? [] : [];
        }
        $shared = static fn (array $days) => $days ? array_values(array_intersect(...$days)) : [];
        [$sharedBefore, $sharedAfter] = [$shared($before), $shared($after)];
        $undated = $servers && (!$sharedBefore || !$sharedAfter) && !in_array([], [...$before, ...$after], true);
        return ['days' => $undated ? null : ReminderSchedules::describe($sharedBefore, $sharedAfter), 'undated' => $undated];
    }
}
