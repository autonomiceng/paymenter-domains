<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api;

/** A NameSilo read stopped before it left the host: our own guard, sandbox sends off, or a cURL handle that never started. */
final class ReadNotSent extends \RuntimeException implements \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadRefusal
{
    public function checkReason(): string { return 'read_limit'; }
    public function cause(): ?string { return null; }
}
