<?php
// Enom444f31c shared refresh semantics; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
use Paymenter\Extensions\Servers\Domains\Management\Records\{GlueDiscoveryLimit, GlueRecords, OwnerRecords, RecordInventory};
use Paymenter\Extensions\Servers\Domains\Holding\{History\RegistrarChanges, Retention\DepartureChecks};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementProgress,ManagementRequest,OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, ReadDeferred, ReadFailed, ReadFailure, ReadRefusal};
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{CallConsumer,Profiles,RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, AttemptEvidence, RequestBudget, RequestContext, RequestOrigin, TransferStatus};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{RenewalOwnership, RenewalRedemption};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
/** Read-only refresh. The financial reconciliation/completion services are never called. */
final class DomainObservation
{
    private const EDIT_SECONDS=300;
    public const DEADLINE_REACHED='Observation deadline reached.';
    public const NAME_CHANGED='Observation name changed.';
    public const UNAVAILABLE='Observation unavailable.';
    public function __construct(private readonly AccountBindings $bindings, private readonly Clock $clock, private readonly ReadLimiter $budget, private readonly ?OwnerPorts $records=null, private readonly ?\Closure $recordGate=null, private readonly ?\Closure $observationReader=null) {}
    /** A core-only observer cannot fill record inventory; do not repeatedly wake it for missing families. */
    public function readsRecords(): bool { return $this->records!==null||$this->observationReader!==null; }
    public function run(int $id, ?int $generation=null, ?string $fingerprint=null, bool $readRecords=true, ?\Closure $current=null, ?\Closure $completion=null, ?\Closure $attempted=null, bool $scheduled=false, ?\Closure $refused=null, int $turnLimit=AccountReadBudget::SCHEDULED_LIMIT): string
    {
        OperationClaims::outside(); if($current){$current();} $seed=Domain::findOrFail($id);
        if (($generation!==null&&$seed->authority_generation!==$generation)||($fingerprint!==null&&$seed->account_fingerprint!==$fingerprint)) { throw new ReadDeferred('Stale observation work.'); }
        [$binding,$stamp,$attempt,$seed,$sections,$recordOverflow,$recordEnabled,$recordProtected]=$this->lockedAuthority($seed,$readRecords,$current);
        $knownGlue=$sections['known_glue']??[];
        $credential=$current?$this->bindings->holdingCredentialRevision($binding):null;
        // Report only the configuration this attempt verified, never a later repaired configuration.
        if($attempted){$attempted($credential);}
        $wireGuard=$current?function()use($current,$binding,$credential):void {
            $current();
            if(!hash_equals($credential,$this->bindings->holdingCredentialRevision($binding))){throw new ReadDeferred('Observation credentials changed.');}
        }:null;
        if(!\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::room(250)){throw new ReadDeferred('Runtime turn budget.');}
        $budget=$scheduled && $this->budget instanceof AccountReadBudget ? $this->budget->restricted($turnLimit) : $this->budget;
        $ctx=new RequestContext($binding,$scheduled?CallConsumer::Holding:CallConsumer::Staff,RequestOrigin::Background,$this->clock->now()->modify('+250 seconds'),new RequestBudget(25),$this->clock,AccountReadBudget::reading($budget),stopOnReadFailure:true,readNameservers:true,current:$wireGuard,
            deferOnReservationLimit:true, observationName:$recordEnabled && $seed->status==='active' && !$recordOverflow ? $seed->domain : null,
            retainDiscovery:$scheduled && $recordEnabled && RegistrarRegistry::retainsDiscovery($binding->registrarKey) ? ObservationRecords::weekly($seed, $this->clock->now()) : [],
            observationCredential:$scheduled && empty($seed->observation['discovery_due']['contacts']) ? $credential : null);
        $records=null; $recordFailed=false; $deferred=false; $capabilities=null; $failedFamily=null;
        $recordHeld=ObservationRecords::held($seed) && !$readRecords;
        try { [$snapshot,$transfer,$failed,$failureCode,$failureDetail]=$this->registrarRead($seed,$binding,$attempt,$ctx,$current,$scheduled,$recordProtected); }
        catch (ReadRefusal $e) { if($refused){$refused($e);} throw $e; }
        // A failed primary read retains inventory; record failures retain successful domain facts.
        if (!$failed && $recordEnabled && $seed->status==='active' && !$recordOverflow && !$recordHeld) {
            $records=['glue'=>['state'=>'partial','records'=>$knownGlue]];
            if ($snapshot?->owned===true) {
                try {
                    if($current){$current();}
                    // A runtime without its own observation reader discovers through its management port and names no expected families.
                    $dedicated=($this->observationReader)?->__invoke($binding);
                    $port=$dedicated??$this->records?->forDomain($seed);
                    if (!$port instanceof \Paymenter\Extensions\Servers\Domains\Contracts\ObservationReader || !$port->bindsTo($binding)) { throw new \DomainException('Observation reader binding changed.'); }
                    if ($dedicated!==null) { $capabilities=$port->observationCapabilities(); }
                    if (Profiles::of($binding->registrarKey)?->glueByHost) { $knownGlue=GlueRecords::known($seed,$knownGlue,$snapshot?->nameservers?->nameservers??[]); }
                    $r=new ManagementRequest($binding,'observation:'.$seed->id,$seed->domain,'discovery',['nameservers'=>$snapshot->nameservers?->nameservers??[]],$seed->provider_domain_id,domainId:(int)$seed->id);
                    if ($scheduled) { $ctx->readsFor(CallConsumer::Discovery); }
                    $records = $port->discover($r, $ctx, $knownGlue);
                    // A family the current delegation does not use is not expected, so it never holds the domain.
                    foreach ($records['not_applicable']??[] as $kind) { if (isset($capabilities['families'][$kind])) { $capabilities['families'][$kind]='unsupported'; } }
                    $failedFamily=$records['failed_family']??null;
                    if (isset($records['failure_code'])) { $failureCode=ReadFailure::safe($records['failure_code']); $failureDetail=$records['failure_detail']??null; }
                    if ($this->clock->now()>=$ctx->deadline) { throw new \DomainException(self::DEADLINE_REACHED); }
                } catch (ReadRefusal $e) { if($refused){$refused($e);} $records=null; $deferred=true; }
                catch (GlueDiscoveryLimit) { $records=null; $recordOverflow=true; }
                catch (\Throwable $error) { $records=['glue'=>['state'=>'partial','records'=>$knownGlue]]; $recordFailed=true; $failureCode=ReadFailure::code($error); $failureDetail=ReadFailure::detail($error); }
            }
        }
        $code=FreshTransaction::run(function () use ($seed,$binding,$stamp,$snapshot,$transfer,$records,$failed,$recordFailed,$deferred,$recordOverflow,$recordHeld,$recordEnabled,$readRecords,$failureCode,$failureDetail,$current,$credential,$capabilities,$failedFamily): string {
            $l=HoldingLocks::take($seed,beforeCatalogue:$current); $this->available($l); $this->bindings->requireReadableLocked($l['server'],$l['account']);
            $binding->requireMatch(AccountBindings::binding($l['account']));
            if($current&&!hash_equals($credential,$this->bindings->holdingCredentialRevision($binding))){throw new ReadDeferred('Observation credentials changed.');}
            if ($stamp!==$l['stamp']) { throw new ReadDeferred('Observation authority changed.'); }
            if ($recordEnabled && $this->recordGate && !($this->recordGate)($l)) { throw new ReadDeferred('Record processing authority changed.'); }
            RenewalOwnership::retainAbsence($l['domain'],$this->clock->now(),$failed&&$failureCode==='domain_not_in_account');
            if ($records!==null && count($records['glue']['records']??[])>GlueDiscoveryLimit::HOSTS) { $records=null; $recordOverflow=true; }
            if ($records!==null) {
                try { ObservationRecords::save($l['domain'],$records,$this->clock->now(),$capabilities); }
                catch (\DomainException $error) { $records=null;$recordFailed=true;$failureCode=ReadFailure::code($error);$failureDetail=ReadFailure::detail($error); }
            }
            if ($snapshot || $transfer!==TransferStatus::Unknown) {
                RenewalOwnership::observe($l['domain'],$snapshot,$this->clock->now()); RenewalRedemption::observe($l['domain'],$snapshot);
                ObservationProjection::save($l['domain'],$snapshot,$transfer,$this->clock->now(),$records['verification']??null);
                ReadNotices::clear($l['domain'],ReadNotices::LOOKUP_FAILED);
                // A records read in this run settles the failure itself: complete clears it, incomplete keeps it with the family hold.
                // A deferred or overflowed records read proves nothing, so the failure stays for the next read.
                if (!$failed&&$snapshot?->owned===true&&$records===null&&!$recordFailed&&!$deferred&&!$recordOverflow) { ObservationRecords::confirmed($l['domain']); }
            }
            RegistrarChanges::record($l['domain'],$snapshot,$failed&&$failureCode==='domain_not_in_account',$l['operations'],$this->clock->now());
            $inventory=$records===null?null:ObservationRecords::current($l['domain'],$this->clock->now());
            $incomplete=$inventory===null?null:RecordInventory::firstIncomplete($inventory);
            $failedFamily??=$incomplete;
            if ($recordEnabled && !$recordHeld && ($recordOverflow || $recordFailed || ($records['glue']['read_failed']??false) || $incomplete!==null || ($records!==null && $inventory===null))) {
                ObservationRecords::hold($l['domain'],$recordOverflow?'child_host_limit':($snapshot?->owned===false?'ownership_drift':(($records['glue']['read_failed']??false)&&$failedFamily==='glue'?'glue_unavailable':(($records['dns']['caa']??false)&&$failedFamily==='dns'?'caa_unsupported':'records_unavailable'))),$this->clock->now(),$failureCode,$failedFamily,$failureDetail);
            }
            if ($failed) { ObservationRecords::failPrimary($l['domain'],$this->clock->now(),$failureCode,$failureDetail); return $failureCode; }
            if ($snapshot?->owned===false && in_array($l['domain']->status,Domain::REGISTERED,true)) { ObservationRecords::failPrimary($l['domain'],$this->clock->now(),'domain_not_in_account'); return 'domain_not_in_account'; }
            if ($deferred) { return 'read_deferred'; }
            $baseCode=$l['domain']->status==='transfer_pending'&&$transfer===TransferStatus::Pending?'healthy_pending':(in_array($l['domain']->status,Domain::REGISTERED,true)&&!($l['domain']->observation['drift']??true)?'refreshed':'unresolved');
            // A record gate must never hide drift, pending status or another unresolved core result.
            if ($baseCode==='refreshed' && $readRecords && $this->readsRecords() && !$recordEnabled) { return 'records_disabled'; }
            return $baseCode;
        });
        FreshTransaction::run(function()use($seed,$code):void { $d=HoldingLocks::take($seed)['domain'];
            if(ObservationRecords::identity($d)===ObservationRecords::identity($seed)){DepartureChecks::capture($d,$this->clock->now()->getTimestamp(),$code==='domain_not_in_account');} });
        // ReadFailure::detail excludes the provider response, any exception message and local paths.
        if ($failureCode==='read_exception' && $failureDetail!==null) {
            try { \Illuminate\Support\Facades\Log::warning('Domain read failed.', ['record'=>$id,'detail'=>$failureDetail]); }
            catch (\Throwable) { /* A logging problem cannot change the outcome of a read. */ }
        }
        $result=$completion ? $completion($code,$wireGuard) : $code;
        $check=$records['verification']??$snapshot?->verification??[];
        if (!$failed && in_array(ContactCheck::of($check),[ContactCheck::Scheduled,ContactCheck::Suspended],true)) {
            (new Reminders($this->clock,$this->bindings))->check($id,contactOnly:true);
        }
        return $result;
    }
    /** Only the registrar's dormant lists. Never advance the domain refresh or clear unrelated holds. */
    public function savedDns(Domain $d,CallConsumer $consumer,bool $fresh=false): void
    {
        OperationClaims::outside();
        [$binding,$stamp,,$seed,$sections,,$enabled]=$this->lockedAuthority($d,true,null);
        if (!$enabled || $seed->status!=='active' || !Profiles::of($seed->registrar_key)?->readsSavedDnsOnEdit || RegistrationDns::registrarDns($seed)!==false
            || !($port=$this->records?->forDomain($seed))) { throw new ReadDeferred(self::UNAVAILABLE); }
        if (!$fresh && $this->recentLists($seed,$sections)) { $d->refresh(); return; }
        $ctx=new RequestContext($binding,$consumer,RequestOrigin::Interactive,$this->clock->now()->modify('+15 seconds'),
            new RequestBudget(3),$this->clock,AccountReadBudget::reading($this->budget),stopOnReadFailure:true,deferOnReservationLimit:true);
        $request=new ManagementRequest($binding,'saved-dns:'.$seed->id,$seed->domain,'saved_dns',[],$seed->provider_domain_id,domainId:(int)$seed->id);
        // Even an unsuccessful check supersedes the previous lists, under the same authority checks.
        $failure=null;
        try { $lists=$port->discover($request,$ctx); }
        catch (\Throwable $error) { $failure=$error;$lists=[]; }
        $lists+=['dns'=>[],'srv'=>[]];
        FreshTransaction::run(function()use($seed,$stamp,$binding,$port,$lists){
            $l=HoldingLocks::take($seed);$this->available($l);$this->bindings->requireReadableLocked($l['server'],$l['account']);
            $binding->requireMatch(AccountBindings::binding($l['account']));
            if ($stamp!==$l['stamp'] || $this->recordGate&&!($this->recordGate)($l)
                || RegistrationDns::registrarDns($l['domain'])!==false) { throw new ReadDeferred('Observation authority changed.'); }
            ObservationRecords::saveLists($l['domain'],array_intersect_key($lists,['dns'=>true,'srv'=>true]),$this->clock->now(),$port->observationCapabilities());
        });
        $d->refresh();
        if ($failure) { throw $failure; }
        if (($lists['dns']['state']??null)!=='complete' && ($lists['srv']['state']??null)!=='complete') { throw new ReadDeferred(self::UNAVAILABLE); }
    }
    /** Only a complete pair opens both editors. A later save supplies its confirmed list without renewing the pair. */
    public function recentLists(Domain $d,?array $sections=null): bool
    {
        $at=ObservationRecords::savedDnsTime($d);
        $now=$this->clock->now()->getTimestamp();
        if ($at===null || $at>$now || $now-$at>=self::EDIT_SECONDS) { return false; }
        $lists=OwnerRecords::forDomain($d,$sections);
        if (!isset($lists['dns'],$lists['srv'])) { return false; }
        $change=ManagementProgress::for($d)['dns']??null;
        if (!empty($change['unreadable'])) { return false; }
        // A failed save can mean that the preimage changed. Require a later read before reusing it.
        if (!isset($change['outcome'])) { return true; }
        $failed=$d->operations()->find($change['id']);
        return $failed?->completed_at && $failed->completed_at->getTimestamp()<$at;
    }
    /** Under the holding locks: the binding and stamp this read works under, the transfer attempt to reconcile, and which records it may read. */
    private function lockedAuthority(Domain $seed, bool $readRecords, ?\Closure $current): array
    {
        return FreshTransaction::run(function () use ($seed,$readRecords,$current): array {
            $l=HoldingLocks::take($seed,beforeCatalogue:$current); $this->available($l); $this->bindings->requireReadableLocked($l['server'],$l['account']);
            if (ObservationRecords::identity($seed)!==ObservationRecords::identity($l['domain'])) { throw new ReadDeferred('Stale observation work.'); }
            $binding=AccountBindings::binding($l['account']); $attempt=null;
            if ($l['domain']->status==='transfer_pending') {
                $op=$l['operations']->first(fn($o)=>$o->action==='transfer'&&$o->authority_generation===$l['domain']->authority_generation&&in_array($o->state,OperationEvent::SENT,true)&&$o->acquisitionAttempt()?->sealed());
                if ($op) { $attempt=ReconciliationEvidence::attempt($op,$l['domain'],$binding); }
            }
            $recordProtected=$this->readsRecords() && (!$this->recordGate || ($this->recordGate)($l));
            $recordEnabled=$readRecords && $recordProtected;
            $sections=$recordEnabled ? ObservationProjection::sections($l['domain']) : [];
            $recordOverflow=count($sections['known_glue']??[])>GlueDiscoveryLimit::HOSTS;
            return [$binding,$l['stamp'],$attempt,$l['domain'],$sections,$recordOverflow,$recordEnabled,$recordProtected];
        });
    }
    /** What the registrar reports for the domain now, or the read failure the save step records for a registered domain. */
    private function registrarRead(Domain $seed, AccountBinding $binding, ?AttemptEvidence $attempt, RequestContext $ctx, ?\Closure $current, bool $scheduled, bool $recordProtected): array
    {
        $snapshot=null; $transfer=TransferStatus::Unknown; $failed=false; $failureCode=null; $failureDetail=null;
        try {
            if($current){$current();}
            $reader=$this->bindings->reader($binding->serverId);
            if ($attempt) {
                $result=$reader->reconcile($attempt,$ctx); $result->requireAttempt($attempt); $facts=$result->result()->evidence();
                $snapshot=$facts->domain; $transfer=$facts->transfer;
            } else { $result=$reader->readDomain($seed->domain,$ctx); $binding->requireMatch($result->binding); $snapshot=$result->evidence()->domain; }
            if ($snapshot) { $binding->requireMatch($snapshot->binding); if ($snapshot->name!==$seed->domain) { throw new \DomainException(self::NAME_CHANGED); } }
            if ($this->clock->now()>=$ctx->deadline) { throw new \DomainException(self::DEADLINE_REACHED); }
            if (!$snapshot&&$transfer===TransferStatus::Unknown) { throw new \DomainException(self::UNAVAILABLE); }
        } catch (\Throwable $e) {
            // Our daily limit and other local refusals wait. A NameSilo safety refusal is a failed read.
            if ($e instanceof CallRefused && $e->checkReason()==='read_limit') { $e=new ReadFailed; }
            if ($e instanceof ReadRefusal) { throw $e; }
            $failureCode=ReadFailure::code($e); $failureDetail=ReadFailure::detail($e);
            if (!in_array($seed->status,Domain::REGISTERED,true)||(!$recordProtected&&$failureCode!=='domain_not_in_account')) { throw $e; }
            $snapshot=null; $transfer=TransferStatus::Unknown; $failed=true;
        }
        return [$snapshot,$transfer,$failed,$failureCode,$failureDetail];
    }
    /** Observation must yield before it can invalidate a live management/financial grant. */
    private function available(array $locked): void
    {
        if (!ObservationEligibility::allows($locked['domain'],$locked['operations'])) { throw new ReadDeferred('Acquisition not submitted.'); }
        foreach ($locked['operations'] as $op) {
            if (Operations::claimLive($op,$this->clock->now())
                || ($op->state==='queued'&&$op->managementAttempt()?->claimed())) { throw new ReadDeferred('Holding authority busy.'); }
        }
    }
}
