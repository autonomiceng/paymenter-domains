<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Data;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{HistoryScan, RegistrarReply};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationRefusal;

/** Server-only normalized facts, never raw provider bodies, credentials, contacts or wire parameters. */
final readonly class Evidence
{
    public array $candidates;
    public function __construct(public ?DomainSnapshot $domain = null, public ?QuoteEvidence $quote = null,
        public ?Money $charge = null, public ?Money $balance = null, public ?bool $available = null,
        public ?bool $premium = null, public RenewalStatus $renewal = RenewalStatus::Unknown,
        array $candidates = [], public ?RegistrationEvidence $registration = null, public bool $historyComplete = false, public ?RenewalEvidence $renewalExecution = null, public TransferStatus $transfer = TransferStatus::Unknown, public ?string $transferReference = null,
        public ?\DateTimeImmutable $renewalUntil = null, public bool $transferPrivacyBlocked = false, public ?RegistrarReply $registrarReply = null, public ?RegistrationRefusal $registrationRefusal = null,
        public ?HistoryScan $historyScan = null, public ?array $billZoneSample = null, public ?Capability $registrationTerms = null)
    {
        if ($billZoneSample !== null && (!in_array($billZoneSample['zone'] ?? null, ['America/Los_Angeles', 'America/Denver'], true)
            || !is_string($billZoneSample['order'] ?? null) || !preg_match('/^[1-9][0-9]{0,19}$/D', $billZoneSample['order']))) { throw new \InvalidArgumentException('Invalid bill zone sample.'); }
        if (count($candidates) > 200) { throw new \InvalidArgumentException('Reconciliation candidates exceed the bounded budget.'); }
        $copy = [];
        foreach ($candidates as $candidate) {
            if (!$candidate instanceof OrderEvidence) { throw new \InvalidArgumentException('Invalid reconciliation candidate.'); }
            $copy[] = $candidate;
        }
        $this->candidates = $copy;
    }

    /** No name-specific restriction reported: the existing catalogue term policy still applies. */
    public function allowsRegistrationTerm(int $years): bool
    { return $this->registrationTerms?->allows($years) ?? true; }
}
