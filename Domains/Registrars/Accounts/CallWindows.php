<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;

use Carbon\Carbon;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CallRefused;

/** The first-use window. A new UTC row carries the count forward until its 24 hours end. */
final readonly class CallWindows
{
    private const DAY = 'day_until';

    private function __construct(public int $used, private int $dayUntil) {}

    /** Use the same wall clock as the minute throttle, also on a first login with no bound account. */
    public static function day(): string { return Carbon::now('UTC')->toDateString(); }

    public static function read(?object $row): self
    {
        $now = Carbon::now()->getTimestamp();
        $times = $row ? json_decode($row->call_counts, true, flags: JSON_THROW_ON_ERROR) : [];
        $day = $row ? ($times[self::DAY] ?? null) : 0;
        if (!is_int($day) || ($row && $day < 1)) {
            throw new CallRefused;
        }
        return new self($day > $now ? (int)$row->used : 0, $day > $now ? $day : $now + 86400);
    }

    /** 'catalogue_until' is read by the version before daily shares, so a shop can go back to it. Remove it once none can. */
    public function counters(): array
    { return ['used'=>$this->used, 'call_counts'=>json_encode([self::DAY=>$this->dayUntil, 'catalogue_until'=>$this->dayUntil], JSON_THROW_ON_ERROR)]; }
}
