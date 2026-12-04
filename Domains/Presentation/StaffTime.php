<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

final class StaffTime
{
    private const DAY = 'M j, Y';
    private const TIME = self::DAY.', g:i A';
    public const UTC_24_HOUR = self::DAY.', H:i';
    public const UTC_BALANCE = self::DAY.' H:i';
    public const UTC_RETRY = self::DAY.' \a\t H:i';
    public const UTC_SECONDS = 'Y-m-d H:i:s';

    public static function day(?DateTimeInterface $date, bool $longMonth = false): ?string
    { return $date?->format($longMonth ? 'F j, Y' : self::DAY); }

    public static function calendar(string $date): string
    { return CarbonImmutable::parse(substr($date, 0, 10), 'UTC')->format(self::DAY); }

    public static function calendarDay(string|DateTimeInterface|null $date, ?DateTimeZone $zone = null): ?DateTimeInterface
    {
        $value = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : substr((string) $date, 0, 10);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
        return $day !== false && $day->format('Y-m-d') === $value ? $day : null;
    }

    public static function utcDay(string $date): string
    { return gmdate(self::DAY, strtotime($date.' 00:00:00 UTC')); }

    public static function utc(int|DateTimeInterface $at, string $format = self::TIME): string
    { return gmdate($format, $at instanceof DateTimeInterface ? $at->getTimestamp() : $at).' UTC'; }

    public static function pacificMonthDay(int $at): string
    { return (new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('America/Los_Angeles'))->format('M j'); }

    /** Staff text uses the site's configured zone and includes its abbreviation. */
    public static function at(int $at): string
    { return self::local($at)->format(self::TIME.' T'); }

    public static function local(int $at): DateTimeImmutable
    {
        $zone = config('domains.time_zone') ?: config('app.timezone');
        $zone = is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC';
        return (new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone($zone));
    }
}
