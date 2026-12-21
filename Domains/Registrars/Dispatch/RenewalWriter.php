<?php
// Enom d1392a8 Extend/UpdateExpiredDomains; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;
use Paymenter\Extensions\Servers\Domains\Contracts\WriteReservation;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Action, Disposition, DriverResult, Evidence, Money, Query, RejectionBasis, RenewalStatus,
    RequestContext, RequestDeadlineReached, ResultReason, SendState,
};
use Paymenter\Extensions\Servers\Domains\Operations\{AdmittedOperation, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalExecution;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestCallLimit, EnomTestWriteReservation};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
/** Named bounded protocol port; default composition supplies no sender. One call consumes one live grant, in the
 * final transport callback. The registrar command comes from that grant: the caller's descriptor only names it. */
final class RenewalWriter
{
    private readonly \SensitiveParameterValue $exchange;
    private readonly \Closure $command;
    private ?WriteReservation $reservation=null;
    private ?int $reservationId=null;
    public function useReservation(WriteReservation $reservation): void
    {if($this->reservation||$this->binding->registrarKey!=='namesilo'||!$reservation->bindsTo($this->binding)){throw new \LogicException('Reservation binding unavailable.');}$this->reservation=$reservation;}
    public function withinReservation(Operation $op,\Closure $work): mixed
    {
        if(!$this->reservation){return $work();}
        if($op->action!=='renew'||$op->registrar_key!==$this->binding->registrarKey||$op->server_id!==$this->binding->serverId||$op->account_fingerprint!==$this->binding->fingerprint){throw new WriteHeld('write_acceptance_required');}
        return $this->reservation->run('renewal',(int)$op->id,function()use($op,$work){
            $this->reservationId=(int)$op->id;try{return $work();}finally{$this->reservationId=null;}
        });
    }
    public function reservePurchase(string $name,int $years,Money $cost): void
    {
        if (!$this->reservation) { return; }
        [$command, $params] = ($this->command)(RenewalStatus::Ordinary, new Query($name, Action::Renew, $years));
        $this->reservation->reserve($command, $params, $cost);
    }
    private function unconsumed(): bool
    {return $this->reservationId!==null&&($this->reservation?->unconsumed($this->reservationId)??false);}

    public function __construct(private readonly AccountBinding $binding, private readonly WriteFeatures $features,
        private readonly RenewalAcceptance $accepted, private readonly \Closure $engine, #[\SensitiveParameter] \Closure $exchange)
    {
        $this->exchange = new \SensitiveParameterValue($exchange);
        $this->command = RegistrarFactories::renewalCommand($binding);
    }
    public function guardAccount(RequestContext $context): void
    {
        RegistrarRegistry::settings($this->binding)->guardPurchase(static fn () => $context);
    }
    public function requirePolicy(AccountBinding $binding, WriteFeatures $features, RenewalAcceptance $accepted): void
    {
        $this->binding->requireMatch($binding);
        if ($features !== $this->features || $accepted !== $this->accepted) { throw new \DomainException('Renewal policy composition changed.'); }
        $features->requireEnabled(Action::Renew); $accepted->requireCurrent($binding);
    }
    public function renew(AdmittedOperation $op, RequestContext $context): DriverResult
    {
        OperationClaims::outside(); $this->binding->requireMatch($op->binding); $this->binding->requireMatch($context->binding);
        $engine = ($this->engine)();
        if (!$engine instanceof RenewalExecution || $op->query->action !== Action::Renew) { throw new \DomainException('No renewal engine scope.'); }
        $mode = $engine->mode($op, $context, $this); $binding = $this->binding;
        $spend = fn () => $engine->consume($op, $context, $this);
        try { $remaining = $context->claimRead($binding); if ($remaining < 1) { return self::unsent($binding); } }
        catch (\Throwable) { return self::unsent($binding); }
        [$command, $params, $decode] = ($this->command)($mode, $op->query);
        try { $body = $this->wire($context, $command, $params, min(25000, $remaining), $spend); }
        catch (RenewalUnsent) { return self::unsent($binding); }
        if (!is_string($body) || strlen($body) > 1048576) { throw new \RuntimeException('Renewal response unavailable.'); }
        $evidence = $decode($body);
        return $evidence === null
            ? new DriverResult($binding, Disposition::Unknown, SendState::PossiblySent, ResultReason::Unresolved)
            : new DriverResult($binding, Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged, new Evidence(renewalExecution: $evidence));
    }
    /** The grant is spent inside the claimed wire, after the capacity and deadline checks. The spend's locks can wait,
     * so the slot is checked again and the timeout recomputed right before the exchange. */
    private function wire(RequestContext $ctx,string $command,array $parameters,int $timeout,\Closure $spend): mixed
    {
        $binding = $this->binding; $origin = RegistrarFactories::purchaseOrigin($binding);
        $started=false;
        try{return $ctx->withinClaimedWire($binding,function()use(&$started,$ctx,$origin,$command,$parameters,$timeout,$spend){
            $spend();$remaining=$ctx->wireRemaining();
            if($remaining<1){throw new ReadDeferred('Wire slot ended before the exchange.');}
            $started=true;return ($this->exchange->getValue())($origin,$command,$parameters,min($timeout,$remaining));});}
        catch(EnomTestCallLimit $e){if(!EnomTestWriteReservation::unsent($binding,'renewal')){throw $e;}throw new RenewalUnsent('TEST send refused before the wire.');}
        catch(ReadDeferred|RequestDeadlineReached $e){if(!$started||$this->unconsumed()){throw new RenewalUnsent('Wire capacity unavailable.');}throw new \RuntimeException('Renewal outcome unresolved.');}
        catch(\Throwable $e){if($this->unconsumed()){throw new RenewalUnsent('Reserved send refused before the wire.');}throw $e;}
    }
    private static function unsent(AccountBinding $binding): DriverResult
    { return new DriverResult($binding, Disposition::Rejected, SendState::DefinitelyUnsent, ResultReason::Unsent, rejectionBasis: RejectionBasis::DefinitelyUnsent); }
    public function __debugInfo(): array { return []; }
    public function __serialize(): never { throw new \LogicException('Renewal writers cannot be persisted.'); }
    public function __clone(): void { throw new \LogicException('Renewal writers cannot be cloned.'); }
}
