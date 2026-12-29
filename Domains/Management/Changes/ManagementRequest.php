<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
/** Server-only desired state. Possession confers no dispatch authority. */
final readonly class ManagementRequest
{
    private \SensitiveParameterValue $data;
    private \SensitiveParameterValue $sequenceData;
    public function __construct(public AccountBinding $binding, public string $key, public string $name,
        public string $action, #[\SensitiveParameter] array $payload, public ?string $providerId = null, public ?string $orderId = null, public ?string $profileId = null, public ?int $domainId = null, #[\SensitiveParameter] ?array $sequence = null,
        public ?array $approvedNameservers = null, #[\SensitiveParameter] public ?array $approvedSwitch = null)
    { $this->sequenceData = new \SensitiveParameterValue($sequence); $this->data = new \SensitiveParameterValue(json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)); }
    public function requireDelegation(array $nameservers): void
    {
        sort($nameservers);
        if ($nameservers !== $this->approvedNameservers) { throw new ManagementStopped('delegation_changed'); }
    }
    public function sequence(): ?array { return $this->sequenceData->getValue(); }
    public function payload(): array { return $this->data->getValue(); }
    public function __debugInfo(): array { return ['action' => $this->action]; }
    public function __serialize(): never { throw new \LogicException('Management requests are server-only.'); }
    public function __clone(): void { throw new \LogicException('Management requests cannot be cloned.'); }
}
