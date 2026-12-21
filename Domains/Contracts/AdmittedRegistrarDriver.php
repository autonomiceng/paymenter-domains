<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;

use Paymenter\Extensions\Servers\Domains\Data\{DriverResult, RequestContext};
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;

/** The admitted writer for registrations and transfers. */
interface AdmittedRegistrarDriver
{
    public function register(AdmittedOperation $operation, RequestContext $context): DriverResult;
    public function transferIn(AdmittedOperation $operation, RequestContext $context): DriverResult;
}
