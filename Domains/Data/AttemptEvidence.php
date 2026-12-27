<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Data;
use Paymenter\Extensions\Servers\Domains\Operations\{DispatchSeal, ExecutionRecord, PersistedExecution};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{HistoryAcceptance, HistoryScan, OrderHistory};

/** Immutable reconciliation input; operation keys are never provider idempotency claims. */
final readonly class AttemptEvidence
{
    /** No usable original order identity was retained, so only accepted history can place the order. */
    public function replyLost(): bool { return !$this->executionFacts || $this->providerReference === null; }
    /** A transfer that was let out and whose own number never came back. One that never left has none to find, and only
     * a registrar that numbers its transfers reads one back. */
    public function transferNumberLost(): bool
    { return $this->query->action === Action::Transfer && $this->transferReference === null && $this->grantConsumedAt !== null; }
    public function withTransferReference(string $reference): self { return new self(...[...get_object_vars($this), 'transferReference' => $reference]); }
    /** This attempt with the order number staff found for it. */
    public function withStaffOrder(string $reference): self
    {
        return new self(...[...get_object_vars($this), 'execution' => ExecutionRecord::StaffAnswer, 'sendState' => SendState::Sent, 'providerReference' => $reference,
            'executionFacts' => new PersistedExecution($this->binding, $this->query, $this->operationKey, Disposition::Accepted, SendState::Sent, $reference)]);
    }
    /** An order may follow its reply only as far as the registrar's order list dates it late, within the accepted listing lag. */
    public function latestOrder(?OrderHistory $history, ?\DateTimeImmutable $observed, int $settledLag = 0): \DateTimeImmutable
    {
        if (!($late = $history?->listedWithin($this)) || $this->execution === ExecutionRecord::StaffAnswer
            || ($observed && $observed <= $this->windowEnd)) { return $this->windowEnd; }
        // A settled renewal keeps the lag accepted at the time of the read, even if staff change the setting.
        $lag = $observed ? ($this->historyAcceptance?->lagSeconds ?? 0) : $settledLag;
        if ($lag <= 0) { return $this->windowEnd; }
        $limit = $this->windowEnd->modify('+'.min($late, $lag).' seconds');
        return $observed ? min($observed, $limit) : $limit;
    }
    public function __construct(public AccountBinding $binding, public Query $query, public string $operationKey,
        public int $authorityGeneration, public ExecutionRecord $execution, public SendState $sendState,
        public \DateTimeImmutable $windowStart, public \DateTimeImmutable $windowEnd,
        public ?DateEvidence $beforeExpiry = null, public ?Money $expectedCharge = null, public DispatchSeal $seal = DispatchSeal::Unknown,
        public ?string $providerReference = null, public ?DateEvidence $expectedExpiry = null, public ?PersistedExecution $executionFacts = null,
        public ?HistoryAcceptance $historyAcceptance = null, public ?string $transferReference = null, public ?bool $expectedPrivacy = null, public ?DateEvidence $supportedOrderDate = null,
        public ?HistoryScan $historyScan = null, public ?string $billZone = null, public bool $expiryUnread = false, public ?\DateTimeImmutable $grantConsumedAt = null)
    {
        if (!preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $operationKey) || $authorityGeneration < 1 || $windowEnd < $windowStart
            || ($providerReference !== null && !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $providerReference))
            || ($sendState === SendState::DefinitelyUnsent
                && ($execution !== ExecutionRecord::Absent || $seal !== DispatchSeal::Absent || $providerReference !== null))) {
            throw new \InvalidArgumentException('Invalid original attempt evidence.');
        }
    }
}
