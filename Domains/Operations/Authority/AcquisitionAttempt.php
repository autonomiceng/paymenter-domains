<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Contracts\Encryption\DecryptException;
use Paymenter\Extensions\Servers\Domains\Models\Operation;

/** Acquisition evidence as seen by checkout, staff, profile and refund readers. */
final readonly class AcquisitionAttempt
{
    private const KINDS = ['claim', 'admission', 'reply', 'decision', 'test_capacity', 'capacity', 'answer', 'settlement'];
    private const HISTORY_KINDS = ['claim' => true, 'capacity' => true, 'test_capacity' => true];

    private function __construct(public AttemptFacts $facts, private string $action, private array $rows, private array $origin, private array $history) {}

    public static function key(string $action): ?StepKey
    {
        return in_array($action, ['register', 'transfer'], true) ? new StepKey($action, 1) : null;
    }

    public static function of(int $id, string $action, bool $lock = false): ?self
    {
        $key = self::key($action);
        $facts = $key ? OperationAttempts::latest($id, $key, $lock) : null;
        if (!$facts) { return null; }
        $rows = OperationAttempts::evidenceMany([$id], self::KINDS, $lock, [$id => $facts->token->stepId]);
        return self::fromRows($facts, $action, $rows[$id] ?? []);
    }

    /** One bad attempt must fail closed at its own reader without hiding the other rows. */
    public static function many(array $facts, bool $lock = false): array
    {
        $steps = array_map(static fn (array $entry): int => $entry['facts']->token->stepId, $facts);
        $rows = OperationAttempts::evidenceMany(array_keys($facts), self::KINDS, $lock, $steps);
        $attempts = [];
        foreach ($facts as $id => ['facts' => $attempt, 'action' => $action]) {
            try { $attempts[$id] = self::fromRows($attempt, $action, $rows[$id] ?? []); }
            catch (DecryptException|\DomainException $error) { $attempts[$id] = $error; }
        }
        return $attempts;
    }

    private static function fromRows(AttemptFacts $facts, string $action, array $rows): self
    {
        $history = [];
        ksort($rows);
        foreach ($rows as $id => $attempt) {
            $evidence = $id === $facts->token->attemptId ? $attempt : array_intersect_key($attempt, self::HISTORY_KINDS);
            if (in_array(OperationAttempts::UNREADABLE, $evidence, true)) { throw new DecryptException('Acquisition attempt evidence is unreadable.'); }
            if (isset($attempt['capacity']['recorded_at'])) { $history['capacity_deferrals'][] = $attempt['capacity']['recorded_at']; }
            if (($attempt['test_capacity']['outcome'] ?? null) === 'fresh') {
                $history['test_call_refusals'][] = $attempt['test_capacity']['evidence'];
            }
        }
        $current = $rows[$facts->token->attemptId] ?? [];
        $claim = $current['claim'] ?? [];
        if (($claim['source'] ?? null) !== 'local' || ($claim['outcome'] ?? null) !== 'claimed'
            || ($claim['evidence']['identity'] ?? null) !== $facts->token->claimKey) {
            throw new \DomainException('Acquisition claim evidence unavailable.');
        }
        $origin = $claim['evidence'];
        if (array_key_exists('origin_attempt_id', $origin)) {
            $originId = $origin['origin_attempt_id'];
            $original = is_int($originId) ? $rows[$originId]['claim'] ?? [] : [];
            if (($original['source'] ?? null) !== 'local' || ($original['outcome'] ?? null) !== 'claimed'
                || $original['attempt_ordinal'] >= $facts->token->ordinal
                || ($original['evidence']['identity'] ?? null) !== $original['attempt_claim_key']
                || array_key_exists('origin_attempt_id', $original['evidence'])) {
                throw new \DomainException('Original acquisition claim unavailable.');
            }
            $origin = [...$original['evidence'], 'origin_attempt_id' => $originId];
        }
        if (!is_string($origin['identity'] ?? null)) { throw new \DomainException('Original acquisition identity unavailable.'); }
        return new self($facts, $action, $current, $origin, $history);
    }

    public function originId(): int { return $this->origin['origin_attempt_id'] ?? $this->facts->token->attemptId; }
    public function originClaimKey(): string { return $this->origin['identity']; }

    public function contactRecheckSince(): ?\DateTimeImmutable
    {
        $claim = $this->rows['claim'];
        return ($claim['evidence']['contact_recheck'] ?? false) === true
            ? new \DateTimeImmutable($claim['recorded_at']) : null;
    }

    /** Immutable bounds on the active purchase seal. */
    public function sealedWindow(): ?array
    {
        return $this->facts->current && $this->sealed() ? ($this->rows['admission']['evidence']['window'] ?? null) : null;
    }

    public function hasOriginalClaim(): bool
    { return ($this->rows['test_capacity']['outcome'] ?? null) !== 'fresh'; }

    public function sealed(): bool { return $this->facts->sealed() && !$this->facts->released; }

    public function sentAt(): ?\DateTimeImmutable { return $this->sealed() ? $this->facts->sealedAt : null; }

    public function digest(): ?string { return $this->hasOriginalClaim() && is_string($this->origin['digest'] ?? null) ? $this->origin['digest'] : null; }

    public function answer(): ?array
    {
        return $this->rows['settlement']['evidence']['answer'] ?? $this->rows['answer']['evidence']['answer'] ?? null;
    }

    public function claimKey(): ?string { return $this->hasOriginalClaim() ? $this->origin['identity'] : null; }

    public function claimFunding(): ?array
    { return $this->hasOriginalClaim() && is_array($this->origin['funding'] ?? null) ? $this->origin['funding'] : null; }

    public function sealFunding(): ?array
    {
        return $this->sealed() && $this->hasOriginalClaim()
            ? AcquisitionSealFunding::resolve($this->facts, $this->rows['admission'] ?? null, $this->originId(), $this->origin)
            : null;
    }

    private function admission(): array
    { return $this->sealed() ? ($this->rows['admission']['evidence'] ?? throw new \DomainException('Acquisition admission evidence unavailable.')) : []; }

    public function transferAdmission(): ?array
    { return $this->admission()['transfer_admission'] ?? null; }

    public function authorizedCost(): ?array
    { return $this->sealed() ? ['amount' => $this->facts->authorizedAmount, 'currency' => $this->facts->authorizedCurrency] : null; }

    public function reconciliation(): ?array
    { return $this->rows['settlement']['evidence']['reconciliation'] ?? null; }

    public function history(): array { return $this->history; }

    public function reply(): ?array { return $this->rows['reply'] ?? null; }

    public function decision(): ?array { return $this->rows['decision'] ?? null; }

    public function registrationAdmission(): ?array
    { return $this->rows['admission']['evidence']['registration_admission'] ?? null; }

    public function untouched(): bool { return !$this->hasOriginalClaim() && $this->history === []; }

    public function sendFailure(): ?array
    { return $this->recordedReply()['send_failure'] ?? null; }

    public function registrarReply(): mixed
    { return $this->recordedReply()['evidence']['registrarReply'] ?? null; }

    private function recordedReply(): array
    { return $this->sealed() && $this->hasOriginalClaim() ? $this->rows['reply']['evidence'] ?? [] : []; }

    /** Compare the recorded facts retained at preflight or seal, including explicit nulls in evidence. */
    public function matchesDispatchEvidence(self $saved): bool
    {
        if ($this->action !== $saved->action || $this->claimKey() !== $saved->claimKey() || $this->originId() !== $saved->originId()
            || $this->sealed() !== $saved->sealed() || $this->history !== $saved->history
            || $this->claimFunding() !== $saved->claimFunding() || $this->sealFunding() !== $saved->sealFunding()) { return false; }
        if (!$this->sealed()) { return true; }

        $admission = [$this->action === 'transfer' ? 'transfer_admission' : 'registration_admission' => true];
        return $this->facts->sendState === $saved->facts->sendState
            && $this->sentAt()->format(DATE_ATOM) === $saved->sentAt()->format(DATE_ATOM)
            && $this->authorizedCost() === $saved->authorizedCost()
            && array_intersect_key($this->admission(), $admission) === array_intersect_key($saved->admission(), $admission)
            && $this->reply() === $saved->reply() && $this->decision() === $saved->decision()
            && array_intersect_key($this->rows['settlement']['evidence'] ?? [], ['reconciliation' => true])
                === array_intersect_key($saved->rows['settlement']['evidence'] ?? [], ['reconciliation' => true]);
    }

    /** Retained serialization for saved registrar identities and existing fixture consumers. */
    public function attempt(): array
    {
        if (!$this->hasOriginalClaim()) { return $this->history; }
        $settlement = array_intersect_key($this->rows['settlement']['evidence'] ?? [], ['reconciliation' => true]);
        $attempt = ['claim_key' => $this->originClaimKey(), 'seal' => $this->sealed() ? 'sealed' : 'absent',
            'send_state' => $this->sealed() ? $this->facts->sendState->value : 'definitely_unsent'];
        if (!$this->sealed()) { return [...$attempt, ...$this->history]; }
        $admission = $this->admission();
        $admissionKey = $this->action === 'transfer' ? 'transfer_admission' : 'registration_admission';
        return [...$attempt, ...$this->history, 'dispatch_attempted_at' => $this->sentAt()->format(DATE_ATOM),
            'authorized_cost' => $this->authorizedCost(),
            ...array_intersect_key($admission, [$admissionKey => true]), ...array_diff_key($this->rows['reply']['evidence'] ?? [], ['reason' => true]),
            ...($this->rows['decision']['evidence'] ?? []),
            ...$settlement];
    }

    /** An older code path may save the projection with new, separately owned operation facts. */
    public static function retain(array $projection, ?array $value): ?array
    {
        if (array_intersect_key($value ?? [], $projection) !== $projection) {
            // Array key order is not part of these independent facts.
            foreach ($projection as $key => $fact) {
                if (!array_key_exists($key, $value ?? []) || $value[$key] !== $fact) {
                    throw new \DomainException('Attempt evidence is write-once.');
                }
            }
        }
        return array_diff_key($value ?? [], $projection) ?: null;
    }

    /** Raw claim facts on a step-backed acquisition are contradictory. Refuse any stale worker that sees them. */
    public static function conflicts(Operation $op): bool
    {
        if ($op->getRawOriginal('started_at') !== null || $op->getRawOriginal('request_fingerprint') !== null
            || $op->getRawOriginal('lease_expires_at') !== null) { return true; }
        if (!($raw = $op->getRawOriginal('attempt'))) { return false; }
        $stored = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($raw), true, 32, JSON_THROW_ON_ERROR);
        return (bool) array_intersect_key($stored, array_flip(['claim_key', 'seal', 'dispatch_attempted_at', 'execution']));
    }
    public static function sameClaim(Operation $a, Operation $b): bool
    {
        return self::lockedClaim($a, $b) !== null;
    }
    public static function lockedClaim(Operation $a, Operation $b): ?AttemptFacts
    {
        return $a->state === 'running' && $b->state === 'running' && $a->transition_revision === $b->transition_revision
            ? self::lockedWorker($a, $b) : null;
    }
    public static function sameWorker(Operation $a, Operation $b): bool
    {
        return self::lockedWorker($a, $b) !== null;
    }
    private static function lockedWorker(Operation $a, Operation $b): ?AttemptFacts
    {
        if (!($token = $b->acquisitionWorker) || $token->operationId !== (int) $a->id) { return null; }
        $facts = OperationAttempts::attempt($token, true);
        return $facts?->current && !$facts->released && !self::conflicts($a) ? $facts : null;
    }
}
