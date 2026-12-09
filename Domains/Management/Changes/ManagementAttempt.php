<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;

use Illuminate\Contracts\Encryption\DecryptException;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AttemptFacts, ManagementEvidenceKind, OperationAttempts};
use Paymenter\Extensions\Servers\Domains\Data\SendState;

/**
 * A management request's latest attempt and its retained evidence, read from the attempt ledger.
 * Send and read authority use the writer's tokens.
 */
final readonly class ManagementAttempt
{
    /**
     * @param list<string> $deferrals when each unsent preparation try was deferred
     * @param ?array $terminal staff or customer retirement approval
     * @param array $ack the registrar's acknowledgement
     * @param ?string $readAt the last read reservation
     * @param ?array{number:int,at:string,reviewed:bool} $recovery paced recovery reads
     * @param ?int $observations fast observation reads, null before the first
     * @param list<array> $reads ordinary readbacks
     * @param ?array{operation_key:string,generation:int,action:string} $refusal a readback that showed the change refused
     */
    private function __construct(
        public ?AttemptFacts $facts, public array $funding, public array $deferrals = [], public ?array $terminal = null,
        public array $ack = [], public bool $unsent = false, public bool $testUnsent = false, public ?string $readAt = null,
        public ?array $recovery = null, public ?int $observations = null, public array $reads = [],
        public ?array $recoveryRead = null, public ?array $refusal = null, public ?array $staffOutcome = null,
    ) {}

    public static function applies(string $action): bool
    {
        return $action === 'auto_renew_off' || in_array($action, ManagementProgress::ACTIONS, true);
    }

    public static function many(array $ids, bool $lock = false): array
    {
        $facts = OperationAttempts::latestManagement($ids, $lock);
        $evidence = OperationAttempts::managementEvidence($ids, $lock);
        $attempts = [];
        foreach ($ids as $id) {
            $live = $facts[$id] ?? null;
            try { $attempts[$id] = ['facts'=>$live, 'projection'=>self::fromRows($live, $evidence[$id] ?? [])]; }
            catch (DecryptException $error) { $attempts[$id] = ['facts'=>$live, 'projection'=>$error]; }
        }
        return $attempts;
    }

    /** The attempt is sealed: it may have reached the registrar. */
    public function sealed(): bool { return $this->facts?->sealed() ?? false; }

    /** A claim or a retirement exists and nothing was sealed. */
    public function unsealed(): bool { return ($this->facts !== null || $this->terminal !== null) && !$this->sealed(); }

    /** The worker claimed the attempt. */
    public function claimed(): bool { return $this->facts !== null; }

    /** What the attempt did at the registrar; a retirement without a claim sent nothing. */
    public function sendState(): ?SendState
    { return $this->facts?->sendState ?? ($this->terminal !== null ? SendState::DefinitelyUnsent : null); }

    public function sealedAt(): ?\DateTimeImmutable { return $this->sealed() ? $this->facts->sealedAt : null; }

    /** Nothing was claimed, deferred or retired. */
    public function recorded(): bool { return $this->facts !== null || $this->deferrals !== [] || $this->terminal !== null; }

    /** Only preparation was recorded: no seal, reply, read, acknowledgement or staff outcome. */
    public function preparationOnly(): bool
    {
        return !$this->sealed() && $this->ack === [] && !$this->unsent && !$this->testUnsent && $this->readAt === null
            && $this->recovery === null && $this->observations === null && $this->reads === [] && $this->recoveryRead === null
            && $this->refusal === null && $this->staffOutcome === null;
    }

    /** Fast observations or ordinary readbacks reached their limit. */
    public function readsExhausted(): bool { return ($this->observations ?? 0) >= 20 || count($this->reads) >= 20; }

    /** The last read reservation, readback or send. */
    public function lastRead(): ?\DateTimeImmutable
    {
        $at = $this->readAt ?? ($this->reads[array_key_last($this->reads) ?? 0]['at'] ?? null);
        return is_string($at) ? new \DateTimeImmutable($at) : $this->sealedAt();
    }

    /** Ordinary readbacks, then the recovery readback. */
    public function allReads(): array
    { return [...$this->reads, ...($this->recoveryRead !== null ? [$this->recoveryRead] : [])]; }

    private static function fromRows(?AttemptFacts $facts, array $rows): ?self
    {
        if (!$facts && !$rows) { return null; }
        $f = ['funding'=>[], 'deferrals'=>[], 'terminal'=>null, 'ack'=>[], 'unsent'=>false, 'testUnsent'=>false, 'readAt'=>null,
            'recovery'=>null, 'observations'=>null, 'reads'=>[], 'recoveryRead'=>null, 'refusal'=>null, 'staffOutcome'=>null];
        foreach ($rows as $row) {
            // An attempt can be claimed between the facts and evidence reads.
            if (!$facts && $row['attempt_id'] !== 0) { return null; }
            if ($row['unreadable'] ?? false) { throw new DecryptException('Management attempt evidence is unreadable.'); }
            $proof = $row['evidence'];
            $kind = $row['kind'];
            if ($kind === 'terminal' && $row['outcome'] === 'management_retired') { $f['terminal'] = $proof['approval']; }
            if ($kind === ManagementEvidenceKind::Deferral->value) { $f['deferrals'][] = $row['recorded_at']; }
            if ($row['attempt_id'] !== $facts?->token->attemptId) { continue; }
            match ($kind) {
                'admission' => $f['funding'] = isset($proof['funding']) ? ['seal'=>$proof['funding']] : [],
                'reply' => self::reply($f, $row),
                ManagementEvidenceKind::ReserveRead->value => self::reservation($f, $row),
                ManagementEvidenceKind::Readback->value => self::readback($f, $row),
                'management_failed' => $f['staffOutcome'] = $proof,
                default => null,
            };
        }
        return new self($facts, ...$f);
    }

    private static function reply(array &$f, array $row): void
    {
        $proof = $row['evidence'];
        if (isset($proof['management_ack'])) { $f['ack'] = $proof['management_ack']; }
        if ($row['source'] === 'local_refusal') {
            $f[($proof['reason'] ?? null) === 'test_capacity' ? 'testUnsent' : 'unsent'] = true;
        }
    }

    private static function reservation(array &$f, array $row): void
    {
        $at = $f['readAt'] = $row['recorded_at'];
        if ($row['outcome'] === 'recovery') {
            $f['recovery'] = ['number'=>($f['recovery']['number'] ?? 0) + $row['recovery_count'], 'at'=>$at, 'reviewed'=>$row['evidence']['reviewed']];
            return;
        }
        $f['observations'] = ($f['observations'] ?? 0) + 1;
    }

    private static function readback(array &$f, array $row): void
    {
        $entry = $row['evidence']['readback'];
        if (isset($entry['recovery_number'])) { $f['recoveryRead'] = $entry; }
        else { $f['reads'][] = $entry; }
        if ($row['evidence']['refused']) {
            $f['refusal'] = array_intersect_key($entry, ['operation_key'=>true, 'generation'=>true, 'action'=>true]);
        }
    }
}
