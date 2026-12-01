<?php
// Claim and seal semantics adapted from Enom 444f31c Services/DomainOperations.php.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, SealPreflight, WriteGate};
use Paymenter\Extensions\Servers\Domains\Data\{Action, AdmittedOperation, DispatchReadiness, RequestContext, SendState};
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Services\{ContactProfileHold, ContactSetup, OperationClaims, ProfileAuthorityMismatch,
    ReadDeferred, RuntimeIneligible, RuntimeReason, TransferInputs, WriteAcceptance, WriteHeld};

/** Final preflight and just-in-time authority for a reserved acquisition exchange. */
final readonly class AcquisitionDispatch
{
    public function __construct(private AcquisitionAuthority $authority, private OperationWriter $attempts, private Clock $clock) {}
    public function seal(Operation $claimed, DispatchReadiness $ready, \DateTimeImmutable $entry, ?SealPreflight $preflight = null, ?WriteGate $writer = null, ?RequestContext $wire = null): ?Operation
    {
        return $this->authority->locked((int) $claimed->id, function ($op, $domain, $all, $funding, $server, $account) use ($claimed, $ready, $entry, $preflight, $writer, $wire): ?Operation {
            $attempt = AcquisitionAttempt::lockedClaim($op, $claimed);
            if ($attempt === null) { return null; }
            $send = OperationAttempts::purchaseSend($op, true);
            if ($send->state !== PurchaseSendState::PreSeal || $send->latest->token != $attempt->token) {
                $this->authority->expire($op);
                return null;
            }
            $continuation = AcquisitionResult::continuation($op, true);
            $op->setRelation('domain', $domain);
            $savedContact = ContactProfileHold::savedForRecovery($op, true) !== null;
            $failure = null;
            try {
                self::requireSameEvidence($op, $claimed); self::requireNoSendEvidence($op);
                [$binding, $paid] = $this->authority->validate($op, $domain, $all, $funding, $server, $account);
                if ($op->registrar_key === 'namesilo' && $op->contactRecheckSince() !== null && !$savedContact) {
                    throw new WriteHeld(ContactProfileHold::CODE);
                }
                if ($op->acquisitionAttempt()?->claimFunding() !== $paid) {
                    throw new \DomainException('Acquisition claim funding changed.');
                }
                ContactSetup::requireReady($op);
                $preflight?->requireAtSeal($op, $domain, $ready);
                $writer?->requireAtSeal($op, $domain, $ready);
                $wire?->requireReservedCapacity();
            } catch (\Throwable $failure) {
                // Use the same cutoff before a local refusal can overwrite the funds wait.
            }
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            if (AcquisitionAuthority::fundsCutoff($op, $continuation, $now, $attempt) !== AcquisitionAuthority::FUNDS_PROCEED
                || $this->authority->expire($op, $now)) { return null; }
            $reason = null;
            try {
                if ($failure) { throw $failure; }
                $requestUntil = $now->modify('+'.RunOperation::REQUEST_SECONDS.' seconds');
                $cutoff = $op->action === 'transfer' ? TransferInputs::deadline($op, $now) : null;
                $window = $continuation->window ?? throw new \DomainException('Missing acquisition window.');
                if ($op->action === 'transfer' && ($cutoff === null || min($cutoff, $window->inputCutoff ?? $cutoff) < $requestUntil)) {
                    $reason = 'transfer_setup_review_required';
                    throw new \DomainException('Transfer input deadline is unavailable.');
                }
                $ready->requireCurrent($binding, AcquisitionAuthority::query($op, $domain), AcquisitionAuthority::payloadDigest($op), $now);
                if (!$window->fits($now)) { throw new WriteHeld($window->blockedReason($now)); }
                if (!AcquisitionResult::ownsAttempt($op, $window, $attempt, true)) {
                    throw new \DomainException('The acquisition window has changed.');
                }
                $lastSend = min($window->effectiveEnd(),
                    $entry->setTimezone(new \DateTimeZone('UTC'))->modify('+'.(RunOperation::EXECUTION_SECONDS - RunOperation::FINISH_SECONDS).' seconds'));
                $dispatchUntil = min($lastSend, $ready->validUntil, $wire?->deadline ?? $lastSend, $cutoff ?? $lastSend);
                if ($ready->observedAt < $window->start || $op->request_fingerprint !== AcquisitionAuthority::digest($op, $domain)
                    || !$op->lease_expires_at || $op->lease_expires_at < $now->modify('+'.(RunOperation::REQUEST_SECONDS + RunOperation::CLEANUP_SECONDS).' seconds')
                    || $dispatchUntil < $requestUntil) {
                    throw new \DomainException('Insufficient dispatch lease or changed request.');
                }
            } catch (ReadDeferred $error) {throw $error;} catch (\Throwable $error) {
                $reason ??= $error instanceof WriteHeld ? $error->reason :
                    ($error instanceof RuntimeIneligible && $error->reason === RuntimeReason::ProcessingOff
                        ? 'processing' : 'seal_authority_invalid');
                if (AcquisitionAuthority::retirePreSeal($op, $attempt, $reason, $now)) {
                    OperationClaims::recordHold($op, $now);
                }
                return null;
            }
            $this->persistSeal($op, $claimed, $ready, min($dispatchUntil, $op->lease_expires_at), $paid, $window);
            // A status notification starts its own delivery backoff once the purchase is sealed.
            DB::table('domains_runtime_operations')->where('operation_id', $op->id)->update(['due_at' => 0, 'attempts' => 0]);
            return $op;
        });
    }

    private function persistSeal(Operation $op, Operation $claimed, DispatchReadiness $ready, \DateTimeImmutable $until,
        array $paid, AcquisitionWindow $window): void
    {
        $cost = ['amount' => $ready->cost->amount, 'currency' => $ready->cost->currency];
        $admission = $ready->query->action === Action::Register
            ? ['registration_admission' => ['premium' => false, 'name' => $ready->query->name, 'years' => $ready->query->years, 'cost' => $cost]]
            : ['transfer_admission' => $ready->transfer];
        $reference = AcquisitionSealFunding::reference($op->acquisitionAttempt()->originId(), $paid);
        $token = $claimed->acquisitionWorker;
        $revision = $op->transition_revision + 1;
        if ($this->attempts->seal($token, new SealTerms($revision, $op->request_fingerprint, $ready->cost, $op->action, $until),
            ['funding_reference' => $reference, 'window' => $window->seal($op->action === 'transfer'), ...$admission]) !== Transition::Applied) {
            throw new \DomainException('Acquisition claim changed.');
        }
        $op->acquisitionWorker = $token;
        $op->reloadAcquisitionAttempt();
        $op->update(['transition_revision' => $revision]);
    }

    /** Authorizes nonmonetary fresh profile creation for this live, funded, unsealed claim only. */
    public function profileAuthority(Operation $claimed): array
    { return $this->withProfileAuthority($claimed,static fn($binding,$owner)=>[$binding,$owner]); }

    /** Ledger locks follow the same funded parent locks; the callback must perform no I/O. */
    public function withProfileAuthority(Operation $claimed,\Closure $work): mixed
    {
        return $this->authority->locked((int) $claimed->id, function ($op, $domain, $all, $funding, $server, $account) use ($claimed,$work): mixed {
            [$binding, $paid] = $this->authority->validate($op, $domain, $all, $funding, $server, $account);
            if ($op->action !== $claimed->action || !self::sameEvidence($op, $claimed)
                || $op->acquisitionAttempt()?->claimFunding() !== $paid
                || $op->authority_generation !== $claimed->authority_generation || $op->authority_generation !== $domain->authority_generation
                || ($claimed->relationLoaded('domain') && $claimed->domain->user_id !== $domain->user_id)) {
                throw new ProfileAuthorityMismatch('Operation evidence changed.');
            }
            ContactSetup::requireReady($op);
            if (!AcquisitionAttempt::sameClaim($op, $claimed) || !AcquisitionRetryProof::unsealed($op) || $op->lease_expires_at <= $this->clock->now()
                || $op->request_fingerprint !== AcquisitionAuthority::digest($op, $domain)
                || AcquisitionAuthority::payloadDigest($op) !== AcquisitionAuthority::payloadDigest($claimed)) {
                throw new ProfileAuthorityMismatch('Profile claim unavailable.');
            }
            return $work($binding, (int) $domain->user_id, $op);
        });
    }

    /** Bridge consumption: acquire current ordered financial locks, commit, then send outside locks. */
    public function verifySend(Operation $sealed, AdmittedOperation $admitted, RequestContext $context,
        DispatchReadiness $ready, ?SealPreflight $preflight, WriteAcceptance $acceptance): array
    {
        return $this->authority->locked((int) $sealed->id, function ($op, $domain, $all, $funding, $server, $account) use ($sealed, $admitted, $context, $ready, $preflight, $acceptance): array {
            [$binding, $paid] = $this->authority->validate($op, $domain, $all, $funding, $server, $account);
            $binding->requireMatch($admitted->binding); $binding->requireMatch($context->binding);
            ContactSetup::requireReady($op); $preflight?->requireAtSeal($op, $domain, $ready);
            $acceptance->requireCurrent($binding, AcquisitionAuthority::query($op, $domain), $op, true);
            $ready->requireCurrent($binding, AcquisitionAuthority::query($op, $domain), AcquisitionAuthority::payloadDigest($op), $this->clock->now());
            self::requireSameEvidence($op, $sealed); self::requireNoSendEvidence($op);
            $attempt = $op->acquisitionAttempt();
            $proof = AcquisitionAttempt::lockedClaim($op, $sealed);
            if (!$proof || !$attempt?->sealed() || $proof->sendState !== SendState::PossiblySent
                || $op->lease_expires_at <= $this->clock->now() || $this->clock->now() >= $context->deadline
                || $op->request_fingerprint !== AcquisitionAuthority::digest($op, $domain) || $op->operation_key !== $admitted->operationKey
                || $attempt->claimKey() !== $admitted->claimKey || $op->authority_generation !== $admitted->authorityGeneration
                || $admitted->fundingEvidenceKey !== 'operation:'.$op->id.':seal' || !AcquisitionAuthority::query($op, $domain)->matches($admitted->query)
                || AcquisitionAuthority::payloadDigest($op) !== $admitted->desiredStateDigest || $attempt->sealFunding() !== $paid
                || $attempt->authorizedCost() !== ['amount' => $admitted->authorizedCost->amount, 'currency' => $admitted->authorizedCost->currency]) {
                throw new \DomainException('Sealed dispatch authority changed.');
            }
            if ($proof->operationRevision !== $op->transition_revision || $proof->requestDigest !== $op->request_fingerprint
                || $this->attempts->consumeGrant($proof->token) !== Transition::Applied) {
                throw new \DomainException('Acquisition grant changed.');
            }
            return $op->payload;
        });
    }

    private static function requireSameEvidence(Operation $current, Operation $snapshot): void
    {
        if (!self::sameEvidence($current, $snapshot)) { throw new \DomainException('Operation evidence changed.'); }
    }
    private static function sameEvidence(Operation $current, Operation $snapshot): bool
    {
        $attempt = $current->acquisitionAttempt();
        $saved = $snapshot->acquisitionAttempt();
        return !$current->hasInlineAttempt() && !$snapshot->hasInlineAttempt()
            && ($attempt && $saved ? $attempt->matchesDispatchEvidence($saved) : $attempt === $saved)
            && $current->receiptFunding() === $snapshot->receiptFunding()
            && $current->cost === $snapshot->cost && $current->operationPolicy() === $snapshot->operationPolicy();
    }
    /** Independent presence guard: null charge/refund/candidate facts are still uncertainty. */
    public static function requireNoSendEvidence(Operation $op): void
    {
        $attempt = $op->acquisitionAttempt();
        $funding = $op->receiptFunding();
        if ($op->hasInlineAttempt() || !AcquisitionRetryProof::settledRefusalHistory($attempt?->history() ?? [])
            || $attempt?->reply() !== null || $attempt?->decision() !== null || $attempt?->reconciliation() !== null
            || array_intersect_key($funding, ['refund' => true, 'claim' => true, 'seal' => true]) || array_key_exists('actual', $op->cost ?? [])
            || array_key_exists('execution', $op->cost ?? []) || array_key_exists('dispatch_attempted_at', $op->policy ?? [])) {
            throw new \DomainException('Prior operation evidence blocks dispatch.');
        }
    }
}
