<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Reconciliation;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Services\{RegistrarAnswers, OperationClaims, RefundProof};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, AttemptFacts, OperationAttempts, OperationWriter, Transition, OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
/** Closure records the acquisition’s own negative send proof. */
final class OperationTerminalProof
{
    public static function encode(OperationClaims $claims, int $id): Operation
    {
        return $claims->locked($id, static function ($op, $domain, $all, InvoiceFunding $funding): Operation {
            $now = app(Clock::class)->now();
            if ($op->state !== 'held') { throw new \DomainException('No definitely-unsent terminal proof.'); }
            $prior = self::requireClosable($op, $domain, $all, $now);
            if ($op->funding_basis === 'complimentary' && $op->moneyRecorded()) { $funding->requireInitial($op, $domain); }
            self::recordUnsent($op, $prior, $now);
            Operations::apply($op, OperationEvent::Close);
            if (!self::safe($op, $domain)) { throw new \DomainException('Terminal identity mismatch.'); }
            $domain->update(['status' => $op->action === 'transfer' ? 'transfer_rejected' : 'registration_rejected']);
            TransferInputs::clearTerminalCode($op);
            return $op;
        });
    }

    public static function requireClosable(Operation $op, Domain $domain, iterable $all, \DateTimeImmutable $at): ?AttemptFacts
    {
        if (!AcquisitionAttempt::key($op->action) || $domain->status !== ($op->action === 'transfer' ? 'transfer_pending' : 'registration_pending')
            || $op->returnMarked() || $op->completed_at !== null
            || ($op->action === 'transfer' && !RefundProof::transferDispositionAvailable($op, $at))
            || collect($all)->contains(static fn ($other) => $other->id !== $op->id && !self::safe($other, $domain))) {
            throw new \DomainException('No definitely-unsent terminal proof.');
        }
        return RefundProof::requireUnsent($op, $domain, at: $at);
    }

    /** Record the audited local closure under the caller's operation and money locks. */
    public static function recordUnsent(Operation $op, ?AttemptFacts $prior, \DateTimeImmutable $at): void
    {
        $writer = OperationWriter::at($at);
        if ($prior?->current && ($prior->sealed()
            ? $writer->releaseUnsent($prior->token)
            : $writer->releasePreSeal($prior->token)) !== Transition::Applied) {
            throw new \DomainException('Purchase attempt changed.');
        }
        if ($writer->recordTerminal((int) $op->id, 'definitely_unsent', [
            'operation_key' => $op->operation_key, 'generation' => $op->authority_generation,
        ]) !== Transition::Applied) {
            throw new \DomainException('Terminal proof already recorded.');
        }
        $op->reloadAcquisitionAttempt();
    }

    public static function safe(Operation $op, Domain $domain): bool
    {
        if ($op->action === 'register' && RefundProof::purchaseReturn($op, $domain) !== null) { return true; }
        if ($op->action === 'renew' && $op->state === 'rejected' && RegistrarAnswers::unprocessed($op, $domain) && RefundProof::answeredAttempt($op)) { return true; }
        if ($op->safe_code === UnpaidAcquisitionProof::CODE) { return UnpaidAcquisitionProof::terminal($op, $domain); }
        if ($op->authority_generation < 1 || !is_string($op->account_fingerprint) || $op->state !== 'rejected'
            || !in_array($op->action, ['register', 'renew', 'transfer'], true) || $op->account_fingerprint !== $domain->account_fingerprint
            || $op->domain_id !== $domain->id || $op->registrar_key !== $domain->registrar_key || $op->server_id !== $domain->server_id || $op->service_id !== $domain->service_id
            || $op->authority_generation !== $domain->authority_generation || $op->confirmed_expires_at !== null || $op->provider_order_id !== null
            || array_intersect(array_keys($op->cost ?? []), ['actual', 'execution'])) {
            return false;
        }
        if ($op->action === 'renew') { return !array_key_exists('dispatch_attempted_at', $op->policy ?? []) && RenewalAttempt::of($op)->closedBeforeSeal($op); }
        return self::recordedPurchase($op);
    }

    public static function recordedPurchase(Operation $op): bool
    {
        $lock = DB::transactionLevel() > 0;
        if ($op->state !== 'rejected' || !($send = OperationAttempts::purchaseSend($op, $lock))->releasedOrUnclaimed()) { return false; }
        return self::acquisitionAuditMatches($op, 'definitely_unsent', [
            'operation_key' => $op->operation_key, 'generation' => $op->authority_generation,
        ], $send->latest?->releasedAt) === true;
    }

    /** Null means there is no operation-level audit. A conflicting audit always refuses. */
    public static function acquisitionAuditMatches(Operation $op, string $outcome, array $evidence, ?\DateTimeImmutable $notBefore = null): ?bool
    {
        try {
            $proof = $op->acquisitionTerminalProof(DB::transactionLevel() > 0);
            if ($proof === []) { return null; }
            return ($proof['source'] ?? null) === 'local' && ($proof['outcome'] ?? null) === $outcome
                && $proof['evidence'] === $evidence && is_string($proof['recorded_at'])
                && ($notBefore === null || new \DateTimeImmutable($proof['recorded_at']) >= $notBefore);
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException|\DateException|\TypeError) { return false; }
    }
}
