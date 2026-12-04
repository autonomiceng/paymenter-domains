<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money;

use App\{Classes\Price, Models\Currency};
use Paymenter\Extensions\Servers\Domains\Services\PricingRule;

final class MoneyDisplay
{
    private const SYMBOLS = ['USD' => '$', 'EUR' => '€', 'GBP' => '£'];

    /** An integer represents cents. Decimal input rounds half-up to match the native invoice. */
    public static function charge(string|int $amount, string $currency = 'USD'): string
    { return self::charges($currency)($amount); }

    /** Share one currency read across a batch of amounts. */
    public static function charges(string $currency = 'USD'): \Closure
    {
        $readStyle = static fn () => Currency::query()->whereKey($currency)->toBase()->first(['prefix', 'suffix', 'format']);
        $style = class_exists(Currency::class) ? (app()->runningInConsole() ? $readStyle() : once($readStyle)) : null;
        return static function (string|int $amount) use ($style, $currency): string {
            if (!is_numeric($amount) || !is_finite((float) $amount)) { throw new \InvalidArgumentException('Enter a valid monetary amount.'); }
            $decimal = is_int($amount) ? PricingRule::decimal($amount) : number_format((float) $amount, 2, '.', '');
            if ($style === null) { return self::exact($decimal, $currency) ?? $decimal.' '.$currency; }
            $price = new Price(['price' => ltrim($decimal, '-'), 'currency' => $style], tax: 0);
            return (str_starts_with($decimal, '-') ? '-' : '').$price->formatted->price;
        };
    }

    public static function exact(?string $amount, string $currency = 'USD', bool $code = false, bool $keepScale = false): ?string
    {
        if ($amount === null || !preg_match('/^[A-Z]{3}$/D', $currency) || !preg_match('/^([+-]?)(\d{1,18})(?:\.(\d{1,8}))?$/D', $amount, $parts)) { return null; }
        $sign = $parts[1] === '-' ? '-' : '';
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', ltrim($parts[2], '0') ?: '0');
        $symbol = self::SYMBOLS[$currency] ?? '';
        $fraction = $parts[3] ?? '';
        return $sign.$symbol.$whole.'.'.str_pad($keepScale ? $fraction : rtrim($fraction, '0'), 2, '0').($code || $symbol === '' ? ' '.$currency : '');
    }

    public static function notice(string $value, bool $allowZero = false): string
    {
        $minor = PricingRule::minor($value);
        if ($minor <= 0 && !($allowZero && $minor === 0)) { throw new \DomainException('Known positive amount required.'); }
        return self::charge($minor);
    }
}
