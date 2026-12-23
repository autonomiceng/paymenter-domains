<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
/** The last check before the send showed this change can't be made, and trying again won't help. It ends unsent with this reason. */
final class ManagementStopped extends \DomainException
{
    public function __construct(public readonly string $reason) { parent::__construct('This change can no longer be made.'); }
}
