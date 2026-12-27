<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;

use Carbon\Carbon;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LiveReservationLimit;

/** First-use windows. A new UTC row carries forward each count until its own 24 hours end. */
final readonly class CallWindows
{
    private const DAY = 'day_until';
    private const CATALOGUE = 'catalogue_until';

    private function __construct(public int $used, public int $catalogue_used, private int $dayUntil, private int $catalogueUntil) {}

    /** Use the same wall clock as the minute throttle, also on a first login with no bound account. */
    public static function day(): string { return Carbon::now('UTC')->toDateString(); }

    public static function read(?object $row): self
    {
        $now = Carbon::now()->getTimestamp();
        $times = $row ? json_decode($row->call_counts, true, flags: JSON_THROW_ON_ERROR) : [];
        $day = $row ? ($times[self::DAY] ?? null) : 0;
        $catalogue = $row ? ($times[self::CATALOGUE] ?? null) : 0;
        if (!is_int($day) || !is_int($catalogue) || ($row && ($day < 1 || ($row->catalogue_used && $catalogue < 1)))) {
            throw new LiveReservationLimit;
        }
        return new self($day > $now ? (int)$row->used : 0, $catalogue > $now ? (int)$row->catalogue_used : 0,
            $day > $now ? $day : $now + 86400, $catalogue > $now ? $catalogue : 0);
    }

    public function counters(bool $catalogue): array
    {
        return ['used'=>$this->used, 'catalogue_used'=>$this->catalogue_used,
            'call_counts'=>json_encode([self::DAY=>$this->dayUntil,
                self::CATALOGUE=>$this->catalogueUntil ?: ($catalogue ? Carbon::now()->getTimestamp() + 86400 : 0)], JSON_THROW_ON_ERROR)];
    }
}
