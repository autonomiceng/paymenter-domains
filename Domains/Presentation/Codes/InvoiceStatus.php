<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation\Codes;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
/** A Paymenter invoice's status. A pending invoice is Unpaid, before and after its due date; the due date says Past due
 * beside it. Paymenter adds statuses without our release, so anything else reads Not recognized. */
final class InvoiceStatus
{
    public const TABLE = ['pending' => State::Unpaid, 'paid' => State::Paid, 'cancelled' => State::Cancelled];
    public static function state(string $status): Coded { return Coded::from(self::TABLE, $status); }
}
