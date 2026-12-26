<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;

/** Reads steps, attempts and evidence. Callers that act on a result hold the operation lock. */
final class OperationAttempts
{
    /** The json_decode depth of stored evidence. The writer refuses deeper evidence before it is stored. */
    public const EVIDENCE_DEPTH = 32;

    /** What evidenceMany() gives for a row that no longer decrypts. */
    public const UNREADABLE = ['unreadable' => true];

    /** The claim evidence purchaseSend() checks for each attempt. */
    public const CLAIM_KINDS = ['claim', 'admission', 'test_capacity', 'capacity'];

    /** Retained evidence that rules out an unsent purchase, even when its contents are unreadable. */
    public static function settlementKinds(bool $unsealed): array
    {
        return ['observation', 'held', 'settlement', 'answer', PurchaseFinalAnswer::KIND, ...($unsealed ? ['admission', 'reply', 'decision'] : [])];
    }

    public static function definitelyUnsent(AttemptFacts $attempt): bool
    {
        return $attempt->sendState === SendState::DefinitelyUnsent
            && ($attempt->sealed() || $attempt->grantConsumedAt === null)
            && !self::unresolvedRead($attempt);
    }

    public static function unresolvedRead(AttemptFacts $attempt): bool
    { return $attempt->readToken !== null || $attempt->readUntil !== null || $attempt->readUnresolved; }

    /** $ledger: the rows a list read for the whole page (SendLedger), in place of reads for this attempt. */
    public static function releasedUnsent(AttemptFacts $attempt, bool $lock = false, ?SendLedger $ledger = null): bool
    {
        return self::orderedRelease($attempt)
            && ($attempt->sealed() ? self::sealedRefusal($attempt, $lock, $ledger) : self::unsealedUnsent($attempt, $lock, $ledger));
    }

    private static function orderedRelease(AttemptFacts $attempt): bool
    {
        return $attempt->released && !$attempt->current && $attempt->claimedAt !== null
            && $attempt->releasedAt !== null && $attempt->releasedAt >= $attempt->claimedAt;
    }

    public static function unsealedUnsent(AttemptFacts $attempt, bool $lock, ?SendLedger $ledger = null): bool
    {
        return !$attempt->sealed() && self::definitelyUnsent($attempt)
            && !($ledger ? $ledger->settled($attempt, unsealed: true) : self::hasAcquisitionSettlementEvidence($attempt->token, $lock, unsealed: true));
    }

    /** Only the transport's durable local refusal, or the registrar's own answer, proves the send bought nothing. */
    public static function sealedRefusal(AttemptFacts $attempt, bool $lock = false, ?SendLedger $ledger = null): bool
    {
        if (!$attempt->sealed() || $attempt->claimedAt === null || $attempt->sealedAt < $attempt->claimedAt
            || !self::definitelyUnsent($attempt)) { return false; }
        $token = $attempt->token;
        $evidence = static fn (string $kind): ?array => $ledger ? $ledger->first($token, $kind) : self::evidence($token->operationId, $token->attemptId, $kind, $lock);
        $reply = $evidence('reply');
        if (!in_array($reply['source'] ?? null, WireOutcome::UNSENT_SOURCES, true) || ($reply['outcome'] ?? null) !== 'unsent'
            || !is_string($reply['recorded_at'] ?? null)) { return false; }
        $at = new \DateTimeImmutable($reply['recorded_at']);
        $grant = $attempt->grantConsumedAt;
        return $at >= $attempt->sealedAt && ($grant === null || $grant >= $attempt->sealedAt && $grant < $attempt->dispatchUntil && $at >= $grant)
            && (!$attempt->released || $attempt->releasedAt >= $at)
            && !($ledger ? $ledger->settled($attempt) : self::hasAcquisitionSettlementEvidence($token, $lock))
            && $evidence('decision') === null;
    }

    /** Every predecessor must be released with its own negative send proof. An unlocked read decides from the ledger rows a list
     * loaded for its page (Operation::loadAcquisitionAttempts with sends), so a request's history is read once per page, not per check. */
    public static function purchaseSend(Operation $op, ?bool $lock = null): PurchaseSendDecision
    {
        $lock ??= DB::transactionLevel() > 0;
        $unresolved = new PurchaseSendDecision(PurchaseSendState::Unresolved);
        $key = AcquisitionAttempt::key($op->action);
        if (!$key || !$op->exists || !$op->id) { return $unresolved; }
        $ledger = $lock ? null : $op->sendLedger();
        if ($ledger !== null && $ledger->key != $key) { $ledger = null; }

        try {
            if ($op->provider_order_id !== null || $op->confirmed_expires_at !== null
                || array_intersect_key($op->cost ?? [], ['actual' => true, 'execution' => true])
                || array_key_exists('dispatch_attempted_at', $op->operationPolicy())) { return $unresolved; }
            $id = (int) $op->id;
            if ($ledger) { [$step, $rows] = [$ledger->step, $ledger->rows]; }
            else {
                $step = $op->acquisitionStepAbsent() ? null : self::step($id, $key, $lock);
                $rows = $step ? DB::table(OperationSchema::ATTEMPTS)->where('step_id', $step->id)
                    ->orderBy('ordinal')->when($lock, fn ($q) => $q->lockForUpdate())->get()->all() : [];
            }
            if (($step->current_attempt_id ?? null) !== null
                && (int) $step->current_attempt_id !== (int) (end($rows)->id ?? 0)) { return $unresolved; }

            if (!$rows) { return new PurchaseSendDecision(PurchaseSendState::NeverClaimed); }

            $evidence = $ledger ? $ledger->claims : self::evidenceMany([$id], self::CLAIM_KINDS, $lock, [$id => (int) $step->id])[$id] ?? [];
            $prior = $origin = null;
            foreach ($rows as $index => $row) {
                $facts = self::facts($id, $step, $row);
                $proof = $evidence[$facts->token->attemptId] ?? [];
                $claim = $proof['claim']['evidence'] ?? [];
                $capacity = $proof['test_capacity']['evidence'] ?? null;
                if ($facts->token->ordinal !== $index + 1 || !self::recordedLease($facts)
                    || in_array(self::UNREADABLE, $proof, true)
                    || ($proof['claim']['source'] ?? null) !== 'local' || ($proof['claim']['outcome'] ?? null) !== 'claimed'
                    || ($claim['identity'] ?? null) !== $facts->token->claimKey || !is_string($proof['claim']['recorded_at'] ?? null)
                    || ($capacity !== null && (!AcquisitionRetryProof::testCallHistory([$capacity])
                        || $capacity['phase'] !== ($facts->sealed() ? 'purchase' : 'preflight')))
                    || (array_key_exists('origin_attempt_id', $claim) && ($origin === null || $claim['origin_attempt_id'] !== $origin['id']))) {
                    return $unresolved;
                }
                $claimed = new \DateTimeImmutable($proof['claim']['recorded_at']);
                if ($claimed < ($prior?->releasedAt ?? $facts->claimedAt) || ($facts->released && $claimed > $facts->releasedAt)) {
                    return $unresolved;
                }
                if (!isset($claim['origin_attempt_id'])) { $origin = [...$claim, 'id' => $facts->token->attemptId]; }
                // Missing pre-seal funding blocks readmission at its funding gate. It cannot establish a send.
                if (!is_string($origin['digest'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $origin['digest'])
                    || (array_key_exists('funding', $origin) && !is_array($origin['funding']))
                    || ($facts->sealed() && AcquisitionSealFunding::resolve($facts, $proof['admission'] ?? null, $origin['id'], $origin) === null)) {
                    return $unresolved;
                }

                if ($facts->current) {
                    $state = $facts->sealed() ? PurchaseSendState::SealedRefusal : PurchaseSendState::PreSeal;
                    if ($facts->released || !($facts->sealed() ? self::sealedRefusal($facts, $lock, $ledger) : self::unsealedUnsent($facts, $lock, $ledger))) {
                        return $unresolved;
                    }
                } else {
                    if (!self::releasedUnsent($facts, $lock, $ledger)) { return $unresolved; }
                    $state = PurchaseSendState::Released;
                }
                $prior = $facts;
            }
            return new PurchaseSendDecision($state, $prior);
        } catch (DecryptException|\JsonException|\DomainException|\ValueError|\TypeError|\DateException) {
            return $unresolved;
        }
    }

    public static function recordedLease(AttemptFacts $attempt): bool
    {
        return $attempt->claimedAt !== null && $attempt->claimUntil !== null && $attempt->claimedAt <= $attempt->claimUntil;
    }

    public static function replaceable(AttemptFacts $attempt, \DateTimeImmutable $now, bool $lock = false): bool
    {
        return self::releasedUnsent($attempt, $lock) || ($attempt->current && !$attempt->released && !$attempt->sealed()
            && self::recordedLease($attempt) && Operations::ended($attempt->claimUntil, $now) && self::unsealedUnsent($attempt, $lock));
    }

    public static function step(int $operationId, StepKey $key, bool $lock = false): ?object
    {
        return DB::table(OperationSchema::STEPS)->where(['operation_id' => $operationId, 'step_type' => $key->type, 'sequence' => $key->sequence])
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    /** The latest attempt, provided any current pointer names that attempt. */
    public static function latest(int $operationId, StepKey $key, bool $lock = false): ?AttemptFacts
    {
        $step = self::step($operationId, $key, $lock);
        if (!$step) { return null; }
        $row = DB::table(OperationSchema::ATTEMPTS)->where('step_id', $step->id)
            ->orderByDesc('ordinal')->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (!$row || ($step->current_attempt_id !== null && (int) $step->current_attempt_id !== (int) $row->id)) {
            return null;
        }
        return self::facts($operationId, $step, $row);
    }

    /** The current attempt, only while the step points at it. */
    public static function current(int $operationId, StepKey $key, bool $lock = false): ?AttemptFacts
    {
        $facts = self::latest($operationId, $key, $lock);
        return $facts?->current ? $facts : null;
    }

    /** The active sealed attempt. A TEST cap refusal may have retired an earlier seal. */
    public static function sealed(int $operationId, StepKey $key, bool $lock = false): ?AttemptFacts
    {
        $facts = self::latest($operationId, $key, $lock);
        return $facts?->sealed() && !$facts->released ? $facts : null;
    }

    /**
     * Each listed acquisition's current attempt, or latest history when the step has no owner.
     * @return array<int, array{facts: AttemptFacts, action: string, start: ?\DateTimeImmutable}>
     */
    public static function latestAcquisitions(array $operationIds, bool $lock = false): array
    {
        if (!$operationIds) { return []; }
        $read = static fn (): array => self::readAcquisitions($operationIds, $lock);
        return $lock ? $read() : AccountPageReads::get(__METHOD__, implode(',', $operationIds), $read);
    }

    private static function readAcquisitions(array $operationIds, bool $lock): array
    {
        $rows = DB::table(OperationSchema::STEPS.' as s')->join(OperationSchema::ATTEMPTS.' as a', 'a.step_id', '=', 's.id')
            ->join('domains_operations as o', 'o.id', '=', 's.operation_id')
            ->leftJoin(OperationSchema::EVIDENCE.' as e', fn ($join) => $join->on('e.attempt_id', '=', 'a.id')
                ->where('e.kind', 'test_capacity')->where('e.outcome', 'fresh'))
            ->whereIn('s.operation_id', $operationIds)->whereIn('s.step_type', ['register', 'transfer'])
            ->where('s.sequence', 1)->whereColumn('s.step_type', 'o.action')
            ->where(self::ownerOrLatest(...))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->orderByDesc('a.ordinal')->get(['a.*', 's.operation_id as step_operation_id', 's.current_attempt_id as step_current_attempt_id',
                's.step_type', 'e.id as fresh_capacity_refusal']);
        $attempts = [];
        foreach ($rows as $row) {
            $id = (int) $row->step_operation_id;
            $step = (object) ['id' => $row->step_id, 'current_attempt_id' => $row->step_current_attempt_id, 'step_type' => $row->step_type];
            $attempts[$id] ??= [
                'facts' => self::facts($id, $step, $row), 'action' => $row->step_type,
                'start' => $row->fresh_capacity_refusal === null ? self::time($row->claimed_at) : null,
            ];
        }
        return $attempts;
    }

    /** The step's current attempt, or its highest ordinal when no attempt owns the step: at most one row per step. */
    private static function ownerOrLatest(Builder $q): void
    {
        $q->whereColumn('a.id', 's.current_attempt_id')->orWhere(static fn ($none) => $none->whereNull('s.current_attempt_id')
            ->whereNotExists(static fn ($later) => $later->from(OperationSchema::ATTEMPTS.' as h')
                ->whereColumn('h.step_id', 's.id')->whereColumn('h.ordinal', '>', 'a.ordinal')));
    }

    /** The latest management attempt of each operation, including released pre-seal history. */
    public static function latestManagement(array $operationIds, bool $lock = false): array
    {
        if (!$operationIds) { return []; }
        $rows = DB::table(OperationSchema::STEPS.' as s')->join(OperationSchema::ATTEMPTS.' as a', 'a.step_id', '=', 's.id')
            ->whereIn('s.operation_id', $operationIds)->where(['s.step_type' => 'management', 's.sequence' => 1])
            ->where(self::ownerOrLatest(...))
            ->when($lock, fn ($q) => $q->lockForUpdate())->orderByDesc('a.ordinal')
            ->get(['a.*', 's.operation_id as step_operation_id', 's.current_attempt_id as step_current_attempt_id', 's.step_type']);
        $attempts = [];
        foreach ($rows as $row) {
            $id = (int) $row->step_operation_id;
            $step = (object) ['id' => $row->step_id, 'current_attempt_id' => $row->step_current_attempt_id, 'step_type' => $row->step_type];
            $attempts[$id] ??= self::facts($id, $step, $row);
        }
        return $attempts;
    }

    /** Ordered facts for the management projection. Paced recovery keeps a separate, unbounded audit trail. */
    public static function managementEvidence(array $operationIds, bool $lock = false): array
    {
        if (!$operationIds) { return []; }
        $reserve = ManagementEvidenceKind::ReserveRead->value;
        $readback = ManagementEvidenceKind::Readback->value;
        // Lock the aggregate's inputs too so the bounds cannot use an earlier transaction snapshot.
        $recovery = DB::table(OperationSchema::EVIDENCE)->whereIn('operation_id', $operationIds)
            ->where(fn ($q) => $q->where(['kind' => $reserve, 'outcome' => 'recovery'])->orWhere('kind', $readback))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->groupBy('attempt_id')->select('attempt_id')
            ->selectRaw('MIN(CASE WHEN kind = ? THEN id END) AS first_reservation', [$reserve])
            ->selectRaw('MAX(CASE WHEN kind = ? THEN id END) AS last_reservation', [$reserve])
            ->selectRaw('COUNT(CASE WHEN kind = ? THEN 1 END) AS recovery_count', [$reserve])
            ->selectRaw('MAX(CASE WHEN kind = ? THEN id END) AS last_readback', [$readback]);
        // Fast reads precede the first recovery reservation. A failed recovery adds no readback.
        $rows = DB::table(OperationSchema::EVIDENCE.' as e')->whereIn('e.operation_id', $operationIds)
            ->leftJoinSub($recovery, 'r', 'r.attempt_id', '=', 'e.attempt_id')
            ->whereIn('e.kind', [...array_column(ManagementEvidenceKind::cases(), 'value'), 'management_failed', 'admission', 'reply', 'claim', 'terminal'])
            ->where(fn ($q) => $q->whereNull('r.first_reservation')->orWhereNotIn('e.kind', [$reserve, $readback])
                ->orWhereColumn('e.id', '<', 'r.first_reservation')->orWhereColumn('e.id', 'r.last_reservation')
                ->orWhereColumn('e.id', 'r.last_readback'))
            ->when($lock, fn ($q) => $q->lockForUpdate())->orderBy('e.id')->get(['e.*', 'r.recovery_count']);
        $found = [];
        foreach ($rows as $row) {
            try { $proof = self::decodeEvidenceRow($row); }
            catch (DecryptException|\JsonException) { $proof = self::UNREADABLE; }
            $found[(int) $row->operation_id][] = ['kind' => $row->kind, 'attempt_id' => (int) $row->attempt_id,
                'recovery_count' => (int) $row->recovery_count, ...$proof];
        }
        return $found;
    }

    /** The active sealed attempt of each operation's step, keyed by operation id, in one read; as in sealed(), a released seal is history. */
    public static function sealedMany(array $operationIds, StepKey $key): array
    {
        if (!$operationIds) { return []; }
        $rows = DB::table(OperationSchema::STEPS.' as s')->join(OperationSchema::ATTEMPTS.' as a', 'a.step_id', '=', 's.id')
            ->whereIn('s.operation_id', $operationIds)->where(['s.step_type' => $key->type, 's.sequence' => $key->sequence])
            ->whereNotNull('a.sealed_at')->whereNull('a.released_at')->get(['a.*', 's.operation_id as step_operation_id', 's.current_attempt_id as step_current_attempt_id', 's.step_type']);
        $sealed = [];
        foreach ($rows as $row) {
            $step = (object) ['id' => $row->step_id, 'current_attempt_id' => $row->step_current_attempt_id, 'step_type' => $row->step_type];
            $sealed[(int) $row->step_operation_id] = self::facts((int) $row->step_operation_id, $step, $row);
        }
        return $sealed;
    }

    /** How many attempts of the step were ever sealed, released ones included. */
    public static function sealedCount(int $operationId, StepKey $key, bool $lock = false): int
    { return ($step = self::step($operationId, $key, $lock)) ? DB::table(OperationSchema::ATTEMPTS)->where('step_id', $step->id)
        ->whereNotNull('sealed_at')->when($lock, fn ($q) => $q->lockForUpdate())->count() : 0; }

    public static function attempt(AttemptToken $token, bool $lock = false): ?AttemptFacts
    {
        $step = DB::table(OperationSchema::STEPS)->where('id', $token->stepId)->where('operation_id', $token->operationId)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $row = $step ? DB::table(OperationSchema::ATTEMPTS)->where('id', $token->attemptId)->where('step_id', $step->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first() : null;
        if (!$row || !hash_equals($row->claim_key, $token->claimKey)) { return null; }
        return self::facts($token->operationId, $step, $row);
    }

    /** A negative answer must see any retained proof, even if its payload is unreadable. */
    public static function hasAcquisitionSettlementEvidence(AttemptToken $token, bool $lock = false, bool $unsealed = false): bool
    {
        return self::attempt($token, $lock)?->purchaseEvidence?->positive() !== false
            || DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $token->operationId, 'attempt_id' => $token->attemptId])
            ->whereIn('kind', self::settlementKinds($unsealed))
            ->when($lock, fn ($q) => $q->lockForUpdate())->first(['id']) !== null;
    }

    /** The hold code of the registrar's last refusal of this order, from any attempt, or null. It only keeps money where it is: a newer attempt needs its own proof. */
    public static function registrarRefusal(int $operationId, bool $lock = false): ?string
    { return ($row = DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $operationId, 'kind' => 'reply', 'source' => 'registrar_refusal'])
        ->when($lock, fn ($q) => $q->lockForUpdate())->orderByDesc('id')->first(['evidence'])) ? self::decodeEvidence($row->evidence)['result']['reason'] : null; }

    /** Decrypted evidence of one kind for an attempt, or for the operation when no attempt is given. */
    public static function evidence(int $operationId, ?int $attemptId, string $kind, bool $lock = false): ?array
    {
        $row = DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $operationId, 'attempt_id' => $attemptId, 'kind' => $kind])
            ->when($lock, fn ($q) => $q->lockForUpdate())->orderBy('id')->first();
        return $row ? self::decodeEvidenceRow($row) : null;
    }

    /** The exact counter refusal and, after seal, the durable proof that this attempt did not reach handoff. */
    public static function testCapacityRefusal(AttemptFacts $attempt, bool $lock = false): ?int
    {
        if (!self::releasedUnsent($attempt, $lock)) { return null; }
        $token = $attempt->token;
        $row = DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $token->operationId, 'attempt_id' => $token->attemptId,
            'kind' => 'test_capacity', 'source' => 'local', 'outcome' => 'fresh'])
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (!$row) { return null; }
        if (DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $token->operationId, 'attempt_id' => $token->attemptId,
            'kind' => 'admission_window', 'outcome' => AcquisitionAdmission::TestCapacity->value])
            ->when($lock, fn ($q) => $q->lockForUpdate())->first(['id'])) { return null; }
        $event = self::decodeEvidence($row->evidence);
        $at = self::time($row->recorded_at);
        return $at !== null && $at >= $attempt->claimedAt && $at <= $attempt->releasedAt
            && ($event['phase'] ?? null) === ($attempt->sealed() ? 'purchase' : 'preflight') ? (int) $row->id : null;
    }

    /**
     * The first evidence of each kind for the given operations in one read, keyed by operation id, then attempt id
     * (0 for operation-level evidence), then kind. A row that no longer decrypts reads as UNREADABLE, so it never
     * hides the evidence of another operation.
     * @param ?array<int, int> $acquisitionSteps Restrict evidence to each operation's exact step and reject competing claim or seal rows.
     */
    public static function evidenceMany(array $operationIds, array $kinds, bool $lock = false, ?array $acquisitionSteps = null): array
    {
        if (!$operationIds || !$kinds) { return []; }
        $found = [];
        $table = OperationSchema::EVIDENCE;
        $query = DB::table($table)->whereIn("$table.operation_id", $operationIds)->whereIn("$table.kind", $kinds)->select("$table.*");
        if ($acquisitionSteps !== null) {
            $query->join(OperationSchema::ATTEMPTS.' as a', 'a.id', '=', "$table.attempt_id")
                ->whereIn('a.step_id', array_values($acquisitionSteps))->addSelect('a.step_id', 'a.ordinal', 'a.claim_key');
        }
        $rows = $query->when($lock, fn ($q) => $q->lockForUpdate())->orderBy("$table.id")->get();
        foreach ($rows as $row) {
            $id = (int) $row->operation_id;
            if ($acquisitionSteps !== null && ($acquisitionSteps[$id] ?? null) !== (int) $row->step_id) { continue; }
            $slot = &$found[$id][(int) ($row->attempt_id ?? 0)][$row->kind];
            if ($slot === null) {
                try {
                    $slot = self::decodeEvidenceRow($row);
                    if ($acquisitionSteps !== null && $row->kind === 'claim') {
                        $slot += ['attempt_ordinal' => (int) $row->ordinal, 'attempt_claim_key' => $row->claim_key];
                    }
                } catch (DecryptException|\JsonException|\TypeError) { $slot = self::UNREADABLE; }
            } elseif ($acquisitionSteps !== null && in_array($row->kind, ['claim', 'admission'], true)) {
                $slot = self::UNREADABLE;
            }
            unset($slot);
        }
        return $found;
    }

    /** Every money decision of these operations, oldest first, as its evidence plus operation_id, kind and recorded_at (a
     * timestamp). An unreadable row throws, so the invoice's money needs review. */
    public static function moneyDecisions(array $operationIds): array
    {
        return self::moneyDecisionRows($operationIds)->map(self::decodeMoneyDecision(...))->all();
    }

    /** Load the batch before decoding, so display callers can handle unreadable evidence per invoice. */
    public static function moneyDecisionRows(array $operationIds): Collection
    {
        if (!$operationIds) { return collect(); }
        return DB::table(OperationSchema::EVIDENCE)->whereIn('operation_id', $operationIds)->whereIn('kind', OperationWriter::MONEY_DECISIONS)->orderBy('id')
            ->get(['operation_id', 'kind', 'evidence', 'recorded_at']);
    }

    public static function decodeMoneyDecision(object $row): array
    {
        return ['operation_id' => (int) $row->operation_id, 'kind' => $row->kind,
            'recorded_at' => self::time($row->recorded_at)?->getTimestamp()] + self::decodeEvidence($row->evidence);
    }

    public static function decodeEvidenceRow(object $row): array
    {
        return ['source' => $row->source, 'outcome' => $row->outcome, 'observed_at' => self::time($row->observed_at)?->format(DATE_ATOM),
            'recorded_at' => self::time($row->recorded_at)?->format(DATE_ATOM), 'evidence' => self::decodeEvidence($row->evidence)];
    }

    public static function decodeEvidence(string $ciphertext): array
    { return json_decode(Crypt::decryptString($ciphertext), true, self::EVIDENCE_DEPTH, JSON_THROW_ON_ERROR); }

    /** The first evidence of one kind on the step's sealed attempt, in one read. */
    public static function sealedEvidence(int $operationId, StepKey $key, string $kind): ?array
    {
        $row = DB::table(OperationSchema::EVIDENCE.' as e')->join(OperationSchema::ATTEMPTS.' as a', 'a.id', '=', 'e.attempt_id')
            ->join(OperationSchema::STEPS.' as s', 's.id', '=', 'a.step_id')
            ->where(['s.operation_id' => $operationId, 's.step_type' => $key->type, 's.sequence' => $key->sequence, 'e.operation_id' => $operationId, 'e.kind' => $kind])
            ->whereNotNull('a.sealed_at')->orderBy('e.id')->first(['e.source', 'e.outcome', 'e.observed_at', 'e.recorded_at', 'e.evidence']);
        return $row ? self::decodeEvidenceRow($row) : null;
    }

    /** Logical step and attempt facts for authority stamps. Evidence is left out, so a read's own proof keeps the stamp. */
    public static function stamp(array $operationIds): array
    {
        if (!$operationIds) { return []; }
        $steps = DB::table(OperationSchema::STEPS)->whereIn('operation_id', $operationIds)->orderBy('id')->get();
        $attempts = DB::table(OperationSchema::ATTEMPTS)->whereIn('step_id', $steps->pluck('id'))->orderBy('id')->get();
        return [$steps->map(fn ($s) => (array) $s)->all(), $attempts->map(fn ($a) => array_diff_key((array) $a, ['purchase_evidence' => true]))->all()];
    }

    /**
     * The contact profile steps of these orders, with their evidence ids. The step left the operation row, so every
     * profile write, including a late reply or readback, must still change the stamps that once covered it.
     */
    public static function profileStamp(array $operationIds): array
    {
        if (!$operationIds) { return []; }
        $key = StepKey::profile();
        $steps = DB::table(OperationSchema::STEPS)->whereIn('operation_id', $operationIds)
            ->where(['step_type' => $key->type, 'sequence' => $key->sequence])->orderBy('id')->get();
        if ($steps->isEmpty()) { return []; }
        $attempts = DB::table(OperationSchema::ATTEMPTS)->whereIn('step_id', $steps->pluck('id'))->orderBy('id')->get();
        return [$steps->map(fn ($s) => (array) $s)->all(), $attempts->map(fn ($a) => (array) $a)->all(),
            DB::table(OperationSchema::EVIDENCE)->whereIn('attempt_id', $attempts->pluck('id'))->orderBy('id')->pluck('id')->all()];
    }

    private static function facts(int $operationId, object $step, object $row): AttemptFacts
    {
        return new AttemptFacts(new AttemptToken($operationId, (int) $step->id, (int) $row->id, (int) $row->ordinal, $row->claim_key),
            $step->current_attempt_id !== null && (int) $step->current_attempt_id === (int) $row->id, $row->released_at !== null,
            self::recordedTime($row->claim_until), self::time($row->sealed_at), $row->operation_revision === null ? null : (int) $row->operation_revision,
            $row->request_digest, SendState::from($row->send_state), self::time($row->grant_consumed_at), $row->authorized_amount,
            $row->authorized_currency, $row->mode, $row->read_token, self::time($row->read_until), (bool) $row->read_unresolved,
            self::recordedTime($row->claimed_at), self::recordedTime($row->released_at), self::recordedTime($row->dispatch_until),
            $step->step_type, property_exists($row, 'purchase_evidence') ? PurchaseEvidence::load($row->purchase_evidence) : null);
    }

    /**
     * Stored as a UTC instant in a datetime column, which no session time zone converts, so a deadline in the
     * repeated hour of a daylight-saving rollback still compares correctly, in PHP and in SQL.
     */
    public static function at(\DateTimeInterface $time): string
    { return \DateTimeImmutable::createFromInterface($time)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }

    private static function recordedTime(?string $value): ?\DateTimeImmutable
    {
        if ($value === null) { return null; }
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        return $time && self::at($time) === $value ? $time : null;
    }

    private static function time(?string $value): ?\DateTimeImmutable
    { return $value === null ? null : new \DateTimeImmutable($value, new \DateTimeZone('UTC')); }
}
