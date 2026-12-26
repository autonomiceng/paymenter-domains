<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
/** What every reader asks of a request's saved change, the policy's management, read by name. Read only:
 * ManagementRequests and ManagementSequence write it. Its input differs per action; only what several readers share is here. */
final class ChangeRequest
{
    /** The request is a change to an owned domain. */
    public static function is(Operation $op): bool { return isset($op->policy['management']); }

    /** The nameservers a nameserver change asked for: empty asks for the registrar's own. Null for any other change. */
    public static function nameservers(Operation $op): ?array { return $op->policy['management']['input']['nameservers'] ?? null; }
}
