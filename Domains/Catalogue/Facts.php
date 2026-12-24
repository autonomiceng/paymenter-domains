<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;

use Paymenter\Extensions\Servers\Domains\Data\{Capability, Support};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;

final readonly class Facts
{
    public function __construct(public array $terms, public ?array $registryFields,
        public ?bool $renewalSafe, public ?bool $requiresNameservers, public ?bool $autoRenewOnly,
        public string $source, public \DateTimeImmutable $observedAt, public \DateTimeImmutable $freshUntil)
    {
        if ($freshUntil <= $observedAt || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $source)
            || array_diff(array_keys($terms), ['register', 'renew', 'transfer']) !== []) {
            throw new \InvalidArgumentException('Invalid offer facts.');
        }
        foreach ($terms as $action => $years) {
            if (!is_array($years)) { throw new \InvalidArgumentException('Invalid fact terms.'); }
            new Capability($years === [] ? Support::Unsupported : Support::Supported, $years);
            if ($action === 'transfer' && array_diff($years, [1]) !== []) {
                throw new \InvalidArgumentException('Transfers are one year.');
            }
        }
    }
    public function supports(string $action, int $year): bool { return in_array($year, $this->terms[$action] ?? [], true); }
    public function fresh(\DateTimeImmutable $now): bool { return $this->observedAt <= $now && $now < $this->freshUntil; }
    public function safeRenewal(): bool { return $this->renewalSafe === true && $this->autoRenewOnly === false; }
    /** Whether checkout can send what the registry asks for. An unknown nameserver rule refuses; a stated one is met, because every new registration can name some (NewDomainDns). */
    public function saleInputs(string $registrar, string $tld, string $action): bool
    { return $this->requiresNameservers !== null && RegistryInputs::supported($registrar, $tld, $this->registryFields, $action); }
}
