<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/** Site-wide pricing, card fee and DNS choices share one native settings lock. */
final class BusinessSetting
{
    private const SCOPE = ['settingable_type' => self::class, 'settingable_id' => 0];
    public const LOCK = 'domains_business_choices';

    private static function settings(): \Illuminate\Database\Eloquent\Builder
    { return Setting::where(self::SCOPE); }

    public static function lock(): void
    {
        if (DB::transactionLevel() === 0) { throw new \LogicException('Global choices require a transaction.'); }
        $anchor = self::settings()->where('key', self::LOCK);
        if ($anchor->exists()) {
            $anchor->lockForUpdate()->sole();
        } else {
            self::settings()->toBase()->upsert([self::SCOPE + ['key' => self::LOCK, 'type' => 'string', 'value' => '']],
                ['key', 'settingable_id', 'settingable_type'], ['key']);
        }
    }

    public static function row(string $key, bool $lock = false): ?Setting
    {
        if ($lock) { self::lock(); }
        return self::settings()->where('key', $key)->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    public static function saveLocked(string $key, array|string $value): void
    {
        $row = self::row($key, true) ?? new Setting(self::SCOPE + ['key' => $key]);
        $row->encrypted = false;
        $row->type = is_array($value) ? 'array' : 'string';
        $row->value = $value;
        $row->save();
    }

    /** DNS changes do not invalidate a pricing review. */
    public static function stamp(bool $lock = false): array
    {
        if ($lock) { self::lock(); }
        return self::settings()->whereIn('key', [PricingRules::KEY, CardFee::KEY])->orderBy('key')
            ->when($lock, fn ($q) => $q->lockForUpdate())->toBase()->get(['key', 'type', 'encrypted', 'value'])->all();
    }
}
