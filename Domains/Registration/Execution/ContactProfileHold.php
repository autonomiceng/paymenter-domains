<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionAttempt, AcquisitionAuthority, AcquisitionDispatch, AcquisitionLane, AcquisitionResult,
    AcquisitionRetryProof, OperationAttempts, OperationClaims, Operations, ProfileAttempt,
};
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
/** Contact creation and purchase have separate grants. A saved contact can be read again, never recreated. */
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
    // Staff words for an unanswered contact step. The request page and the Release refusal say the cause; the Cancel and
    // refund confirm adds only UNANSWERED_REFUND to its amount, since the page already gives the cause.
    public const RETRY_UNANSWERED='NameSilo did not confirm the contact step, so the system retries it once.';
    public const RETRY_WAITS_FOR_ORDERS='NameSilo did not confirm the contact step, so the system retries it after Orders are back on.';
    public const RETRIED_UNANSWERED='NameSilo did not confirm the contact step after one automatic retry, and nothing was bought.';
    public const UNANSWERED_REFUND='Nothing was bought.';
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
        if (!$retry && self::unanswered($op)) { return self::unansweredCause($op); }
        if ($retry || !self::unsent($op)) { return null; }
        try{$matches=self::row($op,false)?->payloadDigest===OperationClaims::payloadDigest($op);}catch(\DomainException){$matches=false;}
        return $matches?self::RETRY_ENDED:self::RETRY_BLOCKED;
    }
    /** Why an unanswered contact step holds the order, and whether its one automatic retry already ran. */
    public static function unansweredCause(Operation $op): string
    { return ProfileAttempt::retried((int) $op->id) ? self::RETRIED_UNANSWERED : self::RETRY_UNANSWERED; }
    private static function registrationHold(Operation $op): bool
    {
        return $op->state === 'held' && $op->safe_code === self::CODE && $op->action === 'register' && $op->funding_basis === 'paid_invoice';
    }
    public static function awaitingReadback(Operation $op): bool
    { return self::registrationHold($op) && self::savedForRecovery($op, DB::transactionLevel() > 0) !== null; }
    public static function forReadmission(Operation $op, \DateTimeImmutable $now, bool $lock = false): ?ProfileAttempt
    {
        if (!Operations::replaceable(OperationAttempts::purchaseSend($op), $now)) { return null; }
        if ($op->state === 'held' && (!in_array($op->safe_code, self::RECOVERY_HOLDS, true)
            || AcquisitionRetryProof::moneyRelease($op,$now))) { return null; }
        if ($op->state === 'held' && $op->safe_code === 'registrar_read_failed'
            && ($op->policy['read_retries'] ?? 0) >= BalanceRetries::READ_LIMIT) { return null; }
        // Older holds have no schedule. Once a check is scheduled, only its admission or staff may restart it.
        if (self::registrationHold($op) && (AcquisitionResult::continuation($op, $lock)?->lane === AcquisitionLane::ContactWait
                || ContactStepRetries::exhausted($op))) { return null; }
        return self::savedForRecovery($op, $lock);
    }

    /** A replacement may read the saved ID through the existing contact sender. */
    public static function savedForRecovery(Operation $op, bool $lock = false): ?ProfileAttempt
    {
        if ($op->registrar_key !== 'namesilo' || AcquisitionAttempt::key($op->action) === null || $op->completed_at !== null) { return null; }
        try {
            $attempt = $op->acquisitionAttempt();
            if (!AcquisitionRetryProof::unsealed($op) || $attempt?->facts->sendState !== SendState::DefinitelyUnsent
                || $attempt->claimFunding() === null || !RefundProof::registrarUnattempted($op, allowClaim: true)) { return null; }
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
            return ($saved && ($op->safe_code !== self::CODE || self::awaitingReadback($op)))
                || (self::unsentContact($row) && ($forReturn || !$row->dispatched()))
                || ($row->state() === 'uncertain' && self::purchaseUnsent($op) && ($forReturn || !ProfileAttempt::retried((int) $op->id, $lock)));
        } catch (\Illuminate\Database\QueryException|\Illuminate\Contracts\Encryption\DecryptException|\JsonException|\DomainException) { return false; }
    }

    /** An unlocked read uses the contact step a list read for its page (SendLedger). */
    private static function row(Operation $op, bool $lock): ?ProfileAttempt
    {
        if ($lock) { Operation::whereKey($op->id)->lockForUpdate()->firstOrFail(['id']); }
        elseif (($ledger = $op->sendLedger()) !== null) { return $ledger->profile(); }
        return ProfileAttempt::load((int) $op->id, $lock);
    }

    private static function bound(ProfileAttempt $row, Operation $op, bool $checkPayload = true, bool $cleared = false): bool
    {
        $domain = $op->domain;
        $parent = $row->parentClaim;
        return preg_match('/^[a-f0-9]{32}$/D', $parent) && $domain && $domain->server_id === $op->server_id
            && $domain->account_fingerprint === $op->account_fingerprint
            && $domain->authority_generation === $op->authority_generation && $parent === $op->acquisitionAttempt()?->claimKey()
            && (!$checkPayload || ($cleared
                ? AcquisitionAuthority::bindPayloadDigest($op, $domain, $row->payloadDigest) === $op->acquisitionAttempt()?->digest()
                : $row->payloadDigest === OperationClaims::payloadDigest($op)));
    }

    private static function saved(ProfileAttempt $row): bool
    {
        return in_array($row->state(), ['created', 'verified'], true) && $row->dispatched();
    }

    /** Nothing reached NameSilo for this order. $retry also requires the contact step to be able to run again, which
     * only a waiting contact row can: a proved-unsent row stays unsent, so a release would only hold again. */
    public static function unsent(Operation $op,bool $retry=false): bool
    {
        $row=self::purchaseUnsent($op)?self::boundRow($op,$retry):null;
        return $row!==null&&self::unsentContact($row, $retry);
    }

    /** NameSilo never replied to the contact step and the purchase was never sent: nothing was bought. A reply may have
     * created a contact, so the one retry first adopts a matching one; staff can still return the payment. */
    public static function unanswered(Operation $op): bool
    {
        return self::purchaseUnsent($op)&&self::boundRow($op,false)?->state()==='uncertain';
    }

    /** NameSilo did not confirm the order's latest contact step, whatever happened to the order after. */
    public static function unconfirmed(Operation $op): bool
    {
        try { return ProfileAttempt::applies($op) && ProfileAttempt::load((int) $op->id, DB::transactionLevel() > 0)?->state() === 'uncertain'; }
        catch (\Illuminate\Database\QueryException|\DomainException) { return false; }
    }
    /** A contact hold's own evidence, so History never words it from the step's later state (holdWords). */
    public static function holdEvidence(Operation $op): array
    {
        if ($op->safe_code !== self::CODE || !self::unconfirmed($op)) { return []; }
        return ['contact' => ProfileAttempt::retried((int) $op->id, DB::transactionLevel() > 0) ? 'retried' : 'unconfirmed'];
    }
    public static function holdWords(array $hold): ?string
    { return ['retried' => self::RETRIED_UNANSWERED, 'unconfirmed' => self::RETRY_UNANSWERED][$hold['contact'] ?? ''] ?? null; }

    /** The held order's unanswered step still has its one automatic retry (ContactStepRetries). Staff Release stays refused. */
    public static function unansweredRetry(Operation $op): bool
    {
        return $op->state === 'held' && self::unanswered($op) && !ProfileAttempt::retried((int) $op->id, DB::transactionLevel() > 0);
    }

    /** A paid order whose purchase step never left: unsealed, definitely unsent, with no worker and no registrar order. */
    private static function purchaseUnsent(Operation $op): bool
    {
        $attempt = $op->acquisitionAttempt();
        return !($op->registrar_key!=='namesilo'||!in_array($op->action,['register','transfer'],true)||$op->funding_basis!=='paid_invoice'
            ||Operations::worker($op)!==null||$op->completed_at!==null||$op->provider_order_id!==null
            ||!$attempt||$attempt->sealed()||$attempt->facts->sendState!==SendState::DefinitelyUnsent
            ||!preg_match('/^[a-f0-9]{32}$/D',$attempt->claimKey()??'')||$attempt->claimFunding()===null
            ||array_diff(array_keys($attempt->history()),['capacity_deferrals'])||!AcquisitionRetryProof::localDeferrals($attempt->history())
            ||array_key_exists('dispatch_attempted_at',$op->operationPolicy()));
    }

    /** The order's contact step, when it belongs to this order. A missing step is not proof that the older direct sender sent nothing. */
    private static function boundRow(Operation $op,bool $checkPayload): ?ProfileAttempt
    {
        try{$row=self::row($op,DB::transactionLevel()>0);}
        catch(\Illuminate\Database\QueryException|\Illuminate\Contracts\Encryption\DecryptException|\DomainException){return null;}
        return $row&&self::bound($row,$op,checkPayload:$checkPayload)?$row:null;
    }

    private static function unsentContact(ProfileAttempt $row, bool $retry = false): bool
    {
        return match ($row->state()) {
            'ready' => OperationAttempts::definitelyUnsent($row->facts),
            // The grant is spent before the exchange. Only the worker's local refusal can settle it as unsent.
            'unsent' => !$retry,
            default => false,
        };
    }
}
