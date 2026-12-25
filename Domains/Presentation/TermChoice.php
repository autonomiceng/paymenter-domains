<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;

use App\Models\CartItem;
use App\Models\Plan;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;

/**
 * One domain term choice, worded the same wherever a term is picked: search results (register), the cart line
 * and its edit page, Configure, and renewal. "5 years · $54.95"; without a known total, "5 years".
 * Host themes call this too, so the cart reads as /domains/register does.
 */
final class TermChoice
{
    public static function years(int $years): string
    {
        return $years.' '.($years === 1 ? 'year' : 'years');
    }

    public static function label(int $years, ?string $total = null): string
    {
        return self::years($years).($total !== null && $total !== '' ? ' for '.$total : '');
    }

    /** A cart line's total on another term, priced like the line itself (tax and coupon included); complimentary pays $0.00. */
    public static function cartTotal(CartItem $item, Plan $plan): string
    {
        return MoneyDisplay::charge(self::cartCents($item, $plan));
    }

    /**
     * The first-year saving search shows, in cents before tax: tax rounded per term would hide or change it. Show it as a
     * share of the plan's own price, not of cartTotal(). A coupon has its own discount line.
     */
    public static function cartSaving(CartItem $item, iterable $plans): ?int
    {
        if ($item->cart?->coupon_id || ComplimentaryAccounts::authorization((int) auth()->id())) { return null; }
        $totals = [];
        foreach ($plans as $plan) {
            $totals[(int) $plan->billing_period] = PricingRule::minor($plan->price($item->cart?->currency_code)->price);
        }
        return TermFacts::savingForTotals($totals);
    }

    /** The saving with no space around it, so a comma can follow: without the marks Livewire puts around a condition, trim() reaches it. */
    public static function saving(string $saving, bool $first = false): HtmlString
    {
        return new HtmlString(trim(preg_replace('/<!--.*?-->/s', '', view('domains::storefront.saving', ['saving' => $saving, 'first' => $first])->render())));
    }

    /** The renewal price beside a registration, "$82.99 / year"; null unless TermFacts::changedRenewal() has one. */
    public static function renewal(?TermFacts $facts): ?string
    {
        $cents = $facts?->changedRenewal();
        return $cents === null ? null : MoneyDisplay::perYear(MoneyDisplay::charge($cents, $facts->currency));
    }

    /**
     * What storefront.term-price shows for each term on sale: its total, the saving on it and what each later year costs.
     *
     * @return array<int, array{total: string, cents: int, saving: ?string, then: ?string}> by years, shortest first
     */
    public static function lines(TermFacts $facts): array
    {
        $then = self::renewal($facts);
        return array_combine($facts->years(), array_map(static fn (int $years) => ['total' => MoneyDisplay::charge($facts->totals[$years], $facts->currency),
            'cents' => $facts->totals[$years], 'saving' => $facts->savingPercent($years), 'then' => $then], $facts->years()));
    }

    /** A cart line's own total where it differs from the price list, in the shape of lines(). */
    public static function paid(string $total, ?TermFacts $facts): array
    { return ['total' => $total, 'cents' => null, 'saving' => null, 'then' => self::renewal($facts)]; }

    private static function cartCents(CartItem $item, Plan $plan): int
    {
        if (ComplimentaryAccounts::authorization((int) auth()->id())) { return 0; }
        $probe = $item;
        if ($plan->id !== $item->plan_id) {
            $probe = $item->replicate();
            $probe->plan_id = $plan->id;
            $probe->setRelation('plan', $plan);
        }
        return PricingRule::minor(number_format($probe->price->total * $item->quantity, 2, '.', ''));
    }
}
