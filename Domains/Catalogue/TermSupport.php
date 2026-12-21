<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;

use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;

final class TermSupport
{
    public const RENEWAL_TERM_UNAVAILABLE = 'Renewal term unavailable.';
    public const MIN_YEARS = 1;
    public const MAX_YEARS = 10;
    public const HORIZON_YEARS = 10;

    public static function valid(int $years): bool { return $years >= self::MIN_YEARS && $years <= self::MAX_YEARS; }
    public static function years(): array { return range(self::MIN_YEARS, self::MAX_YEARS); }

    public static function publicYears(string $action): array
    { return in_array($action, ['register', 'renew'], true) ? self::years() : [self::MIN_YEARS]; }

    /** New sales use the annual renewal price. Owners choose a renewal term against their actual expiry. */
    public static function saleYears(string $action): array
    { return $action === 'register' ? self::years() : [self::MIN_YEARS]; }

    /** Both registrars require at least two years for .ai. Scheduled billing is annual. */
    public static function annualBilling(string $tld): bool { return !str_ends_with('.'.$tld, '.ai'); }

    public static function parse(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^[1-9][0-9]*$/D', $value)) { return null; }
        $years = (int) $value;
        return self::valid($years) ? $years : null;
    }

    /** Renewal years for one holding, keyed by years, inside the registry horizon from today.
     * A missing catalogue (null costs) allows annual renewal only. Each term carries the new expiry and its exact cost or a reason it is held. */
    public static function renewal(?Facts $facts, ?array $costs, \DateTimeImmutable $expiry, \DateTimeImmutable $now): array
    {
        $out = [];
        foreach ($costs === null ? [1] : self::years() as $years) {
            $until = self::extend($expiry, $years);
            if (self::beyondHorizon($until, $now)) { break; }
            $cost = $costs['renew:'.$years] ?? null;
            // The retained annual price survives catalogue outages. New longer invoices need a current term cost.
            $reason = match (true) {
                $years === 1 && $cost && !$cost->enabled => 'provider_disabled',
                $years === 1 && $facts?->fresh($now) && !empty($facts->terms['renew']) && !$facts->supports('renew', 1) => 'unsupported_facts',
                $years === 1 => null,
                !$facts => 'unknown_facts',
                !$facts->fresh($now) => 'stale_facts',
                !$facts->safeRenewal() || !$facts->supports('renew', 1) || !$facts->supports('renew', $years) => 'unsupported_facts',
                $cost?->source === 'enom_renew_annual_total' => 'unknown_price',
                !$cost => 'unknown_price',
                !$cost->enabled => 'provider_disabled',
                !$cost->fresh($now) => 'stale_price',
                default => null,
            };
            $amount = $reason === null && $cost?->enabled && $cost->fresh($now) ? $cost->total : null;
            $rule = $years === 1 || $amount === null ? null : ['years' => $years,
                'cost' => ['amount' => $amount, 'currency' => 'USD', 'source' => $cost->source, 'observed_at' => $cost->observedAt->format(DATE_ATOM)]];
            $out[$years] = ['years' => $years, 'available' => $reason === null, 'reason' => $reason,
                'expiry' => $until->format('Y-m-d'), 'cost' => $amount, 'rule' => $rule];
        }
        return $out;
    }

    public static function readiness(?Facts $facts, array $costs, \DateTimeImmutable $now): array
    {
        return ['renew' => self::renewal($facts, $costs, $now->setTimezone(new \DateTimeZone('UTC')), $now)];
    }

    /** Exact cap for one new renewal debt: the annual cost for 1 year, the frozen exact-term cost otherwise. */
    public static function cap(array $terms, int $years): ?array
    {
        $term = $terms[$years] ?? null;
        if ($term === null || !$term['available']) { throw new \DomainException(self::RENEWAL_TERM_UNAVAILABLE); }
        return $term['cost'] === null ? null : ['amount' => $term['cost'], 'currency' => 'USD'];
    }

    /** A longer renewal must match the term and price frozen when its invoice was issued. */
    public static function admits(int $years, ?array $renewal): bool
    {
        if ($years === 1) { return true; }
        if (!self::valid($years)) { return false; }
        $rule = $renewal['term_rule'] ?? null;
        if (!is_array($rule) || ($rule['years'] ?? null) !== $years || ($renewal['term'] ?? null) !== $years) { return false; }
        try { return PricingRule::units($renewal['cost_cap']['amount'] ?? '') >= PricingRule::units($rule['cost']['amount'] ?? ''); }
        catch (\InvalidArgumentException|\TypeError) { return false; }
    }

    /** One price line: first year plus the renewal price for each later year, 2-decimal USD. */
    public static function lines(string $firstYear, string $renewal, int $years): array
    {
        if (!self::valid($years)) { throw new \InvalidArgumentException('Terms are 1 to 10 years.'); }
        $total = PricingRule::units($firstYear, 2) + PricingRule::units($renewal, 2) * ($years - 1);
        return ['years' => $years, 'first_year' => PricingRule::decimal(PricingRule::units($firstYear, 2)),
            'renewal' => PricingRule::decimal(PricingRule::units($renewal, 2)), 'renewal_years' => $years - 1, 'total' => PricingRule::decimal($total)];
    }

    /** Feb 29 becomes Feb 28 in a common year. Keep the expiry's date label. */
    public static function extend(?\DateTimeImmutable $date, int $years): ?\DateTimeImmutable
    { return $date === null ? null : self::addYears($date, $years); }

    private static function addYears(\DateTimeImmutable $date, int $years): \DateTimeImmutable
    {
        $year = (int) $date->format('Y') + $years;
        $month = (int) $date->format('m');
        $first = $date->setDate($year, $month, 1);
        return $first->setDate($year, $month, min((int) $date->format('d'), (int) $first->format('t')));
    }

    public static function horizon(\DateTimeImmutable $now, int $years = self::HORIZON_YEARS): \DateTimeImmutable
    { return self::addYears($now->setTimezone(new \DateTimeZone('UTC')), $years); }

    /** Stored expiry and normalized RDAP dates are inclusive through the horizon day. */
    public static function beyondHorizon(?\DateTimeImmutable $expiry, \DateTimeImmutable $now, int $years = self::HORIZON_YEARS): bool
    {
        return $expiry !== null && $expiry->format('Y-m-d') > self::horizon($now, $years)->format('Y-m-d');
    }
}
