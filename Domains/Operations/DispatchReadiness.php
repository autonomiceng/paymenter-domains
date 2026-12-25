<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Capabilities, Money, Query};

/** Read evidence only; the engine must still revalidate current financial authority and seal. */
final readonly class DispatchReadiness
{
    public function __construct(public AccountBinding $binding, public Query $query, public Capabilities $capabilities,
        public Money $cost, public bool $eligible, public ?bool $premium,
        public \DateTimeImmutable $observedAt, public \DateTimeImmutable $validUntil, public string $payloadDigest, public ?array $transfer = null) {}

    /** A transfer reads the registry twice. A date that only the earlier read saw is still needed to prove the added year. */
    public function keepExpiry(self $earlier): self
    {
        if ($this->transfer === null || $this->transfer['base_expiry'] !== null || ($earlier->transfer['base_expiry'] ?? null) === null) { return $this; }
        return new self(...[...get_object_vars($this), 'transfer' => [...$this->transfer, ...array_intersect_key($earlier->transfer, ['base_expiry' => 0, 'rdap_unchecked' => 0])]]);
    }

    /** What the order sends: its saved details, with the nameservers a transfer was read to have. */
    public function payload(#[\SensitiveParameter] array $saved): array
    { return [...$saved, ...array_intersect_key($this->transfer ?? [], ['nameservers' => true])]; }

    public function requireCurrent(AccountBinding $binding, Query $query, string $digest, \DateTimeImmutable $now): void
    {
        $binding->requireMatch($this->binding); $binding->requireMatch($this->capabilities->binding);
        if (!$query->matches($this->query) || !$this->capabilities->get($query->action->value)->allows($query->years)
            || !$this->eligible || $this->premium !== false || $this->cost->currency !== 'USD'
            || $this->observedAt > $now || $this->validUntil <= $now || $this->validUntil <= $this->observedAt
            || $this->payloadDigest !== $digest) { throw new \DomainException('Dispatch preflight is not current.'); }
    }
}
