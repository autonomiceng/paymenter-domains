<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;

/**
 * A NameSilo order's contact profile step, read from the attempt ledger (StepKey::profile). The first attempt's claim
 * binds the step to the order details and purchase claim for good. A sealed attempt is the one contactAdd: its reply
 * keeps the returned ID, a local refusal proves it unsent, and each exact readback appends a dated observation.
 */
final readonly class ProfileAttempt
{
    public const READBACK = 'profile_readback';
    /** The step's one retry after a contactAdd with no answer (OperationWriter::retryProfile). */
    public const RETRY = 'profile_retry';

    private function __construct(public string $payloadDigest, public string $parentClaim, public AttemptFacts $facts,
        public ?string $replySource, public ?string $providerId, public ?\DateTimeImmutable $receivedAt,
        public ?\DateTimeImmutable $observedAt) {}

    /** Only a NameSilo order sends a contact profile before its purchase; no other order ever has this step. */
    public static function applies(Operation $op): bool
    {
        return Profiles::of($op->registrar_key)?->profileFirst === true && AcquisitionAttempt::key($op->action) !== null;
    }

    /** Null when the order has no profile step. An unreadable step is refused, never read as absent or ready. */
    public static function load(int $operationId, bool $lock = false): ?self
    {
        $key = StepKey::profile();
        $step = OperationAttempts::step($operationId, $key, $lock);
        if (!$step) { return null; }
        $facts = OperationAttempts::latest($operationId, $key, $lock);
        $first = DB::table(OperationSchema::ATTEMPTS)->where(['step_id' => $step->id, 'ordinal' => 1])->value('id');
        $binding = $first === null ? null : OperationAttempts::evidence($operationId, (int) $first, 'claim', $lock)['evidence'] ?? null;
        if (!$facts || !is_string($binding['payload_digest'] ?? null) || !is_string($binding['parent_claim'] ?? null)) {
            throw new \DomainException('Profile step unavailable.');
        }
        $attempt = $facts->token->attemptId;
        $reply = $facts->sealed() ? OperationAttempts::evidence($operationId, $attempt, 'reply', $lock) : null;
        $id = ($reply['source'] ?? null) === 'reply' ? ($reply['evidence']['contact_id'] ?? null) : null;
        if ($id !== null && (!is_string($id) || !preg_match('/^[1-9][0-9]{0,19}$/D', $id))) { throw new \DomainException('Profile step unavailable.'); }
        $observed = $id === null ? null : DB::table(OperationSchema::EVIDENCE)
            ->where(['operation_id' => $operationId, 'attempt_id' => $attempt, 'kind' => self::READBACK])
            ->when($lock, fn ($q) => $q->lockForUpdate())->max('observed_at');
        return new self($binding['payload_digest'], $binding['parent_claim'], $facts, $reply['source'] ?? null, $id,
            $id === null ? null : new \DateTimeImmutable($reply['recorded_at']),
            $observed === null ? null : new \DateTimeImmutable($observed, new \DateTimeZone('UTC')));
    }

    /** ready: no seal yet, or an unsent one was released; sealed: possibly sent, no reply; created: reply kept its ID; verified: read back; unsent; uncertain. */
    public function state(): string
    {
        if (!$this->facts->sealed() || $this->facts->released) { return 'ready'; }
        return match ($this->replySource) {
            null => 'sealed',
            'local_refusal' => $this->facts->sendState === SendState::DefinitelyUnsent ? 'unsent' : 'uncertain',
            'reply' => $this->providerId === null ? 'uncertain' : ($this->observedAt === null ? 'created' : 'verified'),
            default => 'uncertain',
        };
    }

    /** The step used its one grant: its contactAdd left here, or its retry adopted a matching contact. */
    public function dispatched(): bool { return $this->facts->grantConsumedAt !== null && !$this->facts->released; }

    /** The step already spent its one retry, so a second unanswered contactAdd stays for staff. */
    public static function retried(int $operationId, bool $lock = false): bool
    {
        return DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $operationId, 'attempt_id' => null, 'kind' => self::RETRY])
            ->when($lock, fn ($q) => $q->lockForUpdate())->exists();
    }
}
