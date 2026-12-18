<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

final class StaffTime
{
    private const TIME = 'M j, Y, g:i A';

    public static function day(string|DateTimeInterface|null $date): ?string
    { return ($date instanceof DateTimeInterface ? $date : self::calendarDay($date))?->format('M j, Y'); }

    /** "Due <day>" for a payable invoice, with past due beside the day once it has passed (UTC calendar days). */
    public static function due(string|DateTimeInterface $due, DateTimeImmutable $now): string
    { return 'Due '.self::day($due).(\Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar::passed(self::calendarDay($due)?->format('Y-m-d'), $now) ? ', past due' : ''); }

    public static function calendarDay(string|DateTimeInterface|null $date, ?DateTimeZone $zone = null): ?DateTimeInterface
    {
        $value = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : substr((string) $date, 0, 10);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
        return $day !== false && $day->format('Y-m-d') === $value ? $day : null;
    }

    public static function utc(int|DateTimeInterface $at): string
    { return gmdate(self::TIME, $at instanceof DateTimeInterface ? $at->getTimestamp() : $at).' UTC'; }

    public static function at(int|DateTimeInterface $at): string
    { return self::local($at instanceof DateTimeInterface ? $at->getTimestamp() : $at)->format(self::TIME.' T'); }

    public static function local(int $at): DateTimeImmutable
    {
        $zone = config('domains.time_zone') ?: config('app.timezone');
        $zone = is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC';
        return (new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone($zone));
    }
}
