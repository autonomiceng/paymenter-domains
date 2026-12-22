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
    /** @param list<string> $endings @return array{fees: array<string, ?string>, emails: ?string} */
    public static function read(array $endings): array
    {
        $sellers = SalesPolicy::whereIn('tld', $endings)->pluck('server_id', 'tld');
        $servers = $sellers->filter()->unique()->values()->all();
        $fees = RestoreCost::fees($servers);
        $shown = static fn (?int $server) => ($fee = $fees[$server] ?? null) === null ? null : MoneyDisplay::charge($fee);
        return ['fees' => $sellers->map($shown)->all(), 'emails' => self::emails($servers)];
    }

    /** The days every account sends on, so the line is true for each TLD. Null when they share none. */
    private static function emails(array $servers): ?string
    {
        $shared = null;
        foreach ($servers as $server) {
            $schedule = ReminderSchedules::read($server);
            $days = $schedule?->enabled
                ? [ReminderSchedules::storedDays($schedule->before_days) ?? [], ReminderSchedules::storedDays($schedule->after_days) ?? []]
                : [[], []];
            $shared = $shared === null ? $days
                : [array_values(array_intersect($shared[0], $days[0])), array_values(array_intersect($shared[1], $days[1]))];
        }
        return ReminderSchedules::describe(...($shared ?? [[], []]));
    }
}
