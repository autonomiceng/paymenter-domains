<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Services\StaffOperationReview;

/**
 * The one writer of an operation's state, reason and revisions, and the one lease rule.
 * Callers hold the operation's locks. Saves still run the model's hooks.
 */
final class Operations
{
    private const OWNED = ['state', 'transition_revision', 'acquisition_revision'];
    /** The reason a paid transfer waits with until its owner saves a code. Every other wait is for payment. */
    public const CODE_WAIT = 'transfer_code_required';

    /** Paid, and waiting only for its transfer code. */
    public static function waitsForCode(Operation $op): bool
    {
        return $op->state === 'waiting' && $op->safe_code === self::CODE_WAIT;
    }

    /** Waiting for its invoice to be paid, or paid and not yet picked up by its worker. */
    public static function waitsForPayment(Operation $op): bool
    {
        return $op->state === 'waiting' && $op->safe_code !== self::CODE_WAIT;
    }

    /** A new operation; its first state must be one Issue may enter. */
    public static function issue(array $attributes): Operation
    {
        if (!in_array($attributes['state'] ?? null, OperationEvent::Issue->table()[1], true)
            || array_intersect(array_keys($attributes), ['transition_revision', 'acquisition_revision'])) {
            throw new \LogicException('An operation is issued waiting, ready or held.');
        }
        return Operation::create($attributes);
    }

    /**
     * Record one event. $changes holds the reason and other columns, never the state or a revision. $to names the state
     * when the event may enter several. A caller whose view of the state or revision is stale, or whose event the
     * current state does not allow, changes nothing and is told to reload. $revise advances the revision when the
     * event keeps the state (a renewal claim, a recorded reply, a seal).
     */
    public static function apply(Operation $op, OperationEvent $event, array $changes = [], ?string $to = null,
        bool $revise = false): bool
    {
        if (array_intersect(array_keys($changes), self::OWNED) || $event === OperationEvent::Issue) {
            throw new \LogicException('The event decides the state and its revision.');
        }
        $from = $op->getRawOriginal('state');
        $to ??= $event === OperationEvent::Note ? $from : ($event->target() ?? throw new \LogicException('Name the state.'));
        if (!self::current($op) || !$event->permits($from, $to)) {
            throw new \DomainException(StaffOperationReview::CHANGED);
        }
        if ($revise) {
            $changes['transition_revision'] = (int) $op->getRawOriginal('transition_revision') + 1;
        }
        if ($event === OperationEvent::Expire) {
            // An ended claim is stale unless the caller names its own reason; its lease ends with it.
            return $op->update(['safe_code' => 'stale_claim', 'lease_expires_at' => null, ...$changes, 'state' => $to]);
        }
        return $op->update([...$changes, 'state' => $to]);
    }

    /** The stored state and revision still match the caller's model; read under the caller's lock. */
    private static function current(Operation $op): bool
    {
        $row = DB::table('domains_operations')->where('id', $op->id)
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first(['state', 'transition_revision']);
        return $row !== null && $row->state === $op->getRawOriginal('state')
            && (int) $row->transition_revision === (int) $op->getRawOriginal('transition_revision');
    }

    /** Saving hook: a state change advances an acquisition's or renewal's revision by exactly one. */
    public static function revise(Operation $op): void
    {
        if (!(AcquisitionAttempt::key($op->action) && $op->acquisitionAttempt()) && $op->action !== 'renew') { return; }
        $next = (int) $op->getRawOriginal('transition_revision') + 1;
        if ($op->isDirty('state')) {
            $op->transition_revision = $next;
        } elseif ($op->isDirty('transition_revision') && $op->transition_revision !== $next) {
            throw new \DomainException('Operation revision must advance by one.');
        }
    }

    /** The acquisition continuation's checked revision; the caller holds the operation lock. */
    public static function advance(Operation $operation, int $revision, array $changes): void
    {
        $changes = ['acquisition_revision' => $revision + 1, ...$changes];
        if (DB::table('domains_operations')->where('id', $operation->id)->where('acquisition_revision', $revision)->update($changes) !== 1) {
            throw new \DomainException('Acquisition admission revision changed.');
        }
        $operation->forceFill($changes)->syncOriginalAttributes(array_keys($changes));
    }

    /** The one lease rule: a lease ends at its instant, and a missing lease has ended. */
    public static function ended(?\DateTimeInterface $lease, \DateTimeInterface $now): bool
    {
        return $lease === null || $lease <= $now;
    }

    /** A lease that lasts until at least this instant. */
    public static function covers(?\DateTimeInterface $lease, \DateTimeInterface $until): bool
    {
        return $lease !== null && $lease >= $until;
    }

    public static function claimLive(Operation $op, \DateTimeInterface $now): bool
    {
        return $op->state === 'running' && !self::ended($op->lease_expires_at, $now);
    }

    public static function claimEnded(Operation $op, \DateTimeInterface $now): bool
    {
        return $op->state === 'running' && self::ended($op->lease_expires_at, $now);
    }

    /** An open acquisition whose unsealed claim can be replaced. */
    public static function expiredClaim(Operation $op, \DateTimeImmutable $now): bool
    {
        return $op->completed_at === null && ($op->state === 'running' || ($op->state === 'uncertain' && $op->safe_code === 'stale_claim'))
            && self::replaceable(OperationAttempts::purchaseSend($op), $now);
    }

    /** Nothing was sent: no claim, a released claim, a local refusal or an unsealed claim whose lease ended. */
    public static function closable(PurchaseSendDecision $send, \DateTimeImmutable $now): bool
    {
        return $send->releasedOrUnclaimed() || $send->state === PurchaseSendState::LocalRefusal
            || ($send->state === PurchaseSendState::PreSeal && $send->latest?->claimUntil !== null && self::ended($send->latest->claimUntil, $now));
    }

    public static function replaceable(PurchaseSendDecision $send, \DateTimeImmutable $now): bool
    {
        return $send->latest !== null && !$send->latest->sealed() && self::closable($send, $now);
    }
}
