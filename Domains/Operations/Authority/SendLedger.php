<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;

/**
 * The attempt ledger rows OperationAttempts::purchaseSend decides from, read for many requests at once without locks.
 * A staff list decides several things from each request's send history, and a request can hold many released attempts:
 * this reads them once per page, in five queries however many requests and attempts it has (Operation::loadAcquisitionAttempts).
 * Only unlocked reads use it; a writer under a lock reads the ledger itself. A NameSilo order's contact step is read once too (profile()).
 */
final class SendLedger
{
    /** The contact step, false until read. */
    private ProfileAttempt|\Throwable|null|false $profile=false;

    /** @param list<object> $rows the step's attempts by ordinal @param array $claims OperationAttempts::CLAIM_KINDS evidence by attempt
     * @param array<int,array<string,object>> $kinds each attempt's first row of each settlement kind
     * @param ?object $window the latest admission that names an attempt (AcquisitionResult::windows) */
    private function __construct(private readonly int $operationId, public readonly StepKey $key, public readonly ?object $step,
        public readonly array $rows, public readonly array $claims, private readonly array $kinds, public readonly ?object $window) {}

    /** @param iterable<Operation> $operations @return array<int,self> by operation id, for each acquisition request */
    public static function read(iterable $operations): array
    {
        $keys = $ledgers = [];
        foreach ($operations as $op) {
            $key = AcquisitionAttempt::key((string) $op->action);
            if (!$key || !$op->exists || !$op->id) { continue; }
            // Without a step there is no attempt, so no evidence of one either.
            if ($op->acquisitionStepAbsent()) { $ledgers[(int) $op->id] = new self((int) $op->id, $key, null, [], [], [], null); }
            else { $keys[(int) $op->id] = $key; }
        }
        if (!$keys) { return $ledgers; }
        $steps = DB::table(OperationSchema::STEPS)->whereIn('operation_id', array_keys($keys))
            ->whereIn('step_type', array_unique(array_map(fn (StepKey $k) => $k->type, $keys)))->orderBy('id')->get()
            ->filter(fn ($s) => $s->step_type === $keys[(int) $s->operation_id]->type && (int) $s->sequence === $keys[(int) $s->operation_id]->sequence)
            ->keyBy('operation_id');
        $rows = $steps->isEmpty() ? collect() : DB::table(OperationSchema::ATTEMPTS)->whereIn('step_id', $steps->pluck('id'))->orderBy('ordinal')->get()->groupBy('step_id');
        // Evidence matters only once a step has attempts.
        $claimed = $steps->filter(fn ($s) => $rows->has($s->id))->mapWithKeys(fn ($s) => [(int) $s->operation_id => (int) $s->id])->all();
        $claims = OperationAttempts::evidenceMany(array_keys($claimed), OperationAttempts::CLAIM_KINDS, false, $claimed);
        $kinds = [];
        $windows = $claimed ? AcquisitionResult::windows(array_keys($claimed)) : [];
        if ($claimed) {
            foreach (DB::table(OperationSchema::EVIDENCE)->whereIn('operation_id', array_keys($claimed))->whereNotNull('attempt_id')
                ->whereIn('kind', OperationAttempts::settlementKinds(unsealed: true))->orderBy('id')->get() as $row) {
                $kinds[(int) $row->operation_id][(int) $row->attempt_id][$row->kind] ??= $row;
            }
        }
        foreach ($keys as $id => $key) {
            $step = $steps->get($id);
            $ledgers[$id] = new self($id, $key, $step, $step ? $rows->get($step->id, collect())->all() : [], $claims[$id] ?? [], $kinds[$id] ?? [], $windows[$id] ?? null);
        }
        return $ledgers;
    }

    /** hasAcquisitionSettlementEvidence over these rows: the attempt's own purchase evidence, or any retained settling row, readable or not. */
    public function settled(AttemptFacts $attempt, bool $unsealed = false): bool
    {
        if ($attempt->purchaseEvidence?->positive() !== false) { return true; }
        $kinds = $this->kinds[$attempt->token->attemptId] ?? [];
        return array_intersect_key($kinds, array_flip(OperationAttempts::settlementKinds($unsealed))) !== [];
    }

    /** ProfileAttempt::load for this request, read the first time a check asks. An unreadable step throws each time, as a fresh read does. */
    public function profile(): ?ProfileAttempt
    {
        if ($this->profile === false) {
            try { $this->profile = ProfileAttempt::load($this->operationId); } catch (\Throwable $e) { $this->profile = $e; }
        }
        if ($this->profile instanceof \Throwable) { throw $this->profile; }
        return $this->profile;
    }

    /** OperationAttempts::evidence over these rows: the attempt's first row of a settlement kind. A row that no longer decrypts throws. */
    public function first(AttemptToken $token, string $kind): ?array
    {
        $row = $this->kinds[$token->attemptId][$kind] ?? null;
        return $row ? OperationAttempts::decodeEvidenceRow($row) : null;
    }
}
