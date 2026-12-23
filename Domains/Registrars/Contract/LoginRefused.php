<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;
/** The registrar refused the saved login, so nothing more is sent until it works again. Waiting work keeps its place. */
final class LoginRefused extends ReadDeferred
{
    public const MESSAGE = 'Registrar login refused.';
    public function __construct() { parent::__construct(self::MESSAGE); }
}
