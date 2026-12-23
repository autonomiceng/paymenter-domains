<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

final class StaffTime
{
    /** No-break spaces keep a time with its AM or PM and its zone when a line wraps. */
    private const TIME = "M j, Y, g:i\u{a0}A\u{a0}";

    public static function day(string|DateTimeInterface|null $date): ?string
    { return ($date instanceof DateTimeInterface ? $date : self::calendarDay($date))?->format('M j, Y'); }

    /** "Due <day>" for a payable invoice, with past due beside the day once it has passed (pastDue). */
    public static function due(string|DateTimeInterface $due, bool $pastDue): string
    { return 'Due '.self::day($due).($pastDue ? ', past due' : ''); }

    /** The one past-due rule for customers and staff: the due calendar day is before today in zone(). */
    public static function pastDue(string|DateTimeInterface|null $due, DateTimeImmutable $now): bool
    {
        $day = self::calendarDay($due)?->format('Y-m-d');
        return $day !== null && $day < $now->setTimezone(self::zone())->format('Y-m-d');
    }

    public static function calendarDay(string|DateTimeInterface|null $date, ?DateTimeZone $zone = null): ?DateTimeInterface
    {
        $value = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : substr((string) $date, 0, 10);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
        return $day !== false && $day->format('Y-m-d') === $value ? $day : null;
    }

    public static function utc(int|DateTimeInterface $at): string
    { return gmdate(self::TIME, $at instanceof DateTimeInterface ? $at->getTimestamp() : $at).'UTC'; }

    public static function at(int|DateTimeInterface $at): string
    { return self::local($at instanceof DateTimeInterface ? $at->getTimestamp() : $at)->format(self::TIME.'T'); }

    public static function local(int $at): DateTimeImmutable
    { return (new DateTimeImmutable('@'.$at))->setTimezone(self::zone()); }

    /** The zone staff and customers read dates in. A name that is not a time zone reads as UTC. */
    public static function zone(): DateTimeZone
    {
        $zone = config('domains.time_zone') ?: config('app.timezone');
        return new DateTimeZone(is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC');
    }
}
