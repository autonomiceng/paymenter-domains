<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\PurchaseReadFact;
use Paymenter\Extensions\Servers\Domains\Data\{AttemptEvidence, SendState};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Services\FreshTransaction;

trait WritesOperationEvidence
{
    public const CLOSE_AUTHORITY = 'close_authority', DISPUTE_ASSESSMENT = 'dispute_assessment', VOID_RELEASE = 'void_release', CLOSED_ADOPTION = 'closed_adoption';
    public const STAFF_REFUND = 'staff_payment_refund';
    public const MONEY_DECISIONS = [self::STAFF_REFUND, self::DISPUTE_ASSESSMENT, self::VOID_RELEASE, self::CLOSED_ADOPTION];

    /** Staff authority to close a request and return its payment. Recorded once: a second close writes nothing. */
    public function recordCloseAuthority(int $operationId, array $authority): Transition
    { self::requireTransaction(); return $this->append($operationId, null, self::CLOSE_AUTHORITY, 'staff_review', 'approved', $authority, self::CLOSE_AUTHORITY) ? Transition::Applied : Transition::Stale; }

    /** A money decision no native row records, written in the caller's locked money decision: how much of a lost dispute
     * one receipt owes ({dispute, increment, payment, lost, owed}), that a void allocation was released ({allocation, minor},
     * zero included), a staff payment split by line, or that a closed request adopted the gateway's own return of one receipt ({allocation}). Recorded once per
     * identity: a replay writes nothing. */
    public function recordMoneyDecision(int $operationId, string $kind, string $identity, array $evidence): Transition
    {
        self::requireTransaction();
        if (!in_array($kind, self::MONEY_DECISIONS, true)) { throw new \LogicException('Unknown money decision.'); }
        return $this->append($operationId, null, $kind, 'local', 'recorded', $evidence, $kind.':'.$identity) ? Transition::Applied : Transition::Stale;
    }

    public function mergePurchaseEvidence(ReadToken $read, AttemptEvidence $original, PurchaseReadFact $fact, \DateTimeImmutable $observedAt): Transition
    {
        return FreshTransaction::run(function () use ($read, $original, $fact, $observedAt): Transition {
            $token = $read->attempt;
            $op = Operation::whereKey($token->operationId)->lockForUpdate()->first();
            $sealed = OperationAttempts::attempt($token, true);
            if (!$sealed?->sealed() || $sealed->sendState === SendState::DefinitelyUnsent || $sealed->requestDigest === null
                || $sealed->requestDigest !== $read->requestDigest || $sealed->sealedAt != $original->windowStart
                || $sealed->stepType !== $original->query->action->value || !$op || $op->operation_key !== $original->operationKey
                || $observedAt < $sealed->sealedAt) { return Transition::Stale; }
            $summary = $sealed->purchaseEvidence ?? throw new \DomainException('Unreadable purchase evidence.');
            $merged = $summary->merge($original, $fact, $observedAt);
            if ($merged !== $summary) {
                DB::table(OperationSchema::ATTEMPTS)->where('id', $token->attemptId)->update(['purchase_evidence' => $merged->encrypted()]);
            }
            return Transition::Applied;
        });
    }

    /** An exact readback of the ID a profile reply returned. Each read appends; freshness reads the latest. */
    public function recordProfileReadback(AttemptToken $token): Transition
    {
        self::requireTransaction(); $facts = OperationAttempts::attempt($token, true); $now = $this->clock->now();
        if (!$facts?->current || !$facts->sealed() || $facts->stepType !== StepKey::profile()->type
            || (OperationAttempts::evidence($token->operationId, $token->attemptId, 'reply', true)['source'] ?? null) !== 'reply') { return Transition::Stale; }
        // A second read at the same instant observes the same fact.
        $this->append($token->operationId, $token->attemptId, ProfileAttempt::READBACK, 'registrar_read', 'verified', [],
            ProfileAttempt::READBACK.':'.$now->format('U.u'), $now);
        return Transition::Applied;
    }

    /** Contact recovery history: each readmission and the one disposition are appended once and never rewritten. */
    public function recordContact(int $operationId, string $kind, array $entry, string $identity): bool
    {
        self::requireTransaction();
        return $this->append($operationId, null, $kind, 'local', 'recorded', $entry, $identity) !== null;
    }

    /**
     * One row per authority identity; null when that identity already has evidence. The plain read can miss a row
     * committed after the caller's snapshot, so the unique authority key decides.
     */
    private function append(int $operationId, ?int $attemptId, string $kind, string $source, string $outcome, array $evidence,
        string $identity, ?\DateTimeImmutable $observedAt = null): ?int
    {
        $key = hash('sha256', implode('|', [$operationId, $attemptId ?? '-', $identity]));
        if (DB::table(OperationSchema::EVIDENCE)->where('authority_key', $key)->exists()) { return null; }
        // json_decode counts one level more than json_encode, so this is the deepest evidence the reader accepts.
        $encoded = json_encode($evidence, JSON_THROW_ON_ERROR, OperationAttempts::EVIDENCE_DEPTH - 1);
        $now = $this->clock->now();
        try {
            return (int) DB::table(OperationSchema::EVIDENCE)->insertGetId(['operation_id' => $operationId, 'attempt_id' => $attemptId, 'source' => $source,
                'kind' => $kind, 'outcome' => $outcome, 'observed_at' => $observedAt ? OperationAttempts::at($observedAt) : null,
                'recorded_at' => OperationAttempts::at($now), 'authority_key' => $key,
                'evidence' => Crypt::encryptString($encoded)]);
        } catch (UniqueConstraintViolationException $e) {
            // The driver message names the violated key; the statement text always names the column.
            if (!str_contains((string) ($e->errorInfo[2] ?? ''), 'authority_key')) { throw $e; }
            return null;
        }
    }

    private static function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1 || !DB::connection()->getPdo()->inTransaction()) { throw new \LogicException('Operation writes require the caller\'s locked transaction.'); }
    }
}
