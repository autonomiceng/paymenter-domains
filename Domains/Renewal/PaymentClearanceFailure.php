<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal;

/** A locked decision must roll back. Null means the payment owner could not be read; otherwise the ids are open. */
final class PaymentClearanceFailure extends \RuntimeException
{
    public const REPAIR = "Payments couldn't be checked. Repair the AE Stripe extension and try again.";

    public static function needsRepair(\Throwable $error): bool
    {
        $failure = $error instanceof \DomainException ? $error->getPrevious() : $error;
        return $failure instanceof self && $failure->unreadable;
    }

    public function __construct(public readonly ?array $openInvoices = null, ?\Throwable $previous = null, public readonly bool $unreadable = false)
    {
        parent::__construct(match (true) {
            $unreadable => self::REPAIR,
            $openInvoices === null => 'Stripe payment owner needs review.',
            default => 'A payment on the earlier renewal invoice is still open. Try again later.',
        }, 0, $previous);
    }
}
