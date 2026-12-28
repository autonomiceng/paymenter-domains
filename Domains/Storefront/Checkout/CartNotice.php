<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Checkout;

/**
 * The one customer cart message for this request: a short title, the sentence, and old line prices on a price change.
 * A theme shows it with @includeIf('domains::cart-notice') above the lines (and above an empty cart) and @includeIf('domains::cart-was') in
 * each line's price. A theme without the notice include gets the same words as a toast instead.
 */
final class CartNotice
{
    public const MARKER = 'data-domains-cart-notice';
    public const MISSING_PRICE = 'We could not get your price';

    /** @param list<string> $names domains to set in mono inside the sentence
     *  @param array<int, string> $was amount the line showed before the change, by cart item id
     *  @param bool $unpriced a line has no price, under a title that doesn't say so
     *  @param array<string, string> $reasons why each name isn't confirmed, so an edit can drop the names that left */
    public static function set(object $component, string $title, string $text, string $toast, string $type, array $names = [], array $was = [], bool $unpriced = false, array $reasons = []): void
    {
        \Livewire\store($component)->set($type === 'error' ? 'domains.check_notice' : 'domains.cart_notice', compact('title', 'text', 'toast', 'type', 'names', 'was') + ($unpriced ? ['unpriced' => true] : []) + ($reasons ? ['reasons' => $reasons] : []));
    }

    public static function restore(object $component, ?array $notice): void
    { if ($notice !== null) { \Livewire\store($component)->set(($notice['type'] ?? null) === 'error' ? 'domains.check_notice' : 'domains.cart_notice', $notice); } }

    /** For a changed cart: drops the last message. No edit gives a name its price, so the names that wait for one keep
     *  their mark, and the page drops those that left the cart when it is drawn. */
    public static function clear(object $component): void
    {
        $waiting = self::priceMissing($component) && !empty(self::get($component)['reasons']);
        \Livewire\store($component)->set('domains.cart_notice', null);
        if (!$waiting) { self::clearCheck($component); }
    }

    public static function clearCheck(object $component): void
    { \Livewire\store($component)->set('domains.check_notice', null); }

    public static function review(object $component): ?array
    { return \Livewire\store($component)->get('domains.cart_notice'); }

    /** The cart has no price to show, so a theme hides its totals. */
    public static function priceMissing(?object $component): bool
    { $notice = self::get($component); return ($notice['unpriced'] ?? false) || ($notice['title'] ?? null) === self::MISSING_PRICE; }

    /** @return array{title: string, text: string, toast: string, type: string, names: list<string>, was: array<int, string>, unpriced?: true, reasons?: array<string, string>}|null */
    public static function get(?object $component): ?array
    {
        if (!$component) { return null; }
        $review = self::review($component);
        $check = \Livewire\store($component)->get('domains.check_notice');
        // A failed check takes the notice while the price review keeps its old line amounts.
        return $check ? [...$check, 'was' => $review['was'] ?? []] : $review;
    }
}
