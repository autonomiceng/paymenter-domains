<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use App\Livewire\Cart as Checkout;
use App\Models\Cart;
use Illuminate\Support\Facades\{Auth, Cookie};
use Illuminate\Support\Once;
use Livewire\Mechanisms\HandleComponents\HandleComponents;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\{CartAdmission, OrderContact};

/**
 * Place the order for a prepared fixture cart through the native cart component, without rendering its page: the
 * Domains checks and order contacts a checkout click runs, native order creation, then the after-response jobs. Tests of
 * the cart page itself use commerceCheckout().
 */
function readyCheckout(Cart $cart, CartAdmission $admission): void
{
    $cookies = request()->cookies;
    $previous = $cookies->get('cart');
    $cookiePath = Cookie::forget('cart')->getPath();
    $queued = Cookie::queued('cart', path: $cookiePath);
    $cookies->set('cart', $cart->ulid);
    Once::flush();
    try {
        OrderContact::clear();
        $admission->refresh();
        $checkout = new Checkout;
        $checkout->use_credits = false;
        $checkout->mount();
        expect($checkout->total !== null, 'A ready checkout starts with a priced cart');
        // The admission reads a cart only inside the cart component, as a browser request runs it.
        HandleComponents::$componentStack[] = $checkout;
        try {
            foreach ($admission->contactLines() as $item => ['tld' => $tld, 'action' => $action]) {
                OrderContact::capture(Auth::user(), $tld, $action, $item);
            }
            $checkout->checkout();
        } finally { array_pop(HandleComponents::$componentStack); }
        expect($checkout->getErrorBag()->isEmpty(), 'Ready checkout has no validation errors');
        expect($cart->fresh() === null, 'Ready checkout consumed its cart');
    } finally {
        OrderContact::clear();
        $cookies->remove('cart');
        if ($previous !== null) { $cookies->set('cart', $previous); }
        Cookie::unqueue('cart', $cookiePath);
        if ($queued !== null) { Cookie::queue($queued); }
        Once::flush();
    }
    app()->terminate();
}
