<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationProfiles;
/** Distinct action marker; inherits the exact one-use engine consumption and fixed bounded wire port. */
abstract class TransferProtocol extends RegistrationProtocol
{
    /** Enom has no provider contact profile; NameSilo binds the exact runtime profile policy. */
    public function usesProfilePolicy(?RegistrationProfiles $profiles, WriteAcceptance $accepted): bool { return true; }
}
