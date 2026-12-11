<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

/** The registrar answered that the domain is not in the bound account. */
final class DomainNotInAccount extends \RuntimeException
{
    public function __construct() { parent::__construct('Domain is not in registrar account.'); }
}
