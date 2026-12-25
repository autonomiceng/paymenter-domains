<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;

use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{PriceCatalogue, PricingRule};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;

/**
 * The one rule for a domain product's terms, read by search, the price list and the cart alike: the years actually
 * on sale (1 and 3 never imply 2), the term a line keeps when its own is no longer sold, how a term's total adds up,
 * and the year renewals start. Amounts are whole cents of `currency`, so a page never reads a formatted price back.
 */
final class TermFacts implements \JsonSerializable
{
    /**
     * @param array<int, int> $totals each term's total in cents, by years, shortest first
     * @param array<int, \App\Models\Plan> $plans the native plan that sells each term, by years
     */
    private function __construct(public readonly string $currency, public readonly array $totals, public readonly int $renewal,
        public readonly array $plans, private readonly bool $register) {}

    /** From one product's display offers (one ending, seller and action); null when none is on sale. */
    public static function of(array $offers): ?self
    {
        $offers = array_combine(array_map(static fn (array $offer) => $offer['selection']->term, $offers), $offers);
        if ($offers === []) { return null; }
        ksort($offers);
        $cents = static fn (string $amount): int => PricingRule::units(PriceCatalogue::retail($amount), 2);
        $first = reset($offers)['selection'];
        return new self($first->currency, array_map(static fn (array $offer) => $cents($offer['selection']->catalogue['retail']), $offers),
            $cents($first->catalogue['renewal']), array_map(static fn (array $offer) => $offer['plan'], $offers), $first->action === 'register');
    }

    /** @return list<int> */
    public function years(): array
    { return array_keys($this->totals); }

    /** One saving for the whole registration. Only compare actual registration offers, never a renewal rate. */
    public function registrationSaving(): ?int
    { return $this->register ? self::savingForTotals($this->totals) : null; }

    /**
     * The saving badge's number for one term ("82%"): the saving as a share of the full price before it, to the nearest
     * whole percent with an exact half down. Null below 1%, and for more than one year: only the first is on sale.
     */
    public function savingPercent(int $years): ?string
    {
        $saving = $years === 1 ? $this->registrationSaving() ?? 0 : 0;
        $full = $saving + $this->totals[$years];
        return $saving > 0 && $saving * 100 >= $full ? intdiv(200 * $saving + $full - 1, 2 * $full).'%' : null;
    }

    /**
     * The yearly renewal price to show beside a registration: only when it differs from the first year's (or, with
     * no one-year term on sale, from a year of the shortest one). Complimentary accounts renew free.
     */
    public function changedRenewal(): ?int
    {
        $years = array_key_first($this->totals);
        if (!$this->register || $this->renewal * $years === $this->totals[$years]) { return null; }
        $user = (int) auth()->id();
        return $user && ComplimentaryAccounts::authorization($user) ? null : $this->renewal;
    }

    /** @param array<int, int> $totals registration quotes in cents, keyed by years */
    public static function savingForTotals(array $totals): ?int
    {
        if (!isset($totals[1], $totals[2])) { return null; }
        $first = $totals[1];
        $increment = $totals[2] - $first;
        if ($first <= 0 || $increment <= $first) { return null; }
        foreach ($totals as $years => $total) {
            if ($total !== $first + ($years - 1) * $increment) { return null; }
        }
        return $increment - $first;
    }

    /** The line's own term while it is on sale, else the shortest one that is. */
    public function pick(?int $years): int
    { return $years !== null && isset($this->totals[$years]) ? $years : array_key_first($this->totals); }

    /**
     * One term: its total, and where its years are not one price the first year and each later year, which add up
     * to the total (both null otherwise). A registration renews from the year after the term ends, at `renewal` a
     * year; a transfer adds its year to the current expiry, so it has no such year.
     *
     * @return array{years: int, total: int, firstYear: ?int, laterYears: ?int, renewsFrom: ?int}
     */
    public function term(int $years): array
    {
        $total = $this->totals[$years] ?? throw new \DomainException('Term unavailable.');
        $first = $this->totals[1] ?? null;
        $split = $years > 1 && $first !== null && $first !== $this->renewal && $first + ($years - 1) * $this->renewal === $total;
        return ['years' => $years, 'total' => $total, 'firstYear' => $split ? $first : null, 'laterYears' => $split ? $this->renewal : null,
            'renewsFrom' => $this->register ? $years + 1 : null];
    }

    /** @return array{currency: string, renewal: int, terms: list<array{years: int, total: int, firstYear: ?int, laterYears: ?int, renewsFrom: ?int}>} */
    public function jsonSerialize(): array
    { return ['currency' => $this->currency, 'renewal' => $this->renewal, 'terms' => array_map($this->term(...), $this->years())]; }
}
