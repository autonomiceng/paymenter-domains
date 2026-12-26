<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Reconciliation;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
/** What a request's checks with the registrar saved, the policy's reconciliation, read by name. Read only:
 * OperationReconciliation, AcquisitionSettlement and RegistrarAnswers save the count, reason, alert and corrections;
 * Transfer/Execution saves the transfer's own status, read time and final check. */
final class SavedReconciliation
{
    /** Checks counted toward the read limit, or null before the first. */
    public static function polls(Operation $op): ?int { return self::saved($op)['polls'] ?? null; }

    /** The read limit was reached. */
    public static function readsExhausted(Operation $op): bool { return (self::saved($op)['polls'] ?? 0) >= OperationReconciliation::POLL_LIMIT; }

    /** The saved reason code, such as poll_limit_reached or transfer_deadline_passed. */
    public static function reason(Operation $op): ?string { return self::saved($op)['reason'] ?? null; }

    /** The saved result needs a person. */
    public static function alertsStaff(Operation $op): bool { return (bool) (self::saved($op)['staff_alert'] ?? false); }

    /** A check saved that no person is needed: not the same as no alert saved yet. */
    public static function alertCleared(Operation $op): bool { return (self::saved($op)['staff_alert'] ?? null) === false; }

    /** Sections the registrar did not take as ordered, as a list or keyed by section (RegistrationDns::corrections). */
    public static function observedCorrections(Operation $op): array { return self::saved($op)['observed_corrections'] ?? []; }

    /** The transfer status the latest read saw: a TransferStatus value. */
    public static function transferStatus(Operation $op): ?string { return self::saved($op)['transfer_status'] ?? null; }

    /** When a read last saw the transfer. */
    public static function readAt(Operation $op): ?int { return self::saved($op)['read_at'] ?? null; }

    /** The latest transfer read failed and no read has seen it since. */
    public static function readFailed(Operation $op): bool { return !empty(self::saved($op)['read_failed']); }

    /** Staff asked for one check of a watched transfer that has not run yet. */
    public static function manualCheck(Operation $op): bool { return (bool) (self::saved($op)['manual_check'] ?? false); }

    /** The transfer's final check after its deadline has run. */
    public static function finalCheckDone(Operation $op): bool { return (self::saved($op)['final_check'] ?? null) === 'done'; }

    /** The old registrar holds the transfer for its WHOIS privacy. */
    public static function privacyBlocked(Operation $op): bool { return (self::saved($op)['transfer_privacy_blocked'] ?? false) === true; }

    private static function saved(Operation $op): array { return $op->policy['reconciliation'] ?? []; }
}
