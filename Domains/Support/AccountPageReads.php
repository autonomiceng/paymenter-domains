<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Support;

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

    /** The page being built. Null outside one and in a transaction. */
    private static function current(): ?self
    {
        $cache = app()->bound('request') ? request()->attributes->get(self::class) : null;
        return $cache instanceof self && DB::transactionLevel() === 0 ? $cache : null;
    }

    /** Rows a page loads once for all it shows. Null where get() reads fresh, so the caller reads its own. */
    public static function shared(string $source, \Closure $read): mixed
    { return self::current() === null ? null : self::get($source, '', $read); }

    /** Cache only while a page is built, a refusal included. Actions, workers and locked checks read fresh evidence. */
    public static function get(string $source, string|int $key, \Closure $read): mixed
    {
        $cache = self::current();
        if ($cache === null) { return $read(); }
        if (!array_key_exists($key, $cache->values[$source] ?? [])) {
            try { $cache->values[$source][$key] = $read(); } catch (\DomainException $refused) { $cache->values[$source][$key] = $refused; }
        }
        $value = $cache->values[$source][$key];
        return $value instanceof \DomainException ? throw $value : $value;
    }
}
