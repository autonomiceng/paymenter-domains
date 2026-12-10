<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;

/** A safe account-hold refusal for either reader, including a failed hold read. */
final class TransferOutHeld extends \DomainException
{
    public function __construct(public readonly string $customer, public readonly string $staff, bool $owner)
    { parent::__construct($owner?$customer:$staff); }
}
