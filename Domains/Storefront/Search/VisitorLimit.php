<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Search;

use Illuminate\Support\Facades\RateLimiter;

/** One place in both existing visitor windows. Return it only if the exchange never started. */
final readonly class VisitorLimit
{
    /** @param array<string,array{int,int}> $windows One minute counter followed by the shared day counter. */
    public function __construct(private array $windows) {}

    public function reserve(): \Closure
    {
        $taken = [];
        try {
            foreach ($this->windows as $key => [$max, $seconds]) {
                // The increment decides even when two tabs both see the last available place.
                if (RateLimiter::tooManyAttempts($key, $max)) { throw $this->refusal(); }
                $count = RateLimiter::increment($key, $seconds);
                $taken[$key] = self::endsAt($key);
                if ($count > $max) { throw $this->refusal(); }
            }
        } catch (\Throwable $error) {
            $this->returnUnused($taken);
            throw $error;
        }
        return fn () => $this->returnUnused($taken);
    }

    private function refusal(): VisitorLimitReached
    {
        $day = array_key_last($this->windows);
        $daily = RateLimiter::tooManyAttempts($day, $this->windows[$day][0]);
        $key = $daily ? $day : array_key_first($this->windows);
        return new VisitorLimitReached(max(1, RateLimiter::availableIn($key)), $daily);
    }

    private static function endsAt(string $key): ?int
    { return ($seconds = RateLimiter::availableIn($key)) > 0 ? now()->getTimestamp() + $seconds : null; }

    private function returnUnused(array $taken): void
    {
        foreach ($taken as $key => $end) {
            if ($end !== null && self::endsAt($key) === $end) { RateLimiter::decrement($key, $this->windows[$key][1]); }
        }
    }
}
