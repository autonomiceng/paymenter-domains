<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\SendState;

/**
 * The one writer of steps, attempts and evidence. Callers hold the operation row lock in their transaction
 * (after the native and holding locks); the writer then locks the step and the attempt, in that order.
 * Seal time, attempt identity and frozen terms are set once, and evidence rows are only appended.
 */
final readonly class OperationWriter
{
    use WritesOperationEvidence, WritesManagementEvidence;

    public function __construct(private Clock $clock) {}

    /** A new pre-seal claim. A live claim is busy; a sealed attempt keeps the step, so no second claim exists. */
    public function claim(int $operationId, StepKey $key, \DateTimeImmutable $until, ?array $claimEvidence = null,
        ?\DateTimeImmutable $claimedAt = null): AttemptToken|Transition
    {
        self::requireTransaction(); $now = $this->clock->now();
        $stepId = $this->stepId($operationId, $key);
        $latest = OperationAttempts::latest($operationId, $key, true);
        if ($latest?->claiming($now)) { return Transition::Busy; }
        if ($latest ? !OperationAttempts::replaceable($latest, $now, lock: true)
            : OperationAttempts::step($operationId, $key, true)->current_attempt_id !== null) { return Transition::Stale; }
        // An expired pre-seal claim never held a grant: it stays as history and loses the step.
        if ($latest?->current) { $this->archive($latest, $now); }
        return $this->insertClaim($operationId, $stepId, ($latest?->token->ordinal ?? 0) + 1, $until, $claimEvidence, $claimedAt ?? $now);
    }

    /** The one retry of a contact step whose contactAdd got no answer. The saved retry row makes it once per order:
     * the unanswered attempt keeps its evidence, leaves the step, and a new claim with the same binding takes it. */
    public function retryProfile(AttemptToken $token, \DateTimeImmutable $until, array $claimEvidence): AttemptToken|Transition
    {
        self::requireTransaction(); $facts = OperationAttempts::attempt($token, true); $step = ProfileAttempt::load($token->operationId, true);
        if (!$facts?->current || $facts->released || $step?->facts->token->attemptId !== $token->attemptId || $step->state() !== 'uncertain'
            || $this->append($token->operationId, null, ProfileAttempt::RETRY, 'local', 'claimed', ['attempt_id' => $token->attemptId], ProfileAttempt::RETRY) === null) {
            return Transition::Stale;
        }
        $this->release($facts, $this->clock->now());
        return $this->insertClaim($token->operationId, $token->stepId, $token->ordinal + 1, $until, $claimEvidence, $this->clock->now());
    }

    private function insertClaim(int $operationId, int $stepId, int $ordinal, \DateTimeImmutable $until, ?array $claimEvidence,
        \DateTimeImmutable $claimedAt): AttemptToken
    {
        $claim = bin2hex(random_bytes(16));
        $id = (int) DB::table(OperationSchema::ATTEMPTS)->insertGetId(['step_id' => $stepId, 'ordinal' => $ordinal, 'claim_key' => $claim,
            'claimed_at' => OperationAttempts::at($claimedAt), 'claim_until' => OperationAttempts::at($until), 'send_state' => SendState::DefinitelyUnsent->value]);
        $this->point($stepId, $id);
        if ($claimEvidence !== null) {
            $this->append($operationId, $id, 'claim', 'local', 'claimed', ['identity' => $claim, ...$claimEvidence], 'claim');
        }
        return new AttemptToken($operationId, $stepId, $id, $ordinal, $claim);
    }

    /** Records the exact admission evaluated by AcquisitionResult in this transaction. */
    public function recordAcquisitionAdmission(int $operationId, AcquisitionAdmission $admission, int $revision,
        ?AttemptToken $attempt, array $proof): int
    {
        self::requireTransaction();
        return $this->append($operationId, $attempt?->attemptId, 'admission_window', 'local', $admission->value,
            $proof, 'admission_window:'.$revision)
            ?? throw new \DomainException('Acquisition admission already recorded.');
    }

    private function stepId(int $operationId, StepKey $key): int
    {
        return (int) (OperationAttempts::step($operationId, $key, true)?->id
            ?? DB::table(OperationSchema::STEPS)->insertGetId(['operation_id' => $operationId, 'step_type' => $key->type, 'sequence' => $key->sequence]));
    }

    /** Ends a current pre-seal claim. A sealed or replaced attempt is stale and keeps its state. */
    public function releasePreSeal(AttemptToken $token): Transition
    {
        self::requireTransaction(); $facts = OperationAttempts::attempt($token, true);
        $now = $this->clock->now();
        if (!$facts?->current || $facts->sealed() || $facts->released || !OperationAttempts::definitelyUnsent($facts)
            || !OperationAttempts::recordedLease($facts) || $now < $facts->claimedAt) { return Transition::Stale; }
        $this->archive($facts, $now);
        return Transition::Applied;
    }

    /** Retire a purchase, renewal or contact attempt only after the ledger proves the sealed attempt never reached the wire. */
    public function releaseUnsent(AttemptToken $token): Transition
    {
        self::requireTransaction();
        $facts = OperationAttempts::attempt($token, true);
        $now = $this->clock->now();
        if (!$facts?->current || $facts->released || $facts->claimedAt === null || $now < $facts->claimedAt
            || !DB::table(OperationSchema::STEPS)->where('id', $token->stepId)
                ->whereIn('step_type', ['register', 'transfer', 'renew', StepKey::profile()->type])->exists()
            || !OperationAttempts::sealedRefusal($facts, lock: true)) { return Transition::Stale; }

        $this->release($facts, $now);
        return Transition::Applied;
    }

    /** Ends the step's current pre-seal claim, or its sealed attempt once the ledger proves that bought nothing. Any other seal keeps its state. */
    public function releaseCurrent(int $operationId, StepKey $key): Transition
    {
        self::requireTransaction(); $facts = OperationAttempts::current($operationId, $key, true);
        return $facts ? ($facts->sealed() ? $this->releaseUnsent($facts->token) : $this->releasePreSeal($facts->token)) : Transition::Stale;
    }

    /** A writer whose history times are the caller's locked decision time. */
    public static function at(\DateTimeImmutable $now): self
    { return new self(new class($now) implements Clock { public function __construct(private \DateTimeImmutable $now) {} public function now(): \DateTimeImmutable { return $this->now; } }); }

    /** Seals the current live claim. From here the send is possibly sent until a reply or local refusal proves otherwise. */
    public function seal(AttemptToken $token, SealTerms $terms, ?array $admission = null): Transition
    {
        self::requireTransaction(); $now = $this->clock->now(); $facts = OperationAttempts::attempt($token, true);
        if (!$facts?->claiming($now) || $terms->dispatchUntil <= $now) { return Transition::Stale; }
        DB::table(OperationSchema::ATTEMPTS)->where('id', $token->attemptId)->whereNull('sealed_at')->update([
            'operation_revision' => $terms->operationRevision, 'request_digest' => $terms->requestDigest, 'sealed_at' => OperationAttempts::at($now),
            'dispatch_until' => OperationAttempts::at($terms->dispatchUntil), 'send_state' => SendState::PossiblySent->value,
            'authorized_amount' => $terms->authorized->amount, 'authorized_currency' => $terms->authorized->currency, 'mode' => $terms->mode]);
        $this->bump($token->stepId);
        if ($admission !== null) {
            $this->append($token->operationId, $token->attemptId, 'admission', 'local', 'sealed', $admission, 'admission');
        }
        return Transition::Applied;
    }

    /** Retain a local capacity decision on its worker attempt before dropping the current pointer. */
    public function deferClaim(AttemptToken $token, bool $counted = true): Transition
    {
        self::requireTransaction();
        $facts = OperationAttempts::attempt($token, true);
        $now = $this->clock->now();
        if (!$facts?->claiming($now) || !OperationAttempts::definitelyUnsent($facts)
            || $facts->claimedAt === null || $now < $facts->claimedAt) { return Transition::Stale; }
        $this->append($token->operationId, $token->attemptId, 'capacity', 'local', 'deferred', $counted ? [] : ['counted' => false], 'capacity');
        $this->archive($facts, $now);
        return Transition::Applied;
    }

    /** The caller proved that the TEST purchase counter stopped this worker before any provider exchange. */
    public function refuseTestCapacity(AttemptToken $token, array $proof, bool $balance): Transition
    {
        self::requireTransaction();
        $facts = OperationAttempts::attempt($token, true);
        $now = $this->clock->now();
        if (!$facts?->current || $facts->released || Operations::ended($facts->claimUntil, $now)
            || $facts->claimedAt === null || $now < $facts->claimedAt
            || ($facts->sealed() ? OperationAttempts::unresolvedRead($facts) : !OperationAttempts::definitelyUnsent($facts))) {
            return Transition::Stale;
        }
        if ($facts->sealed() && $this->recordReply($token, WireOutcome::localRefusal('test_capacity')) !== Transition::Applied) {
            return Transition::Stale;
        }
        $this->append($token->operationId, $token->attemptId, 'test_capacity', 'local', $balance ? 'balance' : 'fresh', $proof, 'test_capacity');
        $this->release($facts, $now);
        return Transition::Applied;
    }

    /**
     * Spends the sealed attempt's one wire permission before its dispatch deadline. A second consumption is stale,
     * and so is one after any settlement, which the locking read sees even past an earlier snapshot.
     */
    public function consumeGrant(AttemptToken $token): Transition
    {
        self::requireTransaction(); $facts = OperationAttempts::attempt($token, true);
        if (!$facts?->current || $facts->released || !$facts->sealed() || $facts->claimUntil === null || $facts->dispatchUntil === null
            || $facts->grantConsumedAt !== null || $facts->sendState !== SendState::PossiblySent) { return Transition::Stale; }
        if (DB::table(OperationSchema::EVIDENCE)->where('attempt_id', $token->attemptId)->whereIn('kind', ['settlement', PurchaseFinalAnswer::KIND])
            ->lockForUpdate()->first(['id'])) { return Transition::Stale; }
        $now = OperationAttempts::at($this->clock->now());
        $updated = DB::table(OperationSchema::ATTEMPTS)->where('id', $token->attemptId)->whereNull('grant_consumed_at')
            ->where('dispatch_until', '>', $now)->update(['grant_consumed_at' => $now]);
        return $updated === 1 ? Transition::Applied : Transition::Stale;
    }

    /** Records the sealed attempt's one wire outcome. Only a proved local refusal makes it definitely unsent. */
    public function recordReply(AttemptToken $token, WireOutcome $outcome): Transition
    {
        self::requireTransaction(); $facts = OperationAttempts::attempt($token, true);
        if (!$facts?->sealed() || !$facts->current) { return Transition::Stale; }
        if (!$this->append($token->operationId, $token->attemptId, 'reply', $outcome->kind, $outcome->outcome, $outcome->evidence, 'reply')) { return Transition::Stale; }
        if ($facts->sendState === SendState::PossiblySent && $outcome->sendState !== SendState::PossiblySent) {
            DB::table(OperationSchema::ATTEMPTS)->where('id', $token->attemptId)->update(['send_state' => $outcome->sendState->value]);
            $this->bump($token->stepId);
        }
        return Transition::Applied;
    }

    /** The reply a lost send would have had, proved by a later read. Written once beside the unknown reply. */
    public function recordFoundReply(AttemptToken $token, array $evidence): void
    { self::requireTransaction(); $this->append($token->operationId, $token->attemptId, 'found_reply', 'registrar_read', 'pending', $evidence, 'found_reply'); }

    /** A registrar's immediate acquisition outcome after it has been correlated to the holding. */
    public function recordAcquisitionDecision(AttemptToken $token, string $state, array $proof): Transition
    {
        self::requireTransaction();
        $facts = OperationAttempts::attempt($token, true);
        if (!$facts?->sealed() || !$facts->current
            || !OperationAttempts::evidence($token->operationId, $token->attemptId, 'reply')) { return Transition::Stale; }
        return $this->append($token->operationId, $token->attemptId, 'decision', 'reply', $state, $proof, 'decision')
            ? Transition::Applied : Transition::Stale;
    }

    /** A supported accepted order remains independent of the final negative answer. */
    public function recordAcquisitionAnswer(AttemptToken $token, array $answer): Transition
    {
        self::requireTransaction();
        $facts = OperationAttempts::attempt($token, true);
        return ($answer['outcome'] ?? null) === 'accepted' && $facts?->current && $facts->sealed()
            && !$facts->reading($this->clock->now())
            && $this->append($token->operationId, $token->attemptId, 'answer', 'staff_answer', 'accepted', ['answer' => $answer], 'answer')
            ? Transition::Applied : Transition::Stale;
    }

    /** Fence the expired reader before validating the final answer against the resulting revision. */
    public function fencePurchaseReader(AttemptFacts $facts): ?AttemptFacts
    {
        self::requireTransaction();
        if ($facts->readToken === null && $facts->readUntil === null) { return $facts; }
        if ($facts->readToken === null || !preg_match('/^[a-f0-9]{32}$/D', $facts->readToken)
            || $facts->readUntil === null || $facts->reading($this->clock->now())) { return null; }
        $read = new ReadToken($facts->token, $facts->readToken, $facts->readUntil, $facts->readUnresolved, $facts->requestDigest);
        return $this->closeRead($read, PurchaseReadOutcome::Interrupted) ? OperationAttempts::attempt($facts->token, true) : null;
    }

    public function recordPurchaseFinalAnswer(AttemptFacts $facts, int $reviewedRevision, ?PurchaseFinalAnswer $prior, array $answer): ?int
    {
        self::requireTransaction();
        $token = $facts->token;
        $current = OperationAttempts::attempt($token, true);
        $revision = $current?->purchaseEvidence?->revision;
        if (!$current?->current || !$current->sealed() || $current->released || $revision === null
            || $current->readToken !== null || $current->readUntil !== null
            || $revision !== $facts->purchaseEvidence->revision || $prior?->revision === $revision) { return null; }
        return $this->append($token->operationId, $token->attemptId, PurchaseFinalAnswer::KIND, 'staff_answer', $answer['outcome'], [
            'revision' => $revision, 'reviewed_revision' => $reviewedRevision, 'replaces' => $prior?->id, 'answer' => $answer,
        ], PurchaseFinalAnswer::KIND.':'.$revision);
    }

    /** A new read claim on the sealed attempt. A live read is busy. An earlier claim that was never closed leaves uncertainty. */
    public function openRead(AttemptToken $token, \DateTimeImmutable $until): ReadToken|Transition
    {
        self::requireTransaction(); $now = $this->clock->now(); $facts = OperationAttempts::attempt($token, true);
        if (!$facts?->sealed() || !$facts->current || $until <= $now) { return Transition::Stale; }
        if ($facts->reading($now)) { return Transition::Busy; }
        $inherited = $facts->readUnresolved || $facts->readToken !== null; $read = bin2hex(random_bytes(16));
        DB::table(OperationSchema::ATTEMPTS)->where('id', $token->attemptId)->update(['read_token' => $read,
            'read_until' => OperationAttempts::at($until), ...($facts->readToken !== null ? self::interruptRead($facts) : [])]);
        $this->bump($token->stepId);
        return new ReadToken($token, $read, $until, $inherited, $facts->requestDigest);
    }

    /** True while this read owns the attempt, inherited no uncertainty and is inside its deadline. */
    public function readCurrent(ReadToken $read): bool
    {
        $facts = OperationAttempts::attempt($read->attempt, DB::transactionLevel() > 0); $now = $this->clock->now();
        return $facts !== null && $facts->readToken !== null && hash_equals($facts->readToken, $read->token)
            && !$facts->readUnresolved && $facts->reading($now);
    }

    /** A stale finisher cannot change the schedule or use its evidence once a successor owns the read. */
    public function ownsRead(ReadToken $read, bool $allowExpired = false): bool
    {
        $facts = OperationAttempts::attempt($read->attempt, true);
        return $facts?->current && $facts->readToken !== null && hash_equals($facts->readToken, $read->token)
            && ($allowExpired || $facts->reading($this->clock->now()));
    }

    /** Releases this read. A stale finisher cannot clear a successor; inherited uncertainty stays. */
    public function closeRead(ReadToken $read, PurchaseReadOutcome $outcome = PurchaseReadOutcome::Completed): bool
    {
        self::requireTransaction(); $facts = OperationAttempts::attempt($read->attempt, true);
        if (!$facts || $facts->readToken === null || !hash_equals($facts->readToken, $read->token)) { return false; }
        DB::table(OperationSchema::ATTEMPTS)->where('id', $read->attempt->attemptId)->update(['read_token' => null, 'read_until' => null,
            ...($outcome === PurchaseReadOutcome::Interrupted || (!$facts->reading($this->clock->now()) && AcquisitionAttempt::key($facts->stepType))
                ? self::interruptRead($facts) : [])]);
        $this->bump($read->attempt->stepId);
        return true;
    }

    private static function interruptRead(AttemptFacts $facts): array
    {
        return ['read_unresolved' => true, ...($facts->purchaseEvidence && AcquisitionAttempt::key($facts->stepType)
            ? ['purchase_evidence' => $facts->purchaseEvidence->encrypted(1)] : [])];
    }

    /**
     * Retains the first positive observation of the current sealed attempt. Any reader of that attempt may append it,
     * even after a successor took the read claim, so it changes no claim or stamp.
     */
    public function recordObservation(AttemptToken $token, array $observation, \DateTimeImmutable $observedAt): Transition
    {
        self::requireTransaction(); $facts = OperationAttempts::attempt($token, true);
        if (!$facts?->current || !$facts->sealed()) { return Transition::Stale; }
        return $this->append($token->operationId, $token->attemptId, 'observation', 'registrar_read', 'positive', $observation, 'observation', $observedAt)
            ? Transition::Applied : Transition::Stale;
    }

    /**
     * A settlement that resolves an uncertain send as not sent. Only a current read that inherited no uncertainty
     * may record it, and only while the grant is unspent.
     */
    public const NOT_SENT = 'not_sent';

    /**
     * Records the attempt's settlement through the read that found it. New positive proof only needs the read it came
     * from; resolving the send as not sent also needs a read that inherited no uncertainty and an unspent grant,
     * since a spent grant's send may still complete.
     */
    public function settle(ReadToken $read, string $outcome, array $settlement): Transition
    {
        self::requireTransaction();
        $owned = $outcome === self::NOT_SENT
            ? $this->readCurrent($read) && OperationAttempts::attempt($read->attempt, true)?->grantConsumedAt === null
            : $this->ownsRead($read);
        if (!$owned) { return Transition::Stale; }
        return $this->append($read->attempt->operationId, $read->attempt->attemptId, 'settlement', 'registrar_read', $outcome, $settlement, 'settlement')
            ? Transition::Applied : Transition::Stale;
    }

    /** Positive proof a read captured that waits for charge review. Only the read that found it may record it, once. */
    public function hold(ReadToken $read, array $proof): Transition
    {
        self::requireTransaction();
        if (!$this->ownsRead($read)) { return Transition::Stale; }
        return $this->append($read->attempt->operationId, $read->attempt->attemptId, 'held', 'registrar_read', 'review', $proof, 'held')
            ? Transition::Applied : Transition::Stale;
    }

    /**
     * Settles the exact proof a read held for charge review, through its staff approval. The approval carries the
     * staff and read evidence and becomes the attempt's one settlement.
     */
    public function approveHeld(AttemptToken $token, array $approval): Transition
    {
        self::requireTransaction(); $facts = OperationAttempts::attempt($token, true);
        if (!$facts?->sealed()) { return Transition::Stale; }
        $held = OperationAttempts::evidence($token->operationId, $token->attemptId, 'held')['evidence']['settlement'] ?? null;
        if ($held === null || $held !== ($approval['settlement'] ?? null)) { return Transition::Stale; }
        return $this->append($token->operationId, $token->attemptId, 'settlement', 'staff_review', 'succeeded', $approval, 'settlement')
            ? Transition::Applied : Transition::Stale;
    }

    /**
     * Audited negative proof: staff recorded the registrar's answer that the sealed send was not processed. Only a
     * current read that inherited no uncertainty may record it, while the attempt retains no positive proof. It takes
     * the attempt's one settlement, so no later settlement can follow it.
     */
    public function recordUnprocessed(ReadToken $read, array $answer): Transition
    {
        self::requireTransaction(); $a = $read->attempt;
        if (!$this->readCurrent($read)) { return Transition::Stale; }
        if (OperationAttempts::hasAcquisitionSettlementEvidence($a, lock: true)) { return Transition::Stale; }
        return $this->append($a->operationId, $a->attemptId, 'answer', 'staff_answer', 'not_processed', $answer, 'settlement')
            ? Transition::Applied : Transition::Stale;
    }

    /** Operation-level local terminal proof, such as a never-sent unpaid closure. Recorded once. */
    public function recordTerminal(int $operationId, string $outcome, array $proof): Transition
    {
        self::requireTransaction();
        return $this->append($operationId, null, 'terminal', 'local', $outcome, $proof, 'terminal') ? Transition::Applied : Transition::Stale;
    }

    private function archive(AttemptFacts $facts, \DateTimeImmutable $now): void
    {
        if ($facts->sealed()) { throw new \LogicException('A sealed attempt requires local refusal proof.'); }
        $this->release($facts, $now);
    }

    private function release(AttemptFacts $facts, \DateTimeImmutable $now): void
    {
        DB::table(OperationSchema::ATTEMPTS)->where('id', $facts->token->attemptId)->whereNull('released_at')
            ->update(['released_at' => OperationAttempts::at($now)]);
        $this->point($facts->token->stepId, null);
    }

    private function point(int $stepId, ?int $attemptId): void
    { DB::table(OperationSchema::STEPS)->where('id', $stepId)->update(['current_attempt_id' => $attemptId, 'revision' => DB::raw('revision + 1')]); }

    private function bump(int $stepId): void
    { DB::table(OperationSchema::STEPS)->where('id', $stepId)->update(['revision' => DB::raw('revision + 1')]); }

}
