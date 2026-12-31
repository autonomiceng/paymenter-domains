<?php
// Adapted from Enom d2c55e2 Models/Operation.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Models;

use Illuminate\Database\Eloquent\{Builder, Model};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementAttempt;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, AcquisitionResult, AttemptFacts, AttemptToken, OperationAttempts, OperationSchema, OperationWriter, SendLedger};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;

class Operation extends Model
{
    use HasAccountBinding, HasManagementAttempt, DecodesStoredValuesOnce;

    /** Transaction-local capability evidence; never an attribute, relationship or persisted authority. */
    public ?Tld $catalogueTld = null;
    /** Exact worker authority, set by the claim or seal transaction and never persisted. */
    public ?AttemptToken $acquisitionWorker = null;
    /** @var array{facts: AttemptFacts, action: string, start: ?\DateTimeImmutable}|array{}|null */
    private ?array $acquisitionRow = null;
    private AcquisitionAttempt|\Throwable|null $acquisitionAttempt = null;
    private bool $acquisitionLoaded = false;
    private ?array $terminalProof = null;
    /** Null when not selected, false when the operation query found no audit. */
    private string|false|null $terminalSnapshot = null;
    private string|false|null $closeSnapshot = null;
    private bool $noAcquisitionStep = false;
    /** The send ledger a list read for its page; null reads it now (OperationAttempts::purchaseSend). */
    private ?SendLedger $sendLedger = null;
    /** Attempt facts for the staff list's invoice date only. Writers read their own proof under lock. */
    public ?RenewalAttempt $listedRenewal = null;

    protected $table = 'domains_operations';
    protected $guarded = [];
    /** Written only by Operations::schedule. */
    public const SCHEDULE_FIELDS = ['retry_lane', 'due_at', 'deadline_at'];
    protected $hidden = ['profile_fingerprint', 'account_fingerprint', 'payload', 'policy', 'cost', 'transition_revision', 'funding_reason', 'authorized_by', ...self::SCHEDULE_FIELDS];
    protected $casts = ['transition_revision' => 'integer', 'waiver_note_id' => 'integer', 'authority_generation' => 'integer', 'payload' => 'encrypted:array', 'policy' => 'encrypted:array', 'cost' => 'encrypted:array', 'base_expires_at' => 'immutable_date', 'expected_expires_at' => 'immutable_date', 'confirmed_expires_at' => 'immutable_date', 'completed_at' => 'immutable_datetime'];

    /** Whether this request was made for this domain as it is held now: its service, registrar account and generation. */
    public function names(Domain $d): bool
    {
        return $this->domain_id === $d->id && $this->service_id === $d->service_id && $this->server_id === $d->server_id && $this->registrar_key === $d->registrar_key
            && $this->account_fingerprint === $d->account_fingerprint && $this->authority_generation === $d->authority_generation;
    }
    /** Requests that can still hold a change or concern money. A free change that ended is kept for History alone. */
    public function scopeOpenOrFunded(Builder $query): Builder
    { return $query->where(fn ($q) => $q->where('funding_basis', '!=', 'non_billable_management')->orWhereNotIn('state', RequestStatus::FINISHED)); }
    /** scopeOpenOrFunded() for a loaded row. */
    public function openOrFunded(): bool
    { return $this->funding_basis !== 'non_billable_management' || !in_array($this->state, RequestStatus::FINISHED, true); }

    /** The first terminal audit. Locked callers load it under the operation lock or read it with a lock here. */
    public function acquisitionTerminalProof(bool $lock = false): array
    {
        if ($this->terminalSnapshot === false) { return []; }
        if ($this->terminalSnapshot !== null) {
            return $this->terminalProof ??= OperationAttempts::decodeEvidenceRow(json_decode($this->terminalSnapshot, flags: JSON_THROW_ON_ERROR));
        }
        if ($lock) { return OperationAttempts::evidence((int) $this->id, null, 'terminal', true) ?? []; }
        return $this->terminalProof ??= OperationAttempts::evidence((int) $this->id, null, 'terminal') ?? [];
    }

    /** The staff authority that closed this request for a return (actor_id, reason, operation_key, generation), or null. */
    public function closeAuthority(bool $lock = false): ?array
    {
        if (!$lock && $this->closeSnapshot !== null) {
            return $this->closeSnapshot === false ? null : OperationAttempts::decodeEvidence($this->closeSnapshot);
        }
        return OperationAttempts::evidence((int) $this->id, null, OperationWriter::CLOSE_AUTHORITY, $lock)['evidence'] ?? null;
    }

    /** Refund scans and money decisions each read the write-once close authority with their own operation rows. */
    public function scopeWithCloseAuthority(Builder $query): Builder
    {
        return $query->addSelect(['close_authority_evidence' => DB::table(OperationSchema::EVIDENCE)
            ->select('evidence')->whereColumn('operation_id', 'domains_operations.id')->whereNull('attempt_id')
            ->where('kind', OperationWriter::CLOSE_AUTHORITY)->where('domains_operations.state', 'rejected')->orderBy('id')->limit(1)]);
    }

    /** Where the line's return went, set once in the commit of its first posting or allocation: the first return's
     * destination, or 'late' while only later returns exist. Amounts live in native rows and the AE ledger. */
    public const RETURN_TO = ['original_payment', 'account_credit', 'late'];

    /** Whether the line's initial return was decided. */
    public function returnDecided(): bool { return in_array($this->return_to, ['original_payment', 'account_credit'], true); }

    /** Where the initial return goes: 'original_payment', 'account_credit', or null. */
    public function returnTo(): ?string { return $this->returnDecided() ? $this->return_to : null; }

    /** Whether any return, initial or later, was decided. Dispute assessments and void releases follow a return. */
    public function moneyRecorded(): bool { return $this->return_to !== null; }

    /** Operation policy; registrar attempt history stays on the attempt ledger. */
    public function operationPolicy(): array { return $this->policy ?? []; }

    /** Read step presence with the operation when the caller has a current view of the ledger. */
    public function scopeWithAcquisitionStep(Builder $query): Builder
    {
        return $query->addSelect([
            'has_acquisition_step' => DB::table(OperationSchema::STEPS)
                ->select('id')->whereColumn('operation_id', 'domains_operations.id')
                ->whereIn('step_type', ['register', 'transfer'])->where('sequence', 1)
                ->whereColumn('step_type', 'domains_operations.action')->limit(1),
            'acquisition_terminal_evidence' => DB::table(OperationSchema::EVIDENCE)
                ->selectRaw("JSON_OBJECT('source', source, 'outcome', outcome, 'observed_at', observed_at, 'recorded_at', recorded_at, 'evidence', evidence)")
                ->whereColumn('operation_id', 'domains_operations.id')->whereNull('attempt_id')->where('kind', 'terminal')
                ->whereIn('domains_operations.action', ['register', 'transfer'])->where('domains_operations.state', 'rejected')
                ->orderBy('id')->limit(1),
        ]);
    }

    /** Step absence loaded by withAcquisitionStep while the holding's writers are serialized. */
    public function acquisitionStepAbsent(): bool
    {
        return $this->noAcquisitionStep;
    }

    private function acquisitionRow(array $row): array
    {
        if ($this->noAcquisitionStep
            || !isset($row['id'], $row['action'], $row['transition_revision'])
            || AcquisitionAttempt::key($this->getRawOriginal('action') ?? $row['action']) === null) { return []; }
        $id = (int) $row['id'];
        return $this->acquisitionRow ??= OperationAttempts::latestAcquisitions([$id])[$id] ?? [];
    }

    public function acquisitionAttemptFacts(): ?AttemptFacts
    { return $this->acquisitionRow($this->attributes)['facts'] ?? null; }

    public function acquisitionAttempt(): ?AcquisitionAttempt { return $this->acquisition($this->attributes); }

    public function acquisitionSealWindow(): ?array
    { return $this->acquisition($this->attributes)?->sealedWindow(); }

    public function contactRecheckSince(): ?\DateTimeImmutable
    { return $this->acquisition($this->attributes)?->contactRecheckSince(); }

    private function acquisition(array $row): ?AcquisitionAttempt
    {
        if (!($facts = $this->acquisitionRow($row))) { return null; }
        if (!$this->acquisitionLoaded) {
            $id = (int) $row['id'];
            $this->acquisitionAttempt = AcquisitionAttempt::many([$id => $facts])[$id];
            $this->acquisitionLoaded = true;
        }
        if ($this->acquisitionAttempt instanceof \Throwable) { throw $this->acquisitionAttempt; }
        return $this->acquisitionAttempt;
    }

    public function sendLedger(): ?SendLedger { return $this->sendLedger; }

    /** Batch acquisition facts for list readers. Date-only readers need no encrypted evidence.
     * $sends: also read each request's send ledger, for a list that decides whether its requests were sent (StaffDomainInputs). */
    public static function loadAcquisitionAttempts(iterable $operations, bool $withEvidence = true, bool $lock = false, bool $sends = false): void
    {
        $operations = is_array($operations) ? $operations : iterator_to_array($operations, false);
        if ($sends && !$lock) {
            $ledgers = SendLedger::read($operations);
            foreach ($operations as $op) { $op->sendLedger = $ledgers[(int) $op->id] ?? null; }
        }
        $pending = $terminal = [];
        foreach ($operations as $op) {
            if ($withEvidence && $op->terminalProof === null && $op->terminalSnapshot === null && $op->state === 'rejected' && $op->getRawOriginal('id') !== null
                && AcquisitionAttempt::key((string) $op->getRawOriginal('action')) !== null) {
                $terminal[(int) $op->id][] = $op;
            }
            if ($op->noAcquisitionStep) { continue; }
            if (!$op->acquisitionLoaded && $op->getRawOriginal('id') !== null
                && AcquisitionAttempt::key((string) $op->getRawOriginal('action')) !== null) {
                $pending[(int) $op->id][] = $op;
            }
        }
        $rows = OperationAttempts::latestAcquisitions(array_keys($pending), $lock);
        $attempts = $withEvidence ? AcquisitionAttempt::many($rows, $lock) : [];
        foreach ($pending as $id => $models) {
            foreach ($models as $op) {
                $op->acquisitionRow = $rows[$id] ?? [];
                $op->acquisitionAttempt = $attempts[$id] ?? null;
                $op->acquisitionLoaded = $withEvidence;
            }
        }
        $proofs = OperationAttempts::evidenceMany(array_keys($terminal), ['terminal'], $lock);
        foreach ($terminal as $id => $models) {
            foreach ($models as $op) { $op->terminalProof = $proofs[$id][0]['terminal'] ?? []; }
        }
    }

    /** Called after a writer transition on this model's locked operation. */
    public function reloadAcquisitionAttempt(): void
    {
        $this->acquisitionRow = null;
        $this->acquisitionAttempt = null;
        $this->acquisitionLoaded = false;
        $this->terminalProof = null;
        $this->terminalSnapshot = null;
        $this->noAcquisitionStep = false;
        $this->sendLedger = null;
        $this->listedRenewal = null;
    }

    public function setRawAttributes(array $attributes, $sync = false)
    {
        $this->reloadAcquisitionAttempt();
        $this->reloadManagementAttempt();
        $this->noAcquisitionStep = array_key_exists('has_acquisition_step', $attributes) && $attributes['has_acquisition_step'] === null;
        if (array_key_exists('acquisition_terminal_evidence', $attributes)) {
            $this->terminalSnapshot = $attributes['acquisition_terminal_evidence'] ?? false;
        }
        // A held request can acquire authority before it closes in this transaction. Never cache its absence.
        $this->closeSnapshot = ($attributes['state'] ?? null) === 'rejected' && array_key_exists('close_authority_evidence', $attributes)
            ? ($attributes['close_authority_evidence'] ?? false) : null;
        unset($attributes['has_acquisition_step'], $attributes['acquisition_terminal_evidence'], $attributes['close_authority_evidence']);
        return parent::setRawAttributes($attributes, $sync);
    }

    /** When the current acquisition attempt was claimed, or its original claim for a retry; null before a claim or after a fresh test-capacity refusal. */
    public function acquisitionStart(): ?\DateTimeImmutable
    { return $this->acquisitionRow($this->attributes)['start'] ?? null; }

    protected function performUpdate(Builder $query)
    {
        $action = (string) $this->getRawOriginal('action');
        return match (true) {
            AcquisitionAttempt::key($action) !== null => $this->updateAcquisition($query),
            ManagementAttempt::applies($action) => $this->updateManagement($query),
            default => parent::performUpdate($query),
        };
    }

    private function updateAcquisition(Builder $query): bool
    {
        if (!$this->isDirty('state') || !in_array($this->state, ['succeeded', 'rejected'], true)) {
            return $this->saveAcquisition($query);
        }

        $connection = $this->getConnection();
        $write = function () use ($query): bool {
            if (!$this->saveAcquisition($query)) { return false; }
            AcquisitionResult::close($this);
            return true;
        };
        return $connection->transactionLevel() ? $write() : $connection->transaction($write);
    }

    private function saveAcquisition(Builder $query): bool
    {
        if (!$this->isDirty('payload')) { return parent::performUpdate($query); }

        $connection = $this->getConnection();
        $write = function () use ($query): bool {
            // The attempt writer holds the same operation lock. Read through old snapshots before saving.
            $this->newModelQuery()->whereKey($this->getKeyForSaveQuery())->lockForUpdate()->firstOrFail(['id']);
            $this->reloadAcquisitionAttempt();
            self::loadAcquisitionAttempts([$this], lock: true);
            if ($this->acquisition($this->original)?->sealed() && !TransferInputs::clearingCode($this)) {
                throw new \DomainException('Acquisition authority belongs to its operation attempt.');
            }
            return parent::performUpdate($query);
        };
        return $connection->transactionLevel() ? $write() : $connection->transaction($write);
    }

    /** Operation rows are retained: no writer deletes one. Operations writes every other change. */
    public function delete(): never { throw new \DomainException('Operation ledger rows are retained.'); }

    public function invoice() { return $this->belongsTo(\App\Models\Invoice::class); }
    public function domain() { return $this->belongsTo(Domain::class); }
    /** The issued native line. HoldingLocks sets the row it locked; lists eager load it. */
    public function item() { return $this->belongsTo(\App\Models\InvoiceItem::class, 'invoice_item_id'); }
    /** What the request owes in USD, read only: its issued line's price when paid; complimentary, nonbillable and demo
     * rows owe zero. A paid row without its own line has no amount, so callers refuse. */
    public function getAmountAttribute(): string
    {
        if (in_array($this->funding_basis, ['complimentary', 'non_billable_management', 'offline_demo'], true)) { return '0.00'; }
        if ($this->funding_basis === 'paid_invoice' && ($item = $this->item) && (int) $item->invoice_id === (int) $this->invoice_id) { return (string) $item->price; }
        throw new \DomainException('The paid invoice line is missing. Review the invoice before retrying.');
    }
}
