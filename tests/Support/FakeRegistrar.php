<?php
// Synthetic fake only: no provider client, native extension or real write bridge.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Tests;

use Paymenter\Extensions\Servers\Domains\Registrars\Contract\StatusRead;
use Paymenter\Extensions\Servers\Domains\Contracts\RegistrarDriver;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Action, AttemptEvidence, Capabilities, DriverResult, Query, ReconciliationResult, RequestContext,
};
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;

final class FakeRegistrar implements RegistrarDriver
{
    public array $calls = [];
    public ?\Closure $beforeRead = null;
    public array $reconciliationReferences = [];
    /** A transfer check has its own answer: a registered name is taken for registration and free to transfer. */
    public ?DriverResult $transferable = null;
    public static array $readClaims = [];
    public function __construct(private readonly AccountBinding $account, private readonly Capabilities $capabilities,
        private readonly DriverResult $response)
    {
        $account->requireMatch($capabilities->binding);
        $account->requireMatch($response->binding);
    }
    public function binding(): AccountBinding { return $this->account; }
    private function read(string $method, RequestContext $context): DriverResult
    {
        if($this->beforeRead){($this->beforeRead)($method,$context);}
        $milliseconds = $context->claimRead($this->account);
        self::$readClaims[] = ['milliseconds' => $milliseconds, 'remaining' => $context->budget->remaining()];
        $this->calls[] = $method;
        return $this->response;
    }
    public function accountCapabilities(RequestContext $context): Capabilities
    {
        $this->read('capabilities', $context); return $this->capabilities;
    }
    public function balance(RequestContext $context): DriverResult { return $this->read('balance', $context); }
    public function quote(Query $query, RequestContext $context): DriverResult { return $this->read('quote', $context); }
    public function availability(Query $query, RequestContext $context): DriverResult
    { $read = $this->read('availability', $context); return $query->action === Action::Transfer ? $this->transferable ?? $read : $read; }
    public function readDomain(string $name, RequestContext $context): DriverResult
    {
        Query::requireName($name); return $this->read('domain', $context);
    }
    public function readRenewalDomain(string $name, RequestContext $context): DriverResult
    { return $this->readDomain($name, $context); }
    public function renewalAssessment(Query $query, RequestContext $context): DriverResult
    {
        if ($query->action !== Action::Renew) { throw new \InvalidArgumentException('Renewal assessment requires renew action.'); }
        return $this->read('renewal_assessment', $context);
    }
    public function confirmRenewalExpiry(string $name, RequestContext $context): bool { return $this->account->registrarKey !== 'enom'; }
    public function reconcile(AttemptEvidence $attempt, RequestContext $context, StatusRead $mode = StatusRead::Full): ReconciliationResult
    {
        if ($mode === StatusRead::Overdue) { throw new \DomainException('Transfer status reader unavailable.'); }
        $this->account->requireMatch($attempt->binding);
        $response = $this->read('reconcile', $context);
        $this->reconciliationReferences[] = $attempt->providerReference;
        return new ReconciliationResult($attempt, $response);
    }
}

final class FakeClock implements \Paymenter\Extensions\Servers\Domains\Contracts\Clock
{
    public function __construct(public \DateTimeImmutable $instant) {}
    public function now(): \DateTimeImmutable { return $this->instant; }
}
