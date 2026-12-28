<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SettingsInventory};

/** Shared read-only calendar for native billing and adoption review. */
final class BillingCalendar
{
    public const DEFAULT_ISSUE = SettingsInventory::BUSINESS[SettingsInventory::INVOICE_DAYS]['default']['issue'];
    public const DEFAULT_DUE = SettingsInventory::BUSINESS[SettingsInventory::INVOICE_DAYS]['default']['due'];
    /** Every registrar still takes a renewal on a due day this early, in any store zone. */
    public const MIN_DUE = 3;
    public const MAX_ISSUE = 365;
    public const INVALID_TIMING='Invalid renewal timing.';
    public const INVALID='Valid billing calendar required.';

    /** The site's invoice days. Days that can't be read or used are refused, never repaired. @return array{issue:int, due:int} */
    public static function timing(): array
    {
        $days = BusinessSetting::value(SettingsInventory::INVOICE_DAYS);
        if (!is_int($days['issue'] ?? null) || !is_int($days['due'] ?? null)) { throw new \DomainException(self::INVALID_TIMING); }
        self::requireTiming($days['issue'], $days['due']);
        return ['issue' => $days['issue'], 'due' => $days['due']];
    }
    public static function dates(\DateTimeImmutable $expiry, int $issue = self::DEFAULT_ISSUE, int $due = self::DEFAULT_DUE): array
    {
        self::requireTiming($issue, $due);
        return ['expiry' => $expiry->format('Y-m-d'), 'issue' => self::shift($expiry, -$issue),
            'due' => self::shift($expiry, -$due)];
    }
    public static function requireTiming(int $issue, int $due): void
    { if ($issue <= $due || $due < self::MIN_DUE || $issue > self::MAX_ISSUE) { throw new \DomainException(self::INVALID); } }

    /** Late issue preserves the configured notice up to one week. On-time bills keep their due day. */
    public static function scheduled(array $dates, string $registrar, \DateTimeImmutable $now, bool $complimentary): ?array
    {
        if ($complimentary) { return self::reached($dates['due'], $now) ? null : $dates; }
        $issue = new \DateTimeImmutable($dates['issue'], $now->getTimezone());
        $due = new \DateTimeImmutable($dates['due'], $now->getTimezone());
        $notice = min(7, $issue->diff($due)->days);
        $dates['due'] = max($dates['due'], self::shift($now, $notice));
        return $dates['due'] <= self::last($registrar, $dates['expiry'], $now->getTimezone()) ? $dates : null;
    }

    /** The last whole day a new ordinary renewal can be ordered: before expiry, and while its registrar still takes one. */
    public static function lastDay(Domain $d, \DateTimeZone $zone): string
    {
        return self::last($d->registrar_key, $d->provider_expires_at->format('Y-m-d'), $zone);
    }

    private static function last(string $registrar, string $expiry, \DateTimeZone $zone): string
    {
        $until = RegistrarRegistry::renewalUntil($registrar, $expiry)->setTimezone($zone);
        return min(self::shift(new \DateTimeImmutable($expiry, $zone), -1), self::shift($until, -1));
    }

    public static function shift(\DateTimeImmutable $day, int $days): string
    { return $day->modify(sprintf('%+d days', $days))->format('Y-m-d'); }

    /** Billing compares the clock's local date with confirmed or frozen dates. */
    public static function reached(?string $day, \DateTimeImmutable $now): bool
    { return $day !== null && $day <= $now->format('Y-m-d'); }

    public static function passed(?string $day, \DateTimeImmutable $now): bool
    { return $day !== null && $day < $now->format('Y-m-d'); }

    /** Compare the holding expiry label with the current UTC day. */
    public static function daysLeft(?string $expiry, \DateTimeImmutable $now): ?int
    {
        if ($expiry === null) { return null; }
        $today = $now->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        return (int) $today->diff(new \DateTimeImmutable($expiry, $today->getTimezone()))->format('%r%a');
    }

    public static function expiryWarning(?int $days): bool { return $days !== null && $days >= 0 && $days <= 30; }
}
