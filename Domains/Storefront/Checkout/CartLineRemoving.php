<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Checkout;

/** Sent just before the search takes a line out of the cart, so a host whose own cart offers Undo can keep it. */
final readonly class CartLineRemoving
{
    public function __construct(public int $line) {}
}
