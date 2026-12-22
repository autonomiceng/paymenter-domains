<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Illuminate\Support\HtmlString;

/** A safe account-hold refusal for either reader, including a failed hold read. $linked is the customer's with its links. */
final class TransferOutHeld extends \DomainException
{
    public function __construct(public readonly string $customer, public readonly string $staff, bool $owner, public readonly ?HtmlString $linked = null)
    { parent::__construct($owner?$customer:$staff); }
}
