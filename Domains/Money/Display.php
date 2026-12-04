<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money;

use App\Classes\Price;
use App\Models\Currency;
use Paymenter\Extensions\Servers\Domains\Services\{PriceCatalogue, PricingRule};

final class Display
{
    private const SYMBOLS = ['USD' => '$', 'EUR' => "\u{20AC}", 'GBP' => "\u{00A3}"];

    /** Keep the supplied precision, with at least two decimal places. */
    public static function exact(?string $amount, string $currency = 'USD', bool $code = false): ?string
    {
        if ($amount === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1 || preg_match('/^(-?)(\d{1,18})(?:\.(\d{1,8}))?$/D', $amount, $parts) !== 1) { return null; }
        $symbol = self::SYMBOLS[$currency] ?? '';
        return $parts[1].$symbol.number_format((int) $parts[2]).'.'.self::fraction($parts[3] ?? '').($code || $symbol === '' ? ' '.$currency : '');
    }

    public static function ungroupedUsd(mixed $amount): ?string
    {
        return is_string($amount) && preg_match('/^(\d{1,18})(?:\.(\d{1,8}))?$/D', $amount, $parts) === 1
            ? self::usd($parts[1].'.'.self::fraction($parts[2] ?? '')) : null;
    }

    private static function fraction(string $digits): string
    { return str_pad(rtrim($digits, '0'), 2, '0'); }

    public static function usd(string $decimal): string
    { return '$'.$decimal; }

    public static function trimmedUsd(string $decimal): string
    { return self::usd(preg_replace('/(\.\d{2}\d*?)0+$/D', '$1', $decimal)); }

    public static function withCode(string $amount, string $currency): string
    { return $currency.' '.$amount; }

    public static function retail(string $amount): string
    {
        $decimal = PriceCatalogue::retail(str_starts_with($amount, '-') ? substr($amount, 1) : $amount);
        return self::groupedUsd(str_starts_with($amount, '-') && $decimal !== '0.00' ? '-'.$decimal : $decimal);
    }

    public static function minor(int $minor): string
    { return self::groupedUsd(PricingRule::decimal($minor)); }

    private static function groupedUsd(string $decimal): string
    {
        [$whole, $fraction] = explode('.', $decimal);
        $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        return str_starts_with($grouped, '-') ? '-'.self::usd(substr($grouped, 1).'.'.$fraction) : self::usd($grouped.'.'.$fraction);
    }

    /** Preserve the existing two-place rounding for displays that take native decimal amounts. */
    public static function rounded(float $amount, bool $grouped = true): string
    { return number_format($amount, 2, '.', $grouped ? ',' : ''); }

    public static function roundedMinor(int $minor): string
    { return self::usd(self::rounded($minor / 100)); }

    /** Show cents in the price matrix and CSV. Profit rounds down, including a loss. */
    public static function decimalCents(string $value, bool $roundDown = false): string
    {
        $negative = str_starts_with($value, '-');
        [$whole, $fraction] = explode('.', ltrim($value, '-'));
        $fraction = str_pad($fraction, 4, '0');
        $minor = (int) $whole * 100 + (int) substr($fraction, 0, 2);
        $remainder = (int) substr($fraction, 2);
        if ($roundDown ? ($negative && $remainder > 0) : $remainder >= 50) { $minor++; }
        return PricingRule::decimal($negative ? -$minor : $minor);
    }

    /** Notices read the native USD currency format. A departure can report a zero credit. */
    public static function notice(string $value, bool $allowZero = false): string
    {
        $minor = PricingRule::minor($value);
        if ($minor === 0 && $allowZero) { $value = '0.00'; }
        elseif ($minor <= 0) { throw new \DomainException('Known positive amount required.'); }
        return (new Price(['price' => $value, 'currency' => Currency::where('code', 'USD')->sole()]))->formatted->price;
    }
}
