<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Checkout;

/** Checkout stopped because these names have no confirmed price and availability. The cart's other names keep their check. */
final class CartLinesUnconfirmed extends \RuntimeException
{
    /** @param non-empty-array<string, \Throwable> $refused the reason by domain name, in cart order */
    public function __construct(public readonly array $refused)
    { parent::__construct('Domains in the cart are not confirmed.', previous: reset($refused)); }
}
