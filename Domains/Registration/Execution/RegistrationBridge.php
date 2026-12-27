<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Contracts\{AdmittedRegistrarDriver, RegistrationProtocol, RegistrationTransport, TransferProtocol, WriteGate};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, DriverResult, RequestContext};
use Paymenter\Extensions\Servers\Domains\Operations\{AdmittedOperation, DispatchReadiness};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{ContactSetup, RegistrationPreflight};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPreflight;
/** Named bridge only; raw mappings and descriptors cannot bypass the live engine + durable checks. */
final class RegistrationBridge implements AdmittedRegistrarDriver, WriteGate
{
    private readonly \SensitiveParameterValue $transport;
    public function __construct(private readonly AccountBinding $binding, private readonly WriteFeatures $features,
        private readonly WriteAcceptance $accepted, private readonly \Closure $engine,
        #[\SensitiveParameter] RegistrationProtocol $transport)
    { $this->transport = new \SensitiveParameterValue($transport); }
    final public function guardAccount(\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer $consumer,\Paymenter\Extensions\Servers\Domains\Contracts\Clock $clock,\DateTimeImmutable $deadline): void
    {
        $this->transport->getValue()->guardAccount($this->binding, $consumer, $clock, $deadline);
    }
    final public function withinReservation(Operation $op,\Closure $work): mixed
    { return $this->transport->getValue()->withinReservation($op,$work); }
    final public function reservePurchase(Operation $op,DispatchReadiness $ready): void
    { $this->transport->getValue()->reservePurchase($op,$ready); }
    final public function unconsumed(int $id,?\Throwable $error=null): bool
    { return $this->transport->getValue()->unconsumed($id,$error); }
    final public function requireEnabled(Action $action): void { $this->features->requireEnabled($action); }
    final public function reserve(): void { OperationClaims::outside(); $this->accepted->reserve($this->binding); }
    final public function requireAtSeal(Operation $op, Domain $domain, DispatchReadiness $ready): void
    {
        $this->requireEnabled($ready->query->action); $this->binding->requireMatch($ready->binding);
        ContactSetup::requireReady($op);
        $this->accepted->requireCurrent($this->binding, OperationClaims::query($op, $domain), $op, true);
    }
    final public function register(AdmittedOperation $op, RequestContext $context): DriverResult
    {
        return $this->dispatch($op, $context, Action::Register);
    }
    private function dispatch(AdmittedOperation $op, RequestContext $context, Action $action): DriverResult
    {
        OperationClaims::outside(); $this->requireEnabled($action);
        if ($op->query->action !== $action || ($this->transport->getValue() instanceof TransferProtocol) !== ($action === Action::Transfer)) { throw new \DomainException('Writer action mismatch.'); }
        $this->binding->requireMatch($op->binding); $this->binding->requireMatch($context->binding);
        $engine = ($this->engine)();
        if (!$engine instanceof DomainOperations) { throw new \DomainException('No engine writer scope.'); }
        return $this->transport->getValue()->register($op, $context, $engine, $this->features, $this->accepted);
    }
    final public function checkComposition(\Paymenter\Extensions\Servers\Domains\Contracts\OperationPreflight $preflight): void
    {
        $this->requireComposition($preflight, $this->features, $this->accepted, $this->transport->getValue());
    }
    final public function requireComposition($preflight, WriteFeatures $features, WriteAcceptance $accepted, RegistrationTransport $transport): void
    {
        if ($features !== $this->features || $accepted !== $this->accepted || $transport !== $this->transport->getValue()
            || !$transport->bindsTo($this->binding)
            || !($transport instanceof TransferProtocol ? $preflight instanceof TransferPreflight : $preflight instanceof RegistrationPreflight) || !$preflight->usesPolicy($features, $accepted, $transport)) {
            throw new \DomainException('Registration policy composition is unavailable.');
        }
    }
    final public function transferIn(AdmittedOperation $op, RequestContext $context): DriverResult
    { return $this->dispatch($op, $context, Action::Transfer); }
    final public function __debugInfo(): array { return ['registrar' => $this->binding->registrarKey]; }
    final public function __serialize(): never { throw new \LogicException('Write bridges cannot be persisted.'); }
    final public function __clone(): void { throw new \LogicException('Write bridges cannot be cloned.'); }
}
