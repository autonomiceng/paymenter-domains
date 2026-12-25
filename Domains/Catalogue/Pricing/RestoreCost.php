<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;

use App\Models\{Server, Setting};
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Catalogue\{OfferState, Retail};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{SettingsInventory, StaffSettingsReview};

/** What a registrar charges to restore an expired domain, and what the customer pays for it with one year of renewal.
 * The registrar's own cost for a TLD comes from the price sync or its driver. The account's setting covers the others. */
final class RestoreCost
{
    public const KEY = SettingsInventory::RESTORE_COST;

    public static function read(int $server): string { return self::costs(self::registrars([$server]))[$server]; }

    /** @return array<int, array> server ID => Offers::restore */
    private static function registrars(array $servers): array
    { return array_map(Offers::restore(...), Account::whereIn('server_id', $servers)->pluck('registrar_key', 'server_id')->all()); }

    /** One read for all accounts. @return array<int, string> */
    private static function costs(array $registrars): array
    {
        $saved = Setting::where('settingable_type', (new Server)->getMorphClass())
            ->whereIn('settingable_id', array_keys($registrars))->where('key', self::KEY)->get()->pluck('value', 'settingable_id');
        $costs = [];
        foreach ($registrars as $server => ['default' => $default]) { $costs[$server] = self::validate($saved[$server] ?? null, $default) ?? $default; }
        return $costs;
    }

    /** What each registrar charges: its own cost for the TLD, or the account's setting.
     * @return \Closure(int, string): ?string by server ID and TLD */
    public static function charges(array $servers, Collection $tlds, ?array $registrars = null): \Closure
    {
        $costs = self::costs($registrars ??= self::registrars($servers)); $own = [];
        $saved = OfferState::query('domains_prices')->whereIn('server_id', $servers)->whereIn('tld', $tlds)
            ->where(['action' => 'restore', 'term' => 1, 'currency' => 'USD', 'cost_enabled' => true])->get();
        foreach ($saved as $price) { $own[$price->server_id][$price->tld] = OfferState::savedCost($price)?->total; }
        return static fn (int $server, string $tld): ?string => $own[$server][$tld] ?? $registrars[$server]['costs'][$tld] ?? $costs[$server] ?? null;
    }

    /** The customer's total by TLD, always with one year of renewal. A TLD whose total can't be worked out is left out.
     * @param Collection<string, int> $sellers TLD => server ID @return array<string, string> */
    public static function totals(Collection $sellers): array
    {
        $servers = $sellers->unique()->values()->all(); $renewals = [];
        try { $rule = (new PricingRules)->markupRule(); $registrars = self::registrars($servers); $charge = self::charges($servers, $sellers->keys(), $registrars); }
        catch (\DomainException|\InvalidArgumentException) { return []; }
        foreach (OfferState::query('domains_tlds')->whereIn('server_id', $servers)->whereIn('tld', $sellers->keys())->get() as $row) {
            $renewals[$row->server_id][$row->tld] = OfferState::money($row->catalogue_retained_annual_retail, 2);
        }
        return $sellers->map(static function (int $server, string $tld) use ($registrars, $charge, $renewals, $rule): ?string {
            if (!isset($registrars[$server])) { return null; } // No registrar account on that server.
            $fee = self::fee($charge($server, $tld), $rule);
            if ($fee === null || $registrars[$server]['includes_year']) { return $fee; }
            $renewal = $renewals[$server][$tld] ?? null;
            return $renewal === null ? null : PricingRule::decimal(PricingRule::units($fee, 2) + PricingRule::units($renewal, 2));
        })->filter()->all();
    }

    /** The registrar's cost through Default pricing. */
    public static function fee(string $cost, array $rule): ?string
    {
        try { return Retail::marked($cost, $rule); }
        catch (\InvalidArgumentException) { return null; }
    }

    /** An entered amount in dollars and cents, or null when left empty. */
    public static function validate(mixed $value, string $default): ?string
    {
        if ($value === null || $value === '') { return null; }
        try { $minor = is_scalar($value) ? PricingRule::units((string) $value, 2) : 0; }
        catch (\InvalidArgumentException) { $minor = 0; }
        if ($minor < 1 || $minor > 1000000) { throw new \DomainException('Enter 0.01 to 10000 with up to two decimal places, or leave the field blank to use $'.$default.'.'); }
        return PricingRule::decimal($minor);
    }

    public static function save(StaffSettingsReview $review, array $data): void
    {
        $review->local(static function () use ($review, $data): void {
            if ($review->action !== 'restore_cost' || $review->tldId !== null) { throw new \DomainException('Account restore cost review required.'); }
            $cost = self::validate($data['cost'] ?? null, self::registrars([$review->serverId])[$review->serverId]['default']);
            $settings = Server::whereKey($review->serverId)->lockForUpdate()->firstOrFail()->settings();
            if ($cost === null) { $settings->where('key', self::KEY)->delete(); return; }
            // The review records the change. Paymenter's audit log would show the amount to staff who can't see costs.
            Setting::withoutAuditing(static fn () => $settings->updateOrCreate(['key' => self::KEY], ['value' => $cost, 'type' => 'string', 'encrypted' => false]));
        });
    }
}
