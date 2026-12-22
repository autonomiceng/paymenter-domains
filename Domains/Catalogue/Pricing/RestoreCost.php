<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;

use App\Models\{Server, Setting};
use Paymenter\Extensions\Servers\Domains\Catalogue\Retail;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{SettingsInventory, StaffSettingsReview};

/** What each registrar account is charged to restore an expired domain, before the renewal, and the customer's fee for it. */
final class RestoreCost
{
    public const KEY = SettingsInventory::RESTORE_COST;
    public const INVALID = 'Enter an amount from 0.01 to 10000 with at most two decimal places, or leave it empty.';

    public static function read(int $server): ?string { return self::costs([$server])[$server]; }

    /** One read for all accounts. Null is not set. @return array<int, ?string> */
    private static function costs(array $servers): array
    {
        $saved = Setting::where('settingable_type', (new Server)->getMorphClass())
            ->whereIn('settingable_id', $servers)->where('key', self::KEY)->get()->pluck('value', 'settingable_id');
        $costs = [];
        foreach ($servers as $server) { $costs[$server] = self::validate($saved[$server] ?? null); }
        return $costs;
    }

    /** The customer's one-time fee by account: the cost through Default pricing. Null is not set. @return array<int, ?string> */
    public static function fees(array $servers): array
    {
        try { $rule = (new PricingRules)->defaultRule(); $costs = self::costs($servers); }
        catch (\DomainException|\InvalidArgumentException) { return array_fill_keys($servers, null); }
        return array_map(static fn (?string $cost) => self::fee($cost, $rule), $costs);
    }

    public static function fee(?string $cost, array $rule): ?string
    {
        try { return $cost === null ? null : Retail::marked($cost, $rule); }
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
            $settings->updateOrCreate(['key' => self::KEY], ['value' => $cost, 'type' => 'string', 'encrypted' => false]);
        });
    }
}
