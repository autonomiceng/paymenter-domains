<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal;

/** A locked decision must roll back. Null means the payment owner could not be read; otherwise the ids are open. */
final class PaymentClearanceFailure extends \RuntimeException
{
    public function __construct(public readonly ?array $openInvoices = null, ?\Throwable $previous = null)
    {
        parent::__construct($openInvoices === null ? 'Stripe payment owner needs review.' :
            'A payment on the earlier renewal invoice is still open. Try again later.', 0, $previous);
    }
}
