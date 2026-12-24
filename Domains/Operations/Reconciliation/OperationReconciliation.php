<?php
// Enom 444f31c reconciliation-registration/provider-disposition; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Reconciliation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\BackgroundReads;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomBillZones, EnomTestCallLimit};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\{TransferFollowup, TransferPolling, TransferReadBudget};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{HistoryScan, PurchaseReadFact, ReadRefusal, StatusRead};
use Paymenter\Extensions\Servers\Domains\Data\{
    AttemptEvidence, Disposition, DriverResult, Evidence, RequestBudget, RequestContext, RequestOrigin, ResultReason, SendState, TransferStatus,
};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionAttempt, AcquisitionRetryProof, OperationClaims, OperationEvent, Operations, OperationWriter,
    PurchaseReadOutcome, ReadToken, Transition,
};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementCorrections;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferObservation;
/** Observation never replays a write. No rejection/refund can be inferred from an empty read. */
final class OperationReconciliation
{
    public const POLL_LIMIT=5;
    public const READ_SECONDS=250;
    private readonly OperationWriter $attempts;
    public function __construct(private readonly OperationClaims $claims, private readonly AccountBindings $bindings, private readonly Clock $clock)
    { $this->attempts = new OperationWriter($clock); }
    public function run(int $id): Operation
    {
        OperationClaims::outside();
        $op = Operation::findOrFail($id);
        if (!$this->eligible($op)) { return $op; }
        $check = new RegistrarCheck($this->clock);
        return $this->read($id, $check);
    }
    private function capture(int $id, RegistrarCheck $check): ?AcquisitionRead
    {
        OperationClaims::outside();
        return $this->claims->locked($id, function ($op, $domain, $all, $funding, $server, $account) use ($check): ?AcquisitionRead {
            if (!$this->eligible($op)) { return null; }
            $watch=TransferPolling::applies($op);$now=$this->clock->now()->getTimestamp();
            if ($this->reading($op)) { return null; }
            $check->capture($op);
            $manual=$watch&&($op->policy['reconciliation']['manual_check']??false);
            if($watch&&!TransferPolling::due($op,$now)){$check->deferred='scheduled';return null;}
            $followup = $watch && !$manual && ($op->policy['reconciliation']['final_check'] ?? null) === 'done';
            $this->unresolved($op);
            // Eloquent's UPDATE can advance updated_at beyond the model's timestamp.
            // Capture persisted values under these locks before reading the provider.
            $op->refresh();
            try {
                $sealed = AcquisitionAttempt::of((int) $op->id, $op->action, true);
                if (!$sealed?->sealed() || $sealed->facts->sendState === SendState::DefinitelyUnsent
                    || $sealed->facts->requestDigest !== $sealed->digest()) {
                    $this->unresolved($op, RegistrarCheck::ADOPTION_REFUSED);
                    $check->adoptionRefused = true;
                    return null;
                }
                $binding = $this->authority($op, $domain, $all, $funding, $server, $account, $followup);
                $attempt = ReconciliationEvidence::attempt($op, $domain, $binding);
                if (HistoryResumption::apply($op, $attempt, $this->clock->now())) { $op->refresh(); }
                if ($check->deferHistory($op, $attempt)) { return null; }
                if (RegistrarCheck::lostReply($op, $attempt, $this->clock->now())) {
                    $check->answer = RegistrarCheck::answerFacts($attempt, $sealed->facts->sealedAt);
                    // Enom can still read the domain before staff ask for a case; NameSilo waits for its answer.
                    if (!RegistrarCheck::readBeforeAnswer($attempt->binding->registrarKey)) { return null; }
                }
                if (($op->policy['reconciliation']['polls'] ?? 0) >= self::POLL_LIMIT && !TransferPolling::expected($op) && !$manual && !($watch&&TransferPolling::expired($op,$now))) {
                    // The order history could not confirm a lost reply within the read limit, so only the registrar's answer can settle it.
                    if ($op->action !== 'transfer' && $attempt->replyLost()) { $check->answer = RegistrarCheck::answerFacts($attempt, $sealed->facts->sealedAt); }
                    return null;
                }
                $requestedNameservers = AcquisitionRead::requestedNameservers($op);
                $deadline = $now + self::READ_SECONDS;
                if ($watch && !$manual) {
                    $deadline = min($deadline, TransferPolling::cutoff($op) ?? throw new \DomainException('Missing sealed transfer cutoff.'));
                }
                $until = new \DateTimeImmutable('@'.$deadline);
                if ($deadline <= $now || $sealed->facts->reading($this->clock->now())) { return null; }
                if ($watch) { TransferPolling::reserve($op, $now); $op->refresh(); }
                $contract = self::contract($attempt);
                $mode = $followup ? StatusRead::Overdue
                    : ($watch && TransferPolling::light($op, $now) ? StatusRead::Poll : StatusRead::Full);
                $read = $this->attempts->openRead($sealed->facts->token, $until);
                if (!$read instanceof ReadToken) { $check->discard(); return null; }
            } catch (\PDOException $error) { throw $error; } catch (\Throwable) {
                if($watch){$p=$op->policy;$p['reconciliation']['staff_alert']=true;$p['reconciliation']['reason']='transfer_authority_changed';if(TransferPolling::expired($op,$now)){$p['reconciliation']['final_check']='done';}Operations::apply($op, OperationEvent::Review, ['policy'=>$p]);}
                return null;
            }
            if (!$watch) { $check->book($op); $op->refresh(); }
            return new AcquisitionRead($attempt, AcquisitionRead::stamp($op, $domain), $contract, $requestedNameservers, $watch, $mode, $until, $read);
        });
    }

    private function read(int $id, RegistrarCheck $check): Operation
    {
        $capture = $this->capture($id, $check);
        if (!$capture) { return $check->finish(Operation::findOrFail($id)); }
        $read = $capture->token;
        try {
            return $check->finish($this->readCaptured($id, $check, $capture), $read);
        } catch (\Throwable $error) {
            // Our own database stopped this transfer check before it sent anything. As after a refused read, it gives its turn back.
            if ($error instanceof \PDOException && $capture->watch && !$check->context?->exchanges()) { $this->deferred($id, $capture->stamp, true, $capture->overdue(), $read); }
            FreshTransaction::run(function () use ($id, $read): void {
                Operation::whereKey($id)->lockForUpdate()->firstOrFail();
                $this->attempts->closeRead($read, PurchaseReadOutcome::Interrupted);
            });
            throw $error;
        }
    }

    private function exchange(AcquisitionRead $read, RegistrarCheck $check): Evidence
    {
        $attempt = $read->attempt;
        $runtime = Runtime::limiter();
        $limiter = $read->watch ? new TransferReadBudget($this->clock, $runtime) : $runtime;
        $context = $check->context = new RequestContext($attempt->binding, RequestOrigin::Background, $read->until,
            new RequestBudget(25), $this->clock, $limiter, deferOnReservationLimit: $read->watch);
        $context->observePurchase(fn (PurchaseReadFact $fact) => $this->saveFact($read, $fact));
        $work = fn () => $this->bindings->reader($attempt->binding->serverId)->reconcile($attempt, $context, $read->mode);
        $result = $read->watch ? BackgroundReads::run($attempt->binding, $work) : $work();
        $result->requireAttempt($attempt);
        $facts = $result->result()->evidence();
        if ($sample = $facts->billZoneSample) { EnomBillZones::record($attempt->binding, $sample); }
        return $facts;
    }

    private function saveFact(AcquisitionRead $read, PurchaseReadFact $fact): void
    {
        try {
            if ($this->attempts->mergePurchaseEvidence($read->token, $read->attempt, $fact, $this->clock->now()) !== Transition::Applied) {
                throw new \DomainException('Purchase seal changed.');
            }
        } catch (\Throwable $error) {
            throw new PurchaseEvidenceFailed('Purchase evidence was not saved.', previous: $error);
        }
    }

    private function readCaptured(int $id, RegistrarCheck $check, AcquisitionRead $read): Operation
    {
        $observed = new AcquisitionObservation();
        $callCapBlocked = false;
        try {
            $facts = $this->exchange($read, $check);
            if ($read->attempt->transferNumberLost() && $facts->transferReference !== null) {
                if ($found = $this->keepFound($id, $read, $facts->transferReference)) {
                    $read = $found; $this->saveFact($read, PurchaseReadFact::transfer($facts->transfer, $facts->transferReference));
                } else { $facts = new Evidence(); }
            }
            // Scan progress is reusable after the deadline. Positive proof still needs an in-time read.
            $now = $this->clock->now();
            $observed = $now < $read->until ? AcquisitionObservation::from($read, $facts, $now)
                : new AcquisitionObservation($facts->historyScan);
            if ($now < $read->until) { $check->observe($read->attempt, $facts, $observed->proof !== null); }
        } catch (ReadRefusal $error) {
            $callCapBlocked = $error instanceof EnomTestCallLimit;
            $check->deferred = !$callCapBlocked ? 'read_limit' : ($error->reason === 'send_guard' ? 'send_guard' : 'send_limit');
            if ($read->watch) {
                $noWire = ($check->context?->exchanges() ?? 0) === 0;
                return $this->deferred($id, $read->stamp, $noWire, $read->overdue(), $read->token);
            }
            if (!$callCapBlocked) { return Operation::findOrFail($id); }
        } catch (PurchaseEvidenceFailed) {
            $check->readOutcome = PurchaseReadOutcome::Interrupted;
            $check->discard();
            return Operation::findOrFail($id);
        } catch (\PDOException $error) { throw $error; } catch (\Throwable $error) {
            $check->readOutcome = PurchaseReadOutcome::Interrupted; $check->failed($error);
        }
        $readStarted = !$read->watch || ($check->context?->exchanges() ?? 0) > 0;
        return $observed->covered ? $this->finishObserved($id, $read, $observed, $check, $readStarted)
            : $this->finishUnavailable($id, $read, $observed, $check, $readStarted, $callCapBlocked);
    }

    /** Saves a number this read found where the lost reply would have put it, unless another request for the name has it. */
    private function keepFound(int $id, AcquisitionRead $read, string $number): ?AcquisitionRead
    {
        return $this->claims->locked($id, function ($op, $domain) use ($read, $number): ?AcquisitionRead {
            if (!$this->matchesRead($op, $domain, $read->stamp, $read->token) || Operation::where(['action' => 'transfer', 'registrar_key' => $op->registrar_key])
                ->whereHas('domain', fn ($q) => $q->where('domain', $domain->domain))->get()
                ->contains(fn ($other) => ($other->acquisitionAttempt()?->reply()['evidence']['evidence']['transferReference'] ?? null) === $number)) { return null; }
            $this->attempts->recordFoundReply($read->token->attempt, OperationClaims::replyFacts(new DriverResult($read->attempt->binding, Disposition::Pending,
                SendState::Sent, ResultReason::Processing, new Evidence(transfer: TransferStatus::Pending, transferReference: $number))));
            return new AcquisitionRead(...[...get_object_vars($read), 'attempt' => $read->attempt->withTransferReference($number)]);
        });
    }

    private function finishUnavailable(int $id, AcquisitionRead $read, AcquisitionObservation $observed, RegistrarCheck $check,
        bool $readStarted, bool $callCapBlocked): Operation
    {
        $attempt = $read->attempt;
        $scan = $observed->scan;
        // An order history read of a lost reply counts toward the read limit even when it cannot confirm the order.
        $historyRead=!$callCapBlocked&&$attempt->query->action->value!=='transfer'&&$attempt->replyLost()
            &&($attempt->historyAcceptance?->covers($attempt,$this->clock->now())??false)&&($check->context?->exchanges()??0)>0;
        return $this->claims->locked($id, function ($op, $domain) use ($read, $readStarted, $historyRead, $attempt, $check, $scan, $callCapBlocked): Operation {
            if (!$this->matchesRead($op, $domain, $read->stamp, $read->token, $scan)) { return $op; }
            if ($callCapBlocked) {
                $policy = $op->policy;
                $policy['reconciliation']['staff_alert'] = true;
                $reason = $policy['reconciliation']['reason'] = $check->deferred === 'send_guard' ? 'enom_test_reconciliation_send_guard'
                    : ($op->action === 'transfer' ? 'enom_test_transfer_reconciliation_call_cap' : 'enom_test_reconciliation_call_cap');
                Operations::apply($op, OperationEvent::Note, ['policy' => $policy, 'safe_code' => $reason]); return $op;
            }
            $policy=TransferPolling::finished($op->policy,$readStarted); $reason=$op->safe_code;
            if ($read->watch && $readStarted) {
                $result = $read->overdue() && ($check->context?->completedReads() ?? 0) > 0 ? 'unknown' : 'unavailable';
                $policy = TransferFollowup::record($op, $policy, $this->clock->now()->getTimestamp(), $result);
            }
            if($scan){$policy['history_scan']=$scan->saved();}
            // Every completed history read counts; a scan that resolved more orders runs its next check sooner.
            if($historyRead){
                $policy['reconciliation']['polls']=($policy['reconciliation']['polls']??0)+1;$check->counted=true;$check->continued=(bool)$scan?->progressed;
                $limit=$policy['reconciliation']['polls']>=self::POLL_LIMIT;
                $policy['reconciliation']['reason']=$limit?'poll_limit_reached':'original_attempt_unresolved';
                if($limit){$check->answer = RegistrarCheck::answerFacts($attempt, $op->acquisitionAttempt()->facts->sealedAt);}
            }
            if($read->watch){$policy['reconciliation']['staff_alert']=true;$policy['reconciliation']['reason']=($policy['reconciliation']['final_check']??null)==='done'?'transfer_deadline_passed':'transfer_status_unavailable';}
            elseif(in_array($op->safe_code,['enom_test_reconciliation_call_cap','enom_test_transfer_reconciliation_call_cap','enom_test_reconciliation_send_guard'],true)){$policy['reconciliation']['reason']=$reason='reconciliation_required';}
            if($op->action==='transfer'){$policy['reconciliation']['read_failed']=true;}
            // A watched transfer whose status is unavailable waits for staff.
            Operations::apply($op, $read->watch ? OperationEvent::Review : OperationEvent::Note, ['policy'=>$policy, 'safe_code'=>$reason]);return $op;
        });
    }

    private function finishObserved(int $id, AcquisitionRead $read, AcquisitionObservation $observation, RegistrarCheck $check, bool $readStarted): Operation
    {
        return $this->claims->locked($id, function ($op, $domain, $all, $funding, $server, $account) use ($read, $observation, $check, $readStarted): Operation {
            $attempt = $read->attempt;
            $token = $read->token;
            if (!$this->matchesRead($op, $domain, $read->stamp, $token, $observation->scan)) { return $op; }
            try {
                $binding = $this->authority($op, $domain, $all, $funding, $server, $account, $read->overdue());
                $contract = self::contract(ReconciliationEvidence::attempt($op, $domain, $binding));
                $binding->requireMatch($attempt->binding);
            } catch (\PDOException $error) { throw $error; } catch (\Throwable) {
                if ($this->attempts->ownsRead($token) && TransferPolling::applies($op)){$p=TransferPolling::finished($op->policy,$readStarted);$p['reconciliation']['staff_alert']=true;$p['reconciliation']['reason']='transfer_authority_changed';Operations::apply($op, OperationEvent::Review, ['policy'=>$p]);}
                return $op;
            }
            if ($contract !== $read->contract || !$this->attempts->ownsRead($token)) { return $op; }
            $policy = TransferPolling::finished($op->policy,$readStarted); $policy['reconciliation']['polls'] = ($policy['reconciliation']['polls'] ?? 0) + 1; $check->counted = true;
            if ($observation->scan) { $policy['history_scan'] = $observation->scan->saved(); }
            $policy['reconciliation']['staff_alert']=true;
            if(in_array($op->safe_code,['enom_test_reconciliation_call_cap','enom_test_transfer_reconciliation_call_cap','enom_test_reconciliation_send_guard'],true)){Operations::apply($op, OperationEvent::Note, ['safe_code'=>'reconciliation_required']);}
            $transfer = $observation->transfer();
            if ($op->action === 'transfer' && TransferObservation::apply($op, $observation, $policy, $readStarted, $this->clock->now()->getTimestamp())) { return $op; }
            if (!$observation->proof && !$observation->chargeAnomaly && $op->action==='transfer' && $transfer===TransferStatus::Pending) {
                $expired=TransferPolling::expired($op,$this->clock->now()->getTimestamp());
                $policy['reconciliation']['reason']=$expired?'transfer_deadline_passed':'transfer_pending';
                $policy['reconciliation']['staff_alert']=$expired;
                Operations::apply($op, OperationEvent::Note, ['policy'=>$policy]);return $op;
            }
            if (!$observation->proof) {
                $policy['reconciliation']['reason'] = $op->action==='transfer' ? ($observation->chargeAnomaly?'transfer_charge_unexpected':($transfer===TransferStatus::Unknown?'transfer_status_unavailable':'transfer_completion_unconfirmed'))
                    : ($policy['reconciliation']['polls'] >= self::POLL_LIMIT ? 'poll_limit_reached' : 'original_attempt_unresolved');
                // A transfer read without proof waits for staff.
                if ($op->action === 'transfer') { Operations::apply($op, OperationEvent::Review, ['policy' => $policy]); } else { Operations::apply($op, OperationEvent::Note, ['policy' => $policy]); }
                return $op;
            }
            AcquisitionSettlement::complete($op, $domain, $funding, $read, $observation, $policy, $this->attempts, $this->clock->now());
            return $op;
        });
    }
    public function resume(int $id, string $reason, ?StaffOperationReview $review = null): Operation
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $reason)) { throw new \InvalidArgumentException('Safe resume reason required.'); }
        return $this->claims->locked($id, function ($op, $domain, $all, $funding, $server, $account, $staff) use ($reason, $review): Operation {
            $l=['domain'=>$domain,'operations'=>$all,'staff'=>$staff]; $review?->check($l);
            if (!$this->eligible($op)) { throw new \DomainException('No unresolved attempt.'); }
            $this->authority($op, $domain, $all, $funding, $server, $account);
            $now = $this->clock->now()->getTimestamp();
            if ($this->reading($op)) { return $op; }
            $policy = ($op->policy ?? []); $history = $policy['reconciliation_resumptions'] ?? [];
            if(TransferPolling::applies($op)&&($policy['reconciliation']['manual_check']??false)){return $op;}
            if ($review !== null && TransferPolling::followupScheduled($op, $now)) {
                throw new StaffReviewRefused('Automatic transfer checks are still scheduled.');
            }
            if (count($history) >= 20) { throw new \DomainException('Resume audit is full.'); }
            $resumption=['reason' => $reason, 'at' => $this->clock->now()->format(DATE_ATOM), 'prior_polls' => $policy['reconciliation']['polls'] ?? 0];
            if(TransferPolling::applies($op)){$policy['reconciliation']['manual_check']=true;$policy['reconciliation']['manual_resumption']=$resumption;$policy['reconciliation']['next_at']=0;}
            else{$policy['reconciliation_resumptions']=[...$history,$resumption];}
            $policy['reconciliation']['polls'] = 0; $policy['reconciliation']['reason'] = 'resumed';
            Operations::apply($op, OperationEvent::Note, ['policy' => $policy]); RegistrarCheck::resumed($op, $this->clock->now()->getTimestamp()); $review?->record($l); return $op;
        }, $review?->actorId);
    }
    /** Preserve transfer pacing once a provider exchange started. */
    private function deferred(int $id,string $stamp,bool $noWire,bool $followup, ReadToken $token): Operation
    {
        return $this->claims->locked($id,function($op,$domain)use($stamp,$noWire,$followup,$token):Operation {
            if (!$this->matchesRead($op, $domain, $stamp, $token)) { return $op; }
            $p=TransferPolling::defer($op->policy,$this->clock->now()->getTimestamp(),$noWire);$r=$p['reconciliation']??[];
            if ($followup && !$noWire) {
                $p = TransferFollowup::record($op, $p, $this->clock->now()->getTimestamp(), 'incomplete');
            }
            $ordinary=($r['reason']??null)==='transfer_read_deferred'
                || (($r['reason']??null)==='original_attempt_unresolved'&&($r['polls']??0)===0)
                || (TransferPolling::expected($op)&&($r['transfer_status']??null)==='pending');
            $overdue=TransferPolling::expired($op,$this->clock->now()->getTimestamp());
            if($ordinary||$overdue&&in_array($r['reason']??null,['transfer_deadline_passed','resumed'],true)){
                $p['reconciliation']['staff_alert']=$overdue;$p['reconciliation']['reason']=$overdue?'transfer_deadline_passed':'transfer_read_deferred';
            }
            Operations::apply($op, OperationEvent::Note, ['policy'=>$p]);return $op; // Preserve an existing anomaly or old-registrar action notice.
        });
    }
    private function reading(Operation $op): bool
    {
        $now = $this->clock->now();
        return $op->acquisitionAttemptFacts()?->reading($now) ?? false;
    }

    private function matchesRead(Operation $op, Domain $domain, string $stamp, ReadToken $token, ?HistoryScan $scan = null): bool
    {
        if (!$this->eligible($op) || AcquisitionRead::stamp($op, $domain) !== $stamp) { return false; }
        if ($this->attempts->ownsRead($token)) { return true; }
        if ($scan && $this->attempts->ownsRead($token, allowExpired: true)) {
            Operations::apply($op, OperationEvent::Note, ['policy' => [...$op->policy, 'history_scan' => $scan->saved()]]);
        }
        return false;
    }

    private function eligible(Operation $op): bool
    {
        if (!in_array($op->action, ['register', 'transfer'], true)) { return false; }
        if (Operations::expiredClaim($op, $this->clock->now())) { return false; }
        if (Operations::worker($op) !== null) { return Operations::claimEnded($op, $this->clock->now()); }
        return $op->state === 'uncertain' || ($op->state === 'pending' && ($op->action === 'transfer'
            || ($op->acquisitionAttempt()?->decision()['evidence']['registration']['financial_completion'] ?? null) === 'awaiting_unique_charge'));
    }
    private function unresolved(Operation $op, ?string $reason = null): void
    {
        $policy = $op->policy ?? [];
        if($reason === null && TransferPolling::applies($op)&&isset($policy['reconciliation'])){
            if(Operations::worker($op)!==null){Operations::apply($op, OperationEvent::Expire);}
            return;
        }
        $policy['reconciliation'] = [...($policy['reconciliation'] ?? []), 'polls' => $policy['reconciliation']['polls'] ?? 0,
            'staff_alert' => true, 'reason' => $reason ?? ($op->safe_code === 'transfer_needs_action' ? 'transfer_needs_action'
                : (($policy['reconciliation']['polls'] ?? 0) >= OperationReconciliation::POLL_LIMIT ? 'poll_limit_reached' : 'original_attempt_unresolved'))];
        if (Operations::worker($op) !== null) { Operations::apply($op, OperationEvent::Expire, ['policy' => $policy]); return; }
        Operations::apply($op, $reason !== null && $op->action === 'transfer' ? OperationEvent::Review : OperationEvent::Note, ['policy' => $policy, 'safe_code' => $op->safe_code ?: 'reconciliation_required']);
    }
    private function authority($op, $domain, $all, $funding, $server, $account, bool $followup = false)
    {
        $this->bindings->requireReadableLocked($server, $account); $binding = AccountBindings::binding($account);
        if ($domain->status !== ($op->action === 'transfer' ? 'transfer_pending' : 'registration_pending') || !$domain->billing_managed || $domain->reservation_name !== $domain->domain
            || $domain->provider_expires_at !== null || $domain->provider_domain_id !== null
            || $op->confirmed_expires_at !== null || $op->authority_generation !== $domain->authority_generation
            || $op->account_fingerprint !== $binding->fingerprint || $domain->account_fingerprint !== $binding->fingerprint
            || $op->registrar_key !== $binding->registrarKey || $domain->registrar_key !== $binding->registrarKey
            || (int) $op->server_id !== $binding->serverId || (int) $domain->server_id !== $binding->serverId
            || $all->contains(static fn ($other) => $other->id !== $op->id && !OperationTerminalProof::safe($other, $domain)
                && !ManagementCorrections::resolvedFor($other, $op, $domain))) {
            throw new \DomainException('Reconciliation authority changed.');
        }
        $paid = $funding->requireSent($op, $domain);
        if ($followup) { TransferFollowup::requireClaim($op, $domain, $paid); }
        return $binding;
    }
    private static function contract(AttemptEvidence $attempt): string { return json_encode($attempt->historyAcceptance, JSON_THROW_ON_ERROR); }
}
