<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Installation\Runtime;
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Money\Native\NativePaidHooks;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{CorrectionWork, DomainManagement};
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeCandidates, RuntimeDispatch};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, EnomTestManagement, LiveReservations, TestCatalogue,
};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\AcquisitionPorts;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, ManagementProtocol, ObservationReader};
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{RegistrarFactories, RenewalWriter};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalCompletion, RenewalExecution};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive;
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
        catch (\Exception) { return false; }
    }
    private function composition(Account|AccountBinding $subject): array
    {
        $binding = $subject instanceof Account ? AccountBindings::binding($subject) : $subject;
        $factory = $this->factories[$binding->fingerprint] ?? RegistrarFactories::runtimeFactory($binding);
        $ports=$factory($binding);
        foreach(self::TYPES as $key=>$type){if(!($ports[$key]??null) instanceof $type){throw new \DomainException('Incomplete runtime composition.');}}
        $observation=$ports['observation_reader']??$ports['management_protocol'];
        if (!$observation instanceof ObservationReader || !$observation->bindsTo($binding)) { throw new \DomainException('Runtime observation binding changed.'); }
        $ports['acquisition']->requireBinding($binding);
        if(!$ports['management_protocol']->bindsTo($binding)){throw new \DomainException('Runtime management binding changed.');}
        return $ports;
    }
    public function accepted(Account $account): bool { return $this->ready($account) !== null; }
    /** An account that isn't ready yet has no ports: every caller skips it and the next scan looks again. */
    private function ready(Account $account): ?array
    { try { return $this->composition($account); } catch (\PDOException $error) { throw $error; } catch (\Exception) { return null; } }
    public function recordDiscoveryAccepted(Account $account): bool
    { return $this->accepted($account)&&(isset($this->factories[$account->account_fingerprint])||(!TestCatalogue::testDeployment(AccountBindings::binding($account))&&!EnomLive::deployment(AccountBindings::binding($account)))||EnomTestManagement::accepted(AccountBindings::binding($account))); }
    /** Local composition and feature facts only; these never confer processing or provider acceptance. */
    public function acquisitionGates(Account $account): array
    {
        return AccountPageReads::get(__METHOD__, $account->server_id.':'.$account->account_fingerprint, function () use ($account): array {
            try { return $this->composition($account)['acquisition']->gates(); }
            catch (\Throwable) { return ['register'=>null,'transfer'=>null]; }
        });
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
    { $ports=$this->boundComposition($binding);return $ports['observation_reader']??$ports['management_protocol']; }
    /** The factory's own read-only observation port, or null so refresh discovers through the management port. */
    public function dedicatedObservationReader(AccountBinding $binding): ?ObservationReader
    { return $this->boundComposition($binding)['observation_reader']??null; }
    public function corrections(Domain $domain): void
    {
        $a=Account::where('server_id',$domain->server_id)->firstOrFail();
        if(!$a->processing_enabled||$a->account_fingerprint!==$domain->account_fingerprint){return;}
        if(!$ports=$this->ready($a)){return;}
        $op=CorrectionWork::produce($domain,$ports['management'],$ports['management_protocol']);
        if($op){app(RuntimeDispatch::class)->enqueue((int)$op->id);}
    }
    public function operation(Operation $op, ?string $handler = null): void
    {
        $a=Account::where('server_id',$op->server_id)->firstOrFail();$d=Domain::findOrFail($op->domain_id);
        if($a->account_fingerprint!==$op->account_fingerprint||$d->authority_generation!==$op->authority_generation){throw new \DomainException('Runtime authority changed.');}
        $handler??=RuntimeCandidates::handler($op,app(Clock::class)->now(),$a->processing_enabled);
        if($handler===null||!$ports=$this->ready($a)){return;}
        $id=(int)$op->id;
        $correction = $op->policy['management']['correction'] ?? null;
        $action = $correction === null ? $op->action
            : Operation::where('domain_id', $op->domain_id)->where('operation_key', $correction)->value('action');
        $consumer = \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer::operation($action ?? $op->action);
        LiveReservations::forConsumer($consumer, static function () use ($handler, $id, $ports): void {
            switch($handler){
                case 'management': $ports['management']->run($id,$ports['management_protocol'],\Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background); break;
                case 'management_read': $ports['management']->reconcile($id,$ports['management_protocol']); break;
                case 'renewal': $ports['renewal']->run($id,$ports['renewal_writer']); break;
                case 'renewal_completion': $ports['renewal_completion']->run($id); break;
                case 'acquisition':
                    if($missing=NativePaidHooks::serviceMissing()){HookDiagnostics::deferred($id,$missing);return;}
                    $ports['acquisition']->execute($id); break;
                case 'reconciliation': $ports['reconciliation']->run($id); break;
            }
        });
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
    public function initialManagedRecordObservations(?string $producer=null): void {($this->initialManagedRecordObservations??static fn()=>null)($producer);}
}
