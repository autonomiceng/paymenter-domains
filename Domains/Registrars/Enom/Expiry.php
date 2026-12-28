<?php
// Adapted from autonomiceng/paymenter-enom 444f31c; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;

use Paymenter\Extensions\Servers\Domains\Data\{DateEvidence, ExpiryPrecision};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ProtocolResult;

final class Expiry
{
    /** Enom can round the same expiry differently across replies. Allow one minute, never a missing term. */
    public static function same(?DateEvidence $a, ?DateEvidence $b): bool
    {
        if (!$a || !$b || $a->precision === ExpiryPrecision::Local || $b->precision === ExpiryPrecision::Local) { return false; }
        if ($a->precision === ExpiryPrecision::Instant && $b->precision === ExpiryPrecision::Instant) {
            return abs((new \DateTimeImmutable($a->value))->getTimestamp() - (new \DateTimeImmutable($b->value))->getTimestamp()) <= 60;
        }
        return self::pacificDay($a) === self::pacificDay($b);
    }

    private static function pacificDay(DateEvidence $expiry): string
    {
        if ($expiry->precision === ExpiryPrecision::Date) { return $expiry->value; }
        return (new \DateTimeImmutable($expiry->value))->setTimezone(new \DateTimeZone('America/Los_Angeles'))->format('Y-m-d');
    }

    public static function read(ProtocolResult $reply, ?string &$issue = null): ?DateEvidence
    {
        $issue = 'missing';
        if ($reply->status !== 'success') { return null; }
        $confirmed = null; $seen = []; $empty = false; $missing = new \stdClass;
        foreach (['registryexpdate', 'domaininfo.registryexpdate', 'expirationdate', 'getdomaininfo.status.expiration',
            'expiration', 'expirydatetime'] as $path) {
            if ($path === 'expirydatetime') {
                $item = OrderCharge::singleItem($reply);
                if (!$item || !array_key_exists($path, $item)) { continue; }
                $value = $item[$path];
            } else {
                $value = $reply->value($path, $missing);
            }
            if ($value === $missing) { continue; }
            $zone = new \DateTimeZone('America/Los_Angeles');
            if (is_array($value)) {
                $attributes = $value['@attributes'] ?? [];
                if (!is_array($attributes)) { $issue = 'invalid'; return null; }
                if (array_key_exists('utc', $attributes)) { $value = $attributes['utc']; $zone = new \DateTimeZone('UTC'); }
                else { $value = $value['#text'] ?? null; }
            }
            // An empty field leaves the expiry unconfirmed, but cannot hide a conflict between other dates.
            if ($value === '') { $empty = true; continue; }
            if (!is_string($value) || ($date = self::date($value, $zone)) === null) { $issue = 'invalid'; return null; }
            // Compare each pair so a date-only field cannot hide disagreeing instants.
            foreach ($seen as $prior) {
                if (!self::same($prior, $date)) { $issue = 'conflicting'; return null; }
            }
            $seen[] = $date;
            if (!$confirmed || $confirmed->precision === ExpiryPrecision::Date || $path === 'getdomaininfo.status.expiration') {
                $confirmed = $date;
            }
        }
        if ($empty) { return null; }
        if ($confirmed !== null) { $issue = null; }
        return $confirmed;
    }
    public static function reconcile(ProtocolResult $extend, ?DateEvidence $authenticated, ProtocolResult $authenticatedInfo): ?DateEvidence
    {
        // Only the frozen scalar US local-date and authenticated timestamp shapes may reconcile.
        foreach (['registryexpdate', 'domaininfo.registryexpdate', 'expirationdate', 'getdomaininfo.status.expiration', 'getextendinfo.expiration'] as $path) {
            if ($extend->value($path) !== null) { return null; }
        }
        if (isset(OrderCharge::singleItem($extend)['expirydatetime'])) { return null; }
        $expiry = Expiry::read($extend);
        if ($authenticated?->precision !== ExpiryPrecision::Instant || !self::same($expiry, $authenticated)) { return null; }
        if ($expiry->precision === ExpiryPrecision::Instant) { return $authenticated; }
        $raw = $extend->value('expiration');
        if (!is_string($raw) || !preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/D', $raw)) { return null; }
        $authenticatedRaw = $authenticatedInfo->value('getdomaininfo.status.expiration');
        if (!is_string($authenticatedRaw) || !preg_match('/[T ]\d{1,2}:\d{2}/', $authenticatedRaw)) { return null; }
        return $authenticated;
    }
    private static function date(string $input, \DateTimeZone $zone): ?DateEvidence
    {
        if (!preg_match('/^(?:\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?)?|\d{1,2}\/\d{1,2}\/\d{4}(?: \d{1,2}:\d{2}(?::\d{2})? (?:AM|PM))?|(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?) \d{1,2}, \d{4}(?: \d{1,2}:\d{2}(?::\d{2})? (?:AM|PM))?)$/iD', $input)) { return null; }
        try {
            $date = new \DateTimeImmutable($input, $zone); $errors = \DateTimeImmutable::getLastErrors();
            if ($errors && ($errors['warning_count'] || $errors['error_count'])) { return null; }
            if ($date->format('u') !== '000000') { return null; } // Neutral instants cannot retain nonzero fractions.
            if (!str_contains($input, ':')) { return new DateEvidence($date->format('Y-m-d'), ExpiryPrecision::Date, 'enom_expiry'); }
            // The neutral instant contract is second precision. Never invent fractional precision.
            return new DateEvidence($date->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM), ExpiryPrecision::Instant, 'enom_expiry', 'UTC');
        } catch (\Throwable) { return null; }
    }
}
