<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

/** Refusals of a local test-account enrollment, raised by the enrollment and by the staff settings write. */
final class SandboxEnrollment
{
    public const UNAVAILABLE = 'Sandbox enrollment unavailable.';
    public const INVALID_INPUT = 'Invalid sandbox enrollment input.';
}
