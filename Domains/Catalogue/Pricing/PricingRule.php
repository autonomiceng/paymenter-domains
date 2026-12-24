<?php
// Adapted from Enom 444f31c Services/PricingRule.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;

use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Catalogue\TermSupport};
use InvalidArgumentException;

/** Decimal pricing without floating-point money arithmetic. */
final class PricingRule
{
    public const DEFAULT = ['mode' => 'markup_percent', 'markup' => '30.00', 'round_up' => 'none',
        'fixed' => ['register' => null, 'renew' => null, 'transfer' => null]];

    public const ROUNDING = ['none', 'whole', 'half', 'ending_99'];
    public const TOO_LARGE='The calculated price is too large.';

    public static function units(string $value, int $places = 4): int
    {
        if (!in_array($places, [2, 4], true)) { throw new InvalidArgumentException('Unsupported monetary scale.'); }
        $digits = $places === 2 ? 10 : 8;
        if (!preg_match('/^([0-9]{1,'.$digits.'})(?:\.([0-9]{1,'.$places.'}))?$/D', $value)) {
            throw new InvalidArgumentException('Enter a valid nonnegative amount.');
        }
        return (int) bcmul($value, (string) 10 ** $places, 0);
    }

    /** Native amounts may be signed (successful payment adjustments). Reject lost precision. */
    public static function minor(mixed $amount): int
    {
        if (is_float($amount) && is_finite($amount) && abs($amount - round($amount, 2)) < 0.0000001) {
            $amount = number_format($amount, 2, '.', '');
        }
        if (!is_string($amount) && !is_int($amount)) { throw new \RuntimeException('Invalid internal money amount.'); }
        $value = (string) $amount;
        $negative = str_starts_with($value, '-');
        try { $minor = self::units($negative ? substr($value, 1) : $value, 2); }
        catch (InvalidArgumentException) { throw new \RuntimeException('Invalid internal money amount.'); }
        return $negative ? -$minor : $minor;
    }

    public static function decimal(int $units, int $places = 2): string
    {
        $sign = $units < 0 ? '-' : '';
        $units = abs($units);
        return $sign.intdiv($units, 10 ** $places).'.'.str_pad((string) ($units % (10 ** $places)), $places, '0', STR_PAD_LEFT);
    }

    public static function wholesale(mixed $value): ?string
    {
        if (!is_string($value)) { return null; }
        try { return self::decimal(self::units($value), 4); } catch (InvalidArgumentException) { return null; }
    }

    public static function validate(array $rule): array
    {
        if (!in_array($rule['mode'] ?? null, ['fixed', 'markup_amount', 'markup_percent', 'markup_fee_percent'], true)
            || !in_array($rule['round_up'] ?? null, self::ROUNDING, true)) { throw new InvalidArgumentException('Choose a pricing mode and rounding rule.'); }
        if (!is_scalar($rule['markup'] ?? '0')) { throw new InvalidArgumentException('Enter a valid nonnegative amount.'); }
        $markup = self::units((string) ($rule['markup'] ?? '0'), 2);
        if ($markup > 10000000) { throw new InvalidArgumentException('Enter a markup from 0 to 100000.'); }
        $fixed = [];
        $values = $rule['fixed'] ?? [];
        if (!is_array($values)) { throw new InvalidArgumentException('Enter a valid nonnegative amount.'); }
        foreach (['register', 'renew', 'transfer'] as $action) {
            $value = $values[$action] ?? null;
            if ($value !== null && !is_scalar($value)) { throw new InvalidArgumentException('Enter a valid nonnegative amount.'); }
            $fixed[$action] = $value === null || $value === '' ? null : self::decimal(self::units((string) $value, 2));
            if ($rule['mode'] === 'fixed' && ($fixed[$action] === null || self::units($fixed[$action], 2) < 1)) {
                throw new InvalidArgumentException('Enter all three prices, at least $0.01 each.');
            }
        }
        $validated = ['mode' => $rule['mode'], 'markup' => self::decimal($markup), 'round_up' => $rule['round_up'], 'fixed' => $fixed];
        if ($rule['mode'] === 'markup_fee_percent') {
            if (!is_array($rule['card_fee'] ?? null)) { throw new InvalidArgumentException('Card fee required for this pricing mode.'); }
            $validated['card_fee'] = CardFee::validate($rule['card_fee']);
            CardFee::minimum('0', $validated['markup'], $validated['card_fee']);
        }
        return $validated;
    }

    /** Round-up choices in plain words, in ROUNDING order. */
    public const ROUNDING_LABELS = ['none' => 'No rounding', 'whole' => 'Up to the next whole dollar', 'half' => 'Up to the next $0.50', 'ending_99' => 'Up to the next .99'];

    /** The rule as staff read it, e.g. "cost + $1.00, rounded up to the next $0.50" or "cost + 30%". */
    public static function describe(array $rule, bool $sentence = false): string
    {
        $rule = self::validate($rule);
        if ($rule['mode'] === 'fixed') {
            return MoneyDisplay::charge($rule['fixed']['register']).' for the first registration year, '.MoneyDisplay::charge($rule['fixed']['renew']).' to renew and '.MoneyDisplay::charge($rule['fixed']['transfer']).' to transfer';
        }
        $markup = $rule['mode'] === 'markup_amount' ? MoneyDisplay::charge($rule['markup']) : rtrim(rtrim($rule['markup'], '0'), '.').'%';
        $round = ['none' => '', 'whole' => ', rounded up to the next whole dollar', 'half' => ', rounded up to the next $0.50', 'ending_99' => ', rounded up to the next .99'][$rule['round_up']];
        if ($sentence) { return $markup.' markup on cost'.($rule['mode'] === 'markup_fee_percent' ? ' and card fee' : '').$round; }
        return ($rule['mode'] === 'markup_fee_percent' ? '(cost + card fee) + ' : 'cost + ').$markup.$round;
    }

    public static function covers(string $retail, string $cost): bool
    {
        return self::units($retail, 2) * 100 >= self::units($cost);
    }

    public static function total(string $perYear, int $years): string
    {
        if (!TermSupport::valid($years)) { throw new InvalidArgumentException('Terms are 1 to 10 years.'); }
        $minor = self::units($perYear, 2) * $years;
        if ($minor > 999999999999) { throw new InvalidArgumentException(self::TOO_LARGE); }
        return self::decimal($minor);
    }
}
