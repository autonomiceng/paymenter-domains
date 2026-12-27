<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Capabilities, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomSendRefused, EnomWriteSend};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, ReadDeferred, ReadFailed};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Profiles, RegistrarFactories};
use Paymenter\Extensions\Servers\Domains\Registrars\SendFailure;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ChangeRequest, DomainManagement, ManagementRequest, ManagementResult};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
/** Named capability port. No default exchange, public command execution, purchase or retry path. */
abstract class ManagementProtocol implements ObservationReader
{
    /** The DNS records at the registrar changed since they were read, so nothing was sent. */
    public const DNS_CHANGED='DNS records changed.';
    public const TRANSPORT_UNAVAILABLE='Management transport unavailable.';
    public const RESPONSE_UNAVAILABLE='Management response unavailable.';
    private readonly \SensitiveParameterValue $exchange;
    private ?WriteReservation $reservation=null;
    final public function useReservation(WriteReservation $reservation): void
    {if($this->reservation||!Profiles::of($this->binding->registrarKey)?->reservesSends||!$reservation->bindsTo($this->binding)){throw new \LogicException('Reservation binding unavailable.');}$this->reservation=$reservation;}
    /** Reserved NameSilo writes require the batch route, including work started after the response. */
    final public function afterResponseOrigin(): RequestOrigin
    { return $this->reservation ? RequestOrigin::Background : RequestOrigin::Interactive; }
    final public function withinReservation(Operation $op,\Closure $work): mixed
    {
        if (!$this->reservation) { return $this->withinProviderReservation($op, $work); }
        if (!$this->matchesOperation($op)) { throw new WriteHeld('write_acceptance_required'); }
        $entered=false;
        try{return $this->reservation->run('management',(int)$op->id,function()use(&$entered,$work){$entered=true;return $work(0);});}
        catch(\Throwable $e){if($entered||$e instanceof \PDOException){throw $e;}throw new WriteHeld('write_acceptance_required');}
    }
    protected function withinProviderReservation(Operation $op, \Closure $work): mixed { return $work(0); }
    final protected function matchesOperation(Operation $op): bool
    {
        return ChangeRequest::is($op) && $op->registrar_key === $this->binding->registrarKey
            && $op->server_id === $this->binding->serverId && $op->account_fingerprint === $this->binding->fingerprint;
    }
    final public function sendRefusal(Operation $op, AccountBinding $current, bool $sealed, \Throwable $error, int $generation): ?string
    {
        if (!$this->bindsTo($current) || !$this->matchesOperation($op)) { return null; }
        if (!$sealed) { return $this->preparationRefusal($generation); }
        return $op->funding_basis === 'non_billable_management' && RegistrarFactories::unsent($this->binding, $this->reservation, 'management', (int)$op->id, $error)
            ? ($this->reservation ? 'unsent' : 'test_capacity') : null;
    }
    protected function preparationRefusal(int $generation): ?string { return null; }
    final public static function refusalCause(\Throwable $error): string { return $error instanceof EnomSendRefused ? $error->reason : 'send_check'; }

    private ?ManagementRequest $active = null;
    private ?RequestContext $context = null;
    private ?DomainManagement $engine = null;
    private bool $sent = false;
    protected array $preparedRecords = [];
    final public function preparedRecords(): array { $facts=$this->preparedRecords; $this->preparedRecords=[]; return $facts; }
    public function __construct(protected readonly AccountBinding $binding, #[\SensitiveParameter] \Closure $exchange)
    { $this->exchange = new \SensitiveParameterValue($exchange); }
    final public function bindsTo(AccountBinding $binding): bool { return $this->binding->matches($binding); }
    /** Fail-closed read expectations; providers opt in independently of mutation capabilities. */
    public function observationCapabilities(): array
    { return ['revision'=>null,'families'=>array_fill_keys(['dns','srv','ds','glue'],'unsupported')]; }
    /** Read-only discovery; unsupported families remain unknown, never empty. No write grant. */
    public function discover(ManagementRequest $request, RequestContext $context, array $knownGlue = []): array
    {
        $this->binding->requireMatch($request->binding); $this->binding->requireMatch($context->binding);
        if (count($knownGlue)>50) { throw new \DomainException('Child-host history limit reached.'); }
        return array_fill_keys(['dns','srv','ds'], ['state'=>'unknown'])+['glue'=>['state'=>'partial','records'=>array_slice($knownGlue,0,50,true)]];
    }
    final public function acceptsChanges(AccountBinding $current): bool { return $this->changeAccepted($current); }
    final public function requireChange(AccountBinding $current, string $action, bool $correction): void { $this->checkChange($current, $action, $correction); }
    protected function changeAccepted(AccountBinding $current): bool { return true; }
    protected function checkChange(AccountBinding $current, string $action, bool $correction): void {}
    public function contactCorrectionActions(): array { return ['contacts']; }
    abstract public function capabilities(): Capabilities;
    abstract public function validate(string $action, #[\SensitiveParameter] array $payload, string $name): array;
    public function freeze(string $key, string $name, string $action, #[\SensitiveParameter] array $payload, int $domainId): array { return $payload; }
    /** Optional frozen prerequisite. Each step remains an ordinary one-write management operation. */
    public function prerequisite(string $action, #[\SensitiveParameter] array $payload): ?array { return null; }
    /** Opt-in only: read a complete preimage outside locks, then freeze bounded deltas on one save. */
    public function sequences(string $action): bool { return false; }
    public function plan(ManagementRequest $request, RequestContext $context): array
    { throw new \DomainException('Management sequence unsupported.'); }
    abstract public function prepare(ManagementRequest $request, RequestContext $context): array;
    final public function requireFrozen(string $action, #[\SensitiveParameter] mixed $frozen, #[\SensitiveParameter] array $prepared): void
    {
        if (!is_array($frozen)) { throw new \DomainException('Management input unavailable.'); }
        $keys = array_flip($this->preparationKeys($action, $frozen, $prepared));
        if (array_diff_key($prepared, $keys) !== array_diff_key($frozen, $keys)) { throw new \DomainException('Prepared desired state changed.'); }
    }
    protected function preparationKeys(string $action, #[\SensitiveParameter] array $frozen, #[\SensitiveParameter] array $prepared): array { return []; }
    final public function requireAtSeal(ManagementRequest $request, RequestContext $context): void
    {
        $this->checkSeal($request);
        $context->requireReservedCapacity();
        EnomWriteSend::prepare($this->binding, 'management');
    }
    /** Local provider preconditions checked under the holding locks. */
    protected function checkSeal(ManagementRequest $request): void {}
    abstract public function observe(ManagementRequest $request, RequestContext $context): ManagementResult;
    abstract protected function apply(ManagementRequest $request, RequestContext $context): ManagementResult;
    abstract protected function readCommands(): array;
    abstract protected function validateRead(string $command, #[\SensitiveParameter] array $parameters): void;
    abstract protected function writeCommand(string $action): string;
    abstract protected function origin(RequestContext $context, string $command): string;
    protected function requestCommand(ManagementRequest $request): string { return $this->writeCommand($request->action); }
    public function billingTerms(ManagementRequest $request, RequestContext $context): array
    { throw new \DomainException('Paid privacy unsupported.'); }
    final public function perform(ManagementRequest $request, RequestContext $context, DomainManagement $engine): ManagementResult
    {
        OperationClaims::outside(); $this->binding->requireMatch($request->binding); $this->binding->requireMatch($context->binding);
        if ($this->active !== null) { throw new \DomainException('Nested management refused.'); }
        $this->active = $request; $this->context = $context; $this->engine = $engine; $this->sent = false;
        try { return $this->apply($request, $context); }
        finally { $this->active = null; $this->context = null; $this->engine = null; }
    }
    final protected function read(ManagementRequest $r, RequestContext $c, string $command, #[\SensitiveParameter] array $parameters): string
    {
        if (!in_array($command, $this->readCommands(), true)) { throw new \DomainException('Unsupported management read.'); }
        $this->validateRead($command,$parameters);
        return $c->withinRead($this->binding, fn(int $remaining) => $this->exchange($r, $c, $command, $parameters, $remaining));
    }
    final protected function write(ManagementRequest $r, RequestContext $c, string $command, #[\SensitiveParameter] array $parameters): string
    {
        if ($this->active !== $r || $this->context !== $c || $this->sent || !$this->engine || $command!==$this->requestCommand($r)) { throw new \DomainException('No live management grant.'); }
        try{$c->claimRead($this->binding);return $c->withReservedWire(function()use($r,$c,$command,$parameters):string {
            EnomWriteSend::reserve($this->binding,'management');
            if($this->reservation){
                if($c->origin!==RequestOrigin::Background){throw new WriteHeld('write_acceptance_required');}
                $this->reservation->reserve($command,$parameters);
            }
            $this->engine->consume($r,$c,$this);return $c->withinClaimedWire($this->binding,function(int $remaining)use($r,$c,$command,$parameters):string{$this->sent=true;return $this->exchange($r,$c,$command,$parameters,$remaining);});
        });}catch(ReadDeferred $e){if(!$this->sent){throw new WriteHeld('write_rate_limited');}throw $e;}
    }
    final protected function acknowledge(ManagementRequest $r, RequestContext $c, array $facts): void
    {
        if($this->active!==$r||$this->context!==$c||!$this->sent||!$this->engine){throw new \DomainException('No acknowledgement grant.');}
        $this->engine->acknowledge($r,$c,$this,$facts);
    }
    private function exchange(ManagementRequest $r, RequestContext $c, string $command, #[\SensitiveParameter] array $parameters, int $remaining): string
    {
        OperationClaims::outside(); $this->binding->requireMatch($r->binding); $this->binding->requireMatch($c->binding);
        try { $body = ($this->exchange->getValue())($this->origin($c, $command), $command, $parameters, min(25000, $remaining)); }
        catch (ReadDeferred|\PDOException $e) { throw $e; }
        catch (EnomSendRefused $limit) { throw new EnomSendRefused($limit->reason, $limit->dailyCap); }
        // Refused at our daily cap before sending: a read that waits for the reset stays a refusal, any other keeps the cause.
        catch (CallRefused $e) { if ($c->deferOnReservationLimit && $e->dailyCap!==null) { throw new CallRefused($e->dailyCap); } throw $e->cause()===null ? new \RuntimeException(self::TRANSPORT_UNAVAILABLE) : new ReadFailed($e->cause()); }
        catch (\Throwable $e) {
            // The failure stays what its callers know, and carries the fixed kind of a call that got no answer (SendFailure) for the log.
            $kind = $e instanceof SendFailure ? $e : $e->getPrevious();
            throw new \RuntimeException(self::TRANSPORT_UNAVAILABLE, 0, $kind instanceof SendFailure ? new SendFailure($kind->category, $kind->timeoutMs) : null);
        }
        if (!is_string($body) || strlen($body) > 1048576) { throw new \RuntimeException(self::RESPONSE_UNAVAILABLE); }
        return $body;
    }
    final public function __debugInfo(): array { return []; }
    final public function __serialize(): never { throw new \LogicException('Management ports are server-only.'); }
    final public function __clone(): void { throw new \LogicException('Management ports cannot be cloned.'); }
}
