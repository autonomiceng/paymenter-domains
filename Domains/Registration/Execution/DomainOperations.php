<?php
// Adapted from Enom 444f31c Services/DomainOperations.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, LoginRefused, ReadDeferred};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Operations\{AdmittedOperation, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Operations\Work\{BalanceRetries, RuntimeIneligible, RuntimeReason};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\ExecutionWindow;

use Paymenter\Extensions\Servers\Domains\Contracts\{AdmittedRegistrarDriver, Clock, OperationPreflight, SealPreflight, WriteGate};
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Disposition, DriverResult, Environment, Money, RejectionBasis, RequestBudget, RequestContext, RequestOrigin,
    ResultReason, SendState,
};
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionAuthority, AcquisitionResult, AcquisitionRetryProof, OperationAttempts, OperationClaims, OperationEvent, Operations,
};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistrationPreflight;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\{TransferNameservers, TransferPreflight};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomSendRefused, EnomPurchaseSend, EnomSales};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;

/** Runs one acquisition request. Completion and refund policy live elsewhere. */
final class DomainOperations
{
    private \WeakMap $grants;
    public function __construct(private readonly OperationClaims $claims, private readonly OperationPreflight $preflight,
        private readonly AdmittedRegistrarDriver $writer, private readonly Clock $clock) { $this->grants = new \WeakMap; }

    public function __clone(): void { throw new \LogicException('Dispatch scopes cannot be cloned.'); }
    public function __serialize(): array { throw new \LogicException('Dispatch scopes cannot be persisted.'); }
    public function __debugInfo(): array { return []; }

    /** Authorize one worker under the financial locks. The transport spends its physical reservation at cURL. */
    public function consume(AdmittedOperation $operation, RequestContext $context, WriteAcceptance $acceptance, ?WriteFeatures $features = null, ?\Paymenter\Extensions\Servers\Domains\Contracts\RegistrationTransport $transport = null): array
    {
        OperationClaims::outside();
        $grant = $this->grants[$operation] ?? null;
        if (!$grant || $grant['context'] !== $context || $grant['consumed'] || $this->clock->now() >= $context->deadline) {
            throw new \DomainException('No live engine dispatch authority.');
        }
        if ($transport instanceof \Paymenter\Extensions\Servers\Domains\Contracts\RegistrationProtocol) {
            if (!$this->writer instanceof RegistrationBridge || !$features) { throw new \DomainException('Production dispatch requires a bound bridge.'); }
            $this->writer->requireComposition($this->preflight, $features, $acceptance, $transport);
        }
        $this->grants[$operation] = [...$grant, 'consumed' => true];
        return $this->claims->verifySend($grant['sealed'], $operation, $context, $grant['ready'],
            $this->preflight instanceof SealPreflight ? $this->preflight : null, $acceptance);
    }

    public function execute(int $id): Operation
    {
        $work=fn()=> $this->clock instanceof \Paymenter\Extensions\Servers\Domains\Support\SystemClock
            ? $this->clock->withinExecution(fn () => $this->executeEntered($id)) : $this->executeEntered($id);
        try{return $this->writer instanceof RegistrationBridge?$this->writer->withinReservation(Operation::findOrFail($id),$work):$work();}
        catch(WriteHeld $held){return $this->claims->holdUnclaimed($id,$held->reason);}
    }

    private function executeEntered(int $id): Operation
    {
        $entry = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        OperationClaims::outside();
        $route = Operation::findOrFail($id);
        $expired = Operations::expiredClaim($route, $entry);
        if (ExecutionWindow::pastTransferCutoff($route, $entry) && ($expired || AcquisitionRetryProof::interruptedHold($route,$entry) || TransferNameservers::missing($route))) {
            return $this->claims->holdUnclaimed($id, 'transfer_setup_review_required');
        }
        if ($route->action === 'transfer' && !TransferInputs::validCode($route->payload['epp'] ?? null)) {
            return $expired ? $this->claims->holdUnclaimed($id, 'transfer_setup_review_required') : $route;
        }
        $recover = AcquisitionRetryProof::localRecovery($route, $entry) || ContactProfileHold::forReadmission($route, $entry) !== null;
        // A worker holds this request: only an ended lease is retired here; nothing new is claimed or reserved.
        if (!$recover && Operations::worker($route) !== null) { $this->claims->retireExpiredWorker($route); return Operation::findOrFail($id); }
        if ($this->writer instanceof RegistrationBridge) { $this->writer->checkComposition($this->preflight); }
        if ($this->writer instanceof WriteGate) {
            try {
                $this->writer->requireEnabled(\Paymenter\Extensions\Servers\Domains\Data\Action::from($route->action));
                // Missing/invalid owner setup is not an acquisition attempt or a rate reservation.
                if ($this->preflight instanceof TransferPreflight) { $route = $this->preflight->readNameservers($route, $entry); }
                if ($this->writer instanceof RegistrationBridge && !AcquisitionSetup::ready($route)) {
                    return $expired ? $this->claims->holdUnclaimed($id, 'claim_authority_invalid') : $route;
                }
                if ($recover || in_array($route->state, OperationEvent::CLAIMABLE, true)) { $this->writer->reserve(); }
            }
            catch (WriteHeld $held) {
                if($held->reason==='write_rate_limited'&&!BalanceRetries::active($route)){return $route;}
                return $this->claims->holdUnclaimed($id,$held->reason);
            }
        }
        $admission = $route;
        if ($recover) { $admission = clone $route; $admission->state = 'queued'; }
        if (EnomSales::applies($admission)) {
            try {
                $account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$route->server_id)->first();
                if(!$account) { return $this->claims->holdUnclaimed($id,'write_acceptance_required'); }
                $binding = AccountBindings::binding($account);
                if(!($route->action==='transfer'?(new Accounts($binding))->featureAccepted('transfer'):EnomSales::sellable($binding))) { return $this->claims->holdUnclaimed($id,'write_acceptance_required'); }
                if(($reason=EnomSales::localHoldReason($binding,$route))!==null){return $this->claims->holdUnclaimed($id,$reason);}
                return EnomPurchaseSend::withPurchase($binding,fn()=> $this->executeClaimed($id,$entry,$binding),(int)$route->id,$route->action==='transfer'?'transfer':'registration');
            } catch (EnomSendRefused) { if(BalanceRetries::active($route)){return $this->claims->holdUnclaimed($id,'write_rate_limited');} return $this->claims->holdUnclaimed($id,$route->action==='transfer'?'enom_test_transfer_call_cap':'enom_test_call_cap'); }
            catch (ReadDeferred) { return $route->fresh(); }
            catch (WriteHeld $held) { return $this->claims->holdUnclaimed($id,$held->reason); }
            catch (\PDOException $error) { throw $error; }
            catch (\Throwable) { return $this->claims->holdUnclaimed($id,$route->action==='transfer'?'enom_test_transfer_setup_required':'enom_test_setup_required'); }
        }
        return $this->executeClaimed($id,$entry);
    }

    private function executeClaimed(int $id, \DateTimeImmutable $entry, ?AccountBinding $testPurchase=null): Operation
    {
        $route=Operation::findOrFail($id);
        $balanceRetry=BalanceRetries::active($route);
        $guardBeforeClaim = !$balanceRetry && $this->writer instanceof RegistrationBridge
            && (in_array($route->state, OperationEvent::CLAIMABLE, true)
                || AcquisitionRetryProof::localRecovery($route, $this->clock->now()) && !ContactProfileHold::savedForRecovery($route));
        if($guardBeforeClaim){
            try{$this->writer->guardAccount(CallConsumer::operation($route->action),$this->clock,$entry->modify('+'.(RunOperation::EXECUTION_SECONDS-RunOperation::FINISH_SECONDS).' seconds'));}
            catch(ReadDeferred){return $route->fresh();}
            catch(WriteHeld $held){return $this->claims->holdUnclaimed($id,$held->reason);}
        }
        $consumer = CallConsumer::operation($route->action);
        $claim = $this->claims->claim($id,$testPurchase!==null?$entry:null);
        if (!$claim) { return Operation::findOrFail($id); }
        [$op, $domain, $binding] = $claim;
        $result = null;
        try {
            if($testPurchase!==null){$binding->requireMatch($testPurchase);}
            $deadline = $entry->modify('+'.(RunOperation::EXECUTION_SECONDS - RunOperation::FINISH_SECONDS).' seconds');
            if (!$guardBeforeClaim && !$balanceRetry && $this->writer instanceof RegistrationBridge && $op->contactRecheckSince() !== null) {
                $this->writer->guardAccount($consumer, $this->clock, $deadline);
            }
            $context = new RequestContext($binding, $consumer, RequestOrigin::Background, $deadline, new RequestBudget($op->action === 'transfer' ? 12 : RunOperation::REQUEST_LIMIT), $this->clock, Runtime::limiter(),
                deferOnReservationLimit: $binding->environment === Environment::Live);
            $purchasePreflight = $this->preflight instanceof RegistrationPreflight || $this->preflight instanceof TransferPreflight;
            $ready = $purchasePreflight
                ? $this->preflight->inspectFunds($op, $domain, $context)
                : $this->preflight->inspect($op, $domain, $context);
            if (!$this->claims->confirmFunds($op, $ready)) { return $op->fresh(); }
            // After verified funds end the wait, a later local refusal has its own outcome.
            if ($purchasePreflight) { AcquisitionAuthority::requirePurchasePrice($op, $ready->cost); }
            if ($this->preflight instanceof TransferPreflight) {
                $ready = $this->preflight->inspect($op, $domain, $context, $ready);
            }
            // A balance retry stops cheaply before account/profile reads. The account guard still precedes every seal.
            if($balanceRetry&&$this->writer instanceof RegistrationBridge){$this->writer->guardAccount($consumer,$this->clock,$deadline);}
            if($testPurchase!==null){EnomPurchaseSend::assertPurchaseCurrent($binding);EnomPurchaseSend::reservePurchase($binding,$consumer,$ready->cost);}
            if ($context->budget->remaining() < 1) { throw new \DomainException('No dispatch request budget remains.'); }
            // Each physical call has its own 25-second cap. Sealing must not spend that call's time.
            $now = $this->clock->now();
            $requestUntil = $now->modify('+'.RunOperation::REQUEST_SECONDS.' seconds');
            $window = AcquisitionResult::window($op) ?? throw new \DomainException('Missing acquisition window.');
            $cutoff = $op->action === 'transfer' ? TransferInputs::deadline($op, $now) : null;
            if ($op->action === 'transfer' && !$window->transferCutoffFits($cutoff, $requestUntil)) {
                return $this->interrupted($op, $binding, $result, 'transfer_setup_review_required');
            }
            if (!$window->fits($now)) { throw new WriteHeld($window->blockedReason($now)); }
            $dispatchDeadline = min($deadline, $ready->validUntil, $window->effectiveEnd(), $cutoff ?? $deadline);
            if ($dispatchDeadline < $requestUntil) { return $this->interrupted($op, $binding, $result, 'pre_send_interrupted'); }
            $context = new RequestContext($binding, $consumer, RequestOrigin::Background, $dispatchDeadline, $context->budget, $this->clock, Runtime::limiter());
            return $context->withReservedWire(function()use(&$op,$ready,$context,$binding,&$result,$entry):Operation {
            if($this->writer instanceof RegistrationBridge){$this->writer->reservePurchase($op,$ready);}
            $sealed = $this->claims->seal($op, $ready, $entry, $this->preflight instanceof SealPreflight ? $this->preflight : null,
                $this->writer instanceof WriteGate ? $this->writer : null,$context);
            if (!$sealed) { return $op->fresh(); }
            $op = $sealed;
            $admitted = new AdmittedOperation($binding, $ready->query, $op->operation_key,
                $op->acquisitionAttempt()->claimKey(), $op->authority_generation, 'operation:'.$op->id.':seal', OperationClaims::payloadDigest($op), $ready->cost);
            $this->grants[$admitted] = ['context' => $context, 'consumed' => false, 'sealed' => $op, 'ready' => $ready];
            try {
                $response = $op->action === 'transfer' ? $this->writer->transferIn($admitted, $context) : $this->writer->register($admitted, $context);
                if (!$this->grants[$admitted]['consumed']) { throw new \LogicException('Writer omitted engine authority consumption.'); }
                $binding->requireMatch($response->binding); $result = $response;
            } finally { unset($this->grants[$admitted]); }
            return $this->claims->finish($op, $result);
            });
        } catch (CallRefused $limit) {
            $reason = 'write_rate_limited';
            if ($binding->environment === Environment::Live && $op->funding_basis === 'paid_invoice') {
                $reason = match (true) {
                    $limit->dailyCap !== null => 'daily_call_limit',
                    $limit->spend && !$limit->aboveCeiling => 'daily_spend_limit',
                    default => $reason,
                };
            }
            return $this->interrupted($op, $binding, $result, $reason);
        } catch (EnomSendRefused $limit) {
            return $this->claims->holdTestCallCap($op, $limit->reason) ?? $this->interrupted($op, $binding, $result);
        } catch (ReadDeferred $wait) {
            if ($op->acquisitionAttemptFacts()?->sealed()) { return $this->interrupted($op, $binding, $result); }
            return $this->claims->defer($op, counted: !$wait instanceof LoginRefused);
        } catch (WriteHeld $held) {
            if ($held->read) {
                try {
                    Log::warning('Domains registrar check failed.', [
                        'operation_id' => (int) $op->id, 'attempt_id' => $op->acquisitionWorker?->attemptId,
                        'registrar' => $op->registrar_key, 'action' => $op->action,
                    ] + $held->read);
                } catch (\Throwable) { /* The hold must still be recorded if the log is unavailable. */ }
            }
            return $this->interrupted($op,$binding,$result,$held->reason,$held->cost,read:$held->read);
        } catch (RuntimeIneligible $error) {
            return $this->interrupted($op, $binding, $result,
                $error->reason === RuntimeReason::ProcessingOff ? 'processing' : null);
        } catch (\Paymenter\Extensions\Servers\Domains\Registrars\SendFailure $error) {
            return $this->interrupted($op,$binding,$result,failure:$error);
        } catch (\Throwable $error) {
            // A database error before the seal says nothing about the order: its lease ends and the next worker starts again.
            if ($error instanceof \PDOException && !$op->acquisitionAttemptFacts()?->sealed()) { throw $error; }
            // Never chain a provider/input exception or expose raw evidence through diagnostic traces.
            return $this->interrupted($op,$binding,$result,OperationClaims::fundingHold($op,$error),cause:$error); // Completion never repeats a send.
        }
    }
    private function interrupted(Operation $op,AccountBinding $binding,?DriverResult $result,?string $reason=null,?Money $cost=null,?\Paymenter\Extensions\Servers\Domains\Registrars\SendFailure $failure=null,?array $read=null,?\Throwable $cause=null): Operation
    {
        $unsent = $this->writer instanceof RegistrationBridge && $this->writer->unconsumed((int) $op->id, $cause ?? $failure);
        if ($this->writer instanceof RegistrationBridge && Profiles::of($op->registrar_key)?->reservesSends === false && $result === null && $op->acquisitionWorker !== null
            && ($attempt = OperationAttempts::attempt($op->acquisitionWorker))?->sealed()) {
            // The send check's own hold keeps the staff release and the balance schedule.
            if ($unsent && $attempt->grantConsumedAt !== null && ($held = $this->claims->holdTestCallCap($op))) { return $held; }
            $unsent = $attempt->grantConsumedAt === null;
        }
        if($unsent){$result=new DriverResult($binding,Disposition::Rejected,
            SendState::DefinitelyUnsent,ResultReason::Unsent,
            rejectionBasis:RejectionBasis::DefinitelyUnsent);}
        return $this->claims->finish($op,$result,$reason,$cost,locallyUnsent:$unsent,failure:$failure,read:$read);
    }
}
