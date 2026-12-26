<?php
// Enom d1392a8 renewal completion; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Execution;
use Paymenter\Extensions\Servers\Domains\Money\Native\{MoneyDecisions, MoneyLockContext, MoneyOutcome, MoneyRequest};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\RenewalFunding;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\{ComplimentaryCosts, ComplimentaryInvoices};
use Paymenter\Extensions\Servers\Domains\Operations\Work\EntryDeadline;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteMoney};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Holding\HoldingWriter;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{HoldingObservationWork, ObservationProjection};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomBillZones, EnomTestCallLimit};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{
    CapturedChargeReview, HistoryResumption, OperationReconciliation, ReconciliationEvidence, RegistrarCheck,
};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, OperationEvent};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
/** Bounded observation of the original sealed renewal. Never retries, refunds or invents expiry. */
final readonly class RenewalCompletion
{
    public function __construct(private AccountBindings $bindings, private Clock $clock) {}
    public function run(int $id, bool $staff = false): Operation
    {
        OperationClaims::outside(); $op = Operation::findOrFail($id);
        if (!self::eligible($op,$this->clock) || self::capturedChargeHeld($op)) { return $op; }
        $check = new RegistrarCheck($this->clock);
        return $check->finish(EntryDeadline::run($this->clock, fn ($deadline) => $this->runEntered($id, $deadline, $check, $staff), RenewalAdmission::READ_SECONDS));
    }
    private function runEntered(int $id, \DateTimeImmutable $deadline, RegistrarCheck $check, bool $staff): Operation
    {
        OperationClaims::outside(); $seed = Operation::findOrFail($id)->domain()->firstOrFail();
        $capture = $this->claimCheck($seed, $id, $check, $staff, $deadline);
        if (!$capture) { return Operation::findOrFail($id); }
        [$attempt, $stamp,$financialRead,$saved] = $capture; $proof = null; $matchedCharge = null; $covered = false; $autoRenewConfirmed = false; $autoRenewUnconfirmed = $needsOff = Profiles::of($attempt->binding->registrarKey)?->settlesWithAutoRenewOff === true; $scan = null; $sample = null;
        try {
            $ctx = $check->context = new RequestContext($attempt->binding, RequestOrigin::Background, $deadline, new RequestBudget(25), $this->clock, Runtime::limiter());
            $ctx->observe($saved->saw(...));
            $result = $this->bindings->reader($attempt->binding->serverId)->reconcile($attempt, $ctx); $result->requireAttempt($attempt);
            $facts = $result->result()->evidence(); $sample = $facts->billZoneSample;
            // Scan progress is reusable after the deadline; financial conclusions still require an in-time read.
            $scan = $facts->historyScan;
            if ($this->clock->now() < $ctx->deadline) {
                $covered = $facts->domain?->owned === true && $facts->domain->expiry !== null
                    && ($facts->historyComplete || ($attempt->executionFacts && $attempt->providerReference !== null && count($facts->candidates) > 0));
                $autoRenewUnconfirmed = $needsOff
                    && (!$facts->domain || !$facts->domain->binding->matches($attempt->binding)
                        || $facts->domain->name !== $attempt->query->name || $facts->domain->owned !== true
                        || $facts->domain->providerAutoRenew !== false);
                $autoRenewConfirmed = $needsOff && !$autoRenewUnconfirmed;
                // The charge is matched on every read. Only completion waits for auto-renew to be off.
                $completion = ReconciliationEvidence::completion($attempt, $facts, $this->clock->now(), $matchedCharge);
                $proof = $autoRenewUnconfirmed ? null : $completion;
                if ($facts->domain) { $saved->saw($facts->domain); }
                $check->observe($attempt,$facts,$proof!==null);
            }
        } catch (ReadDeferred) { $check->deferred = 'read_limit';
        } catch (EnomTestCallLimit $error) { $check->deferred = $error->reason === 'send_guard' ? 'send_guard' : 'send_limit';
        } catch (\Throwable $error) { $check->failed($error); }
        // A charge or later expiry any reply showed was saved as it arrived; a failed save stops this check before it counts.
        $saved->requireSaved();
        // Every check that reached the registrar counts toward the read limit, whatever the reply looked like.
        $ran = $check->deferred === null && isset($ctx) && $ctx->exchanges() > 0;
        // A bill zone sample is saved only after this turn's locked step: server settings are part of the holding stamp it compares.
        try {
        // A check with nothing to project still releases its claim.
        if (!$financialRead && !$covered && !$autoRenewUnconfirmed && !$autoRenewConfirmed && !$ran) { return Operation::findOrFail($id); }
        return $this->decide($seed, function (MoneyLockContext $locks) use ($id, $stamp, $proof, $matchedCharge, $attempt, $covered, $autoRenewUnconfirmed, $autoRenewConfirmed,$financialRead,$check,$scan,$ran,$saved) {
            $op = $locks->operation($id); $d = $locks->domain(); $l = $locks->facts();
            // A change saved while this check read the registrar makes its answer unusable. The read runs again soon instead of a doubled wait later.
            if ($l['stamp'] !== $stamp) { $check->continued = true; return $op; }
            if (!$op || !self::eligible($op,$this->clock) || ($proof && $proof['provider_domain_id'] !== $d->provider_domain_id)) { return $op; }
            try { $this->bindings->requireReadableLocked($l['server'], $l['account']); RenewalFunding::requireCurrent($op, $l, true); }
            catch (\PDOException|RenewalBusy $e) { throw $e; } catch (\Throwable) { return $op; }
            if($financialRead){CapturedChargeReview::retain($op,$financialRead,$proof,$this->clock);return $op;}
            // Every completed check counts, a history scan that resolved more orders too. Admission and call-cap deferrals never count.
            $check->counted = $covered || $ran;
            $policy = $op->policy; $policy['renewal_polls'] = ($policy['renewal_polls'] ?? 0) + ($check->counted ? 1 : 0);
            // Saved scan progress; a scan that resolved more orders runs its next check sooner.
            if ($scan) { $policy['history_scan'] = $scan->saved(); $check->continued = !$covered && $scan->progressed; }
            if (!$proof) {
                $policy['renewal_execution']['reason'] = $autoRenewUnconfirmed ? 'provider_auto_renew_unconfirmed'
                    : ($policy['renewal_polls'] >= OperationReconciliation::POLL_LIMIT ? 'poll_limit_reached' : 'original_attempt_unresolved');
                $changed = isset($policy['renewal']['late']) && Profiles::of($op->registrar_key)?->pauseLateOnDifference
                    && ($op->safe_code === 'actual_charge_changed' || $matchedCharge && $attempt->expectedCharge
                        && WriteMoney::compare($matchedCharge->amount, $attempt->expectedCharge->amount) !== 0);
                $code = $autoRenewUnconfirmed ? 'provider_auto_renew_unconfirmed'
                    : ($autoRenewConfirmed && $op->safe_code === 'provider_auto_renew_unconfirmed' ? null : $op->safe_code);
                Operations::apply($op, OperationEvent::Note, ['safe_code' => $changed ? 'actual_charge_changed' : $code, 'policy' => $policy]); return $op;
            }
            $cost = $proof['charge']; $cap = $op->policy['renewal']['cost_cap'];
            if(isset($op->policy['account_complimentary'])){$cap['amount']=ComplimentaryCosts::cap($op,$cap['amount']);}
            $decision = RenewalDecision::settlement($attempt->binding->registrarKey, $attempt->query->years,
                $cost['amount'], $attempt->expectedCharge->amount, $cap['amount'],
                $op->funding_basis === 'complimentary' ? null : $op->amount, $proof['observed_corrections'] !== []);
            $policy['renewal_execution'] = $decision['renewal_execution'];
            $confirmed = $decision['state'] === 'succeeded';
            // Completion is settled on the sealed attempt through the read that proved it, in the same transaction.
            // Proof that needs charge review is kept on the attempt the same way, without settling it.
            if (!($confirmed ? $saved->settleLocked($op, $proof) : $saved->holdLocked($op, $proof))) { return $op; }
            Operations::apply($op, OperationEvent::Reply, ['safe_code' => $decision['safe_code'], 'policy' => $policy,
                'cost' => ['actual' => $cost],
                ...($confirmed ? ['provider_order_id' => $proof['order_reference'],
                    'confirmed_expires_at' => $proof['expiry'], 'completed_at' => $this->clock->now()] : [])], $decision['state']);
            if (!$confirmed) {
                $d->update(['renewal_policy' => [...$d->renewal_policy, 'automatic_spend_paused' => true]]);
                return $op;
            }
            $priorExpiry=$d->provider_expires_at;
            HoldingWriter::confirm($d, $proof['expiry'], $op->operation_key, ['last_synced_at' => $this->clock->now()],
                ['automatic_spend_paused' => $decision['pause'] || ($d->renewal_policy['automatic_spend_paused'] ?? false)]);
            if(ObservationProjection::renewed($d,$priorExpiry)){HoldingObservationWork::renewed($d,$this->clock->now());}
            ComplimentaryInvoices::complete($op);
            return $op;
        }, $staff) ?? Operation::findOrFail($id);
        } finally {
            try {
                if (!$saved->release()) { $check->discard(); }
            } finally {
                if ($sample) { EnomBillZones::record($attempt->binding, $sample); }
            }
        }
    }
    /** Under the money locks: whether this check may run now, one at a time per attempt. It notes the hold, opens the read proof
     * and books the check, then returns what the read needs, or null. */
    private function claimCheck(Domain $seed, int $id, RegistrarCheck $check, bool $staff, \DateTimeImmutable $deadline): ?array
    {
        return $this->decide($seed, function (MoneyLockContext $locks) use ($id, $check, $staff, $deadline) {
            $op = $locks->operation($id);
            if (!$op || !self::eligible($op,$this->clock) || self::capturedChargeHeld($op)) { return null; }
            // One registrar check at a time per attempt: another check (staff, cron or retry) waits while this one runs.
            if (RenewalProof::running($op, $this->clock->now())) { if ($staff) { throw new StaffReviewRefused(MoneyDecisions::BUSY); } return null; }
            $l = $locks->facts();
            $check->capture($op);
            $financial=CapturedChargeReview::hasProof($op);
            $policy = $op->policy; $policy['renewal_execution'] = ['staff_alert' => true, 'reason' => self::autoRenewReason($op) ?? (($op->policy['renewal_polls'] ?? 0) >= OperationReconciliation::POLL_LIMIT ? 'poll_limit_reached' : 'original_attempt_unresolved'), 'refundable_later' => false];
            if(!$financial){Operations::apply($op, Operations::worker($op) !== null ? OperationEvent::Review : OperationEvent::Note, ['policy' => $policy]);}
            try {
                $this->bindings->requireReadableLocked($l['server'], $l['account']); RenewalFunding::requireCurrent($op, $l, true);
                $attempt = ReconciliationEvidence::attempt($op, $l['domain'], AccountBindings::binding($l['account']));
                HistoryResumption::apply($op, $attempt, $this->clock->now());
                if ($check->deferHistory($op, $attempt)) { return null; }
                if (RegistrarCheck::lostReply($op, $attempt, $this->clock->now())) {
                    $check->answer = RegistrarCheck::answerFacts($attempt, $attempt->windowStart);
                    // No read can find a captured charge that history no longer covers: the audited read is used up as unavailable.
                    if ($financial) { CapturedChargeReview::retain($op, CapturedChargeReview::reserve($op, $this->clock), null, $this->clock); return null; }
                    // Enom can still read the domain before staff ask for a case; NameSilo waits for its answer.
                    if (!RegistrarCheck::readBeforeAnswer($attempt->binding->registrarKey)) { return null; }
                }
                // Checks stop at the read limit.
                if (($op->policy['renewal_polls'] ?? 0) >= OperationReconciliation::POLL_LIMIT) { return null; }
                $read=$financial?CapturedChargeReview::reserve($op,$this->clock):null;
            } catch (\PDOException|RenewalBusy $e) { throw $e; } catch (\Exception) { return null; }
            $readProof = RenewalProof::open($op, $attempt, $deadline, $this->clock);
            $check->book($op); $op->refresh();
            return [$attempt, $l['stampForHeldRows'](), $read, $readProof];
        }, $staff);
    }
    /** Contention leaves automatic work eligible for the next scan; interactive checks refuse so staff never see an unsaved read as finished. */
    private function decide($seed, \Closure $step, bool $staff): mixed
    {
        $decision = MoneyDecisions::run(new MoneyRequest($seed), $step);
        if ($decision->error) { throw $decision->error; }
        if ($staff && $decision->outcome === MoneyOutcome::Deferred) { throw new StaffReviewRefused(MoneyDecisions::BUSY); }
        return $decision->value;
    }
    /** Explicit bounded read-only recovery; original paid uncertainty and attempt remain unchanged. */
    public function resume(int $id, StaffOperationReview $review): Operation
    {
        OperationClaims::outside(); $seed=Operation::findOrFail($id)->domain()->firstOrFail();
        return FreshTransaction::run(function()use($seed,$id,$review){
            $l=HoldingLocks::take($seed,$review->actorId);$review->check($l);$op=$l['operations']->firstWhere('id',$id);
            if(!$op){throw new \DomainException('No unresolved sealed renewal.');}
            if($reason=self::resumeRefusal($op,$this->clock)){throw new \DomainException($reason);}
            $this->bindings->requireReadableLocked($l['server'],$l['account']);RenewalFunding::requireCurrent($op,$l,true);
            ReconciliationEvidence::attempt($op,$l['domain'],AccountBindings::binding($l['account']));
            $policy=$op->policy;$history=$policy['renewal_resumptions']??[];
            $policy['renewal_resumptions']=[...$history,['prior_polls'=>$policy['renewal_polls']??0,'at'=>$this->clock->now()->format(DATE_ATOM)]];
            $policy['renewal_polls']=0;$policy['renewal_execution']=['staff_alert'=>true,'reason'=>self::autoRenewReason($op)??'resumed','refundable_later'=>false];
            Operations::apply($op, OperationEvent::Note, ['policy'=>$policy]);RegistrarCheck::resumed($op,$this->clock->now()->getTimestamp());$review->record($l);return $op;
        });
    }
    /** Turning registrar auto-renew off follows this saved reason (CorrectionWork), so only a read that answered replaces it. */
    private static function autoRenewReason(Operation $op): ?string
    { return ($op->policy['renewal_execution']['reason'] ?? null) === 'provider_auto_renew_unconfirmed' ? 'provider_auto_renew_unconfirmed' : null; }
    /** Captured financial proof needs review; an audited resume permits one fresh bounded observation. */
    public static function capturedChargeHeld(Operation $op): bool
    {
        return in_array($op->safe_code, ['actual_charge_changed', 'actual_cost_overrun'], true)
            && ($op->policy['renewal_execution']['reason'] ?? null) !== 'resumed'
            && RenewalAttempt::of($op)->readProof() !== null;
    }
    /** Saved facts only; the writer still checks current funding and authority under lock. */
    public static function resumeRefusal(Operation $op, Clock $clock): ?string
    {
        try { if (!self::eligible($op,$clock)) { return 'No unresolved sealed renewal.'; } }
        catch (\Illuminate\Contracts\Encryption\DecryptException) { return 'No unresolved sealed renewal.'; }
        $history=$op->policy['renewal_resumptions']??[];
        return !is_array($history)||!array_is_list($history)||count($history)>=20 ? 'Renewal read resume limit reached.' : null;
    }
    private static function eligible(Operation $op, Clock $clock): bool
    {
        return $op->action === 'renew' && in_array($op->state, OperationEvent::UNCONFIRMED, true)
            && !Operations::claimLive($op, $clock->now()) && RenewalAttempt::of($op)->sealed();
    }
}
