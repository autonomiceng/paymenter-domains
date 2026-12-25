<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementAttempt;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\{ObligationAlerts, RequestAlerts};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;

/**
 * The one writer of operation rows: their state, reason and revision, every other column through Note, and the
 * invariants each write keeps (OperationInvariants). Also the one lease rule and the one owner of a worker's claim and
 * its expiry, which it reads from the attempt ledger. Callers hold the operation's locks.
 */
final class Operations
{
    private const OWNED = ['state', 'transition_revision'];
    /** The reason a paid transfer waits with until its owner saves a code. Every other wait is for payment. */
    public const CODE_WAIT = 'transfer_code_required';
    /** Paid, and waiting only for its transfer code. */
    public static function waitsForCode(Operation $op): bool { return $op->state === 'waiting' && $op->safe_code === self::CODE_WAIT; }
    /** Waiting for its invoice to be paid, or paid and not yet picked up by its worker. */
    public static function waitsForPayment(Operation $op): bool { return $op->state === 'waiting' && $op->safe_code !== self::CODE_WAIT; }

    /** A new operation; its first state must be one Issue may enter. */
    public static function issue(array $attributes): Operation
    {
        if (!in_array($attributes['state'] ?? null, OperationEvent::Issue->table()[1], true)
            || array_key_exists('transition_revision', $attributes)) {
            throw new \LogicException('An operation is issued waiting, ready or held.');
        }
        $op = new Operation($attributes);
        OperationInvariants::issue($op);
        $op->save();
        return $op;
    }

    /**
     * Record one event. $changes holds the reason and other columns, never the state or the revision. $to names the state
     * when the event may enter several. A caller whose view of the state or revision is stale, or whose event the
     * current state does not allow, changes nothing and is told to reload. Every state change, claim and reply advances
     * the revision; $revise also advances it for another event that keeps the state.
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
        if ($revise || $to !== $from || $event === OperationEvent::Claim || $event === OperationEvent::Reply) {
            $changes['transition_revision'] = (int) $op->getRawOriginal('transition_revision') + 1;
        }
        // A failed-read streak (BalanceRetries::held) runs only through failed reads and our rate guard: any other hold ends it.
        $policy = $changes['policy'] ?? $op->policy ?? [];
        if (isset($changes['safe_code']) && !in_array($changes['safe_code'], [...BalanceRetries::READ_CODES, 'write_rate_limited'], true)
            && array_intersect_key($policy, ['read_retries' => 0, 'read_since' => 0])) { unset($policy['read_retries'], $policy['read_since']); $changes['policy'] = $policy; }
        // An expiry's reason records the ended lease unless the caller names its own; no reader decides by it.
        $op->fill([...$changes, 'state' => $to]);
        if ($event === OperationEvent::Expire && !array_key_exists('safe_code', $changes)) { $op->fill(['safe_code' => 'stale_claim']); }
        return self::save($op);
    }

    /**
     * Saves the filled changes after checking every invariant. A return to held is noted in the same save, an alert the
     * result settles closes in the same transaction, and a staff notice is sent only after commit.
     */
    private static function save(Operation $op): bool
    {
        OperationInvariants::update($op);
        if ($op->isDirty('state')) { StaffOperationReview::noteReturn($op); }
        OperationInvariants::evidence($op);
        if (!$op->save()) { return false; }
        if ($op->wasChanged('state')) { ObligationAlerts::settle($op); }
        if ($op->wasChanged(['state', 'safe_code'])) { RequestAlerts::changed($op); }
        return true;
    }

    /** The stored state and revision still match the caller's model; read under the caller's lock. */
    private static function current(Operation $op): bool
    {
        $row = DB::table('domains_operations')->where('id', $op->id)
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first(['state', 'transition_revision']);
        return $row !== null && $row->state === $op->getRawOriginal('state')
            && (int) $row->transition_revision === (int) $op->getRawOriginal('transition_revision');
    }

    /**
     * The one writer of the schedule columns: the retry lane, its due time and the funds deadline. The caller holds the
     * operation lock. A schedule paces work and is not a command, so it never advances the revision.
     */
    public static function schedule(Operation $operation, array $changes): void
    {
        if (array_diff(array_keys($changes), Operation::SCHEDULE_FIELDS) || DB::transactionLevel() === 0) {
            throw new \LogicException('Schedule writes hold the operation lock.');
        }
        DB::table('domains_operations')->where('id', $operation->id)->update($changes);
        $operation->forceFill($changes)->syncOriginalAttributes(array_keys($changes));
    }

    /** The one writer of a contact profile request's profile identity: set once, by the caller holding the operation lock. */
    public static function profile(Operation $op, string $hash): void
    {
        try {
            if (Operation::whereKey($op->id)->whereNull('profile_fingerprint')->toBase()->update(['profile_fingerprint' => $hash]) !== 1) {
                throw new \DomainException('Profile identity changed.');
            }
        } catch (\Illuminate\Database\UniqueConstraintViolationException) { throw new \DomainException('Contact profile is already assigned.'); }
        $op->forceFill(['profile_fingerprint' => $hash])->syncOriginalAttribute('profile_fingerprint');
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

    /**
     * The attempt the operation's worker holds: its current claim before the seal, while the request is queued, or its
     * sealed send while the request is pending and no operation event has followed the seal (the seal recorded the
     * revision). A hold, a reply or an expiry ends the worker's part; the ledger keeps the attempt as evidence.
     * A renewal's claim before its seal belongs to renewal execution, which retries it in place, so only its sealed
     * send is a worker here. A list that already loaded a renewal's sealed attempt passes it as $sealedRenewal.
     */
    public static function worker(Operation $op, ?AttemptFacts $sealedRenewal = null): ?AttemptFacts
    {
        $state = $op->state;
        if ($state !== 'queued' && $state !== 'pending') { return null; }
        $facts = match (true) {
            AcquisitionAttempt::key((string) $op->action) !== null => $op->acquisitionAttemptFacts(),
            $op->action === 'renew' => $op->exists && $state === 'pending'
                ? $sealedRenewal ?? OperationAttempts::latest((int) $op->id, StepKey::renew()) : null,
            ManagementAttempt::applies((string) $op->action) => $op->managementAttemptFacts(),
            default => null,
        };
        if (!$facts?->current || $facts->released) { return null; }
        if (!$facts->sealed()) { return $state === 'queued' ? $facts : null; }
        return $state === 'pending' && $facts->operationRevision === (int) $op->transition_revision ? $facts : null;
    }

    /** Work nobody has picked up: waiting or queued, with no worker on the ledger. */
    public static function unclaimed(Operation $op): bool
    {
        return in_array($op->state, OperationEvent::CLAIMABLE, true) && self::worker($op) === null;
    }

    /** SQL form of worker() before the seal: a queued request whose own step has a current, unreleased, unsealed claim. */
    public static function whereClaimed(Builder $q): Builder
    {
        return $q->where('domains_operations.state', 'queued')->whereExists(fn ($step) => $step->selectRaw('1')
            ->from(OperationSchema::STEPS.' as claim_step')
            ->join(OperationSchema::ATTEMPTS.' as claim_attempt', 'claim_attempt.id', '=', 'claim_step.current_attempt_id')
            ->whereColumn('claim_step.operation_id', 'domains_operations.id')->whereNotIn('claim_step.step_type', [StepKey::profile()->type, StepKey::renew()->type])
            ->whereNull('claim_attempt.sealed_at')->whereNull('claim_attempt.released_at'));
    }

    /**
     * The worker's lease: its claim, or the sealed send's later dispatch deadline. A claim with no saved lease has ended;
     * the dispatch deadline only extends a saved one.
     */
    public static function workerUntil(AttemptFacts $worker): \DateTimeImmutable
    {
        if ($worker->claimUntil === null) { return new \DateTimeImmutable('@0'); }
        return $worker->dispatchUntil !== null && $worker->dispatchUntil > $worker->claimUntil ? $worker->dispatchUntil : $worker->claimUntil;
    }

    /** A worker inside its lease. */
    public static function claimLive(Operation $op, \DateTimeInterface $now, ?AttemptFacts $sealedRenewal = null): bool
    {
        return ($worker = self::worker($op, $sealedRenewal)) !== null && !self::ended(self::workerUntil($worker), $now);
    }

    /** A worker whose lease ended before it finished: a stopped claim before the seal, or a crash after it. */
    public static function claimEnded(Operation $op, \DateTimeInterface $now): bool
    {
        return ($worker = self::worker($op)) !== null && self::ended(self::workerUntil($worker), $now);
    }

    /** An open acquisition whose worker stopped before the seal, so its claim can be replaced. */
    public static function expiredClaim(Operation $op, \DateTimeImmutable $now): bool
    {
        return $op->completed_at === null && ($worker = self::worker($op)) !== null && !$worker->sealed()
            && self::replaceable(OperationAttempts::purchaseSend($op), $now);
    }

    /** Nothing was sent: no claim, a released claim, a local refusal or an unsealed claim whose lease ended. */
    public static function closable(PurchaseSendDecision $send, \DateTimeImmutable $now): bool
    {
        return $send->releasedOrUnclaimed() || $send->state === PurchaseSendState::SealedRefusal
            || ($send->state === PurchaseSendState::PreSeal && $send->latest?->claimUntil !== null && self::ended($send->latest->claimUntil, $now));
    }

    public static function replaceable(PurchaseSendDecision $send, \DateTimeImmutable $now): bool
    {
        return $send->latest !== null && !$send->latest->sealed() && self::closable($send, $now);
    }
}
