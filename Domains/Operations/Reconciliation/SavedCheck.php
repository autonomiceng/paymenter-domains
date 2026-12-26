<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Reconciliation;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
/** A request's last saved registrar check, the policy's status_check, read by name. Read only: RegistrarCheck writes it.
 * It is the check as saved, for whichever attempt it named; RegistrarCheck::status() is the check of the current attempt. */
final class SavedCheck
{
    /** A check of this request was saved, for any attempt. */
    public static function exists(Operation $op): bool { return self::saved($op) !== null; }

    public static function outcome(Operation $op): ?string { return self::saved($op)['outcome'] ?? null; }

    /** The check could not tie the saved attempt to this request. */
    public static function adoptionRefused(Operation $op): bool { return (self::saved($op)['reason'] ?? null) === RegistrarCheck::ADOPTION_REFUSED; }

    /** When the next automatic check runs, as saved. */
    public static function nextAt(Operation $op): ?int
    {
        $next = self::saved($op)['next_at'] ?? null;
        return $next === null ? null : (int) $next;
    }

    /** The next automatic check while the checks work: null once one could not read the registrar, or our own limits paused it. */
    public static function plannedAt(Operation $op): ?int
    {
        $check = self::saved($op) ?? []; $outcome = $check['outcome'] ?? null;
        $works = !isset($check['unread']) && (in_array($outcome, ['checked', 'scheduled'], true) || $outcome === 'deferred' && ($check['reason'] ?? null) === 'scheduled');
        return $works ? self::nextAt($op) : null;
    }

    /** The latest exchange with the registrar. */
    public static function readAt(Operation $op): ?int { return self::saved($op)['read_at'] ?? null; }

    /** What a finished staff check keeps in History: the saved result, or unavailable when none was saved. */
    public static function forHistory(Operation $op): array { return self::saved($op) ?? ['outcome' => 'unavailable']; }

    private static function saved(Operation $op): ?array { return $op->policy['status_check'] ?? null; }
}
