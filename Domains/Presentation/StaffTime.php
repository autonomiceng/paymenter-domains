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
    { return gmdate(self::TIME, $at instanceof DateTimeInterface ? $at->getTimestamp() : $at).' UTC'; }

    /** A moment as staff read it, zone named: "Nov 1, 2026, 9:12 AM PST". */
    public static function at(int|DateTimeInterface $at): string
    { return self::shown($at instanceof DateTimeInterface ? $at->getTimestamp() : $at)->format(self::TIME.' T'); }

    /**
     * A moment to print with its zone. A host can show times in the reader's own zone: `domains.display_zone` is a
     * callable that returns one, or null. One that fails counts as null. It never decides anything: what is due, and the day something counts for, is zone()'s.
     */
    public static function shown(int $at): DateTimeImmutable
    {
        $reader = config('domains.display_zone');
        $zone = is_callable($reader) ? rescue(static fn () => $reader()) : null;
        return is_string($zone) && !str_contains($zone, "\0") && ($known = @timezone_open($zone)) ? self::local($at)->setTimezone($known) : self::local($at);
    }

    /** A moment on the site's calendar. */
    public static function local(int $at): DateTimeImmutable
    { return (new DateTimeImmutable('@'.$at))->setTimezone(self::zone()); }

    /** The site's calendar: what is past due, and which day a moment falls on. A name that is not a time zone reads as UTC. */
    public static function zone(): DateTimeZone
    {
        $zone = config('domains.time_zone') ?: config('app.timezone');
        return new DateTimeZone(is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC');
    }
}
