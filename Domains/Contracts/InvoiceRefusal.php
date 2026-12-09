<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceTotals;

/** Refuses a consumer's own invoice rule as Domains refuses its own: a notice and rollback on invoice pages, a 409 on the admin API, else a DomainException. */
final class InvoiceRefusal
{
    public static function refuse(string $message): never { InvoiceTotals::refuse($message); }
}
