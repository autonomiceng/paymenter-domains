<?php
// Enom 444f31c reconciliation-registration/provider-disposition; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Transfer\Execution;

use Paymenter\Extensions\Servers\Domains\Data\TransferStatus;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\AcquisitionObservation;
use Paymenter\Extensions\Servers\Domains\Services\{TransferFollowup, TransferPolling};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;

final class TransferObservation
{
    /** Applies transfer-specific status without inferring finality or a settled failed fee. */
    public static function apply(Operation $op, AcquisitionObservation $observation, array &$policy, bool $readStarted, int $now): bool
    {
        $transfer = $observation->transfer();
        if ($readStarted) {
            $policy = TransferFollowup::record($op, $policy, $now, $transfer->value,
                $observation->facts->domain?->owned === true || $observation->facts->candidates !== []);
        }
        $policy['reconciliation']['transfer_privacy_blocked'] = $transfer === TransferStatus::NeedsAction && $observation->facts->transferPrivacyBlocked;
        $policy['reconciliation']['transfer_status'] = $transfer->value; $policy['reconciliation']['read_at'] = $now; unset($policy['reconciliation']['read_failed']);
        // The old registrar's approval was outstanding. This read decides again, so clear that code and keep the transfer pending;
        // a conflict, a rejection or a read without proof still goes to staff below and in the caller.
        if ($op->safe_code === 'transfer_needs_action') { Operations::apply($op, OperationEvent::Note, ['safe_code' => 'reconciliation_required']); }
        if ($observation->transferConflict) {
            $policy['reconciliation']['reason'] = $transfer === TransferStatus::Rejected ? 'transfer_rejection_contradiction' : 'transfer_status_contradiction';
            Operations::apply($op, OperationEvent::Review, ['policy' => $policy]); return true;
        }
        if ($transfer === TransferStatus::NeedsAction) {
            $policy['reconciliation']['reason'] = TransferPolling::expired($op,$now) ? 'transfer_deadline_passed' : 'transfer_needs_action';
            // The transfer was sent and keeps its reads while the old registrar's approval is outstanding.
            Operations::apply($op, OperationEvent::Check, ['safe_code' => 'transfer_needs_action', 'policy' => $policy], 'pending'); return true;
        }
        if ($transfer === TransferStatus::Rejected) {
            // Status and empty history do not establish irrevocable finality or a settled failed fee.
            $policy['reconciliation']['reason'] = 'transfer_rejection_unreconciled';
            Operations::apply($op, OperationEvent::Review, ['policy' => $policy]); return true;
        }
        return false;
    }
}
