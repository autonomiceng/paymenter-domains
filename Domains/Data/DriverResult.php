<?php
// Adapted from NameSilo Api/RegistrarResult.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Data;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RefusalKind;

/** Provider disposition is independent of local operation lifecycle; acknowledgement is not completion. */
final class DriverResult implements \JsonSerializable
{
    public readonly array $discrepancies;
    private static ?\WeakMap $facts = null;
    public function __construct(public readonly AccountBinding $binding, public readonly Disposition $disposition, public readonly SendState $sendState,
        public readonly ResultReason $reason, #[\SensitiveParameter] Evidence $evidence = new Evidence,
        array $discrepancies = [], public readonly ?RejectionBasis $rejectionBasis = null, public readonly ?string $registrarCode = null)
    {
        if($registrarCode!==null&&!preg_match('/^[0-9]{3,9}$/D',$registrarCode)){throw new \InvalidArgumentException('Invalid registrar diagnostic.');}
        $copy = [];
        foreach ($discrepancies as $item) {
            if (!$item instanceof Discrepancy) { throw new \InvalidArgumentException('Invalid discrepancy.'); }
            $copy[] = $item;
        }
        $this->discrepancies = $copy;
        $chargedCandidate = false;
        foreach ($evidence->candidates as $candidate) { $chargedCandidate = $chargedCandidate || $candidate->charge !== null; }
        $allowedReasons = match ($disposition) {
            Disposition::Accepted => [ResultReason::Acknowledged],
            Disposition::AcceptedWithDiscrepancy => [ResultReason::Fallback],
            Disposition::Pending => [ResultReason::Processing],
            Disposition::Rejected => $rejectionBasis === RejectionBasis::DefinitelyUnsent
                ? [ResultReason::Unsent, ResultReason::Unsupported, ResultReason::BindingMismatch, ResultReason::Unverified]
                : [ResultReason::ProvenRejected, ResultReason::AccountRefused, ResultReason::FundsRefused, ResultReason::RestorationRefused],
            Disposition::Unknown => [ResultReason::Unresolved, ResultReason::Unverified],
        };
        if (!in_array($reason, $allowedReasons, true)
            || ($disposition === Disposition::Unknown && $sendState === SendState::DefinitelyUnsent)
            || ($rejectionBasis === RejectionBasis::ProviderProof && $sendState !== SendState::Sent)
            || (($disposition === Disposition::Rejected) !== ($rejectionBasis !== null))
            || ($rejectionBasis === RejectionBasis::DefinitelyUnsent && $sendState !== SendState::DefinitelyUnsent)
            || ($disposition === Disposition::Rejected && ($evidence->charge !== null || $chargedCandidate))
            || (in_array($disposition, [Disposition::Accepted, Disposition::AcceptedWithDiscrepancy, Disposition::Pending], true)
                && $sendState !== SendState::Sent)
            || ($disposition === Disposition::AcceptedWithDiscrepancy && $discrepancies === [])
            || ($disposition !== Disposition::AcceptedWithDiscrepancy && $discrepancies !== [])) {
            throw new \InvalidArgumentException('Contradictory registrar disposition evidence.');
        }
        $binding->requireMatch($evidence->domain?->binding ?? $binding);
        $binding->requireMatch($evidence->registration?->readback?->binding ?? $binding);
        foreach ($evidence->candidates as $candidate) { $binding->requireMatch($candidate->binding); }
        $facts = self::$facts ??= new \WeakMap;
        $facts[$this] = $evidence;
    }
    /** Only a documented refusal that bought nothing allows a payment return. */
    public static function refused(AccountBinding $binding, RefusalKind $kind, Evidence $evidence = new Evidence): self
    {
        $reason = match ($kind) { RefusalKind::Account => ResultReason::AccountRefused, RefusalKind::Funds => ResultReason::FundsRefused,
            RefusalKind::Restoration => ResultReason::RestorationRefused, default => null };
        return $reason ? new self($binding, Disposition::Rejected, SendState::Sent, $reason, $evidence, rejectionBasis: RejectionBasis::ProviderProof)
            : new self($binding, Disposition::Unknown, SendState::PossiblySent, ResultReason::Unresolved, $evidence);
    }
    /** The hold after a refusal that bought nothing; null for every other result. */
    public function refusedHold(): ?string { return in_array($this->reason->value, [...ResultReason::REFUSED_HOLDS, ResultReason::RestorationRefused->value], true) ? $this->reason->value : null; }
    public function evidence(): Evidence { return self::$facts[$this]; }
    /** A read that was lost, never sent or answered with an error says nothing about the domain, so it is read again.
     * An answer about the domain, such as its absence from the account, is Unverified instead. */
    public function unread(): bool { return in_array($this->reason, [ResultReason::Unresolved, ResultReason::Unsent], true); }
    public function jsonSerialize(): array
    {
        return ['disposition' => $this->disposition->value, 'send_state' => $this->sendState->value,
            'reason' => $this->reason->value, 'discrepancies' => array_map(fn ($d) => $d->value, $this->discrepancies)];
    }
    public function __debugInfo(): array { return $this->jsonSerialize(); }
    public function __serialize(): array { throw new \LogicException('Persist driver evidence through an encrypted storage adapter.'); }
    public function __clone(): void { throw new \LogicException('Driver results cannot be cloned.'); }
}
