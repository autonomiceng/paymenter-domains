<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
/** A request's staff history, the policy's staff_actions, read by name. Read only: StaffOperationReview, the automatic
 * retry in ContactStepRetries and the cost approval in ComplimentaryCosts each append under their own lock.
 * Each question reads the policy, so it throws when the policy can't be decrypted, as reading the policy does. */
final class StaffActions
{
    /** Every write keeps a list (OperationInvariants); anything else reads as unreadable. */
    public static function readable(Operation $op): bool { return self::saved($op) !== null; }

    public static function count(Operation $op): int { return count(self::saved($op) ?? []); }

    /** The newest entry, or null when there is none. */
    public static function last(Operation $op): mixed
    {
        $saved = self::saved($op);
        return $saved ? $saved[array_key_last($saved)] : null;
    }

    /** The newest entry of this action. */
    public static function latest(Operation $op, string $action): ?array
    {
        foreach (array_reverse(self::entries($op)) as $entry) {
            if (($entry['action'] ?? null) === $action) { return $entry; }
        }
        return null;
    }

    /** Completed entries of this action, oldest first. */
    public static function completed(Operation $op, string $action): array
    { return array_values(array_filter(self::entries($op), static fn (array $e): bool => ($e['action'] ?? null) === $action && ($e['phase'] ?? null) === 'completed')); }

    /** The staff member who cancelled and refunded the request, or null. */
    public static function refundedBy(Operation $op): ?int
    {
        $actor = self::latest($op, 'refund')['actor_id'] ?? null;
        return $actor === null ? null : (int) $actor;
    }

    /** Whether the newest entry is staff asking for a status check of this request at its current key and generation. */
    public static function checkRequested(Operation $op): bool
    {
        $last = self::last($op);
        return is_array($last) && ($last['action'] ?? null) === 'recheck' && ($last['phase'] ?? null) === 'read_requested'
            && ($last['operation_key'] ?? null) === $op->operation_key && ($last['generation'] ?? null) === $op->authority_generation;
    }

    /** When the newest entry, a completed release, was saved; null when the newest entry is anything else. */
    public static function releasedAt(Operation $op): ?int
    {
        $last = self::last($op);
        if (!is_array($last) || ($last['action'] ?? null) !== 'release' || ($last['phase'] ?? null) !== 'completed' || !is_string($last['at'] ?? null)) { return null; }
        $at = strtotime($last['at']);
        return $at === false ? null : $at;
    }

    /** Completed releases out of a hold with this reason; $automatic counts only those the system made. */
    public static function releasedFrom(Operation $op, string $reason, bool $automatic = false): int
    {
        return count(array_filter(self::completed($op, 'release'), static fn (array $e): bool => ($e['before']['reason'] ?? null) === $reason
            && (!$automatic || ($e['automatic'] ?? false) === true)));
    }

    /** Automatic retries made for any cause but this one. */
    public static function automaticTriesExcept(Operation $op, string $reason): int
    {
        return count(array_filter(self::entries($op), static fn (array $e): bool => ($e['automatic'] ?? false) === true && ($e['before']['reason'] ?? null) !== $reason));
    }

    /** The newest registrar cost staff approved, or null. */
    public static function approvedCost(Operation $op): ?string
    {
        foreach (array_reverse(self::entries($op)) as $entry) {
            if (isset($entry['approved_cost'])) { return $entry['approved_cost']; }
        }
        return null;
    }

    /** The saved list, or null when it is not one. */
    private static function saved(Operation $op): ?array
    {
        $saved = $op->policy['staff_actions'] ?? [];
        return is_array($saved) && array_is_list($saved) ? $saved : null;
    }

    /** @return list<array> */
    private static function entries(Operation $op): array { return array_values(array_filter(self::saved($op) ?? [], 'is_array')); }
}
