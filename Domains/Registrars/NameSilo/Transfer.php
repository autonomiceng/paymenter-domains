<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Contracts\TransferProtocol;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Disposition, DriverResult, Evidence, Query, RequestContext, ResultReason, SendState,
    TransferStatus,
};
use Paymenter\Extensions\Servers\Domains\Operations\{AdmittedOperation, DispatchReadiness};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationProfiles;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{Outcome, PurchaseMapping, ResponseParser};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
final class Transfer extends TransferProtocol
{
    public function __construct(AccountBinding $binding, private readonly RegistrationProfiles $profiles, #[\SensitiveParameter] \Closure $exchange)
    {
        if ($binding->registrarKey !== 'namesilo') { throw new \InvalidArgumentException('Wrong transfer registrar.'); }
        parent::__construct($binding, $exchange);
    }
    public function usesProfilePolicy(?RegistrationProfiles $profiles, WriteAcceptance $accepted): bool
    { return $this->profiles === $profiles && $accepted->usesProfiles($this->profiles); }
    protected function purchaseReservation(Operation $op,DispatchReadiness $ready): array
    { $m=$this->mapping($ready->query,$op->payload,$op->operation_key,OperationClaims::payloadDigest($op));return [$m->command,$m->parameters()]; }
    private function mapping(Query $query,#[\SensitiveParameter] array $payload,string $key,string $digest): PurchaseMapping
    {
        $roles = $this->profiles->wireRoles($key, $digest);
        if (count(array_unique($roles)) !== 1) { throw new \DomainException('Transfer requires one proven four-role profile.'); }
        $nexus = RegistryInputs::nameSiloNexus(explode('.', $query->name, 2)[1], $payload['registry'] ?? null);
        return PurchaseMapping::transfer($query->name, $payload['epp'], $payload['privacy'] ?? false,
            $roles['registrant'], $payload['nameservers'] ?? [], $nexus);
    }
    protected function sendRegistration(AdmittedOperation $op, RequestContext $ctx, #[\SensitiveParameter] array $payload, string $origin, int $timeoutMs): DriverResult
    {
        $this->requireInFlight($op, $ctx, $payload, $origin, $timeoutMs);
        $mapping=$this->mapping($op->query,$payload,$op->operationKey,$op->desiredStateDigest);
        $reply = (new ResponseParser)->parse($this->request($op, $ctx, $origin, $mapping->command, $mapping->parameters()), $mapping, '');
        if (!in_array($reply->outcome, [Outcome::Success, Outcome::Fallback], true)) {
            return new DriverResult($op->binding, Disposition::Unknown, SendState::PossiblySent, ResultReason::Unresolved);
        }
        // 301/302 fallback acks remain pending; completion readback owns all correction work.
        return new DriverResult($op->binding, Disposition::Pending, SendState::Sent, ResultReason::Processing, new Evidence(transfer: TransferStatus::Pending));
    }
}
