<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\ReadDeferred, CurlGroup};

/** One monotonic deadline shared by pacing, coalescing and every read in a cart batch. */
final class CheckoutRefreshBudget
{
    private readonly int $until;
    public function __construct() { $this->until = hrtime(true) + 15000000000; }
    public function remainingMilliseconds(): int
    {
        $remaining = (int) floor(($this->until - hrtime(true)) / 1000000);
        if ($remaining < 1) { throw new CheckoutRefreshTimeout; }
        return $remaining;
    }
    /** Runs a guarded read again after our own pacing delay. A deferred read was never sent, and its reservation has
     * unwound, so the whole read is repeated and no guard is skipped. */
    public function paced(\Closure $read): mixed
    {
        while (true) {
            try { return $read(); }
            catch (ReadDeferred $deferred) { $this->wait($deferred->retryAfterMicros ?? throw $deferred); }
        }
    }
    private function wait(int $microseconds): void
    {
        if ($microseconds > $this->remainingMilliseconds() * 1000) { throw new CheckoutRefreshTimeout; }
        CurlGroup::pause($microseconds);
        $this->remainingMilliseconds();
    }
}
