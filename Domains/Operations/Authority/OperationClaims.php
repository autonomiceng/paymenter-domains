<?php
// Claim/seal semantics adapted from Enom 444f31c Services/DomainOperations.php.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;
use Paymenter\Extensions\Servers\Domains\Money\Native\{HoldingNativeLocks, InvoiceFunding};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{ContactSetup, NewAccountLimits};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationWork;
use Paymenter\Extensions\Servers\Domains\Operations\{
    AdmittedOperation, DispatchReadiness, OperationFailure, OperationRefused,
};
use Paymenter\Extensions\Servers\Domains\Operations\Work\{
    BalanceRetries, BalanceRetry, RuntimeIneligible, RuntimeReason,
};
use Paymenter\Extensions\Servers\Domains\Registrars\{SendFailure, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteAcceptance};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    ContactProfileHold, ContactRecovery, ContactStepRetries, PriceHoldRetries, RegistrationCompletion,
};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\ExecutionWindow;

use App\Models\Server;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, SealPreflight, WriteGate};
use Paymenter\Extensions\Servers\Domains\Data\{
    Disposition, DriverResult, Money, Query, RequestContext, ResultReason, SendState,
};
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomPurchaseSend;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;

/** All financial checks run twice: claim and final seal. No provider callback runs under these locks. */
final class OperationClaims
{
    private readonly OperationWriter $attempts;
    private readonly AcquisitionAuthority $authority;
    private readonly AcquisitionDispatch $dispatch;
    public function __construct(AccountBindings $bindings, private readonly Clock $clock, ?\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities $offers = null)
    {
        $this->attempts = new OperationWriter($clock);
        $this->authority = new AcquisitionAuthority($bindings, $clock, $offers);
        $this->dispatch = new AcquisitionDispatch($this->authority, $this->attempts, $clock);
    }

    /** Balance readmission checks the due continuation and retained proof under the financial locks. */
    public function readmitBalance(int $id): bool
    {
        return $this->locked($id,function($op,$domain,$all,$funding,$server,$account):bool {
            $continuation = AcquisitionResult::continuation($op, true);
            if ($op->state !== 'held' || $continuation?->lane !== AcquisitionLane::BalanceWait
                || !$account->processing_enabled) { return false; }
            $facts = $funding->initialFacts($domain) + ['account' => $account, 'operations' => $all];
            $reason = AcquisitionRetryProof::balanceAdmissionReason($op, $facts,
                requireLockedProcessing: fn () => $this->authority->requireProcessingLocked($server, $account));
            $now = $this->clock->now();
            if (!$continuation->due($now)) { return false; }
            $transferExpired = ExecutionWindow::pastTransferCutoff($op, $now);
            if (($reason !== null || $transferExpired)
                && AcquisitionAuthority::fundsCutoff($op, $continuation, $now) !== AcquisitionAuthority::FUNDS_PROCEED) { return false; }
            if($reason!==null){
                $review=in_array($reason,BalanceRetries::REVIEW_CODES,true);
                if($review&&AcquisitionRetryProof::virgin($op)){
                    // No original claim exists to replace. Recheck repaired native facts on backoff, without provider reads.
                    AcquisitionResult::schedule($op, AcquisitionLane::BalanceWait, $now->getTimestamp() + (BalanceRetry::from($op)?->delay() ?? 900));
                    return false;
                }
                // Frozen purchase proof cannot be replaced by a changed invoice, owner or desired state.
                $policy=$op->policy;
                if($review&&BalanceRetry::from($op)===null){$policy['balance_retry']=BalanceRetry::held($op,$now,null)->record;}
                Operations::apply($op, OperationEvent::Note, ['safe_code'=>$reason,'policy'=>$policy]);
                // Recheck local proof on backoff. Unresolved send evidence never enters this retry path.
                AcquisitionResult::schedule($op, $review ? AcquisitionLane::BalanceWait : null,
                    $review ? $now->getTimestamp() + BalanceRetry::from($op)->delay() : null);
                ObligationAlerts::record($domain,'operation_review',$now->getTimestamp(),(int)$op->id);
                return false;
            }
            if ($transferExpired) {
                Operations::apply($op, OperationEvent::Note, ['safe_code' => 'transfer_setup_review_required']);
                AcquisitionResult::schedule($op, null, null);
                return false;
            }
            return AcquisitionResult::admit($op, AcquisitionAdmission::Balance,
                $op->acquisitionAttemptFacts()?->token, $this->clock, static function (\DateTimeImmutable $at) use ($op): array {
                    $retry = BalanceRetry::held($op, $at, null);
                    if (!BalanceRetries::dailyLimit($op)) { $retry = $retry->admitted($op, $at); }
                    return ['safe_code' => null, 'policy' => [...$op->policy, 'balance_retry' => $retry->record]];
                }) === AcquisitionAdmissionOutcome::Applied;
        });
    }

    public function readmitOrdersOff(int $id): bool
    {
        return $this->locked($id,function($op,$domain,$all,$funding,$server,$account):bool {
            if(!$account->processing_enabled
                ||!AcquisitionRetryProof::ordersOffReturns($op,fn()=>$funding->initialFacts($domain)+['account'=>$account,'operations'=>$all])){return false;}
            $continuation = AcquisitionResult::continuation($op, true);
            $contactBlocked = ContactStepRetries::candidate($op) && ContactProfileHold::releaseBlocked($op) !== null;
            $now = $this->clock->now();
            if (AcquisitionAuthority::fundsCutoff($op, $continuation, $now) !== AcquisitionAuthority::FUNDS_PROCEED) { return false; }
            $window = $continuation->window;
            if ($window && !$window->fits($now)) {
                $this->expireWindow($op, $window, $now);
                return false;
            }
            if ($contactBlocked) { return false; }
            Operations::apply($op, OperationEvent::Release, ['safe_code'=>null]);
            // Details the customer still owes are their hold, not a quiet wait in the queue.
            try{ContactSetup::requireReady($op);}catch(\DomainException){DB::afterCommit(static fn()=>ContactRecovery::hold((int)$op->id));}
            return true;
        });
    }

    /** Paid wakes also reach this check while Orders are off or a transfer still needs its code. */
    public function reviewPaid(int $id): bool
    {
        return $this->locked($id,fn($op,$domain,$all,$funding)=>$this->reviewPaidLocked($op,$domain,$funding));
    }

    private function reviewPaidLocked(Operation $op, Domain $domain, InvoiceFunding $funding): bool
    {
        if (!NewAccountLimits::candidate($op)) { return false; }
        try { $funding->requireInitial($op,$domain,true); }
        catch (\DomainException) { return false; }
        return NewAccountLimits::hold($op,$funding->initialFacts($domain),$this->clock->now());
    }

    public function claim(int $id, ?\DateTimeImmutable $startedAt = null): ?array
    {
        self::outside();
        $route = Operation::findOrFail($id);
        $now = $this->clock->now();
        $recover = AcquisitionRetryProof::localRecovery($route, $now)
            || $route->state !== 'queued' && ContactProfileHold::forReadmission($route, $now) !== null;
        if (Operations::worker($route) !== null && !$recover) {
            $this->retireExpiredWorker($route);
            return null;
        }
        if (!$recover && !in_array($route->state, OperationEvent::CLAIMABLE, true)) { return null; }
        return $this->locked($id, function ($op, $domain, $all, $funding, $server, $account) use ($startedAt, $recover): ?array {
            $op->setRelation('domain', $domain);
            $routeAt = $this->clock->now();
            $this->endStoppedContact($op, $routeAt);
            $contact = $op->state !== 'queued' ? ContactProfileHold::forReadmission($op, $routeAt, true) : null;
            if ($contact || AcquisitionRetryProof::localRecovery($op, $routeAt)) {
                return $this->recoverUnsent($op, $domain, $all, $funding, $server, $account, $contact);
            }
            // A live worker keeps its claim; one whose lease ended continues to reconciliation.
            if ($recover || Operations::worker($op) !== null) {
                if (!$recover) { $this->authority->expire($op, $routeAt); }
                return null;
            }
            if (!in_array($op->state, OperationEvent::CLAIMABLE, true)) { return null; }
            $continuation = AcquisitionResult::continuation($op, true);
            if (in_array($continuation->lane, [AcquisitionLane::BalanceWait, AcquisitionLane::FundsWait,
                AcquisitionLane::PriceWait, AcquisitionLane::ContactWait], true)) { return null; }
            if ($this->reviewPaidLocked($op,$domain,$funding)) { return null; }
            if ($op->action === 'transfer' && !TransferInputs::validCode($op->payload['epp'] ?? null)) { return null; }
            $window = $continuation->window;
            $prior = AcquisitionAttempt::of((int) $op->id, $op->action, true);
            $first = AcquisitionResult::unclaimed($op);
            $compatible = $first || ($prior && $window && AcquisitionResult::continues($op, $window, $prior->facts));
            $failure = null;
            $contactReady = true;
            if ($compatible) {
                try { [$binding, $paid] = $this->authority->validate($op, $domain, $all, $funding, $server, $account); }
                catch (\PDOException $error) { throw $error; } // The database, not the order: the next scan tries again.
                catch (\Throwable $failure) {}
                if ($failure === null) {
                    if (NewAccountLimits::candidate($op) && NewAccountLimits::hold($op,$funding->initialFacts($domain),$this->clock->now())) { return null; }
                    try { ContactSetup::requireReady($op); }
                    catch (\DomainException) { $contactReady = false; }
                }
            }
            $now = $this->clock->now();
            if ($continuation->lane !== null && !$continuation->due($now)) { return null; }
            $transferExpired = ExecutionWindow::pastTransferCutoff($op, $now);
            $entryExpired = $startedAt !== null
                && ($startedAt > $now || $startedAt < $now->modify('-'.RunOperation::EXECUTION_SECONDS.' seconds'));
            if ($first && $failure === null && $contactReady && !$transferExpired && !$entryExpired) {
                $digest = AcquisitionAuthority::digest($op, $domain);
                $outcome = AcquisitionResult::admit($op, AcquisitionAdmission::FirstClaim, null, $this->clock,
                    function (\DateTimeImmutable $at) use ($op, $domain, $all, $digest, $paid): array {
                        ObservationWork::discardUnsent($domain, $at, $all);
                        return $this->claimWorker($op, null, $digest, $paid, $at);
                    });
                return $outcome === AcquisitionAdmissionOutcome::Applied ? [$op, $domain, $binding] : null;
            }
            // A hold or an existing-window claim does not pass through the admission writer.
            if (AcquisitionAuthority::fundsCutoff($op, $continuation, $now) !== AcquisitionAuthority::FUNDS_PROCEED) { return null; }
            // Discovery may not have visited this order before dispatch starts.
            ObservationWork::discardUnsent($domain,$now,$all);
            if (!$compatible) {
                Operations::apply($op, OperationEvent::Review, ['safe_code' => 'prior_attempt']);
                AcquisitionResult::schedule($op, null, null);
                return null;
            }
            if ($transferExpired) {
                Operations::apply($op, OperationEvent::Hold, ['safe_code' => 'transfer_setup_review_required']);
                AcquisitionResult::schedule($op, null, null);
                return null;
            }
            if ($failure instanceof RuntimeIneligible) {
                $reason = $failure->reason === RuntimeReason::ProcessingOff ? 'processing' : 'claim_authority_invalid';
                Operations::apply($op, OperationEvent::Hold, ['safe_code' => $reason]);
                self::recordHold($op, $now);
                return null;
            }
            $holdInvalidAuthority = static function () use ($op,$failure,$now): null {
                Operations::apply($op, OperationEvent::Hold, ['safe_code' => self::fundingHold($op,$failure,'claim_authority_invalid')]);
                if ($op->safe_code==='balance_retry_funding_changed') { self::recordHold($op, $now); }
                else { AcquisitionResult::schedule($op, null, null); }
                return null;
            };
            if ($failure !== null) { return $holdInvalidAuthority(); }
            if (!$contactReady) {
                // The contact service owns its transaction and rechecks payment/identity after commit.
                DB::afterCommit(static fn () => ContactRecovery::hold((int) $op->id));
                return null;
            }
            // The worker still has its entry budget.
            if ($entryExpired) { return $holdInvalidAuthority(); }
            $digest = AcquisitionAuthority::digest($op, $domain);
            if (!$window->fits($now)) {
                $this->expireWindow($op, $window, $now);
                return null;
            }
            if ($prior->hasOriginalClaim() && ($prior->digest() !== $digest || !InvoiceFunding::sameFunding($prior->claimFunding(), $paid))) {
                return $holdInvalidAuthority();
            }
            $this->startWorker($op, $prior, $digest, $paid, $now, ContactProfileHold::savedForRecovery($op, true) !== null, $window);
            return [$op, $domain, $binding];
        });
    }

    /** A worker stopped after its contactAdd sealed and before it saved the reply, and its lease ended. The contactAdd may have
     * left, so it is unanswered: the order takes the same one retry, and staff the same Cancel and refund, as a lost reply. */
    private function endStoppedContact(Operation $op, \DateTimeImmutable $now): bool
    {
        if (!ProfileAttempt::applies($op) || !Operations::expiredClaim($op, $now)) { return false; }
        try { $step = ProfileAttempt::load((int) $op->id, true); } catch (\DomainException) { return false; }
        return $step?->state() === 'sealed' && $step->facts->dispatchUntil <= $now
            && $this->attempts->recordReply($step->facts->token, WireOutcome::unknown()) === Transition::Applied;
    }

    private function recoverUnsent(Operation $op, Domain $domain, Collection $all, InvoiceFunding $funding,
        Server $server, Account $account, ?ProfileAttempt $contact): ?array
    {
        $prior = AcquisitionAttempt::of((int) $op->id, $op->action, true);
        $continuation = AcquisitionResult::continuation($op, true);
        if (!$prior || $prior->sealed()) { return null; }

        $failure = null;
        try {
            AcquisitionDispatch::requireNoSendEvidence($op);
            [$binding, $paid] = $this->authority->validate($op, $domain, $all, $funding, $server, $account);
            ContactSetup::requireReady($op);
            $digest = AcquisitionAuthority::digest($op, $domain);
            if ($prior->digest() !== $digest || !InvoiceFunding::sameFunding($prior->claimFunding(), $paid)) {
                throw new \DomainException('Recovered acquisition authority changed.');
            }
        } catch (\DomainException $failure) {}
        $now = $this->clock->now();
        $send = OperationAttempts::purchaseSend($op, true);
        if (!Operations::replaceable($send, $now) || $send->latest->token != $prior->facts->token) { return null; }
        $window = $continuation->window;
        $transferExpired = ExecutionWindow::pastTransferCutoff($op, $now);
        if ($window !== null && !AcquisitionResult::ownsAttempt($op, $window, $send->latest, true)) { return null; }
        if ($window && !$window->fits($now) && $failure === null && !$transferExpired) {
            $admission = $contact === null ? AcquisitionAdmission::WorkerRecovery : AcquisitionAdmission::SavedContactRecovery;
            $outcome = AcquisitionResult::admit($op, $admission, $prior->facts->token, $this->clock,
                fn (\DateTimeImmutable $at) => $this->claimWorker($op, $prior, $digest, $paid, $at, $contact !== null),
                expectedContact: $contact?->facts->token->claimKey);
            if ($outcome === AcquisitionAdmissionOutcome::Unavailable) {
                // An unanswered contact step is why the order stops, not the ended window: it takes its retry or staff Cancel and refund.
                $reason = ContactProfileHold::unconfirmed($op) ? ContactProfileHold::CODE : $window->blockedReason($now);
                $this->holdRecovered($op, $prior, $reason, $now);
            }
            return $outcome === AcquisitionAdmissionOutcome::Applied ? [$op, $domain, $binding] : null;
        }
        if (AcquisitionAuthority::fundsCutoff($op, $continuation, $now, $prior->facts) !== AcquisitionAuthority::FUNDS_PROCEED) { return null; }
        if ($transferExpired) {
            $this->holdRecovered($op, $prior, 'transfer_setup_review_required', $now);
            return null;
        }
        if ($failure !== null) {
            $money=self::fundingHold($op,$failure);
            if (Operations::expiredClaim($op,$now) || $money!==null&&$money!==$op->safe_code) {
                $reason = $failure instanceof RuntimeIneligible && $failure->reason === RuntimeReason::ProcessingOff
                    ? 'processing' : ($money??'claim_authority_invalid');
                $this->holdRecovered($op, $prior, $reason, $now);
            }
            return null;
        }

        if ($window === null) {
            $this->holdRecovered($op, $prior, 'claim_authority_invalid', $now);
            return null;
        }
        $this->startWorker($op, $prior, $digest, $paid, $now, $contact !== null, $window);
        return [$op, $domain, $binding];
    }

    private function holdRecovered(Operation $op, AcquisitionAttempt $prior, string $reason, \DateTimeImmutable $now): void
    {
        if (AcquisitionResult::holdPreSeal($op, $prior->facts, $reason, OperationWriter::at($now))) {
            self::recordHold($op, $now);
        }
    }

    private function expireWindow(Operation $op, AcquisitionWindow $window, \DateTimeImmutable $now): void
    {
        $reason = $window->blockedReason($now);
        Operations::apply($op, OperationEvent::Hold, ['safe_code' => $reason]);
        if ($reason === 'write_rate_limited' && BalanceRetries::active($op)) {
            AcquisitionResult::schedule($op, AcquisitionLane::BalanceWait,
                $now->getTimestamp() + (BalanceRetry::from($op)?->delay() ?? 900));
            return;
        }
        if ($reason === 'write_rate_limited') {
            BalanceRetries::rateHeld($op, $now);
            if (BalanceRetries::pending($op)) { return; }
        }
        self::recordHold($op, $now);
    }

    public static function fundingHold(Operation $op, ?\Throwable $failure, ?string $fallback=null): ?string
    {
        return $failure instanceof OperationRefused && $failure->reason===OperationFailure::FundingChanged
            ? (BalanceRetries::owns($op)?'balance_retry_funding_changed':'invoice_unpaid') : $fallback;
    }

    /** Record the outcome once the operation and attempt reflect the new hold. Orders changes only its display. */
    public static function recordHold(Operation $op, \DateTimeImmutable $now, ?Money $cost = null, bool $shortfall = false): void
    {
        if ($op->safe_code === 'processing') { return; }
        if ($op->safe_code === 'registrar_price_increased' && PriceHoldRetries::schedule($op, $now)
            || ContactStepRetries::schedule($op, $now)
            || BalanceRetries::held($op, $now, $cost, $shortfall)) { return; }
        if ($shortfall) {
            AcquisitionResult::schedule($op, AcquisitionLane::FundsWait, null, $now);
            return;
        }
        AcquisitionResult::schedule($op, null, null);
    }

    /** Expiry only: retires a worker whose lease ended and never claims a replacement. */
    public function retireExpiredWorker(Operation $route): void
    {
        DB::transaction(function () use ($route): void {
            $domain = Domain::whereKey($route->domain_id)->lockForUpdate()->firstOrFail();
            if ($domain->adoptionPending()) { return; }
            $op = HoldingNativeLocks::rows(Operation::where('domain_id', $domain->id))->firstWhere('id', $route->id);
            if ($op) { $this->authority->expire($op); }
        });
    }

    private function startWorker(Operation $op, ?AcquisitionAttempt $prior, string $digest, array $paid,
        \DateTimeImmutable $now, bool $recheckContact = false, ?AcquisitionWindow $window = null): AttemptToken
    {
        Operations::apply($op, OperationEvent::Claim, $this->claimWorker($op, $prior, $digest, $paid, $now, $recheckContact, $window));
        return $op->acquisitionWorker;
    }

    /** Claims the attempt and returns the operation columns its Claim saves. */
    private function claimWorker(Operation $op, ?AcquisitionAttempt $prior, string $digest, array $paid,
        \DateTimeImmutable $now, bool $recheckContact = false, ?AcquisitionWindow $window = null): array
    {
        $system = BalanceRetry::from($op);
        $policy = $op->policy; unset($policy['read_failure']); // The check detail belongs to the hold this claim ends.
        $lease = $now->modify('+'.RunOperation::LEASE_SECONDS.' seconds');
        $start = $now;
        $origin = ['digest' => $digest, 'funding' => $paid];
        if ($prior?->hasOriginalClaim()) {
            $start = $prior->facts->claimedAt ?? throw new \DomainException('Original acquisition start unavailable.');
            $origin = ['origin_attempt_id' => $prior->originId()];
        }
        if ($recheckContact) { $origin['contact_recheck'] = true; }
        if ($window !== null) { $origin['admission_id'] = $window->authorityId; }
        $token = $this->attempts->claim((int) $op->id, AcquisitionAttempt::key($op->action), $lease, $origin, $start);
        if (!$token instanceof AttemptToken) { throw new \DomainException('Acquisition claim changed.'); }
        $op->reloadAcquisitionAttempt();
        if ($system && $system->record['claim_key'] === null) { $policy['balance_retry'] = $system->claimed($op)->record; }
        $op->acquisitionWorker = $token;
        return ['safe_code' => null, 'policy' => $policy];
    }

    /** Post-send bookkeeping needs only domain and operation locks. An open pre-seal wait also takes financial locks. */
    public function finish(Operation $claimed, ?DriverResult $result = null, ?string $holdReason = null, ?Money $holdCost = null, bool $locallyUnsent = false, ?SendFailure $failure = null, ?array $read = null): Operation
    {
        self::outside();
        $checkCutoff = AcquisitionRetryProof::unsealed($claimed) && AcquisitionResult::continuation($claimed)?->deadlineAt !== null;
        $complete = function (Operation $op, Domain $domain) use ($claimed, $result, $holdReason, $holdCost, $locallyUnsent, $failure, $read, $checkCutoff): Operation {
            $sealed = !AcquisitionRetryProof::unsealed($op);
            $late = $sealed && $op->state === 'uncertain'
                && AcquisitionAttempt::sameWorker($op, $claimed);
            $worker = AcquisitionAttempt::lockedClaim($op, $claimed);
            if ($worker === null && !$late) { return $op; }
            $continuation = $checkCutoff && !$sealed ? AcquisitionResult::continuation($op, true) : null;
            $facts = $sealed ? OperationAttempts::attempt($claimed->acquisitionWorker, true) : null;
            $now = $this->clock->now();
            if ($continuation && AcquisitionAuthority::fundsCutoff($op, $continuation, $now, $worker) !== AcquisitionAuthority::FUNDS_PROCEED) {
                return $op;
            }
            if (!$sealed && Operations::expiredClaim($op, $now)) { return $op; }
            $expired = $late || Operations::claimEnded($op, $now);
            if (!$sealed && !$expired) {
                $reason = $holdReason ?? 'pre_send_interrupted';
                AcquisitionResult::holdPreSeal($op, $worker, $reason, $this->attempts, $read);
                if ($op->state === 'held') {
                    self::recordHold($op, $now, $holdCost, $reason === 'registrar_balance_insufficient');
                }
                return $op;
            }
            $hasReply = $op->acquisitionAttempt()?->reply() !== null;
            $unsent = $facts !== null && !$hasReply && $locallyUnsent
                && (($reserves = Profiles::of($op->registrar_key)?->reservesSends) || $reserves === false && $facts->grantConsumedAt === null)
                && $result?->disposition === Disposition::Rejected
                && $result->sendState === SendState::DefinitelyUnsent
                && $result->reason === ResultReason::Unsent;
            $refused = $sealed && !$hasReply ? $result?->refusedHold() : null;
            if ($sealed && !$hasReply) {
                $reply = self::replyFacts($result, $failure, $unsent);
                $outcome = $unsent ? WireOutcome::localRefusal('transport', $reply) : ($refused ? WireOutcome::registrarRefusal($reply)
                    : ($result && $result->sendState !== SendState::DefinitelyUnsent
                        ? WireOutcome::reply($result->sendState, $result->disposition->value, $reply)
                        : WireOutcome::unknown($reply)));
                if ($this->attempts->recordReply($claimed->acquisitionWorker, $outcome) !== Transition::Applied) { return $op; }
            } elseif (!$sealed && $this->attempts->releasePreSeal($claimed->acquisitionWorker) !== Transition::Applied) {
                return $op;
            }
            $op->reloadAcquisitionAttempt();
            // Ack/rejection still require action-specific correlation and completion.
            $completion = !$expired && $sealed && $result
                ? $this->recordDecision($op, $domain, $claimed->acquisitionWorker, $result) : null;
            // A transfer the registrar took as pending keeps its read schedule; any other sealed result waits for proof.
            $state = $unsent || $refused ? 'held' : (!$expired && $op->action === 'transfer' && $result?->disposition === Disposition::Pending
                && $result->sendState === SendState::Sent ? 'pending' : 'uncertain');
            $reason = match (true) {
                $unsent => 'acquisition_definitely_unsent',
                $refused !== null => $refused,
                $expired => $late ? ($op->safe_code ?? 'stale_claim') : 'stale_claim',
                default => 'reconciliation_required',
            };
            $changes = array_replace(['safe_code' => $reason], $completion ?? []);
            $to = $changes['state'] ?? $state; unset($changes['state']);
            // A worker whose claim ended before its seal has no reply: its lease expired.
            Operations::apply($op, $sealed ? OperationEvent::Reply : OperationEvent::Expire, $changes, $to);
            if ($op->state === 'held') {
                self::recordHold($op, $now, $holdCost);
            } elseif (!in_array($op->state, ['succeeded', 'rejected'], true)) {
                AcquisitionResult::schedule($op, null, null);
            }
            return $op;
        };
        if ($checkCutoff) { return $this->locked((int) $claimed->id, $complete); }
        return DB::transaction(function () use ($claimed, $complete): Operation {
            $domain = Domain::whereKey($claimed->domain_id)->lockForUpdate()->firstOrFail();
            $all = HoldingNativeLocks::rows(Operation::where('domain_id', $claimed->domain_id));
            $op = $all->firstWhere('id', $claimed->id);
            return $op ? $complete($op, $domain) : $claimed->fresh();
        });
    }

    private function recordDecision(Operation $op, Domain $domain, AttemptToken $token, DriverResult $result): ?array
    {
        $decision = RegistrationCompletion::record($op, $domain, $result);
        if (!$decision) { return null; }
        if ($this->attempts->recordAcquisitionDecision($token, $decision['state'], $decision['evidence']) !== Transition::Applied) {
            throw new \DomainException('Acquisition reply was already decided.');
        }
        unset($decision['evidence']);
        $op->reloadAcquisitionAttempt();
        return $decision;
    }

    public static function replyFacts(?DriverResult $result, ?SendFailure $failure = null, bool $unsent = false): array
    {
        $facts = ['execution' => $result?->jsonSerialize()];
        if ($failure && !$result && !$unsent) { $facts['send_failure'] = $failure->facts(); }
        if ($result && !$unsent) {
            // Only bounded neutral facts cross the evidence boundary.
            $evidence = json_decode(json_encode($result->evidence(), JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
            $facts += ['evidence' => $evidence, 'charge' => $evidence['charge'], 'order_candidates' => $evidence['candidates']];
        }
        return $facts;
    }

    /** Retry only an exact live, unsealed local-capacity refusal; retain the original claim identity. A refused login uses no try. */
    public function defer(Operation $claimed, bool $counted = true): Operation
    {
        if(BalanceRetries::active($claimed)){return $this->finish($claimed,holdReason:'write_rate_limited');}
        return $this->locked((int)$claimed->id,function($op, $domain)use($claimed,$counted):Operation {
            $worker = AcquisitionAttempt::lockedClaim($op, $claimed);
            if (!$worker || !AcquisitionRetryProof::unsealed($op)) { return $op; }
            $deferrals = $counted ? count($op->acquisitionAttempt()?->history()['capacity_deferrals'] ?? []) : 0;
            $op->setRelation('domain', $domain);
            $savedContact = ContactProfileHold::savedForRecovery($op, true) !== null;
            $continuation = AcquisitionResult::continuation($op, true);
            $now = $this->clock->now();
            if (AcquisitionAuthority::fundsCutoff($op, $continuation, $now, $worker) !== AcquisitionAuthority::FUNDS_PROCEED
                || !Operations::claimLive($op, $now)) { return $op; }
            $release = $deferrals >= 6
                ? $this->attempts->releasePreSeal($claimed->acquisitionWorker)
                : $this->attempts->deferClaim($claimed->acquisitionWorker, $counted);
            if ($release !== Transition::Applied) { return $op; }
            $op->reloadAcquisitionAttempt();
            $window = $continuation->window;
            $fits = $window?->fits($now) === true;
            Operations::apply($op, OperationEvent::Defer,
                ['safe_code' => $window === null ? 'claim_authority_invalid' : ($fits ? ($counted ? 'write_rate_limited' : null) : $window->blockedReason($now))],
                $fits && $deferrals < 5 ? 'queued' : 'held');
            if ($op->state === 'held') {
                if ($window && !$fits && BalanceRetries::active($op)) {
                    $this->expireWindow($op, $window, $now);
                } else {
                    if ($op->safe_code === 'write_rate_limited' && !$savedContact) { BalanceRetries::rateHeld($op, $now); }
                    if (!BalanceRetries::pending($op)) { self::recordHold($op, $now); }
                }
            }
            return $op;
        });
    }
    /** Record the counter refusal, or leave completion to the caller when the sealed purchase lacks physical no-send proof. */
    public function holdTestCallCap(Operation $claimed, string $cause = 'send_check'): ?Operation
    {
        return $this->locked((int)$claimed->id,function($op,$domain,$all,$funding,$server,$account)use($claimed, $cause):?Operation {
            $worker = AcquisitionAttempt::lockedClaim($op, $claimed);
            if ($worker === null || AcquisitionAttempt::key($op->action) === null) { return $op; }
            $attempt = $op->acquisitionAttempt();
            $sealed = $attempt?->sealed();
            try { AcquisitionDispatch::requireNoSendEvidence($op); } catch (\DomainException) { return $op; }
            if($sealed) {
                if ($worker->sendState !== SendState::PossiblySent
                    || ($op->action === 'transfer' ? $attempt->transferAdmission() : $attempt->registrationAdmission()) === null) { return $op; }
                if(!EnomPurchaseSend::purchaseUnconsumed($op->account_fingerprint,(int)$op->id)) { return null; }
            } elseif(!AcquisitionRetryProof::unsealed($op)||$worker->sendState !== SendState::DefinitelyUnsent) { return $op; }
            $continuation = AcquisitionResult::continuation($op, true);
            $now = $this->clock->now();
            if (!$sealed && AcquisitionAuthority::fundsCutoff($op, $continuation, $now, $worker) !== AcquisitionAuthority::FUNDS_PROCEED) { return $op; }
            // Live reserves calls and spend before sealing. Keep the original funding for a fresh preflight.
            $limit = !$sealed && $op->funding_basis === 'paid_invoice' && $account->environment === 'live'
                && Profiles::of($op->registrar_key)?->reportsDailyPurchaseLimits
                ? BalanceRetries::DAILY_LIMITS[$cause] ?? null : null;
            $retry = $limit !== null || ($continuation->lane === AcquisitionLane::BalancePurchase && $cause !== 'above_spend_limit');
            return $this->refuseTestCapacity($op, $worker->token, $now, $retry, $cause, $limit);
        });
    }

    private function refuseTestCapacity(Operation $op, AttemptToken $token, \DateTimeImmutable $now, bool $balance, string $cause, ?string $limit): Operation
    {
        $attempt = $op->acquisitionAttempt();
        $sealed = $attempt->sealed();
        if (!$balance && DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $op->id,
            'kind' => 'test_capacity', 'outcome' => 'fresh'])->count() >= 100) { return $op; }
        $proof = ['phase' => $sealed ? 'purchase' : 'preflight', 'refused_at' => $now->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM),
            'dispatch_attempted_at' => $sealed ? $attempt->facts->sealedAt->format(DATE_ATOM) : null, 'authorized_cost' => $attempt->authorizedCost()];
        if ($this->attempts->refuseTestCapacity($token, $proof, $balance) !== Transition::Applied) { return $op; }
        $op->reloadAcquisitionAttempt();
        $reason = match (true) {
            ExecutionWindow::pastTransferCutoff($op, $now) => 'transfer_setup_review_required',
            $limit !== null => $limit,
            $balance => 'write_rate_limited',
            $cause === 'above_spend_limit' => $cause,
            $op->action === 'transfer' => 'enom_test_transfer_call_cap',
            default => 'enom_test_call_cap',
        };
        Operations::apply($op, OperationEvent::Hold, ['safe_code' => $reason, 'policy' => [...$op->policy ?? [], 'send_refusal' => $cause]]);
        if (!$balance || !BalanceRetries::held($op, $now)) { AcquisitionResult::schedule($op, null, null); }
        return $op;
    }
    /** Disabled feature gates create no claim, seal or provider traffic. */
    public function holdUnclaimed(int $id, string $reason): Operation
    {
        self::outside();
        $route = Operation::findOrFail($id);
        $checkCutoff = AcquisitionResult::continuation($route)?->deadlineAt !== null;
        $hold = function (Operation $op, Domain $held) use ($reason, $checkCutoff): Operation {
            if ($held->adoptionPending()) { return $op; }
            if ($op->action === 'transfer' && Operations::waitsForCode($op) && !TransferInputs::validCode($op->payload['epp'] ?? null)) { return $op; }
            $continuation = $checkCutoff ? AcquisitionResult::continuation($op, true) : null;
            $prior = $checkCutoff && (Operations::worker($op) !== null || $op->state === 'uncertain')
                ? AcquisitionAttempt::of((int) $op->id, $op->action, true) : null;
            $now = $this->clock->now();
            $expired = Operations::expiredClaim($op, $now);
            if ($continuation && AcquisitionAuthority::fundsCutoff($op, $continuation, $now, $expired ? $prior?->facts : null)
                !== AcquisitionAuthority::FUNDS_PROCEED) { return $op; }
            if ($expired || AcquisitionRetryProof::interruptedHold($op,$now)) {
                // An unanswered contact step holds as one: its retry waits for Orders like any other contact retry.
                if ($this->endStoppedContact($op, $now)) { $reason = ContactProfileHold::CODE; }
                $prior ??= AcquisitionAttempt::of((int) $op->id, $op->action, true);
                if ($prior) {
                    $this->holdRecovered($op, $prior, ExecutionWindow::pastTransferCutoff($op, $now) ? 'transfer_setup_review_required' : $reason, $now);
                }
            } elseif (Operations::worker($op) !== null) {
                $this->authority->expire($op, $now);
            } elseif (in_array($op->state, OperationEvent::CLAIMABLE, true)) {
                $window = ($continuation ?? AcquisitionResult::continuation($op, true))?->window;
                $prior = $op->acquisitionAttemptFacts();
                if (AcquisitionResult::unclaimed($op)
                    || $window && $prior && AcquisitionResult::continues($op, $window, $prior)) {
                    if (in_array($reason, AcquisitionRetryProof::TEST_CAPACITY_CODES, true)) { $reason = 'pre_send_interrupted'; }
                    if ($reason !== 'processing' && $window && !$window->fits($now)) {
                        $this->expireWindow($op, $window, $now);
                    } else {
                        Operations::apply($op, OperationEvent::Hold, ['safe_code' => $reason]);
                        self::recordHold($op, $now);
                    }
                }
            }
            return $op;
        };
        if ($checkCutoff) { return $this->locked($id, $hold); }
        return DB::transaction(function () use ($route, $hold): Operation {
            $held = Domain::whereKey($route->domain_id)->lockForUpdate()->firstOrFail();
            $all = HoldingNativeLocks::rows(Operation::where('domain_id', $route->domain_id));
            return $hold($all->firstWhere('id', $route->id), $held);
        });
    }

    /** Successful preflight can end a shortfall even when a later local gate stops the send. */
    public function confirmFunds(Operation $claimed, DispatchReadiness $ready): bool
    {
        if (AcquisitionResult::continuation($claimed)?->deadlineAt === null) { return true; }
        return $this->locked((int) $claimed->id, function ($op, $domain, $all, $funding, $server, $account) use ($claimed, $ready): bool {
            $attempt = AcquisitionAttempt::lockedClaim($op, $claimed);
            if ($attempt === null || !AcquisitionRetryProof::unsealed($op)) { return false; }
            $continuation = AcquisitionResult::continuation($op, true);
            $binding = AccountBindings::binding($account);
            $now = $this->clock->now();
            if (AcquisitionAuthority::fundsCutoff($op, $continuation, $now, $attempt) !== AcquisitionAuthority::FUNDS_PROCEED
                || !Operations::claimLive($op, $now)) { return false; }
            $ready->requireCurrent($binding, self::query($op, $domain), self::payloadDigest($op), $now);
            AcquisitionResult::clearShortfall($op, $continuation);
            return true;
        });
    }

    public function locked(int $id, \Closure $callback, ?int $staffId = null): mixed
    { return $this->authority->locked($id, $callback, $staffId); }

    public function seal(Operation $claimed, DispatchReadiness $ready, \DateTimeImmutable $entry, ?SealPreflight $preflight = null,
        ?WriteGate $writer = null, ?RequestContext $wire = null): ?Operation
    { return $this->dispatch->seal($claimed, $ready, $entry, $preflight, $writer, $wire); }

    public function profileAuthority(Operation $claimed): array
    { return $this->dispatch->profileAuthority($claimed); }

    public function withProfileAuthority(Operation $claimed, \Closure $work): mixed
    { return $this->dispatch->withProfileAuthority($claimed, $work); }

    public function verifySend(Operation $sealed, AdmittedOperation $admitted, RequestContext $context, DispatchReadiness $ready,
        ?SealPreflight $preflight, WriteAcceptance $acceptance): array
    { return $this->dispatch->verifySend($sealed, $admitted, $context, $ready, $preflight, $acceptance); }

    public static function payloadDigest(Operation $op): string { return AcquisitionAuthority::payloadDigest($op); }
    public static function query(Operation $op, Domain $domain): Query { return AcquisitionAuthority::query($op, $domain); }
    public static function outside(): void { AcquisitionAuthority::outside(); }
}
