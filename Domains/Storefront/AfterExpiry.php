<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront;

use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RestoreCost;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, SalesPolicy};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\{ReminderDelivery, ReminderSchedules};

/** The facts about expired domains on the price list and the domain pages: each TLD's restore fee with one year of renewal and when expiry emails go out. */
final class AfterExpiry
{
    /** Beside every restore fee, whichever registrar it comes from. */
    public const INCLUDES = 'Includes a one-year renewal.';
    /** The same fact in a sentence of its own. */
    public const RESTORES = 'The restore fee includes a one-year renewal.';

    /** What this customer pays to restore the domain at the registrar that holds it, tax included like the renewal price
     * on the same page. Null for a domain we don't bill or may not hold, and when the fee can't be worked out. */
    public static function fee(Domain $d): ?string
    {
        $user = $d->service?->user;
        if ($d->status !== 'active' || $d->price_mode !== 'standard' || $user === null || $d->service->currency_code !== 'USD' || DepartureChecks::suspected($d)) { return null; }
        $fee = RestoreCost::totals(collect([$d->tld => (int) $d->server_id]))[$d->tld] ?? null;
        return $fee === null ? null : MoneyDisplay::charge(NativeDomainGuard::gross($fee, HoldingNativeLocks::tax($user)));
    }

    /** The "?" beside a renewal price, before redemption. */
    public static function help(string $fee): string { return 'In redemption, the restore fee is '.$fee.' including a one-year renewal.'; }

    /** @param list<string> $endings @return array{fees: array<string, string>, emails: ?array{list<int>, list<int>}} */
    public static function read(array $endings): array
    {
        $sellers = SalesPolicy::whereIn('tld', $endings)->pluck('server_id', 'tld')->filter();
        return ['fees' => array_map(MoneyDisplay::charge(...), RestoreCost::totals($sellers)),
            'emails' => ReminderDelivery::emailsEveryone() ? self::days($sellers->unique()->values()->all()) : null];
    }

    /** The days before and after expiry that every account sends on, so they are true for each TLD. Two empty lists when
     * all send before and after but share no days on a side, null when one of them doesn't. */
    private static function days(array $servers): ?array
    {
        $before = $after = [];
        foreach ($servers as $server) {
            $schedule = ReminderSchedules::read($server);
            // Day 0 sends on the expiry day itself, neither before nor after it.
            $sent = static fn (string $days) => $schedule->enabled ? array_filter(ReminderSchedules::storedDays($days) ?? []) : [];
            $before[] = $schedule ? $sent($schedule->before_days) : []; $after[] = $schedule ? $sent($schedule->after_days) : [];
        }
        $shared = array_map(static fn (array $days) => $days ? array_values(array_intersect(...$days)) : [], [$before, $after]);
        if (!in_array([], $shared, true)) { return $shared; }
        if ($servers && !in_array([], [...$before, ...$after], true)) { return [[], []]; }
        return $shared === [[], []] ? null : $shared;
    }
}
