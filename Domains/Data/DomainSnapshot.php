<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Data;

/** Nullable fields are independently unknown; an absent flag is never false. */
final readonly class DomainSnapshot
{
    public function __construct(public AccountBinding $binding, public string $name, public ?bool $owned = null,
        public ?DateEvidence $expiry = null, public ?bool $providerAutoRenew = null,
        public ?bool $privacy = null, public ?bool $locked = null, public ?string $providerReference = null, public ?bool $active = null,
        public ?NameserverEvidence $nameservers = null, public ?array $verification = null)
    {
        Query::requireName($name);
        if ($providerReference !== null && !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $providerReference)) {
            throw new \InvalidArgumentException('Invalid opaque provider reference.');
        }
    }
    /** The registrar answered every part of the read. A read that failed after the first answer has the expiry without the settings. */
    public function complete(): bool
    { return $this->owned === true && $this->expiry !== null && $this->providerAutoRenew !== null && $this->locked !== null; }
}
