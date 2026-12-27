<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

/** A local refusal to make or accept a read. Observation must propagate it as a deferral. */
interface ReadRefusal extends \Throwable
{
    /** Why a status check waits, by one rule for every registrar: read_limit, send_limit or send_guard. */
    public function checkReason(): string;
    /** The fixed cause (ReadFailed::CAUSE) when our daily limit, which resets at 00:00 UTC, refused the read. */
    public function cause(): ?string;
}
