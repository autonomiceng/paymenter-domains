<?php
// Claim and seal semantics adapted from Enom 444f31c Services/DomainOperations.php.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, SealPreflight, WriteGate};
use Paymenter\Extensions\Servers\Domains\Data\{Action, RequestContext, SendState};
use Paymenter\Extensions\Servers\Domains\Operations\{AdmittedOperation, DispatchReadiness, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeIneligible, RuntimeReason};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance;
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\ReadDeferred, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{ContactProfileHold, ProfileAuthorityMismatch};
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;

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
                if (Profiles::of($op->registrar_key)?->profileFirst && $op->contactRecheckSince() !== null && !$savedContact) {
                    throw new WriteHeld(ContactProfileHold::CODE);
                }
                if (!InvoiceFunding::sameFunding($op->acquisitionAttempt()?->claimFunding(), $paid)) {
                    throw new \DomainException('Acquisition claim funding changed.');
                }
                ContactSetup::requireReady($op);
                $preflight?->requireAtSeal($op, $domain, $ready);
                $writer?->requireAtSeal($op, $domain, $ready);
                $wire?->requireReservedCapacity();
            } catch (\PDOException $error) { throw $error; } catch (\Throwable $failure) {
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
                if ($op->action === 'transfer' && !$window->transferCutoffFits($cutoff, $requestUntil)) {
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
                $lease = Operations::worker($op)?->claimUntil;
                if ($ready->observedAt < $window->start || $op->acquisitionAttempt()?->digest() !== AcquisitionAuthority::digest($op, $domain)
                    || !Operations::covers($lease, $now->modify('+'.(RunOperation::REQUEST_SECONDS + RunOperation::CLEANUP_SECONDS).' seconds'))
                    || $dispatchUntil < $requestUntil) {
                    throw new \DomainException('Insufficient dispatch lease or changed request.');
                }
            } catch (ReadDeferred|\PDOException $error) {throw $error;} catch (\Throwable $error) {
                $reason ??= $error instanceof WriteHeld ? $error->reason :
                    ($error instanceof RuntimeIneligible && $error->reason === RuntimeReason::ProcessingOff
                        ? 'processing' : OperationClaims::fundingHold($op,$error,'seal_authority_invalid'));
                if (AcquisitionResult::holdPreSeal($op, $attempt, $reason, OperationWriter::at($now))) {
                    OperationClaims::recordHold($op, $now);
                }
                return null;
            }
            $this->persistSeal($op, $claimed, $ready, min($dispatchUntil, $lease), $op->acquisitionAttempt()->claimFunding(), $window);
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
        if ($this->attempts->seal($token, new SealTerms($revision, $op->acquisitionAttempt()->digest(), $ready->cost, $op->action, $until),
            ['funding_reference' => $reference, 'window' => $window->seal($op->action === 'transfer'), ...$admission]) !== Transition::Applied) {
            throw new \DomainException('Acquisition claim changed.');
        }
        $op->acquisitionWorker = $token;
        $op->reloadAcquisitionAttempt();
        Operations::apply($op, OperationEvent::Seal, revise: true);
    }

    /** Authorizes nonmonetary fresh profile creation for this live, funded, unsealed claim only. */
    public function profileAuthority(Operation $claimed): array
    { return $this->withProfileAuthority($claimed,static fn($binding)=>[$binding]); }

    /** Ledger locks follow the same funded parent locks; the callback must perform no I/O. */
    public function withProfileAuthority(Operation $claimed,\Closure $work): mixed
    {
        return $this->authority->locked((int) $claimed->id, function ($op, $domain, $all, $funding, $server, $account) use ($claimed,$work): mixed {
            [$binding, $paid] = $this->authority->validate($op, $domain, $all, $funding, $server, $account);
            if ($op->action !== $claimed->action || !self::sameEvidence($op, $claimed)
                || !InvoiceFunding::sameFunding($op->acquisitionAttempt()?->claimFunding(), $paid)
                || $op->authority_generation !== $claimed->authority_generation || $op->authority_generation !== $domain->authority_generation
                || ($claimed->relationLoaded('domain') && $claimed->domain->user_id !== $domain->user_id)) {
                throw new ProfileAuthorityMismatch('Operation evidence changed.');
            }
            ContactSetup::requireReady($op);
            if (!AcquisitionAttempt::sameClaim($op, $claimed) || !AcquisitionRetryProof::unsealed($op) || Operations::ended(Operations::worker($op)?->claimUntil, $this->clock->now())
                || $op->acquisitionAttempt()?->digest() !== AcquisitionAuthority::digest($op, $domain)
                || AcquisitionAuthority::payloadDigest($op) !== AcquisitionAuthority::payloadDigest($claimed)) {
                throw new ProfileAuthorityMismatch('Profile claim unavailable.');
            }
            return $work($binding, $op);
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
                || Operations::ended(Operations::worker($op)?->claimUntil, $this->clock->now()) || $this->clock->now() >= $context->deadline
                || $attempt->digest() !== AcquisitionAuthority::digest($op, $domain) || $op->operation_key !== $admitted->operationKey
                || $attempt->claimKey() !== $admitted->claimKey || $op->authority_generation !== $admitted->authorityGeneration
                || $admitted->fundingEvidenceKey !== 'operation:'.$op->id.':seal' || !AcquisitionAuthority::query($op, $domain)->matches($admitted->query)
                || AcquisitionAuthority::payloadDigest($op) !== $admitted->desiredStateDigest || !InvoiceFunding::sameFunding($attempt->sealFunding(), $paid)
                || $attempt->authorizedCost() !== ['amount' => $admitted->authorizedCost->amount, 'currency' => $admitted->authorizedCost->currency]) {
                throw new \DomainException('Sealed dispatch authority changed.');
            }
            if ($proof->operationRevision !== $op->transition_revision || $proof->requestDigest !== $attempt->digest()
                || $this->attempts->consumeGrant($proof->token) !== Transition::Applied) {
                throw new \DomainException('Acquisition grant changed.');
            }
            return $ready->payload($op->payload);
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
        return ($attempt && $saved ? $attempt->matchesDispatchEvidence($saved) : $attempt === $saved)
            && $current->return_to === $snapshot->return_to
            && $current->cost === $snapshot->cost && $current->operationPolicy() === $snapshot->operationPolicy();
    }
    /** Independent presence guard: null charge/refund/candidate facts are still uncertainty. */
    public static function requireNoSendEvidence(Operation $op): void
    {
        $attempt = $op->acquisitionAttempt();
        if (!AcquisitionRetryProof::settledRefusalHistory($attempt?->history() ?? [])
            || $attempt?->reply() !== null || $attempt?->decision() !== null || $attempt?->reconciliation() !== null
            || $op->returnDecided() || array_key_exists('actual', $op->cost ?? [])
            || array_key_exists('execution', $op->cost ?? []) || array_key_exists('dispatch_attempted_at', $op->policy ?? [])) {
            throw new \DomainException('Prior operation evidence blocks dispatch.');
        }
    }
}
