<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api;

/** A NameSilo read was stopped before entering the transport. */
final class ReadNotSent extends \RuntimeException {}
