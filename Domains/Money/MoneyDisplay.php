<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money;

use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;

final class MoneyDisplay
{
    private const SYMBOLS = ['USD' => '$', 'EUR' => '€', 'GBP' => '£'];

    /** An integer represents cents. Decimal input rounds half-up to match the native invoice. */
    public static function charge(string|int $amount, string $currency = 'USD'): string
    {
        if (!is_numeric($amount) || !is_finite((float) $amount)) { throw new \InvalidArgumentException('Enter a valid monetary amount.'); }
        $decimal = is_int($amount) ? PricingRule::decimal($amount) : number_format((float) $amount, 2, '.', '');
        return self::exact($decimal, $currency) ?? throw new \InvalidArgumentException('Enter a valid monetary amount.');
    }

    public static function perYear(?string $price): ?string
    { return $price === null ? null : $price.' / year'; }

    public static function exact(?string $amount, string $currency = 'USD', bool $code = false): ?string
    {
        if ($amount === null || !preg_match('/^[A-Z]{3}$/D', $currency) || !preg_match('/^([+-]?)(\d{1,18})(?:\.(\d{1,8}))?$/D', $amount, $parts)) { return null; }
        $sign = $parts[1] === '-' ? '-' : '';
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', ltrim($parts[2], '0') ?: '0');
        $symbol = self::SYMBOLS[$currency] ?? '';
        $fraction = $parts[3] ?? '';
        return $sign.$symbol.$whole.'.'.str_pad(rtrim($fraction, '0'), 2, '0').($code || $symbol === '' ? ' '.$currency : '');
    }

    public static function notice(string $value, bool $allowZero = false): string
    {
        $minor = PricingRule::minor($value);
        if ($minor <= 0 && !($allowZero && $minor === 0)) { throw new \DomainException('Known positive amount required.'); }
        return self::charge($minor);
    }
}
