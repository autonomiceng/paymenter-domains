<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;

/** Shared read-only calendar for native billing and adoption review. */
final class BillingCalendar
{
    public const DEFAULT_ISSUE = SettingsInventory::SERVER[SettingsInventory::ISSUE_DAYS]['default'];
    public const DEFAULT_DUE = SettingsInventory::SERVER[SettingsInventory::DUE_DAYS]['default'];
    /** Every registrar still takes a renewal on a due day this early, in any store zone. */
    public const MIN_DUE = 3;
    public const MAX_ISSUE = 365;
    public const INVALID_TIMING='Invalid renewal timing.';
    public const INVALID='Valid billing calendar required.';

    public static function timing(\Illuminate\Support\Collection $settings): array
    {
        $values = $settings->pluck('value', 'key');
        $issue = self::days($values->get(SettingsInventory::ISSUE_DAYS, self::DEFAULT_ISSUE)); $due = self::days($values->get(SettingsInventory::DUE_DAYS, self::DEFAULT_DUE));
        self::requireTiming($issue, $due); return compact('issue', 'due');
    }
    public static function dates(\DateTimeImmutable $expiry, int $issue = self::DEFAULT_ISSUE, int $due = self::DEFAULT_DUE): array
    {
        self::requireTiming($issue, $due);
        return ['expiry' => $expiry->format('Y-m-d'), 'issue' => self::shift($expiry, -$issue),
            'due' => self::shift($expiry, -$due)];
    }
    public static function requireTiming(int $issue, int $due): void
    { if ($issue <= $due || $due < self::MIN_DUE || $issue > self::MAX_ISSUE) { throw new \DomainException(self::INVALID); } }

    /** The last whole day a new ordinary renewal can be ordered: before expiry, and while its registrar still takes one. */
    public static function lastDay(Domain $d, \DateTimeZone $zone): string
    {
        $until = RegistrarRegistry::renewalUntil($d->registrar_key, $d->provider_expires_at->format('Y-m-d'))->setTimezone($zone);
        return min(self::shift($d->provider_expires_at, -1), self::shift($until, -1));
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

    private static function days(mixed $value): int
    { if (filter_var($value, FILTER_VALIDATE_INT) === false) { throw new \DomainException(self::INVALID_TIMING); } return (int) $value; }
}
