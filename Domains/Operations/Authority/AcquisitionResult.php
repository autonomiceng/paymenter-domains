<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    ContactProfileHold, ContactRecovery, ContactStepRetries,
};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffActions;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;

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
            isset($row->retry_lane) ? AcquisitionLane::from($row->retry_lane) : null,
            isset($row->due_at) ? (int) $row->due_at : null,
            isset($row->deadline_at) ? (int) $row->deadline_at : null,
            self::readWindow($operation),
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

    /** Commit the hold against the exact unsealed worker, which recovery may already have released.
     * Only a hold from a failed registrar check keeps its fixed detail; any other hold drops an older one. */
    public static function holdPreSeal(Operation $op, AttemptFacts $attempt, string $reason, OperationWriter $writer, ?array $read = null): bool
    {
        if ($attempt->current && $writer->releasePreSeal($attempt->token) !== Transition::Applied) {
            return false;
        }
        $op->reloadAcquisitionAttempt();
        $policy = $op->policy ?? []; unset($policy['read_failure']); if ($read !== null) { $policy['read_failure'] = $read; }
        return Operations::apply($op, OperationEvent::Hold, ['safe_code' => $reason] + ($policy !== ($op->policy ?? []) ? ['policy' => $policy] : []));
    }

    /**
     * Retry outcomes never change the existing admission or the attempt's sealed bounds. Only a timed retry has a due
     * time. The first confirmed shortfall sets the funds deadline, and later shortfalls keep it.
     */
    public static function schedule(Operation $operation, ?AcquisitionLane $lane, ?int $dueAt,
        ?\DateTimeImmutable $confirmedShortfall = null): void
    {
        if (($dueAt !== null) !== ($lane?->timed() === true)
            || $confirmedShortfall !== null && !in_array($lane, [AcquisitionLane::BalanceWait, AcquisitionLane::FundsWait], true)) {
            throw new \LogicException('Invalid acquisition retry outcome.');
        }
        $row = self::readContinuation(self::row($operation, true));
        $deadline = $row->deadlineAt ?? ($confirmedShortfall === null ? null : FundsWaits::deadline($confirmedShortfall));
        if ($lane === AcquisitionLane::FundsWait && $deadline === null) { throw new \LogicException('A funds wait needs its deadline.'); }
        if ($row->lane === $lane && $row->dueAt === $dueAt && $row->deadlineAt === $deadline) { return; }
        Operations::schedule($operation, ['retry_lane' => $lane?->value, 'due_at' => $dueAt, 'deadline_at' => $deadline]);
    }

    public static function clearShortfall(Operation $operation, AcquisitionContinuation $continuation): void
    {
        if ($continuation->deadlineAt !== null) {
            Operations::schedule($operation, ['deadline_at' => null]);
        }
    }

    /** The model closes the schedule in the same transaction as any terminal purchase update. */
    public static function close(Operation $operation): void
    {
        $row = self::row($operation, true);
        if ($row->retry_lane !== null || $row->due_at !== null || $row->deadline_at !== null) {
            Operations::schedule($operation, ['retry_lane' => null, 'due_at' => null, 'deadline_at' => null]);
        }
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
     * The cutoff, the transition and the new bounds share an instant sampled inside the writer. The caller's model
     * fences the admission: a changed revision, state, reason or latest attempt refuses it.
     */
    public static function admit(Operation $operation, AcquisitionAdmission $admission, ?AttemptToken $expectedAttempt, Clock $clock, \Closure $prepare, ?\Closure $approve = null,
        ?string $expectedContact = null): AcquisitionAdmissionOutcome
    {
        $key = AcquisitionAttempt::key($operation->action) ?? throw new \LogicException('Acquisition required.');
        $id = (int) $operation->id;
        $row = self::row($operation, true);
        $send = OperationAttempts::purchaseSend($row, true);
        $latest = $send->latest;
        if ($send->state === PurchaseSendState::Unresolved || $latest?->token != $expectedAttempt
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
        $proof = ['operation_revision' => $operation->transition_revision, 'state' => $operation->state, 'reason' => $hold, 'prior_attempt_id' => $latest?->token->attemptId];
        if ($admission === AcquisitionAdmission::FirstClaim) {
            if (!self::neverAttempted($operation)
                || !in_array($operation->state, OperationEvent::CLAIMABLE, true)) {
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
            $refused = $admission === AcquisitionAdmission::StaffRelease && $send->state === PurchaseSendState::SealedRefusal;
            if ($operation->state !== 'held'
                || (!$refused && !$send->releasedOrUnclaimed())
                || !ContactProfileHold::allowsPurchaseDisposition($operation, true)) {
                throw new \DomainException('The acquisition hold no longer permits release.');
            }
            $refusal = $admission === AcquisitionAdmission::TestCapacity
                ? AcquisitionRetryProof::currentTestRefusal($operation, true) : null;
            $valid = match ($admission) {
                AcquisitionAdmission::TestCapacity => $refusal !== null,
                AcquisitionAdmission::Balance => $oldLane === AcquisitionLane::BalanceWait && $continuation->due($now)
                    && AcquisitionRetryProof::balanceRefusalRetryable($operation),
                AcquisitionAdmission::Price => $hold === 'registrar_price_increased',
                AcquisitionAdmission::CostApproval => $hold === 'registrar_price_increased' && $approve !== null,
                AcquisitionAdmission::ContactRetry => ContactStepRetries::candidate($operation)
                    && ContactStepRetries::blocked($operation) === null,
                AcquisitionAdmission::StaffRelease => !in_array($hold, AcquisitionRetryProof::TEST_CAPACITY_CODES, true),
            };
            if (!$valid) { throw new \DomainException('Acquisition admission proof changed.'); }
            $proof['refusal_evidence_id'] = $refusal;
            $proof['approval'] = null;
            if ($admission === AcquisitionAdmission::ContactRetry) {
                $proof['contact_operation_id'] = ProfileAttempt::load((int) $operation->id, true)?->facts->token->claimKey;
            }
        }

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
        // Every admission is a command, so it advances the revision even when the state stays held.
        Operations::apply($operation, $event, $prepared, $correctedTransfer ? 'held' : null, revise: true);
        if ($admission === AcquisitionAdmission::CostApproval) {
            $approval = $approve($now);$saved = $operation->fresh();
            if (($approval['approved_cost'] ?? null) !== ($row->policy['complimentary_cost_review']['amount'] ?? null)
                || StaffActions::last($saved) !== $approval || StaffActions::count($saved) !== StaffActions::count($row) + 1) {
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
        OperationWriter::at($now)->recordAcquisitionAdmission($id, $admission, $operation->transition_revision,
            $admission->startsWorker() ? $issued : $expectedAttempt, $proof);
        $balance = $admission === AcquisitionAdmission::Balance
            || ($admission === AcquisitionAdmission::FirstClaim && $oldLane === AcquisitionLane::BalancePurchase);
        // An admitted purchase is due now, so only its lane is saved; a held correction keeps no lane.
        $lane = $operation->state === 'held' ? null : ($balance ? AcquisitionLane::BalancePurchase : AcquisitionLane::Purchase);
        Operations::schedule($operation, ['retry_lane' => $lane?->value, 'due_at' => null]);
        return AcquisitionAdmissionOutcome::Applied;
    }

    /**
     * The window is the latest admission that names an attempt: a first claim, or any admission after one. An
     * admission before any attempt opens no window. Its evidence row holds the origin, the prior reason and the start.
     */
    private static function readWindow(Operation $operation): ?AcquisitionWindow
    {
        // A list read its page's windows with the send history. A locked read has its own row, without that history.
        $ledger = DB::transactionLevel() > 0 ? null : $operation->sendLedger();
        $row = $ledger ? $ledger->window : self::windowRows()->where('operation_id', $operation->id)->orderByDesc('id')->first();
        if ($row === null) { return null; }
        $start = AcquisitionWindow::time($row->recorded_at);
        return new AcquisitionWindow($row->outcome, OperationAttempts::decodeEvidence($row->evidence)['reason'] ?? null, (int) $row->id,
            $start, $start->modify('+'.RunOperation::EXECUTION_SECONDS.' seconds'),
            $operation->action === 'transfer' ? TransferInputs::deadline($operation, $start) : null);
    }

    private static function windowRows(): \Illuminate\Database\Query\Builder
    {
        return DB::table(OperationSchema::EVIDENCE)->where(['kind' => 'admission_window', 'source' => 'local'])->whereNotNull('attempt_id');
    }

    /** Each request's window row, for a list. @param list<int> $operationIds @return array<int,object> by request */
    public static function windows(array $operationIds): array
    {
        $latest = self::windowRows()->whereIn('operation_id', $operationIds)->groupBy('operation_id')->selectRaw('max(id)');
        return DB::table(OperationSchema::EVIDENCE)->whereIn('id', $latest)->get()->keyBy('operation_id')->all();
    }

    private static function row(Operation $operation, bool $lock): Operation
    {
        if (!$lock) { return $operation; }
        if (DB::transactionLevel() === 0) { throw new \LogicException('Acquisition result writes require the operation lock.'); }
        return Operation::whereKey($operation->id)->lockForUpdate()->firstOrFail();
    }
}
