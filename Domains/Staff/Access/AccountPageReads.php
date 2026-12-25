<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Access;

use Illuminate\Support\Facades\DB;

/** Local account reads shared by a staff page and its action visibility callbacks, or by one customer page or list. */
final class AccountPageReads
{
    private array $values = [];

    public static function begin(): void
    {
        request()->attributes->set(self::class, new self);
    }

    /** Goes on with the reads of a page already begun. */
    public static function open(): void
    {
        if (!request()->attributes->get(self::class) instanceof self) { self::begin(); }
    }

    public static function end(): void
    {
        request()->attributes->remove(self::class);
    }

    /** One page's reads. Inside another page's, they share that page's. */
    public static function during(\Closure $page): mixed
    {
        if (!app()->bound('request') || request()->attributes->get(self::class) instanceof self) { return $page(); }
        self::begin();
        try { return $page(); } finally { self::end(); }
    }

    /** Cache only while a page is built, a refusal included. Actions, workers and locked checks read fresh evidence. */
    public static function get(string $source, string|int $key, \Closure $read): mixed
    {
        $cache = app()->bound('request') ? request()->attributes->get(self::class) : null;
        if (!$cache instanceof self || DB::transactionLevel() > 0) {
            return $read();
        }
        if (!array_key_exists($key, $cache->values[$source] ?? [])) {
            try { $cache->values[$source][$key] = $read(); } catch (\DomainException $refused) { $cache->values[$source][$key] = $refused; }
        }
        $value = $cache->values[$source][$key];
        return $value instanceof \DomainException ? throw $value : $value;
    }
}
