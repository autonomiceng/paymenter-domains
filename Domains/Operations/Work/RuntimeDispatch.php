<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Work;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionAttempt, AcquisitionLane, AcquisitionResult, AcquisitionRetryProof, OperationClaims, OperationEvent, Operations,
};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    ContactProfileHold, ContactRecovery, ContactStepRetries, PriceHoldRetries,
};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\{ExecutionWindow, TransferPolling};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRetries;
/** Current operation facts govern each wake; unique jobs bound worker backlog. */
final readonly class RuntimeDispatch
{
    public function __construct(private Clock $clock) {}
    public static function matchesHolding(Operation $op, ?Domain $domain, ?Account $account): bool
    {
        return $domain && !$domain->adoptionPending() && $account
            && $account->account_fingerprint === $op->account_fingerprint && $domain->account_fingerprint === $op->account_fingerprint
            && $domain->authority_generation === $op->authority_generation;
    }
    public function current(Operation $op, ?Account $account = null): bool
    {
        $d=Domain::find($op->domain_id);$a=$account ?? Account::where('server_id',$op->server_id)->first();
        if ($d && $op->action === 'renew' && in_array($op->state, OperationEvent::CLAIMABLE, true) && RenewalCycles::registrarVirgin($op) && RenewalStop::adopted(RenewalStop::read($d))) { ObligationAlerts::record($d, 'operation_review', $this->clock->now()->getTimestamp(), (int) $op->id); return false; }
        if (self::matchesHolding($op, $d, $a)) { return true; }
        if($d){ObligationAlerts::record($d,'operation_review',$this->clock->now()->getTimestamp(),(int)$op->id);}return false;
    }
    public function enqueue(int $id): void
    {
        if($route=$this->route(Operation::findOrFail($id),false)){DB::afterCommit(static fn()=>RunOperation::dispatch($id,$route[1]));}
    }

    /** Both wakes and deliveries classify current authority and inputs; only delivery readmits a renewal. */
    public function route(Operation $op,bool $delivered,?RuntimePorts $ports=null): ?array
    {
        // Nothing is claimed while the registrar refuses the login or does not answer, so every request keeps its tries and money until it works.
        if(!($account=Account::where('server_id',$op->server_id)->first())||AccountReadBudget::loginRefused((int)$op->server_id)||AccountReadBudget::down((int)$op->server_id)){return null;}
        if(AcquisitionAttempt::key($op->action)!==null){
            if(!($route=$this->acquisition($op,$account,$delivered,$ports))){return null;}
        }else{
            $retry=RenewalRetries::candidate($op);
            if(!$this->current($op,$account)||$op->state==='held'&&!ManagementEvidence::recoverable($op)&&!$retry
                ||!$account->processing_enabled&&!self::statusWork($op)){return null;}
            $route=[$delivered&&$retry?RenewalRetries::recover((int)$op->id,$this->clock):$op,null];
        }
        $handler=RuntimeCandidates::handler($route[0],$this->clock->now(),$account->processing_enabled,!$delivered);
        return $handler===null?null:[...$route,$handler];
    }

    /**
     * The scheduler and every delivered notification use the same current continuation and Orders gate.
     * The revision deduplicates queued wakes. Delivery rechecks the current continuation, including its due time.
     *
     * @return array{Operation, ?int}|null
     */
    public function acquisition(Operation $op, Account $account, bool $delivered, ?RuntimePorts $ports = null): ?array
    {
        $instant = $this->clock->now();
        $id = (int) $op->id;
        if (!$this->current($op, $account)) {
            if (BalanceRetries::pending($op)) { app(OperationClaims::class)->readmitBalance($id); }
            return null;
        }
        if (\Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits::candidate($op)
            && InvoiceMoney::status($op->invoice_id)==='paid') {
            $held=app(OperationClaims::class)->reviewPaid($id);
            $op->refresh();
            if ($held && $op->safe_code!=='contact_details_required') { return null; }
        }
        $recovering = Operations::expiredClaim($op, $instant)
            || AcquisitionRetryProof::interruptedHold($op,$instant) && !BalanceRetries::pending($op);
        if ($recovering && ExecutionWindow::pastTransferCutoff($op, $instant)) {
            app(OperationClaims::class)->holdUnclaimed($id, 'transfer_setup_review_required');
            return null;
        }
        if (!$account->processing_enabled) {
            $paidTest = $op->action === 'register' && $op->state === 'waiting'
                && InvoiceMoney::status($op->invoice_id) === 'paid'
                && RuntimeWork::paidRegistrationEnabled($account);
            if ($recovering || $paidTest || $op->state === 'queued' && Operations::unclaimed($op)
                && ($op->acquisitionAttemptFacts() || BalanceRetries::active($op))) {
                app(OperationClaims::class)->holdUnclaimed($id, 'processing');
                return null;
            }
            return self::statusWork($op) ? [$op, null] : null;
        }
        // Recovery can change the operation before execution resolves its own current runtime.
        if ($recovering && !($ports ?? app(RuntimePorts::class))->accepted($account)) {
            app(OperationClaims::class)->holdUnclaimed($id, 'write_disabled');
            return null;
        }
        if ($op->state === 'held' && $op->safe_code === 'contact_details_required') {
            ContactRecovery::retryAccount($id, $this->clock);
            $op->refresh();
        }
        if ($op->state === 'held' && AcquisitionRetryProof::ordersOffHold($op,$instant)) {
            if (!app(OperationClaims::class)->readmitOrdersOff($id)) { return null; }
            $op->refresh();
        }
        if (self::statusWork($op) || $op->completed_at !== null) { return [$op, null]; }
        $continuation = AcquisitionResult::continuation($op);
        if (FundsWaits::deadlinePassed($continuation?->deadlineAt, $instant)) { return null; }
        $lane = $continuation?->lane;
        if ($op->state === 'held') {
            if (in_array($lane, [AcquisitionLane::BalanceWait, AcquisitionLane::ContactWait, AcquisitionLane::PriceWait], true)) {
                if (!$continuation->due($instant)) { return null; }
                if ($lane === AcquisitionLane::BalanceWait && !$delivered) { return [$op, (int) $op->transition_revision]; }
                $readmitted = match ($lane) {
                    AcquisitionLane::BalanceWait => app(OperationClaims::class)->readmitBalance($id),
                    AcquisitionLane::ContactWait => ContactStepRetries::readmit($id, $this->clock),
                    AcquisitionLane::PriceWait => PriceHoldRetries::readmit($id, $this->clock),
                };
                if (!$readmitted || !($ready = $op->fresh()) || $ready->state !== 'queued') { return null; }
                $admitted = AcquisitionResult::continuation($ready);
                if (!in_array($admitted?->lane, [AcquisitionLane::Purchase, AcquisitionLane::BalancePurchase], true)) { return null; }
                return [$ready, (int) $ready->transition_revision];
            }
            if (!AcquisitionRetryProof::localRecovery($op, $instant)
                && !ContactProfileHold::forReadmission($op, $instant) && !TransferPolling::applies($op)) { return null; }
        }
        if ($lane === AcquisitionLane::FundsWait) { return null; }
        return [$op, $lane === null ? null : (int) $op->transition_revision];
    }

    private static function statusWork(Operation $op): bool
    {
        return in_array($op->state, OperationEvent::UNCONFIRMED, true) || Operations::worker($op) !== null || TransferPolling::applies($op);
    }
}
