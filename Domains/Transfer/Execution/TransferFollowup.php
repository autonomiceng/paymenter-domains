<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Transfer\Execution;

use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAuthority, OperationEvent};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch;

/** The second week observes only a known pending transfer of the original funded claim. */
final class TransferFollowup
{
    public const DAY = 86400;

    public static function observation(Operation $op): ?array
    {
        $read = $op->policy['reconciliation']['last_transfer_read'] ?? null;
        return ($read['identity'] ?? null) === RegistrarAnswers::identity($op) ? $read : null;
    }

    public static function record(Operation $op, array $policy, int $at, string $result, bool $conflict = false): array
    {
        $policy['reconciliation']['last_transfer_read'] = ['at' => $at, 'result' => $result,
            'identity' => RegistrarAnswers::identity($op), 'conflict' => $conflict];
        return $policy;
    }

    public static function stopReason(Operation $op, ?array $read): ?string
    {
        $r = $op->policy['reconciliation'];
        $reason = $r['reason'] ?? null;
        if ($reason !== 'transfer_deadline_passed') {
            return $reason ?? 'transfer_followup_unproven';
        }
        if (($r['read_failed'] ?? false) || in_array($read['result'] ?? null, ['unavailable','unknown'], true)) {
            return 'transfer_status_unavailable';
        }
        if (($r['transfer_status'] ?? null) === 'needs_action') {
            return 'transfer_needs_action';
        }
        // A partial status/history pass had a wire but no usable new conclusion. Its reservation still paces the retry.
        $partial = ($read['result'] ?? null) === 'incomplete' && isset($r['capacity_wait_since']);
        if ((!$partial && ($read['result'] ?? null) !== 'pending') || ($read['conflict'] ?? false)
            || ($r['transfer_status'] ?? null) !== 'pending' || !self::pendingClaim($op)) {
            return 'transfer_followup_unproven';
        }
        if (!RuntimeDispatch::matchesHolding($op, $op->domain, Account::where('server_id', $op->server_id)->first())) {
            return 'transfer_authority_changed';
        }
        return null;
    }

    private static function pendingClaim(Operation $op): bool
    {
        $attempt = $op->acquisitionAttempt();
        if (!$attempt?->sealed()) { return false; }
        $reply = $attempt->reply()['evidence'] ?? [];
        $reference = $reply['evidence']['transferReference'] ?? null;
        return Accounts::transferStatusAddressable($op->registrar_key, $reference) && in_array($op->state, OperationEvent::UNCONFIRMED, true)
            && preg_match('/^[0-9a-f]{32}$/D', $attempt->claimKey() ?? '') && in_array($attempt->facts->sendState, [SendState::PossiblySent, SendState::Sent], true)
            && ($reply['execution']['send_state'] ?? null) === 'sent' && ($reply['execution']['disposition'] ?? null) === 'pending'
            && ($reply['evidence']['transfer'] ?? null) === 'pending'
            && $op->completed_at === null && $op->confirmed_expires_at === null && $op->provider_order_id === null
            && $attempt->reconciliation() === null && $attempt->answer() === null
            && ($reply['charge'] ?? null) === null && ($reply['order_candidates'] ?? []) === [] && !array_key_exists('actual', $op->cost ?? [])
            && $attempt->claimFunding() !== null && $attempt->claimFunding() === $attempt->sealFunding()
            && !$op->moneyRecorded();
    }

    /** Called under the authority and funding locks on both sides of the provider read. */
    public static function requireClaim(Operation $op, Domain $domain, array $funding): void
    {
        $attempt = $op->acquisitionAttempt();
        $admission = $attempt?->transferAdmission() ?? [];
        if ($domain->adoptionPending() || !isset($admission['cost'])
            || ($admission['name'] ?? null) !== $domain->domain || ($admission['years'] ?? null) !== $op->term
            || ($admission['cost'] ?? null) !== $attempt->authorizedCost()
            || $attempt->digest() !== AcquisitionAuthority::digest($op, $domain)
            || $attempt->sealFunding() !== $funding) {
            throw new \DomainException('Original transfer claim changed.');
        }
    }
}
