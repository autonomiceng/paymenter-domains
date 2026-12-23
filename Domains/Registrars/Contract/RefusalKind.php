<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

/** Why a registrar did not place a paid order. Each driver sorts its own replies; DriverResult and RegistrationRefusals decide what follows. */
enum RefusalKind: string
{
    /** The name, term or ending: the same order can never succeed. */
    case Order = 'order';
    /** Our key or account. Only a documented or recorded reply that proves nothing was bought; the same for Funds. */
    case Account = 'account';
    case Funds = 'funds';
    case Restoration = 'restoration';
    /** Nothing usable came back. */
    case NoAnswer = 'no_answer';
    case Unknown = 'unknown';
}
