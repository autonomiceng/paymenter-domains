<?php
// Enom 444f31c/d1392a8 Refunds, stricter retained evidence; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{OperationTerminalProof, RegistrarAnswers};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementEvidence, PrivacyRetirement};
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{ContactProfileHold, RegistrationRefusals};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{ResultReason, SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, AttemptFacts, OperationAttempts, PurchaseFinalAnswer, PurchaseSendState, Operations};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\{ExecutionWindow, TransferRejections};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
/** Payment-return proof. Sent finality never grants definitely-unsent proof or retry authority. */
final class RefundProof
{
    /** A registrar's negative disposition can support a return without proving the request was unsent. */
    public static function requireReturnable(Operation $op, Domain $d, ?string &$sentReason = null): ?AttemptFacts
    {
        if ($purchase = self::purchaseReturn($op, $d)) {
            $sentReason = $purchase['reason'];
            return null;
        }
        if ($op->action === 'renew' && RegistrarAnswers::unprocessed($op, $d)) {
            self::requireOwned($op, $d);
            self::requireAnsweredAttempt($op);
            $sentReason = RegistrarAnswers::notProcessedReason($op);
            return null;
        }
        $sentReason = null;
        return self::requireUnsent($op, $d);
    }

    /** Exact proof coordinates for a sent purchase return. Native funding and once-only checks still apply. */
    public static function purchaseReturn(Operation $op, Domain $d): ?array
    {
        if ($op->acquisitionStepAbsent() || $op->state !== 'rejected'
            || !in_array($op->safe_code, [RegistrationRefusals::CODE, TransferRejections::CODE, 'refund_approved'], true)
            || $op->domain_id !== $d->id || $op->service_id !== $d->service_id || $op->server_id !== $d->server_id
            || $op->registrar_key !== $d->registrar_key || $op->account_fingerprint !== $d->account_fingerprint
            || $op->authority_generation < 1 || $op->authority_generation !== $d->authority_generation) { return null; }
        $lock = DB::transactionLevel() > 0;
        if (!($facts = PurchaseFinalAnswer::attempt($op, $lock)) || $facts->readToken !== null || $facts->readUntil !== null
            || PurchaseFinalAnswer::contradictsFinality($op, $d, $facts, $lock)) { return null; }
        try {
            $attempt = $op->acquisitionAttempt();
            if ($attempt?->facts->token != $facts->token || $attempt->sealFunding() === null) { return null; }
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException|\DomainException) { return null; }
        $revision = $facts->purchaseEvidence->revision;
        $proof = ['attempt_id' => $facts->token->attemptId, 'revision' => $revision, 'answer_id' => null];
        if (RegistrationRefusals::proved($op, $d, $facts) && !$facts->purchaseEvidence->positive() && !$facts->readUnresolved) {
            return [...$proof, 'reason' => RegistrationRefusals::CODE];
        }
        try { $answer = PurchaseFinalAnswer::latest($facts, $lock); }
        catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException) { return null; }
        if (!$answer?->matches($op, $facts)) { return null; }
        if ($op->action === 'register') {
            try { self::requireOwned($op, $d, true); }
            catch (\DomainException) { return null; }
        }
        $reason = match ($op->action) {
            'register' => $op->safe_code === 'refund_approved' && in_array($d->status, ['registration_pending', 'registration_rejected'], true)
                ? RegistrarAnswers::notProcessedReason($op) : null,
            'transfer' => $op->safe_code === TransferRejections::CODE && $d->status === 'transfer_rejected'
                && TransferRejections::matchesAccounting($op, $facts->purchaseEvidence, $answer->answer) ? TransferRejections::CODE : null,
            default => null,
        };
        return $reason ? [...$proof, 'answer_id' => $answer->id, 'reason' => $reason] : null;
    }

    /** $renewal: this renewal's attempt facts when the caller already read them in a batch. */
    public static function requireUnsent(Operation $op, Domain $d, ?RenewalAttempt $renewal = null, ?\DateTimeImmutable $at = null): ?AttemptFacts
    {
        $purchase = AcquisitionAttempt::key($op->action) !== null;
        self::requireOwned($op, $d, $purchase);
        if ($purchase) {
            $lock = DB::transactionLevel() > 0;
            $send = OperationAttempts::purchaseSend($op, $lock);
            if (!Operations::closable($send, $at ?? app(Clock::class)->now())
                || !ContactProfileHold::allowsPurchaseDisposition($op, $lock, forReturn: true)
                || ($op->safe_code === UnpaidAcquisitionProof::CODE && !UnpaidAcquisitionProof::terminal($op, $d))) {
                throw new OperationRefused(OperationFailure::ProviderEvidence);
            }
            return $send->latest;
        }
        if ($op->action === 'renew') { self::requireRenewalUnsent($op, $renewal ?? RenewalAttempt::of($op)); return null; }
        if (PrivacyRetirement::safe($op, $d)) { return null; }

        $m = $op->managementAttempt();
        if (!$m?->recorded()) { return null; }
        if ($m?->claimed() && (count($m->deferrals) > ManagementEvidence::DEFERRAL_LIMIT
            || $m->facts->claimedAt === null || !in_array($op->safe_code, ['management_unconfirmed', 'refund_approved'], true))) {
            throw new \DomainException('Unknown privacy claim.');
        }
        if (!$m?->claimed() || !$m->unsealed() || $m->sendState() !== SendState::DefinitelyUnsent || $m->terminal !== null
            || !$m->preparationOnly()) {
            throw new \DomainException('Unresolved attempt facts prevent refund.');
        }
        return null;
    }

    /** A fresh registry 404 before cutoff is the documented exception to hold-code independence (docs/design/transfers.md). */
    public static function transferDispositionAvailable(Operation $op, ?\DateTimeImmutable $at = null): bool
    {
        return $op->safe_code !== 'transfer_not_registered' || ExecutionWindow::pastTransferCutoff($op, $at ?? app(Clock::class)->now());
    }

    /** A renewal seal commits possibly_sent; ONLY its exact typed local prewire result, or the registrar's refusal of our account, can override it. */
    private const REFUSALS = [['disposition' => 'rejected', 'send_state' => 'definitely_unsent', 'reason' => 'unsent', 'discrepancies' => []],
        ['disposition' => 'rejected', 'send_state' => 'sent', 'reason' => 'registrar_refused_account', 'discrepancies' => []],
        ['disposition' => 'rejected', 'send_state' => 'sent', 'reason' => 'registrar_refused_funds', 'discrepancies' => []]];
    /** Identity and money shape every payment return needs: the request still belongs to this holding and its funding is known. */
    private static function requireOwned(Operation $op, Domain $d, bool $purchase = false): void
    {
        $policy = $purchase ? $op->operationPolicy() : ($op->policy ?? []);
        $c = $op->cost ?? []; $closed = $op->safe_code === UnpaidAcquisitionProof::CODE;
        if (!in_array($op->action, ['register', 'renew', 'transfer', 'privacy_purchase', 'privacy_renew'], true) || $op->domain_id !== $d->id || $op->service_id !== $d->service_id
            || $op->server_id !== $d->server_id || $op->registrar_key !== $d->registrar_key || $op->account_fingerprint !== $d->account_fingerprint
            || $op->authority_generation < 1 || $op->authority_generation !== $d->authority_generation
            || $op->provider_order_id !== null || $op->confirmed_expires_at !== null || (!$purchase && Operations::worker($op) !== null)
            || array_diff(array_keys($c), ['estimated', 'currency', 'unit'])
            // Only renewals and closed orders take paid late returns; a complimentary receipt's late credit is receipt accounting.
            || ($op->return_to === 'late' && $op->funding_basis !== 'complimentary' && $op->action !== 'renew' && !$closed)
            || array_key_exists('dispatch_attempted_at', $policy)) { throw new \DomainException('Refund lacks definitely-unsent proof.'); }
        if (in_array($op->action, ['register', 'transfer'], true) && ($d->provider_domain_id !== null || $d->provider_expires_at !== null
            || !in_array($d->status, [...($op->action === 'transfer' ? ['transfer_pending', 'transfer_rejected'] : ['registration_pending', 'registration_rejected']), ...($closed ? ['cancelled'] : [])], true))) { throw new OperationRefused(OperationFailure::ProviderEvidence); }
    }
    /** Collection is separate from registrar dispatch: no seal, no claim unless allowed, and no money record. Callers verify current native funding. */
    public static function registrarUnattempted(Operation $op, bool $allowClaim = false): bool
    {
        // A complimentary line's late credits are receipt accounting, not dispatch evidence.
        return !(($attempt = $op->acquisitionAttempt()) && ($attempt->sealed() || (!$allowClaim && $attempt->claimKey() !== null)))
            && ($op->return_to === null || ($op->funding_basis === 'complimentary' && $op->return_to === 'late'));
    }
    /**
     * A renewal is unsent only through its rows; its JSON copy is not read. Never sealed means no send, so its only
     * other proof is its own terminal row. A sealed attempt is unsent only through the final transport's local refusal or the registrar's own.
     */
    private static function requireRenewalUnsent(Operation $op, RenewalAttempt $r): void
    {
        $terminal = $r->terminal()['evidence'] ?? null;
        if ($terminal !== null && (($terminal['operation_key'] ?? null) !== $op->operation_key || ($terminal['generation'] ?? null) !== $op->authority_generation)) {
            throw new \DomainException('Foreign terminal proof.');
        }
        if ($r->unsealed()) { return; }
        $authorization = $op->policy['complimentary'] ?? null;
        $funded = $op->funding_basis === 'paid_invoice' ? !$r->observed() && $r->funded($op)
            : $op->funding_basis === 'complimentary' && is_array($authorization)
                && $r->sealedFunding($op) === ['basis' => 'complimentary', 'authorization' => $authorization];
        $claimKey = $r->claimKey();
        if (!in_array($op->safe_code, ['renewal_definitely_unsent', 'refund_approved', ...ResultReason::REFUSED_HOLDS], true) || !$r->locallyRefused() || !in_array($r->reply(), self::REFUSALS, true)
            || !is_string($claimKey) || !preg_match('/^[a-f0-9]{32}$/D', $claimKey) || $r->requestDigest() === null
            || $r->sentAt() === null || $r->authorizedCost() === null || !in_array($r->mode(), ['ordinary', 'grace'], true) || !$funded) {
            throw new \DomainException('Sealed attempt is not proven prewire refusal.');
        }
    }
    public static function answeredAttempt(Operation $op): bool
    {
        if ($op->action !== 'renew') { return false; }
        $answer = RenewalAttempt::of($op)->unprocessedAnswer();
        return $answer !== null && $answer === ($op->policy['enom_answer'] ?? null);
    }
    private static function requireAnsweredAttempt(Operation $op): void
    { if (!self::answeredAttempt($op)) { throw new \DomainException('Not processed needs a sealed attempt without positive proof.'); } }
    public static function transferTimeout(Operation $op, Domain $d): bool
    {
        if ($op->action !== 'transfer' || $op->state !== 'rejected' || $op->safe_code !== 'transfer_code_timeout'
            || $op->term !== 1 || $op->completed_at === null) { return false; }
        $at = $op->completed_at->toDateTimeImmutable();
        $deadline = TransferInputs::deadline($op, $at);
        return $deadline !== null && $at >= $deadline
            && TransferInputs::neverEntered($op)
            && OperationAttempts::purchaseSend($op)->state === PurchaseSendState::NeverClaimed
            && OperationTerminalProof::acquisitionAuditMatches($op, 'transfer_timeout', [
                'operation_key' => $op->operation_key, 'generation' => $d->authority_generation, 'deadline' => $deadline->format(DATE_ATOM),
            ]) === true;
    }
    public static function retired(Operation $op, Domain $d): bool
    {
        return $op->action === 'renew' && $op->safe_code === 'renewal_cancelled_unpaid' && OperationTerminalProof::safe($op, $d)
            && RenewalAttempt::of($op)->closedOnlyWith(['operation_key' => $op->operation_key, 'generation' => $op->authority_generation,
                'invoice_id' => $op->invoice_id, 'transactions' => []]);
    }
}
