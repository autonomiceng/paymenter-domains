<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;

/** A parsed registrar read reply: whether it succeeded and, when it did not, its one fixed cause (Data\ReadFailed). */
interface ReadReply
{
    public function succeeded(): bool;
    /** No provider text or ids: no reply, a reply we could not use, the reply code or our own call cap. */
    public function failureCause(): ?string;
}
