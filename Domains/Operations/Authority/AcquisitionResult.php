<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Services\{ContactProfileHold, ContactRecovery, ContactStepRetries, TransferInputs};

/** Admission, pre-seal holds and retry schedules for an acquisition. Writes hold the operation lock. */
final class AcquisitionResult
{
    public static function continuation(Operation $operation, bool $lock = false): ?AcquisitionContinuation
    {
        if (!$operation->exists || $operation->id === null || AcquisitionAttempt::key($operation->action) === null) { return null; }
        return self::readContinuation(self::row($operation, $lock));
    }

    private static function readContinuation(Operation $operation): AcquisitionContinuation
    {
        $row = (object) $operation->getRawOriginal();
        return new AcquisitionContinuation(
            (int) $row->acquisition_revision,
            isset($row->retry_lane) ? AcquisitionLane::from($row->retry_lane) : null,
            isset($row->retry_due_at) ? (int) $row->retry_due_at : null,
            isset($row->confirmed_shortfall_at) ? AcquisitionWindow::time($row->confirmed_shortfall_at) : null,
            self::readWindow($operation, $row),
        );
    }

    public static function window(Operation $operation, bool $lock = false): ?AcquisitionWindow
    {
        return self::continuation($operation, $lock)?->window;
    }

    /** The offer reads the same decision without retiring a worker. */
    public static function admissionOpen(Operation $operation, \DateTimeImmutable $now): bool
    {
        $continuation = self::continuation($operation);
        return $continuation === null
            || AcquisitionAuthority::fundsCutoff($operation, $continuation, $now) === AcquisitionAuthority::FUNDS_PROCEED;
    }

    /** Commit the hold against the exact unsealed worker, which recovery may already have released. */
    public static function holdPreSeal(Operation $op, AttemptFacts $attempt, string $reason, OperationWriter $writer): bool
    {
        if ($attempt->current && $writer->releasePreSeal($attempt->token) !== Transition::Applied) {
            return false;
        }
        $op->reloadAcquisitionAttempt();
        return Operations::apply($op, OperationEvent::Hold, ['safe_code' => $reason, 'lease_expires_at' => null]);
    }

    /** Retry outcomes never change the existing admission or the attempt's sealed bounds. */
    public static function schedule(Operation $operation, ?AcquisitionLane $lane, ?int $dueAt,
        ?\DateTimeImmutable $confirmedShortfall = null): void
    {
        if (($lane === null) !== ($dueAt === null)
            || $confirmedShortfall !== null && !in_array($lane, [AcquisitionLane::BalanceWait, AcquisitionLane::FundsWait], true)) {
            throw new \LogicException('Invalid acquisition retry outcome.');
        }
        $row = self::row($operation, true);
        $start = $row->confirmed_shortfall_at;
        if ($start === null && $confirmedShortfall !== null) {
            $start = OperationAttempts::at($confirmedShortfall->setTimezone(new \DateTimeZone('UTC')));
        }
        if ($row->retry_lane === $lane?->value && ($row->retry_due_at === null ? null : (int) $row->retry_due_at) === $dueAt
            && $row->confirmed_shortfall_at === $start) { return; }
        Operations::advance($operation, (int) $row->acquisition_revision, [
            'retry_lane' => $lane?->value, 'retry_due_at' => $dueAt, 'confirmed_shortfall_at' => $start,
        ]);
    }

    public static function clearShortfall(Operation $operation, AcquisitionContinuation $continuation): void
    {
        if ($continuation->shortfallAt !== null) {
            Operations::advance($operation, $continuation->revision, ['confirmed_shortfall_at' => null]);
        }
    }

    /** The model closes the schedule in the same transaction as any terminal purchase update. */
    public static function close(Operation $operation): void
    {
        $row = self::row($operation, true);
        if ($row->retry_lane !== null || $row->confirmed_shortfall_at !== null) {
            Operations::advance($operation, (int) $row->acquisition_revision, [
                'retry_lane' => null, 'retry_due_at' => null, 'confirmed_shortfall_at' => null,
            ]);
        }
    }

    public static function revision(Operation $operation, bool $lock = true): int
    {
        return (int) self::row($operation, $lock)->getRawOriginal('acquisition_revision');
    }

    public static function unclaimed(Operation $operation): bool
    {
        return self::neverAttempted($operation);
    }

    private static function neverAttempted(Operation $operation): bool
    {
        // Only a NameSilo order has a profile step, so other orders skip the lookup.
        return AcquisitionRetryProof::virgin($operation)
            && (!ProfileAttempt::applies($operation)
                || OperationAttempts::step((int) $operation->id, StepKey::profile(), DB::transactionLevel() > 0) === null);
    }

    /** A queued worker can use the window's exact held attempt or a deferred worker on that same admission. */
    public static function continues(Operation $operation, AcquisitionWindow $window, AttemptFacts $prior, bool $lock = true): bool
    {
        if (!AcquisitionRetryProof::releasedForReadmission($operation, $prior, $lock)
            || !self::ownsAttempt($operation, $window, $prior, $lock)
            || !ContactProfileHold::allowsPurchaseDisposition($operation, $lock)) { return false; }
        return $operation->safe_code === null
            || in_array($operation->safe_code,['processing','invoice_unpaid'],true)
            || ($operation->safe_code === 'write_rate_limited' && AcquisitionRetryProof::deferred($prior, $lock));
    }

    /** Fences every continuation by the saved admission, including a worker retired after a later check. */
    public static function ownsAttempt(Operation $operation, AcquisitionWindow $window, AttemptFacts $attempt, bool $lock): bool
    {
        $authority = DB::table(OperationSchema::EVIDENCE)->where([
            'id' => $window->authorityId, 'operation_id' => $operation->id, 'kind' => 'admission_window',
            'source' => 'local', 'outcome' => $window->origin,
        ])->when($lock, fn ($q) => $q->lockForUpdate())->first(['attempt_id']);
        if ($authority === null) { return false; }
        $token = $attempt->token;
        if ((int) $authority->attempt_id === $token->attemptId) { return true; }
        $claim = OperationAttempts::evidence($token->operationId, $token->attemptId, 'claim', $lock);
        return ($claim['evidence']['identity'] ?? null) === $token->claimKey
            && ($claim['evidence']['admission_id'] ?? null) === $window->authorityId;
    }

    public static function workerRecoveryWindow(Operation $op, AcquisitionWindow $window, bool $savedContact): bool
    {
        $origin = AcquisitionAdmission::tryFrom($window->origin);
        return in_array($origin,[AcquisitionAdmission::FirstClaim,AcquisitionAdmission::WorkerRecovery],true)
            || $savedContact && in_array($origin,[AcquisitionAdmission::ContactRetry,AcquisitionAdmission::SavedContactRecovery],true)
            || AcquisitionRetryProof::catalogueRetry($op);
    }

    /**
     * The sole writer of send bounds. The caller holds the operation and its native authority locks.
     * $prepare returns the other columns this admission saves (reason, corrected details or policy), never the state.
     * A worker admission's $prepare claims the attempt; the admission then records a Claim, otherwise a Release
     * (a corrected transfer stays held), in this same transaction.
     * The cutoff, the transition and the new bounds share an instant sampled inside the writer.
     */
    public static function admit(Operation $operation, AcquisitionAdmission $admission, int $expectedRevision,
        ?AttemptToken $expectedAttempt, Clock $clock, \Closure $prepare, ?\Closure $approve = null,
        ?string $expectedContact = null): AcquisitionAdmissionOutcome
    {
        $key = AcquisitionAttempt::key($operation->action) ?? throw new \LogicException('Acquisition required.');
        $id = (int) $operation->id;
        $row = self::row($operation, true);
        $send = OperationAttempts::purchaseSend($row, true);
        $latest = $send->latest;
        if ($send->state === PurchaseSendState::Unresolved || (int) $row->acquisition_revision !== $expectedRevision || $latest?->token != $expectedAttempt
            || $row->transition_revision !== $operation->transition_revision || $row->state !== $operation->state
            || $row->safe_code !== $operation->safe_code || $row->completed_at !== null) {
            throw new \DomainException('Acquisition admission changed.');
        }
        $continuation = self::readContinuation($row);
        $now = $clock->now()->setTimezone(new \DateTimeZone('UTC'));
        if (AcquisitionAuthority::fundsCutoff($operation, $continuation, $now, $latest) !== AcquisitionAuthority::FUNDS_PROCEED) {
            return AcquisitionAdmissionOutcome::RetireForCredit;
        }
        $hold = $operation->safe_code;
        $oldLane = $continuation->lane;
        if ($oldLane?->ownsBalance() && $admission->startsWorker() && $admission !== AcquisitionAdmission::FirstClaim) {
            return AcquisitionAdmissionOutcome::Unavailable;
        }
        if ($oldLane?->ownsBalance() && !in_array($admission, [AcquisitionAdmission::Balance, AcquisitionAdmission::FirstClaim], true)) {
            throw new \DomainException('The automatic balance retry owns this request.');
        }
        $proof = ['operation_revision' => $operation->transition_revision, 'result_revision' => $expectedRevision,
            'state' => $operation->state, 'reason' => $hold, 'prior_attempt_id' => $latest?->token->attemptId];
        if ($admission === AcquisitionAdmission::FirstClaim) {
            if (!self::neverAttempted($operation)
                || !in_array($operation->state, ['queued', 'waiting'], true)) {
                throw new \DomainException('Acquisition has already claimed a worker.');
            }
        } elseif ($admission->startsWorker()) {
            $window = $continuation->window;
            $recoveringContact = $admission === AcquisitionAdmission::SavedContactRecovery;
            $contact = $recoveringContact && $expectedContact !== null
                ? ContactProfileHold::forReadmission($operation, $now, true) : null;
            $eligible = $recoveringContact
                ? $contact?->facts->token->claimKey === $expectedContact
                : $expectedContact === null && AcquisitionRetryProof::localRecovery($operation, $now);
            // Plain queued work has nothing to recover; a stopped claim keeps its worker on the ledger.
            if (!$latest || !$window || $window->fits($now) || $operation->state === 'queued' && Operations::worker($operation) === null
                || !Operations::replaceable($send, $now) || !self::ownsAttempt($operation, $window, $latest, true) || !$eligible) {
                throw new \DomainException('The acquisition worker cannot be recovered.');
            }
            if (!self::workerRecoveryWindow($operation,$window,$recoveringContact)) { return AcquisitionAdmissionOutcome::Unavailable; }
            $proof['contact_operation_id'] = $contact?->facts->token->claimKey;
        } elseif ($admission === AcquisitionAdmission::ContactCorrection) {
            if ($operation->state !== 'held' || $hold !== 'contact_details_required'
                || !self::neverAttempted($operation) || !ContactRecovery::provenUnsent($operation)) {
                throw new \DomainException('The acquisition hold no longer permits contact correction.');
            }
        } else {
            $refused = $admission === AcquisitionAdmission::StaffRelease && $send->state === PurchaseSendState::LocalRefusal;
            if ($operation->state !== 'held' || $operation->lease_expires_at !== null
                || (!$refused && !$send->releasedOrUnclaimed())
                || !ContactProfileHold::allowsPurchaseDisposition($operation, true)) {
                throw new \DomainException('The acquisition hold no longer permits release.');
            }
            $refusal = $admission === AcquisitionAdmission::TestCapacity
                ? AcquisitionRetryProof::currentTestRefusal($operation, true) : null;
            $valid = match ($admission) {
                AcquisitionAdmission::TestCapacity => $refusal !== null,
                AcquisitionAdmission::Balance => $oldLane === AcquisitionLane::BalanceWait
                    && (int) $row->retry_due_at <= $now->getTimestamp()
                    && AcquisitionRetryProof::balanceRefusalRetryable($operation),
                AcquisitionAdmission::Price => $hold === 'registrar_price_increased',
                AcquisitionAdmission::CostApproval => $hold === 'registrar_price_increased' && $approve !== null,
                AcquisitionAdmission::ContactRetry => ContactStepRetries::candidate($operation)
                    && ContactProfileHold::releaseBlocked($operation) === null,
                AcquisitionAdmission::StaffRelease => !in_array($hold, AcquisitionRetryProof::TEST_CAPACITY_CODES, true),
            };
            if (!$valid) { throw new \DomainException('Acquisition admission proof changed.'); }
            $proof['refusal_evidence_id'] = $refusal;
            $proof['approval'] = null;
            if ($admission === AcquisitionAdmission::ContactRetry) {
                $proof['contact_operation_id'] = ProfileAttempt::load((int) $operation->id, true)?->facts->token->claimKey;
            }
        }

        $saveWindow = $admission === AcquisitionAdmission::FirstClaim || $latest !== null;
        $requiresCutoff = $operation->action === 'transfer' && $admission !== AcquisitionAdmission::ContactCorrection;
        $cutoff = $requiresCutoff ? TransferInputs::deadline($operation, $now) : null;
        if ($requiresCutoff && ($cutoff === null || $cutoff <= $now)) {
            throw new \DomainException('Transfer input deadline is unavailable.');
        }
        if ($refused ?? false) {
            if (OperationWriter::at($now)->releaseUnsent($latest->token) !== Transition::Applied) {
                throw new \DomainException('The refused purchase has changed.');
            }
            $operation->reloadAcquisitionAttempt();
        }
        $prepared = $prepare($now);
        $correctedTransfer = $operation->action === 'transfer' && $admission === AcquisitionAdmission::ContactCorrection;
        $event = $admission->startsWorker() ? OperationEvent::Claim
            : ($correctedTransfer ? OperationEvent::EditInputs : OperationEvent::Release);
        Operations::apply($operation, $event, $prepared, $correctedTransfer ? 'held' : null);
        if ($admission === AcquisitionAdmission::CostApproval) {
            $approval = $approve($now);$history = $operation->fresh()->policy['staff_actions'] ?? [];
            if (($approval['approved_cost'] ?? null) !== ($row->policy['complimentary_cost_review']['amount'] ?? null)
                || end($history) !== $approval || count($history) !== count($row->policy['staff_actions'] ?? []) + 1) {
                throw new \DomainException('Acquisition cost approval changed.');
            }
            $proof['approval'] = $approval;
        }
        if ($admission->startsWorker()) {
            $issued = $operation->acquisitionWorker;
            if (Operations::worker($operation) === null || !$issued instanceof AttemptToken
                || OperationAttempts::current($id, $key, true)?->token != $issued || $issued == $expectedAttempt) {
                throw new \DomainException('Acquisition worker transition changed.');
            }
        }
        $revision = $expectedRevision + 1;
        $authorityId = OperationWriter::at($now)->recordAcquisitionAdmission($id, $admission, $revision,
            $admission->startsWorker() ? $issued : $expectedAttempt, $proof);
        $balance = $admission === AcquisitionAdmission::Balance
            || ($admission === AcquisitionAdmission::FirstClaim && $oldLane === AcquisitionLane::BalancePurchase);
        $changes = [
            'retry_lane' => $balance ? AcquisitionLane::BalancePurchase->value : AcquisitionLane::Purchase->value,
            'retry_due_at' => $now->getTimestamp(),
        ];
        if ($operation->state === 'held') {
            $changes['retry_lane'] = $changes['retry_due_at'] = null;
        }
        if ($saveWindow) {
            $changes += [
                'window_origin' => $admission->value,
                'window_reason' => $hold,
                'window_authority_id' => $authorityId,
                'window_started_at' => OperationAttempts::at($now),
            ];
        }
        Operations::advance($operation, $expectedRevision, $changes);
        return AcquisitionAdmissionOutcome::Applied;
    }

    private static function readWindow(Operation $operation, object $row): ?AcquisitionWindow
    {
        if (!isset($row->window_started_at)) { return null; }
        $start = AcquisitionWindow::time($row->window_started_at);
        return new AcquisitionWindow($row->window_origin, $row->window_reason, (int) $row->window_authority_id,
            $start, $start->modify('+'.RunOperation::EXECUTION_SECONDS.' seconds'),
            $operation->action === 'transfer' ? TransferInputs::deadline($operation, $start) : null);
    }

    private static function row(Operation $operation, bool $lock): Operation
    {
        if (!$lock) { return $operation; }
        if (DB::transactionLevel() === 0) { throw new \LogicException('Acquisition result writes require the operation lock.'); }
        return Operation::whereKey($operation->id)->lockForUpdate()->firstOrFail();
    }
}
