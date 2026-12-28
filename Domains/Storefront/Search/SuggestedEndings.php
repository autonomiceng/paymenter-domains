<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Search;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;

use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/** The endings a search checks after the typed name, in the order staff saved them. Display only: no price or sale rule. */
final class SuggestedEndings
{
    public const KEY = SettingsInventory::SUGGESTED_ENDINGS;
    public const DEFAULT = SettingsInventory::SITE[self::KEY]['default'];
    /** The most names one search checks, and the most TLDs the list holds: enough to fill nine cards when a few are registered. */
    public const MOST = 14;
    /** The most cards the names under the large one take. */
    public const CARDS = 9;

    /** @return list<string> Staff can save any order, including an empty list. Only the default follows the shop. */
    public static function saved(?array $onSale = null): array
    {
        try {
            $row = self::row()->first();
            if ($row !== null) { return self::normalize(json_decode((string) $row->value, true, 4, JSON_THROW_ON_ERROR)); }
        } catch (\Throwable) { return self::DEFAULT; }
        $onSale ??= self::onSale();
        return array_slice(array_values(array_unique([...array_intersect(self::DEFAULT, $onSale), ...$onSale])), 0, self::MOST);
    }

    /** @return list<string> Registration choices for the settings page, as on the search page. */
    public static function onSale(): array
    {
        return array_column(array_filter(rescue(fn () => app(Storefront::class)->endings(), [], false),
            static fn (array $row) => $row['terms'] !== []), 'tld');
    }

    /** @param array<mixed> $endings as staff typed them, with or without the leading dot */
    public static function save(array $endings): void
    {
        $endings = self::normalize($endings);
        DB::transaction(static function () use ($endings): void {
            $row = self::row()->lockForUpdate()->first() ?? new Setting(['settingable_type' => null, 'settingable_id' => null, 'key' => self::KEY]);
            $row->encrypted = false; $row->type = 'string'; $row->value = json_encode($endings, JSON_THROW_ON_ERROR);
            $row->save();
        });
    }

    /**
     * The ending a name without one is checked at: the first saved ending on sale, else the first ending on sale.
     *
     * @param list<string> $onSale
     */
    public static function first(array $onSale): ?string
    {
        return array_values(array_intersect(self::saved($onSale), $onSale))[0] ?? $onSale[0] ?? null;
    }

    /**
     * The names a search checks: the typed ending, then the saved list in order without repeating it.
     * A saved ending that is not on sale is skipped until it is.
     *
     * @param list<string> $onSale @return list<string>
     */
    public static function checks(array $onSale, string $typed): array
    {
        $order = array_values(array_unique([$typed, ...self::saved($onSale)]));
        return array_slice(array_values(array_intersect($order, $onSale)), 0, self::MOST);
    }

    /**
     * The key of the available name to offer in place of one that is taken: the first in the list's order. Never .co,
     * because it reads as a mistyped .com.
     *
     * @param array<int, string> $available endings by key
     */
    public static function instead(array $available): ?int
    { return array_key_first(array_diff($available, ['co'])); }

    /** @return list<string> */
    private static function normalize(mixed $endings): array
    {
        if (!is_array($endings)) { throw new \InvalidArgumentException('Enter TLDs like .net or .co.uk.'); }
        $out = [];
        foreach ($endings as $ending) {
            $ending = is_string($ending) ? ltrim(strtolower(trim($ending)), '.') : '';
            if (!preg_match('/\A[a-z0-9]+(?:-+[a-z0-9]+)*(?:\.[a-z0-9]+(?:-+[a-z0-9]+)*)*\z/D', $ending) || strlen($ending) > 63) {
                throw new \InvalidArgumentException('Enter TLDs like .net or .co.uk.');
            }
            $out[$ending] = $ending;
        }
        if (count($out) > self::MOST) { throw new \InvalidArgumentException('Pick up to '.self::MOST.' TLDs.'); }
        return array_values($out);
    }

    private static function row(): \Illuminate\Database\Eloquent\Builder
    { return Setting::whereNull('settingable_type')->whereNull('settingable_id')->where('key', self::KEY); }
}
