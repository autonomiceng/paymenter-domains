<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;
/** The registrar stopped answering, so nothing more is sent until one test read gets a reply. Waiting work keeps its place and its tries. */
final class RegistrarDown extends ReadDeferred
{
    public function __construct() { parent::__construct('Registrar is not answering.'); }
}
