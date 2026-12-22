<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

/** Why a registrar did not place a paid registration. Each driver sorts its own replies; RegistrationRefusals decides what follows. */
enum RefusalKind: string
{
    /** The name, term or ending: the same order can never succeed. */
    case Order = 'order';
    /** Our request, key or account. */
    case Account = 'account';
    case Funds = 'funds';
    /** Nothing usable came back. */
    case NoAnswer = 'no_answer';
    case Unknown = 'unknown';
}
