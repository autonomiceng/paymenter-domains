<?php
// Claim and seal semantics adapted from Enom 444f31c Services/DomainOperations.php.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{BalanceRetries, BalanceRetry};
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactProfileHold;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\ExecutionWindow;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding;

/** Evidence needed for local readmission or return, without any authority to spend. */
final class AcquisitionRetryProof
{
    public const INTERRUPTED_HOLDS = ['processing', 'write_disabled', 'namesilo_account_guard', 'write_acceptance_required','invoice_unpaid'];

    /** These feature and account holds can be checked again after the worker was fenced. */
    public static function interruptedHold(Operation $op, ?\DateTimeImmutable $now=null): bool
    {
        return $op->state === 'held' && in_array($op->safe_code, self::INTERRUPTED_HOLDS, true)
            && $op->completed_at === null
            && ($send = OperationAttempts::purchaseSend($op))->state === PurchaseSendState::Released && !$send->latest->sealed()
            && !self::moneyRelease($op,$now??app(Clock::class)->now());
    }

    public static function localRecovery(Operation $op, \DateTimeImmutable $now): bool
    {
        return Operations::expiredClaim($op, $now) || self::interruptedHold($op,$now);
    }

    /** Staff can open a new window only for a retained refusal outside existing automatic authority. */
    public static function moneyRelease(Operation $op, \DateTimeImmutable $now): bool
    {
        if ($op->safe_code!=='invoice_unpaid'||$op->state!=='held'||$op->completed_at!==null||BalanceRetries::owns($op)) { return false; }
        $lock=DB::transactionLevel()>0;
        $send=OperationAttempts::purchaseSend($op,$lock);$prior=$send->latest;
        if (!$prior||!in_array($send->state,[PurchaseSendState::Released,PurchaseSendState::SealedRefusal],true)) { return false; }
        if ($send->state===PurchaseSendState::SealedRefusal) { return true; }
        $window=AcquisitionResult::window($op,$lock);
        if (!$window||$window->fits($now)||!AcquisitionResult::ownsAttempt($op,$window,$prior,$lock)) { return false; }
        if ($prior->sealed()) { return true; }
        return !AcquisitionResult::workerRecoveryWindow($op,$window,ContactProfileHold::savedForRecovery($op,$lock)!==null);
    }

    public static function releasedForReadmission(Operation $op, ?AttemptFacts $prior = null, ?bool $lock = null): bool
    {
        $send = OperationAttempts::purchaseSend($op, $lock);
        return $send->releasedOrUnclaimed() && ($prior === null || $send->latest?->token == $prior->token);
    }

    /** Orders paused before a first claim or suspended a continuing purchase admission. */
    public static function ordersOffHold(Operation $op,?\DateTimeImmutable $now=null): bool
    {
        if ($op->state !== 'held' || !in_array($op->safe_code,['processing','invoice_unpaid'],true) || AcquisitionAttempt::key($op->action) === null
            || ($op->action === 'transfer' && !TransferInputs::validCode($op->payload['epp'] ?? null))) { return false; }
        $lock = DB::transactionLevel() > 0;
        $continuation = AcquisitionResult::continuation($op, $lock);
        if ($continuation?->lane !== null
            && !in_array($continuation->lane, [AcquisitionLane::Purchase, AcquisitionLane::BalancePurchase], true)) { return false; }
        if (self::virgin($op)) { return true; }
        $prior = $op->acquisitionAttemptFacts();
        if ($op->safe_code==='invoice_unpaid' && (!$prior?->sealed() || !$continuation?->window?->fits($now??app(Clock::class)->now()))) { return false; }
        return $prior !== null && $continuation?->window !== null
            && AcquisitionResult::continues($op, $continuation->window, $prior, $lock);
    }
    /** Will the tick take this back? The writer passes its locked read, a page reads without locks; the check is the same. */
    public static function ordersOffReturns(Operation $op,?\Closure $facts=null): bool
    {
        if(!self::ordersOffHold($op)){return false;}
        try{InvoiceFunding::requireInitialFacts($op,$facts?$facts():HoldingLocks::take($op->domain,advisory:true,completeInvoices:true),spending:true);}catch(\Exception){return false;}
        return true;
    }
    /** Bounded local timestamps. They prove nothing was sent and nothing about the registrar. */
    public static function localDeferrals(array $attempt): bool
    {
        if (!array_key_exists('capacity_deferrals', $attempt)) { return true; }
        $dates = $attempt['capacity_deferrals'];
        return is_array($dates) && array_is_list($dates) && count($dates) <= 6
            && !array_filter($dates, static fn ($at) => !is_string($at)
                || !($date = \DateTimeImmutable::createFromFormat(DATE_ATOM, $at)) || $date->format(DATE_ATOM) !== $at);
    }

    public static function settledRefusalHistory(array $attempt): bool
    {
        return self::localDeferrals($attempt) && (!array_key_exists('test_call_refusals', $attempt)
            || self::testCallHistory($attempt['test_call_refusals']));
    }

    public static function deferred(AttemptFacts $attempt, bool $lock = false): bool
    {
        $token = $attempt->token;
        $event = OperationAttempts::evidence($token->operationId, $token->attemptId, 'capacity', $lock);
        return !$attempt->sealed() && ($event['source'] ?? null) === 'local' && ($event['outcome'] ?? null) === 'deferred';
    }

    public static function capacityRetry(Operation $op): bool
    {
        $prior = $op->acquisitionAttemptFacts();
        return $prior !== null && self::releasedForReadmission($op, $prior) && self::deferred($prior);
    }

    /** A paid preflight shortfall retains negative proof through validated staff or system readmission. */
    public static function balanceRefusalRetryable(Operation $op): bool
    {
        if (!in_array($op->action,['register','transfer'],true) || !in_array($op->state,['held','queued'],true)
            || $op->completed_at!==null || !self::releasedForReadmission($op)) { return false; }
        try {
            $attempt = $op->acquisitionAttempt();
            if (!RefundProof::registrarUnattempted($op, allowClaim: true)
                || ($attempt?->claimKey() !== null && $attempt->claimFunding() === null)) { return false; }
            $window = AcquisitionResult::window($op);
            $retry = BalanceRetry::from($op);
            // The old admission is negative-send proof for staff even after automatic ownership ends.
            $released = BalanceRetries::owns($op) || $window?->origin === AcquisitionAdmission::Balance->value
                || ($retry !== null && $window?->origin === AcquisitionAdmission::StaffRelease->value && $window->reason === $op->safe_code);
            if ($attempt?->claimKey() === null && (!self::virgin($op)
                || !in_array($op->safe_code, ['usd_balance_required', 'enom_test_transfer_usd_balance_required'], true) && $retry === null)) {
                return false;
            }
        } catch (\PDOException $error) { throw $error; } catch (\Exception) { return false; }
        $rateHold = $op->safe_code === 'write_rate_limited' && ($released || ($window !== null
            && !in_array($window->origin, [AcquisitionAdmission::TestCapacity->value, AcquisitionAdmission::StaffRelease->value], true)
            && self::capacityRetry($op))) && $retry !== null;
        $review = in_array($op->safe_code, BalanceRetries::REVIEW_CODES, true) && $retry !== null;
        $held = $op->state === 'held' && in_array($op->safe_code, ExecutionWindow::BALANCE_HOLDS, true)
            && (in_array($op->safe_code, BalanceRetries::INITIAL_CODES, true) || $released || $rateHold || $review || BalanceRetries::acceptanceHold($op));
        $queued = $op->state === 'queued' && in_array($op->safe_code, [null, 'write_rate_limited'], true) && $released;
        if (!$held && !$queued) { return false; }
        try {
            RefundProof::requireUnsent($op, $op->domain);
            return ContactProfileHold::allowsPurchaseDisposition($op, DB::transactionLevel() > 0);
        } catch (\PDOException $error) { throw $error; } catch (\Exception) { return false; }
    }
    /** A held NameSilo purchase can open a new window once its old worker is fenced. */
    public static function catalogueRetry(Operation $op): bool
    {
        if (!Profiles::of($op->registrar_key)?->reservesSends || $op->state !== 'held' || $op->safe_code !== 'write_acceptance_required'
            || $op->completed_at !== null) { return false; }
        $prior = $op->acquisitionAttemptFacts();
        return $prior !== null && $prior->grantConsumedAt === null && self::releasedForReadmission($op) && self::unsealed($op);
    }

    public static function accountGuardRetryable(Operation $op): bool
    {
        if ($op->state !== 'held' || $op->safe_code !== 'namesilo_account_guard'
            || AcquisitionAttempt::key($op->action) === null || $op->completed_at !== null) {
            return false;
        }
        if (self::capacityRetry($op)) { return true; }
        // A worker can exhaust the account guard's Release window before it reaches purchase.
        $lock = DB::transactionLevel() > 0;
        $prior = $op->acquisitionAttemptFacts();
        return $prior !== null && !$prior->sealed() && self::releasedForReadmission($op, $prior, $lock)
            && AcquisitionResult::window($op, $lock)?->reason === $op->safe_code;
    }
    public static function virgin(Operation $op): bool
    {
        return OperationAttempts::purchaseSend($op)->state === PurchaseSendState::NeverClaimed
            && !$op->returnDecided();
    }
    public static function testCallHistory(mixed $history): bool
    {
        if(!is_array($history)||!array_is_list($history)||count($history)>100) { return false; }
        foreach($history as $event) {
            if(!is_array($event)||array_keys($event)!==['phase','refused_at','dispatch_attempted_at','authorized_cost']
                ||!in_array($event['phase']??null,['preflight','purchase'],true)||!is_string($event['refused_at']??null)) { return false; }
            try { if((new \DateTimeImmutable($event['refused_at']))->format(DATE_ATOM)!==$event['refused_at']) { return false; } }
            catch(\Throwable) { return false; }
            if($event['phase']==='preflight') {
                if($event['dispatch_attempted_at']!==null||$event['authorized_cost']!==null) { return false; }
            } elseif(!is_string($event['dispatch_attempted_at'])||!is_array($event['authorized_cost'])
                ||array_keys($event['authorized_cost'])!==['amount','currency']||!is_string($event['authorized_cost']['amount']??null)
                ||$event['authorized_cost']['currency']!=='USD') { return false; }
        }
        return true;
    }
    public static function unsealed(Operation $op): bool
    {
        return !$op->acquisitionAttempt()?->sealed()
            && $op->provider_order_id === null
            && !array_key_exists('execution', $op->cost ?? []) && !array_key_exists('actual', $op->cost ?? [])
            && !array_key_exists('dispatch_attempted_at', $op->policy ?? []);
    }
    public const TEST_CAPACITY_CODES = ['enom_test_call_cap', 'enom_test_transfer_call_cap', 'above_spend_limit'];

    /** Older above-ceiling holds released the original claim and still need their exact counter evidence. */
    public static function testCapacityHold(Operation $op): bool
    {
        return in_array($op->safe_code, self::TEST_CAPACITY_CODES, true)
            && ($op->safe_code !== 'above_spend_limit' || !$op->acquisitionAttempt()?->hasOriginalClaim());
    }

    /** Preflight holds that keep their unsent claim for a later release. */
    public const UNSENT_HOLDS=[...self::TEST_CAPACITY_CODES,'pre_send_interrupted','seal_authority_invalid','claim_authority_invalid',
        'nameservers_required','write_acceptance_required','write_rate_limited','registry_details_unsupported','processing','write_disabled',
        'usd_balance_required','enom_test_transfer_usd_balance_required','enom_test_setup_required','enom_test_transfer_setup_required',...WriteHeld::UNSENT_REFUSALS];

    public static function currentTestRefusal(Operation $op, bool $lock = false): ?int
    {
        $key = AcquisitionAttempt::key($op->action);
        if (!$key || $op->state !== 'held' || $op->completed_at !== null
            || !in_array($op->safe_code, ['above_spend_limit', $op->action === 'transfer' ? 'enom_test_transfer_call_cap' : 'enom_test_call_cap'], true)
            || !RefundProof::registrarUnattempted($op, allowClaim: true)) { return null; }
        $send = OperationAttempts::purchaseSend($op, $lock);
        return $send->state === PurchaseSendState::Released ? OperationAttempts::testCapacityRefusal($send->latest, $lock) : null;
    }

    /** Staff may release the present cap refusal or a present, definitely-unsent preflight hold. */
    public static function unsentHoldRetryable(Operation $op): bool
    {
        $lock = DB::transactionLevel() > 0;
        if (self::testCapacityHold($op)) { return self::currentTestRefusal($op, $lock) !== null; }
        if ($op->state !== 'held' || !in_array($op->safe_code, self::UNSENT_HOLDS, true)
            || $op->completed_at !== null
            || !RefundProof::registrarUnattempted($op, allowClaim: true) || !self::unsealed($op)) {
            return false;
        }
        $prior = $op->acquisitionAttemptFacts();
        if ($op->safe_code === 'write_rate_limited' && $prior !== null) {
            $window = AcquisitionResult::window($op, $lock);
            if ($window?->origin === AcquisitionAdmission::TestCapacity->value && $window->expiryReason === $op->safe_code) {
                // The released attempt may still be the cap refusal that opened this window.
                return self::releasedForReadmission($op, $prior, $lock) && AcquisitionResult::ownsAttempt($op, $window, $prior, $lock);
            }
        }
        if (in_array($op->safe_code, WriteHeld::FINAL_REFUSALS, true)) {
            // Staff can review fresh availability after a capacity release whose retry never reached purchase.
            if ($prior === null || $op->action !== 'register' || $op->safe_code !== 'name_unavailable'
                || AcquisitionResult::window($op, $lock)?->origin !== AcquisitionAdmission::TestCapacity->value) {
                return false;
            }
        }
        return ($prior === null ? $op->safe_code === 'registrar_price_increased' && self::virgin($op) : !$prior->sealed())
            && self::releasedForReadmission($op, $prior, $lock);
    }

    /** Local proof for readmission. The worker supplies its locked processing check. */
    public static function balanceAdmissionReason(Operation $op, ?array $facts = null, ?\Closure $requireLockedProcessing = null): ?string
    {
        if (AcquisitionAttempt::key($op->action) === null) { return 'balance_retry_authority_changed'; }
        try {
            BalanceRetry::from($op);
            if (!self::releasedForReadmission($op)
                || !RefundProof::registrarUnattempted($op, allowClaim: true)) { return 'pre_send_interrupted'; }
            RefundProof::requireUnsent($op, $op->domain);
        }catch(\PDOException $e){throw $e;}catch(\Throwable){return 'pre_send_interrupted';}
        try {
            if ($requireLockedProcessing !== null) {
                $requireLockedProcessing();
            } elseif (!app(AccountBindings::class)->configurationAvailable((int) $op->server_id)) {
                return 'balance_retry_authority_changed';
            }
            $facts??=HoldingLocks::take($op->domain,advisory:true,completeInvoices:true);
            $domain=$facts['domain'];AcquisitionAuthority::requireAcquisitionAuthority($op,$domain,$facts['operations'],$facts['account'],app(Clock::class)->now());
        }catch(\PDOException $e){throw $e;}catch(\Throwable){return 'balance_retry_authority_changed';}
        try {
            $paid=InvoiceFunding::requireInitialFacts($op,$facts,spending:true);
            $attempt = $op->acquisitionAttempt();
            if ($attempt?->claimKey() !== null && !InvoiceFunding::sameFunding($attempt->claimFunding(),$paid)) { return 'balance_retry_funding_changed'; }
        }catch(\PDOException $e){throw $e;}catch(\Throwable){return 'balance_retry_funding_changed';}
        $op->setRelation('domain',$domain);
        try{ContactSetup::requireReady($op);}catch(\PDOException $e){throw $e;}catch(\Throwable){return 'balance_retry_setup_changed';}
        if($attempt?->claimKey() !== null &&$attempt->digest()!==AcquisitionAuthority::digest($op,$domain)){return 'balance_retry_authority_changed';}
        return self::balanceRefusalRetryable($op)?null:'pre_send_interrupted';
    }
}
