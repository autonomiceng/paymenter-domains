<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
/** A sent transfer as staff follow it: its registrar checks on schedule, the automatic wait before the old registrar
 * answers, and a wait that has run too long. */
final class TransferChecks
{
    /** What staff ask of the customer when the old registrar has not approved a sent transfer. */
    public const OLD_REGISTRAR_FIX='Ask the customer to check approval, the domain lock and the auth code with their old registrar.';
    public const AUTO_TRANSFER='Transfer pending.';
    /** An overdue registrar wait, including a check still running when further reads are no longer scheduled. */
    public static function delayedTransfer(Operation $op): bool
    {
        if ($op->action !== 'transfer') { return false; }
        try {
            $now = app(Clock::class)->now()->getTimestamp();
            if (!TransferPolling::expired($op, $now)) { return false; }
            $r = $op->policy['reconciliation'] ?? [];
            if (TransferPolling::reading($op, $now) || TransferPolling::retryingFailedRead($op, $now)) { return true; }
            return in_array($r['transfer_status'] ?? null, [null, 'pending', 'needs_action'], true)
                && in_array($r['reason'] ?? null, [null, 'transfer_deadline_passed', 'transfer_pending', 'transfer_read_deferred', 'original_attempt_unresolved', 'poll_limit_reached', 'resumed'], true);
        } catch (\Exception) { return false; }
    }
    public static function automaticTransfer(Operation $op): bool
    {
        $now=app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimestamp();
        // The sweep's first-poll wait (ObligationAlerts::review) is the same automatic wait, so staff have no task before the first read.
        try{return (\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::expected($op)
            &&($op->policy['reconciliation']['transfer_status']??null)==='pending'
            &&($op->policy['reconciliation']['staff_alert']??true)===false||\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::firstPoll($op))
            &&!\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::expired($op,$now)
            &&($op->policy['reconciliation']['read_at']??\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::start($op))>$now-86400;
        }catch(\Exception){return false;}
    }
    /** Every active transfer shows the dispatcher's schedule, independently of any staff action. */
    public static function transferChecks(Operation $op): ?array
    {
        if (!TransferPolling::applies($op)) { return null; }
        $r = $op->policy['reconciliation'] ?? [];
        $now = app(Clock::class)->now()->getTimestamp();
        $schedule = TransferPolling::schedule($op, $now);
        $last=$schedule['last_read_at'];
        $result = match ($schedule['last_result']) {
            'pending' => self::AUTO_TRANSFER,
            'needs_action' => null,
            'completed' => 'Transfer reported complete.',
            'rejected' => 'Transfer reported rejected.',
            'unknown', 'unavailable', 'incomplete' => $last!==null&&$schedule['stop_reason']==='transfer_status_unavailable'
                ? null : 'Transfer status could not be confirmed.',
            default => null,
        };
        $reason = match ($schedule['stop_reason']) {
            null => null,
            'transfer_followup_expired', 'transfer_followup_window_complete', 'transfer_followup_unproven' => Labels::reason($schedule['stop_reason']).'.',
            'transfer_status_unavailable' => 'Transfer status unconfirmed.',
            'transfer_needs_action' => 'The old registrar needs an update.',
            'transfer_authority_changed' => 'The saved transfer details changed.',
            default => 'Registrar didn’t confirm further checks.',
        };
        return ['last_at'=>is_int($last)?$last:null, 'last_result'=>$result, 'next_at'=>$schedule['next_read_at'],
            'next_reason'=>$reason, 'due'=>$schedule['next_read_at'] !== null && $schedule['next_read_at'] <= $now,
            'manual_queued'=>($r['manual_check'] ?? false) === true,
            'checking'=>TransferPolling::reading($op, $now), 'customer_action'=>$schedule['last_result']==='needs_action'?self::transferFix($r):null];
    }
    private static function transferFix(array $read): string
    { return ($read['transfer_privacy_blocked']??false)===true ? rtrim(self::OLD_REGISTRAR_FIX,'.').' and turn off WHOIS privacy there.' : self::OLD_REGISTRAR_FIX; }
}
