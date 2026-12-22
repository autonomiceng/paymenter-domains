<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;

use App\Models\{Server, Setting};
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Catalogue\{OfferState, Retail};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{SettingsInventory, StaffSettingsReview};

/** What a registrar charges to restore an expired domain, before the renewal, and the customer's fee for it.
 * The registrar's own price for a TLD comes from the price sync. The account's setting covers TLDs without one. */
final class RestoreCost
{
    public const KEY = SettingsInventory::RESTORE_COST;
    public const DEFAULT = '250.00';
    public const INVALID = 'Enter 0.01 to 10000 with up to two decimal places, or leave the field blank to use $'.self::DEFAULT.'.';

    public static function read(int $server): string { return self::costs([$server])[$server]; }

    /** One read for all accounts. @return array<int, string> */
    private static function costs(array $servers): array
    {
        $saved = Setting::where('settingable_type', (new Server)->getMorphClass())
            ->whereIn('settingable_id', $servers)->where('key', self::KEY)->get()->pluck('value', 'settingable_id');
        $costs = [];
        foreach ($servers as $server) { $costs[$server] = self::validate($saved[$server] ?? null) ?? self::DEFAULT; }
        return $costs;
    }

    /** The customer's one-time fee by TLD, or none while Default pricing can't be read.
     * @param Collection<string, int> $sellers TLD => server ID @return array<string, string> */
    public static function fees(Collection $sellers): array
    {
        $servers = $sellers->unique()->values()->all(); $own = [];
        try { $rule = (new PricingRules)->defaultRule(); $costs = self::costs($servers); }
        catch (\DomainException|\InvalidArgumentException) { return []; }
        $saved = OfferState::query('domains_prices')->whereIn('server_id', $servers)->whereIn('tld', $sellers->keys())
            ->where(['action' => 'restore', 'term' => 1, 'currency' => 'USD', 'cost_enabled' => true])->get();
        foreach ($saved as $price) { $own[$price->server_id][$price->tld] = OfferState::savedCost($price)?->total; }
        return $sellers->map(static fn (int $server, string $tld) => self::fee($own[$server][$tld] ?? $costs[$server], $rule))->filter()->all();
    }

    public static function fee(string $cost, array $rule): ?string
    {
        try { return Retail::marked($cost, $rule); }
        catch (\InvalidArgumentException) { return null; }
    }

    /** An entered amount in dollars and cents, or null when left empty. */
    public static function validate(mixed $value): ?string
    {
        if ($value === null || $value === '') { return null; }
        try { $minor = is_scalar($value) ? PricingRule::units((string) $value, 2) : 0; }
        catch (\InvalidArgumentException) { $minor = 0; }
        if ($minor < 1 || $minor > 1000000) { throw new \DomainException(self::INVALID); }
        return PricingRule::decimal($minor);
    }

    public static function save(StaffSettingsReview $review, array $data): void
    {
        $review->local(static function () use ($review, $data): void {
            if ($review->action !== 'restore_cost' || $review->tldId !== null) { throw new \DomainException('Account restore cost review required.'); }
            $cost = self::validate($data['cost'] ?? null);
            $settings = Server::whereKey($review->serverId)->lockForUpdate()->firstOrFail()->settings();
            if ($cost === null) { $settings->where('key', self::KEY)->delete(); return; }
            // The review records the change. Paymenter's audit log would show the amount to staff who can't see costs.
            Setting::withoutAuditing(static fn () => $settings->updateOrCreate(['key' => self::KEY], ['value' => $cost, 'type' => 'string', 'encrypted' => false]));
        });
    }
}
