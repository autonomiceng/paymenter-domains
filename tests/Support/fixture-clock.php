<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

/** The framework instant a native fixture boots at, so migrated rows and snapshots carry the same times in every process. */
const NATIVE_FIXTURE_INSTANT = '2026-10-18T12:00:00Z';

/** Set the framework instant for boot or a scheduled minute. Laravel timestamps and cache expiry use it. */
function nativeFixtureClock(?DateTimeImmutable $at = null): void
{
    Carbon\CarbonImmutable::setTestNow($at ?? new DateTimeImmutable(NATIVE_FIXTURE_INSTANT));
}

/**
 * After the boot, the framework clock reads the test's injected time: the instant of a bound FakeClock, so a test that
 * moves its FakeClock moves Laravel timestamps with it. A test that binds the system clock gets wall time, which its
 * raw time() reads also see. A test may still set its own framework instant.
 */
function nativeFixtureClockFollow(): void
{
    Carbon\CarbonImmutable::setTestNow(static function (): DateTimeInterface {
        $app = Illuminate\Container\Container::getInstance();
        $clock = $app->bound(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class) ? $app->make(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class) : null;
        // The instant is read, not now(): a test that counts its clock's reads sees only product reads. Wall time is read
        // here, not taken from Carbon's argument, which re-parses local wall time in the requested zone and shifts UTC.
        // Either instant is given in the site zone, as the real framework clock gives it.
        $zone = new DateTimeZone(date_default_timezone_get());
        return $clock instanceof Paymenter\Extensions\Servers\Domains\Tests\FakeClock
            ? DateTimeImmutable::createFromInterface($clock->instant)->setTimezone($zone) : new DateTimeImmutable('now', $zone);
    });
}
