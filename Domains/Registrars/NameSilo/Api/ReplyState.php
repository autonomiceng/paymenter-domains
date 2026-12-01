<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api;

/** Provenance of a registrar result, independent of its business outcome. */
enum ReplyState
{
    case NotSent;
    case Decoded;
    case Interrupted;
}
