<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Paymenter\Extensions\Servers\Domains\Data\SendState;

/** Read-only projection of one attempt. Never accepted as authority by a send, refund or settlement. */
final readonly class AttemptFacts
{
    public function __construct(public AttemptToken $token, public bool $current, public bool $released,
        public ?\DateTimeImmutable $claimUntil, public ?\DateTimeImmutable $sealedAt, public ?int $operationRevision,
        public ?string $requestDigest, public SendState $sendState, public ?\DateTimeImmutable $grantConsumedAt,
        public ?string $authorizedAmount, public ?string $authorizedCurrency, public ?string $mode,
        public ?string $readToken, public ?\DateTimeImmutable $readUntil, public bool $readUnresolved, public ?\DateTimeImmutable $claimedAt,
        public ?\DateTimeImmutable $releasedAt, public ?\DateTimeImmutable $dispatchUntil, public string $stepType, public ?PurchaseEvidence $purchaseEvidence) {}

    public function sealed(): bool { return $this->sealedAt !== null; }

    public function definitelyUnsent(): bool
    {
        return $this->sendState === SendState::DefinitelyUnsent
            && ($this->sealed() || $this->grantConsumedAt === null)
            && !$this->unresolvedRead();
    }

    public function unresolvedRead(): bool
    { return $this->readToken !== null || $this->readUntil !== null || $this->readUnresolved; }

    public function orderedRelease(): bool
    {
        return $this->released && !$this->current && $this->claimedAt !== null
            && $this->releasedAt !== null && $this->releasedAt >= $this->claimedAt;
    }

    public function recordedLease(): bool
    {
        return $this->claimedAt !== null && $this->claimUntil !== null && $this->claimedAt <= $this->claimUntil;
    }

    /** A live pre-seal claim: current, unreleased and inside its deadline. */
    public function claiming(\DateTimeImmutable $now): bool
    { return $this->current && !$this->released && !$this->sealed() && !Operations::ended($this->claimUntil, $now); }

    public function reading(\DateTimeImmutable $now): bool
    { return $this->readToken !== null && !Operations::ended($this->readUntil, $now); }
}
