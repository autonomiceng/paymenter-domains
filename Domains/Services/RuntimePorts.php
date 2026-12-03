<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Paymenter\Extensions\Servers\Domains\Money\Native\NativePaidHooks;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, ManagementProtocol, ObservationReader};
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionRetryProof;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{RegistrarFactories, RenewalWriter};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalCompletion, RenewalExecution};
/** Deployment-owned, account-bound executors. Absent acceptance is a hard refusal, never a sender fallback. */
final class RuntimePorts
{
    private array $factories=[];
    public const TYPES=['acquisition'=>AcquisitionPorts::class,'reconciliation'=>OperationReconciliation::class,
        'renewal'=>RenewalExecution::class,'renewal_writer'=>RenewalWriter::class,'renewal_completion'=>RenewalCompletion::class,
        'management'=>DomainManagement::class,'management_protocol'=>ManagementProtocol::class];
    public function register(string $fingerprint,\Closure $factory): void
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$fingerprint)||isset($this->factories[$fingerprint])){throw new \DomainException('Duplicate or invalid runtime binding.');}
        $this->factories[$fingerprint]=$factory;
    }
    public function registered(Account $account): bool
    {
        if(isset($this->factories[$account->account_fingerprint])){return true;}
        try { return RegistrarFactories::runtimeAvailable(AccountBindings::binding($account)); }
        catch (\Throwable) { return false; }
    }
    private function composition(Account|AccountBinding $subject): array
    {
        $binding = $subject instanceof Account ? AccountBindings::binding($subject) : $subject;
        $factory = $this->factories[$binding->fingerprint] ?? RegistrarFactories::runtimeFactory($binding);
        $ports=$factory($binding);
        foreach(self::TYPES as $key=>$type){if(!($ports[$key]??null) instanceof $type){throw new \DomainException('Incomplete runtime composition.');}}
        // Old deployment factories remain compatible; no new reader or sender is selected by default.
        $ports['observation_dedicated']=isset($ports['observation_reader']);
        $ports['observation_reader'] ??= $ports['management_protocol'];
        if (!$ports['observation_reader'] instanceof ObservationReader
            || !$ports['observation_reader']->bindsTo($binding)) { throw new \DomainException('Runtime observation binding changed.'); }
        $ports['acquisition']->requireBinding($binding);
        if(!$ports['management_protocol']->bindsTo($binding)){throw new \DomainException('Runtime management binding changed.');}
        return $ports;
    }
    public function accepted(Account $account): bool {try{$this->composition($account);return true;}catch(\Throwable){return false;}}
    public function recordDiscoveryAccepted(Account $account): bool
    { return $this->accepted($account)&&(isset($this->factories[$account->account_fingerprint])||(!TestCatalogue::testDeployment(AccountBindings::binding($account))&&!EnomLive::deployment(AccountBindings::binding($account)))||EnomTestManagement::accepted(AccountBindings::binding($account))); }
    /** Local composition and feature facts only; these never confer processing or provider acceptance. */
    public function acquisitionGates(Account $account): array
    {
        try { return $this->composition($account)['acquisition']->gates(); }
        catch (\Throwable) { return ['register'=>null,'transfer'=>null]; }
    }
    private function boundComposition(AccountBinding $expected): array
    {
        $binding = AccountBindings::binding(Account::where('server_id', $expected->serverId)->firstOrFail());
        $expected->requireMatch($binding);
        return $this->composition($binding);
    }
    public function management(AccountBinding $binding): ManagementProtocol
    { return $this->boundComposition($binding)['management_protocol']; }
    public function managementEngine(AccountBinding $binding): DomainManagement
    { return $this->boundComposition($binding)['management']; }
    public function observationReader(AccountBinding $binding): ObservationReader
    { return $this->boundComposition($binding)['observation_reader']; }
    /** The factory's own read-only observation port, or null so refresh keeps the legacy management read. */
    public function dedicatedObservationReader(AccountBinding $binding): ?ObservationReader
    { $ports=$this->boundComposition($binding);return $ports['observation_dedicated']?$ports['observation_reader']:null; }
    public function corrections(Domain $domain): void
    {
        $a=Account::where('server_id',$domain->server_id)->firstOrFail();
        if(!$a->processing_enabled||$a->account_fingerprint!==$domain->account_fingerprint){return;}
        $ports=$this->composition($a);$op=CorrectionWork::produce($domain,$ports['management'],$ports['management_protocol']);
        if($op){app(RuntimeDispatch::class)->enqueue((int)$op->id);}
    }
    public function operation(Operation $op, bool $skipUnavailable = false): void
    {
        if($op->state==='awaiting_payment'&&\App\Models\Invoice::whereKey($op->invoice_id)->value('status')!=='paid'){return;}
        if($op->action==='transfer'&&in_array($op->state,['awaiting_payment','awaiting_code','queued'],true)&&!TransferInputs::validCode($op->payload['epp']??null)){return;}
        $a=Account::where('server_id',$op->server_id)->firstOrFail();$d=Domain::findOrFail($op->domain_id);
        if($a->account_fingerprint!==$op->account_fingerprint||$d->authority_generation!==$op->authority_generation){throw new \DomainException('Runtime authority changed.');}
        try { $ports = $this->composition($a); }
        catch (\Throwable $error) {
            if ($skipUnavailable) { return; }
            throw $error;
        }
        if(isset($op->policy['management'])){
            if(in_array($op->state,['queued','awaiting_payment'],true)||ManagementEvidence::recoverable($op)){$ports['management']->run((int)$op->id,$ports['management_protocol'],\Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background);}
            elseif(in_array($op->state,['pending','uncertain','running'],true)){$ports['management']->reconcile((int)$op->id,$ports['management_protocol']);}
        }elseif($op->action==='renew'){
            if(in_array($op->state,['queued','awaiting_payment'],true)){$ports['renewal']->run((int)$op->id,$ports['renewal_writer']);}
            elseif(in_array($op->state,['pending','uncertain','running'],true)){$ports['renewal_completion']->run((int)$op->id);}
        }elseif(in_array($op->action,['register','transfer'],true)){
            $now = app(Clock::class)->now();
            if(in_array($op->state,['queued','awaiting_payment','awaiting_code'],true)
                ||AcquisitionRetryProof::expiredClaim($op,$now)
                ||$a->processing_enabled&&(AcquisitionRetryProof::localRecovery($op,$now)||ContactProfileHold::forReadmission($op,$now))){
                if($missing=NativePaidHooks::serviceMissing()){HookDiagnostics::deferred((int)$op->id,$missing);return;}
                $ports['acquisition']->execute((int)$op->id);
            }
            elseif(in_array($op->state,['pending','uncertain','running'],true)||TransferPolling::applies($op)){$ports['reconciliation']->run((int)$op->id);}
        }
    }
    /** The sole named attachment point for initial managed-record work; registration itself grants no account authority. */
    private ?\Closure $initialManagedRecordObservations=null;
    public function registerInitialManagedRecordObservations(\Closure $producer): void
    {if($this->initialManagedRecordObservations){throw new \LogicException('Initial managed-record producer already registered.');}$this->initialManagedRecordObservations=$producer;}
    public function initialManagedRecordProducer(): ?array
    {
        if ($this->initialManagedRecordObservations === null) { return null; }
        $reflection = new \ReflectionFunction($this->initialManagedRecordObservations);
        return [$reflection->getClosureScopeClass()?->getName(), $reflection->getName()];
    }
    public function initialManagedRecordObservations(): void {($this->initialManagedRecordObservations??static fn()=>null)();}
}
