<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Access;

use Illuminate\Support\Facades\DB;

/** Local display reads shared by the account page and its action visibility callbacks. */
final class AccountPageReads
{
    private array $values = [];

    public static function begin(): void
    {
        request()->attributes->set(self::class, new self);
    }

    public static function end(): void
    {
        request()->attributes->remove(self::class);
    }

    /** Cache only during Blade rendering. Actions, workers and locked checks read fresh evidence. */
    public static function get(string $source, string|int $key, \Closure $read): mixed
    {
        $cache = app()->bound('request') ? request()->attributes->get(self::class) : null;
        if (!$cache instanceof self || DB::transactionLevel() > 0) {
            return $read();
        }
        if (!array_key_exists($key, $cache->values[$source] ?? [])) {
            $cache->values[$source][$key] = $read();
        }
        return $cache->values[$source][$key];
    }
}
