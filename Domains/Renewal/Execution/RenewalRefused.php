<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Execution;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
final class RenewalRefused extends \DomainException
{
    public function __construct(public readonly RenewalCode $reason) { parent::__construct($reason->value); }
}
