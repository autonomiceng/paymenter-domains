<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;
/** The registrar refused the saved login, so nothing more is sent until it works again. Waiting work keeps its place. */
final class LoginRefused extends ReadDeferred
{
    public const MESSAGE = 'Registrar login refused.';
    /** What the registrar refused, as each parser says it and the pause keeps it. The address one ends with the address it names, if any. */
    public const KEY = 'key';
    public const ADDRESS = 'address';
    public function __construct() { parent::__construct(self::MESSAGE); }
}
