<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\{Models\Domain, Models\Operation, Registrars\Dispatch\Profiles};

/** The final staff disposition is authority only at the purchase evidence revision it reviewed. */
final readonly class PurchaseFinalAnswer
{
    public const KIND = 'purchase_final_answer';

    private function __construct(public int $id, public ?int $revision, public array $answer,
        public ?int $reviewedRevision, public ?int $replaces) {}

    public static function attempt(Operation $op, bool $lock = false): ?AttemptFacts
    {
        $key = AcquisitionAttempt::key($op->action);
        $facts = $key ? OperationAttempts::sealed((int) $op->id, $key, $lock) : null;
        return self::reviewable($facts) ? $facts : null;
    }

    public static function reviewable(?AttemptFacts $facts): bool
    {
        return $facts?->current && $facts->purchaseEvidence !== null && $facts->sendState !== SendState::DefinitelyUnsent
            && is_string($facts->requestDigest) && preg_match('/^[a-f0-9]{64}$/D', $facts->requestDigest)
            && preg_match('/^[a-f0-9]{32}$/D', $facts->token->claimKey);
    }

    private static function history(AttemptToken $token)
    {
        return DB::table(OperationSchema::EVIDENCE)->where([
            'operation_id' => $token->operationId, 'attempt_id' => $token->attemptId,
        ])->where(fn ($q) => $q->where('kind', self::KIND)
            ->orWhere(fn ($q) => $q->where('kind', 'settlement')->where('source', 'staff_answer')));
    }

    public static function hasHistory(AttemptFacts $attempt): bool
    { return self::history($attempt->token)->exists(); }

    public static function latest(AttemptFacts $attempt, bool $lock = false): ?self
    {
        $row = self::history($attempt->token)->when($lock, fn ($q) => $q->lockForUpdate())->orderByDesc('id')->first();
        if (!$row) { return null; }
        try { $value = OperationAttempts::decodeEvidence($row->evidence); }
        catch (\TypeError $error) { throw new DecryptException('Purchase answer evidence is unreadable.', previous: $error); }
        $answer = $value['answer'] ?? null;
        $revision = $value['revision'] ?? null;
        $reviewed = $value['reviewed_revision'] ?? null;
        $replaces = $value['replaces'] ?? null;
        $bound = $row->kind === self::KIND;
        $outcome = $attempt->stepType === 'register' ? 'not_processed' : 'transfer_rejected';
        if ($row->source !== 'staff_answer' || !is_array($answer) || ($answer['outcome'] ?? null) !== $row->outcome
            || $row->outcome !== $outcome || !is_int($answer['actor_id'] ?? null) || $answer['actor_id'] < 1
            || ($bound && (!is_int($reviewed) || $reviewed < 0 || $reviewed === PHP_INT_MAX
                || !in_array($revision, [$reviewed, $reviewed + 1], true)
                || ($replaces !== null && (!is_int($replaces) || $replaces < 1 || $replaces >= (int) $row->id))))) {
            throw new DecryptException('Purchase answer evidence is unreadable.');
        }
        return new self((int) $row->id, $bound ? $revision : null, $answer, $bound ? $reviewed : null, $bound ? $replaces : null);
    }

    public function matches(Operation $op, AttemptFacts $attempt): bool
    {
        return $this->revision === $attempt->purchaseEvidence->revision && $this->belongsTo($op)
            && self::reviewCovers($op, $attempt, $this->answer, $this->replaces !== null);
    }

    public function belongsTo(Operation $op): bool
    {
        return ($this->answer['operation_key'] ?? null) === $op->operation_key
            && ($this->answer['fingerprint'] ?? null) === $op->account_fingerprint
            && ($this->answer['generation'] ?? null) === $op->authority_generation
            && in_array($this->answer['account'] ?? null, [null, [
                'registrar' => $op->registrar_key, 'server_id' => $op->server_id, 'domain_id' => $op->domain_id, 'service_id' => $op->service_id,
            ]], true);
    }

    /** A transfer with its own number has a separate billing reference. A registration must explain any observed order. */
    public static function billingReferenceToCite(Operation $op, AttemptFacts $facts): ?string
    {
        return $op->action === 'register' || Profiles::of($op->registrar_key)?->transferNumber || count($facts->purchaseEvidence->creditTotals()) > 1
            ? ($facts->purchaseEvidence->order['reference'] ?? null) : null;
    }

    public static function needsExplanation(Operation $op, AttemptFacts $facts, bool $correction): bool
    {
        $evidence = $facts->purchaseEvidence;
        return $correction || $facts->readToken !== null || $facts->readUnresolved || $evidence->conflict
            || $evidence->transferSeenOpen || $evidence->transferSeenCompleted || ($evidence->order['seen_open'] ?? false)
            || self::billingReferenceToCite($op, $facts) !== null;
    }

    public static function reviewCovers(Operation $op, AttemptFacts $facts, array $answer, bool $correction): bool
    {
        if ($facts->purchaseEvidence->conflict && ($answer['all_orders_reviewed'] ?? null) !== true) { return false; }
        if (!self::needsExplanation($op, $facts, $correction)) { return true; }
        foreach (['case_reference', 'evidence'] as $field) {
            $text = $answer[$field] ?? null;
            if (!is_string($text) || preg_match('/[^\s\p{Z}]/u', $text) !== 1) { return false; }
        }
        return true;
    }

    /** A completed status read by the transfer's number names this exact transfer. One that names only the domain may be explained by a reviewed case. */
    public static function transferCompleted(Operation $op, AttemptFacts $facts): bool
    { return $op->action === 'transfer' && Profiles::of($op->registrar_key)?->transferNumber && $facts->purchaseEvidence->transferSeenCompleted; }

    /** Positive fulfilment, a transfer completed under its own number or a registration charge precludes a negative answer. */
    public static function contradictsFinality(Operation $op, Domain $d, AttemptFacts $facts, bool $lock = false): bool
    {
        $token = $facts->token;
        $attempt = $op->acquisitionAttempt();
        $reply = $attempt?->reply()['evidence'] ?? [];
        return !$attempt || $attempt->facts->token != $token || $op->provider_order_id !== null || $op->confirmed_expires_at !== null
            || $d->provider_domain_id !== null || $d->provider_expires_at !== null
            || $facts->purchaseEvidence->ownership !== 'none' || self::transferCompleted($op, $facts)
            || ($op->action === 'register' && (($facts->purchaseEvidence->order['charged_usd'] ?? '0.00') !== '0.00'
                || isset($reply['charge']) || isset($reply['evidence']['charge'])
                || isset($attempt->decision()['evidence']['registration']) || isset($reply['registration']) || isset($reply['evidence']['registration'])))
            || DB::table(OperationSchema::EVIDENCE)->where([
                'operation_id' => $token->operationId, 'attempt_id' => $token->attemptId,
            ])->where(fn ($q) => $q->whereIn('kind', ['answer', 'held', 'observation'])
                ->orWhere(fn ($q) => $q->where('kind', 'settlement')->where('source', '!=', 'staff_answer')))
                ->when($lock, fn ($q) => $q->lockForUpdate())->first(['id']) !== null;
    }
}
