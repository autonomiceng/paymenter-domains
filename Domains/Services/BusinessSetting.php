<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;

use Illuminate\Support\Facades\DB;

/** Site-wide pricing, card fee and DNS choices: one owned row, which is also their lock. Values are stored as JSON. */
final class BusinessSetting
{
    private const CHOICES = ['pricing_rule', 'card_fee', 'site_dns_template', 'dns_template_revision'];

    private static function choices(): \Illuminate\Database\Query\Builder
    { return DB::table('domains_business_choices')->where('id', 1); }

    /** Returns the row as read under its lock: the current values, not the transaction's earlier snapshot. */
    public static function lock(): object
    {
        if (DB::transactionLevel() === 0) { throw new \LogicException('Global choices require a transaction.'); }
        DB::table('domains_business_choices')->insertOrIgnore(['id' => 1]);
        return self::choices()->lockForUpdate()->sole();
    }

    /** Null when unset; otherwise the decoded value, which is null when the saved bytes cannot be read. */
    public static function row(string $choice, bool $lock = false): ?object
    {
        if (!in_array($choice, self::CHOICES, true)) { throw new \LogicException('Unknown business choice.'); }
        $raw = $lock ? self::lock()->{$choice} : self::choices()->value($choice);
        return $raw === null ? null : (object) ['value' => json_decode((string) $raw, true)];
    }

    public static function saveLocked(string $choice, array|string $value): void
    {
        self::row($choice, true);
        self::choices()->update([$choice => json_encode($value, JSON_THROW_ON_ERROR)]);
    }

    /** DNS changes do not invalidate a pricing review. */
    public static function stamp(bool $lock = false): array
    {
        $row = $lock ? self::lock() : self::choices()->first();
        return $row === null ? [] : ['pricing_rule' => $row->pricing_rule, 'card_fee' => $row->card_fee];
    }
}
