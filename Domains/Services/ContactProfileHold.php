<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, AcquisitionAuthority, AcquisitionDispatch, AcquisitionRetryProof, OperationAttempts, Operations};
/** A paid NameSilo order held at its contact step with nothing sent: the purchase was never sealed and the order's own
 * contact creation is still waiting or proved unsent. Callers hold the operation locks; the contact step is read under them. */
final class ContactProfileHold
{
    public const CODE='contact_profile_proof_required';
    /** Holds an order can reach at its contact step with nothing sent: the contact hold, or the real local cause. */
    public const HOLDS=[self::CODE,'processing','write_rate_limited'];
    public const RECOVERY_HOLDS = [
        self::CODE, 'write_rate_limited', 'processing', 'namesilo_account_guard', 'write_acceptance_required',
        'pre_send_interrupted', 'registrar_read_failed', 'registrar_price_missing','invoice_unpaid',
    ];
    public const RETRY_BLOCKED='The contact step cannot be retried with these order details. Cancel and refund this order.';
    public const RETRY_ENDED='This contact step has ended and cannot be retried. Cancel and refund this order.';
    /** A saved step cannot be reopened or send different details. The offer and writer give the same cause. */
    public static function releaseBlocked(Operation $op): ?string
    {
        $retry = self::unsent($op, retry: true);
        if ($retry) {
            $environment=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->value('environment');
            $test=$environment==='test';
            if(config('domains.namesilo_'.($test?'test':'live').'.management',$test)!==true){
                return 'Contact creation is off on this site; the site administrator must enable NameSilo contact creation before this order can retry.';
            }
        }
        if ($retry || !self::unsent($op)) { return null; }
        $matches=($op->contact_step['payload_digest']??null)===OperationClaims::payloadDigest($op);
        return $matches?self::RETRY_ENDED:self::RETRY_BLOCKED;
    }
    public static function forReadmission(Operation $op, \DateTimeImmutable $now, bool $lock = false): ?array
    {
        if (!Operations::replaceable(OperationAttempts::purchaseSend($op), $now)) { return null; }
        if ($op->state === 'held' && (!in_array($op->safe_code, self::RECOVERY_HOLDS, true)
            || AcquisitionRetryProof::moneyRelease($op,$now))) { return null; }
        if ($op->state === 'held' && $op->safe_code === 'registrar_read_failed'
            && ($op->policy['read_retries'] ?? 0) >= BalanceRetries::READ_LIMIT) { return null; }
        return self::savedForRecovery($op, $lock);
    }

    /** A replacement may read the saved ID through the existing contact sender. */
    public static function savedForRecovery(Operation $op, bool $lock = false): ?array
    {
        if ($op->registrar_key !== 'namesilo' || AcquisitionAttempt::key($op->action) === null || $op->completed_at !== null) { return null; }
        try {
            $attempt = $op->acquisitionAttempt();
            if (!AcquisitionRetryProof::unsealed($op) || $attempt?->facts->sendState !== SendState::DefinitelyUnsent
                || $attempt->claimFunding() === null || !FinancialAdjustments::registrarUnattemptedFunding($op, allowClaim: true)) { return null; }
            AcquisitionDispatch::requireNoSendEvidence($op);
            $row = self::row($op, $lock);
            return $row && self::bound($row, $op) && self::saved($row) ? $row : null;
        } catch (\Illuminate\Database\QueryException|\Illuminate\Contracts\Encryption\DecryptException|\JsonException|\DomainException) { return null; }
    }

    /** A purchase disposition must account for the order's contact evidence when a row exists. */
    public static function allowsPurchaseDisposition(Operation $op, bool $lock = false, bool $forReturn = false): bool
    {
        if ($op->registrar_key !== 'namesilo') { return true; }
        try {
            $row = self::row($op, $lock);
            if ($row === null) { return $op->safe_code !== self::CODE; }
            $saved = self::saved($row);
            // A closed transfer's original claim still binds the retained contact digest after the code is cleared.
            $cleared = $forReturn && $op->action === 'transfer' && $op->state === 'rejected'
                && ($op->policy['code_cleared'] ?? null) === true;
            if (!self::bound($row, $op, checkPayload: !$forReturn || $saved, cleared: $cleared)) { return false; }
            return ($saved && $op->safe_code !== self::CODE)
                || (self::unsentContact($row) && ($forReturn || !isset($row['dispatch_at'])));
        } catch (\Illuminate\Database\QueryException|\Illuminate\Contracts\Encryption\DecryptException|\JsonException|\DomainException) { return false; }
    }

    private static function row(Operation $op, bool $lock): ?array
    {
        $r = $lock ? Operation::whereKey($op->id)->lockForUpdate()->firstOrFail() : $op;
        $step = $r->contact_step;
        if ($r->getRawOriginal('contact_step') !== null && !$step) { throw new \DomainException('Profile step unavailable.'); }
        return $step;
    }

    private static function bound(array $row, Operation $op, bool $checkPayload = true, bool $cleared = false): bool
    {
        $domain = $op->domain;
        $parent = $row['parent_claim'] ?? null;
        return is_string($parent) && preg_match('/^[a-f0-9]{32}$/D', $parent) && $domain && $domain->server_id === $op->server_id
            && $domain->account_fingerprint === $op->account_fingerprint
            && $domain->authority_generation === $op->authority_generation && $parent === $op->acquisitionAttempt()?->claimKey()
            && (!$checkPayload || ($cleared
                ? AcquisitionAuthority::bindPayloadDigest($op, $domain, $row['payload_digest']) === $op->request_fingerprint
                : $row['payload_digest'] === OperationClaims::payloadDigest($op)));
    }

    private static function saved(array $row): bool
    {
        return in_array($row['state'] ?? null, ['created', 'verified'], true) && ($row['seal'] ?? null) === 'sealed'
            && ($row['send_state'] ?? null) === 'possibly_sent' && isset($row['worker_key'], $row['dispatch_at'], $row['received_at'])
            && is_string($row['provider_id'] ?? null) && preg_match('/^[1-9][0-9]{0,19}$/D', $row['provider_id']);
    }

    /** Nothing reached NameSilo for this order. $retry also requires the contact step to be able to run again, which
     * only a waiting contact row can: a proved-unsent row stays unsent, so a release would only hold again. */
    public static function unsent(Operation $op,bool $retry=false): bool
    {
        $attempt = $op->acquisitionAttempt();
        if($op->registrar_key!=='namesilo'||!in_array($op->action,['register','transfer'],true)||$op->funding_basis!=='paid_invoice'
            ||$op->lease_expires_at!==null||$op->completed_at!==null||$op->provider_order_id!==null
            ||$op->hasInlineAttempt()||!$attempt||$attempt->sealed()||$attempt->facts->sendState!==SendState::DefinitelyUnsent
            ||!preg_match('/^[a-f0-9]{32}$/D',$attempt->claimKey()??'')||$attempt->claimFunding()===null
            ||array_diff(array_keys($attempt->history()),['capacity_deferrals'])||!AcquisitionRetryProof::localDeferrals($attempt->history())
            ||array_intersect_key($op->receiptFunding(),['claim'=>true,'seal'=>true])
            ||array_key_exists('dispatch_attempted_at',$op->operationPolicy())){return false;}
        // A missing step is not proof that the older direct sender sent nothing.
        try{$row=self::row($op,DB::transactionLevel()>0);}
        catch(\Illuminate\Database\QueryException|\Illuminate\Contracts\Encryption\DecryptException|\DomainException){return false;}
        if(!$row||!self::bound($row,$op,checkPayload:$retry)){return false;}
        return self::unsentContact($row, $retry);
    }

    private static function unsentContact(array $row, bool $retry = false): bool
    {
        if (array_intersect_key($row, array_fill_keys(['provider_id', 'received_at', 'observed_at'], true))) {
            return false;
        }
        return match ($row['state'] ?? null) {
            'ready' => ($row['seal'] ?? null) === 'absent' && ($row['send_state'] ?? null) === 'definitely_unsent'
                && !isset($row['worker_key']) && !isset($row['dispatch_at']),
            // The dispatch timestamp precedes consumption. Only the worker's terminal proof can settle it as unsent.
            'unsent' => !$retry && ($row['execution'] ?? null) === 'definitely_unsent',
            default => false,
        };
    }
}
