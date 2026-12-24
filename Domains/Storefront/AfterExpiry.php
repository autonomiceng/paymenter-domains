<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront;

use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RestoreCost;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, SalesPolicy};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\LateRenewal;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;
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

    /** @param list<string> $endings @return array{late: bool, fees: array<string, string>, emails: ?array{list<int>, list<int>}} late: Late renewal is on and an account that sells one of these endings accepts it. */
    public static function read(array $endings): array
    {
        $sellers = SalesPolicy::whereIn('tld', $endings)->pluck('server_id', 'tld')->filter();
        $accepts = static fn (int $server): bool => rescue(static fn () => LateRenewal::accepted(AccountBindings::binding(Account::where('server_id', $server)->sole())), false, false);
        return ['late' => SiteRules::on('late_renewal') && $sellers->unique()->contains($accepts),
            'fees' => array_map(MoneyDisplay::charge(...), RestoreCost::totals($sellers)),
            'emails' => ReminderDelivery::emailsEveryone() ? self::days($sellers->isNotEmpty()) : null];
    }

    /** The days before and after expiry the site sends on. Null while no reminder goes out, or nothing here is for sale. */
    private static function days(bool $sells): ?array
    {
        $saved = $sells ? ReminderSchedules::read() : null;
        // Day 0 sends on the expiry day itself, neither before nor after it.
        $days = $saved !== null && $saved['enabled'] ? [array_values(array_filter($saved['before'])), array_values(array_filter($saved['after']))] : [[], []];
        return $days === [[], []] ? null : $days;
    }
}
