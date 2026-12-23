<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Settings;

use Illuminate\Support\Facades\DB;

/** Site-wide choices, such as pricing, DNS and the renewal rules: one owned row, which is also their lock. Values are stored as JSON. */
final class BusinessSetting
{
    private ?array $snapshot = null;

    /** Keep even an absent row for this request or job. Transaction snapshots never enter or reuse the memo. */
    private static function read(bool $lock): array
    {
        if ($lock) { return (array) self::lock(); }
        $scope = DB::transactionLevel() > 0 ? new self : app(self::class);
        return $scope->snapshot ??= (array) self::choices()->first(array_keys(SettingsInventory::BUSINESS));
    }

    private static function choices(): \Illuminate\Database\Query\Builder
    { return DB::table('domains_business_choices')->where('id', 1); }

    /** Returns the row as read under its lock: the current values, not the transaction's earlier snapshot. */
    public static function lock(): object
    {
        if (DB::transactionLevel() === 0) { throw new \LogicException('Global choices require a transaction.'); }
        app()->forgetInstance(self::class);
        DB::table('domains_business_choices')->insertOrIgnore(['id' => 1]);
        return self::choices()->lockForUpdate()->sole();
    }

    /** Null when unset; otherwise the decoded value, which is null when the saved bytes cannot be read. */
    public static function row(string $choice, bool $lock = false): ?object
    {
        if (!isset(SettingsInventory::BUSINESS[$choice])) { throw new \LogicException('Unknown business choice.'); }
        $raw = self::read($lock)[$choice] ?? null;
        return $raw === null ? null : (object) ['value' => json_decode((string) $raw, true)];
    }

    /** The saved choice, its default when unset, or null when the saved bytes cannot be read. */
    public static function value(string $choice, bool $lock = false): mixed
    {
        $row = self::row($choice, $lock);
        return $row === null ? SettingsInventory::BUSINESS[$choice]['default'] : $row->value;
    }

    public static function saveLocked(string $choice, mixed $value): void
    {
        self::row($choice, true);
        self::choices()->update([$choice => json_encode($value, JSON_THROW_ON_ERROR)]);
    }

    /** DNS changes do not invalidate a pricing review. */
    public static function stamp(bool $lock = false): array
    {
        $row = self::read($lock);
        return $row === [] ? [] : [
            SettingsInventory::PRICING_RULE => $row[SettingsInventory::PRICING_RULE],
            SettingsInventory::CARD_FEE => $row[SettingsInventory::CARD_FEE],
        ];
    }
}
