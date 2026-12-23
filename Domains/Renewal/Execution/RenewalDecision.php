<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Execution;

use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Disposition, DomainSnapshot, OrderEvidence, SendState};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;

/** Decisions for a worker holding the current operation facts. */
final class RenewalDecision
{
    public const INVOICE_UNPAID='The full invoice must remain paid.';
    public static function awaitsAdmission(string $state): bool
    {
        return in_array($state, ['waiting', 'queued'], true);
    }

    /** The caller reads registrar evidence only for work that can enter admission. $sentUntil is the lease of the sealed
     * send its worker still holds, null without one; $admissionUntil is a live claim's lease. */
    public static function admission(string $state, ?\DateTimeInterface $sentUntil, ?\DateTimeInterface $admissionUntil,
        \DateTimeImmutable $now): ?string
    {
        if ($sentUntil !== null && Operations::ended($sentUntil, $now)) { return 'quarantine'; }
        if (self::awaitsAdmission($state) && Operations::ended($admissionUntil, $now)) { return 'admit'; }
        return null;
    }

    public static function canSend(int $reservedRevision, int $currentRevision, string $state,
        bool $reservationMatches, bool $fundingMatches, ?\DateTimeInterface $lease,
        \DateTimeImmutable $deadline, \DateTimeImmutable $now): bool
    {
        return $reservedRevision === $currentRevision && $state === 'pending' && $reservationMatches && $fundingMatches
            && !Operations::ended($lease, $now) && $deadline >= $now->modify('+25 seconds');
    }

    /** $worker: the sealed send's worker still holds it, so its reply decides the state. */
    public static function reply(bool $worker, string $state, ?string $code, ?SendState $send, ?Disposition $disposition,
        bool $inTime, ?string $refusedHold = null): array
    {
        if (!$worker) {
            return ['state' => $state, 'safe_code' => $code];
        }
        if ($send === SendState::DefinitelyUnsent) {
            return ['state' => 'held', 'safe_code' => 'renewal_definitely_unsent'];
        }
        // Only staff send it again: a retry by itself would repeat the refusal.
        if ($refusedHold !== null) { return ['state' => 'held', 'safe_code' => $refusedHold]; }
        $accepted = $inTime && in_array($disposition, [Disposition::Accepted, Disposition::Pending], true);
        return ['state' => $accepted ? 'pending' : 'uncertain', 'safe_code' => 'renewal_confirmation_required'];
    }

    public static function invoiceRefusal(?string $due, ?string $issuedDue, string $status): ?string
    {
        if ($due === null || $due !== $issuedDue) { return 'renewal_funding_or_authority'; }
        return $status === 'paid' ? null : 'renewal_invoice_unpaid';
    }

    public static function hold(string $reason, bool $retry, bool $hasPayment): array
    {
        return ['state' => $retry ? 'queued' : 'held', 'safe_code' => $reason,
            'renewal_execution' => ['reason' => $reason, 'staff_alert' => true, 'refundable_later' => !$retry && $hasPayment]];
    }

    /** A single positive reply blocks an automatic return even when it cannot prove completion. */
    public static function positiveObservation(AccountBinding $account, string $name, ?string $beforeExpiry,
        DomainSnapshot|OrderEvidence $seen): ?array
    {
        if (!$seen->binding->matches($account)) { return null; }
        if ($seen instanceof OrderEvidence) {
            if ($seen->query->name !== $name || $seen->charge === null) { return null; }
            return ['kind' => 'charged_order', 'amount' => $seen->charge->amount, 'currency' => $seen->charge->currency,
                'reference' => $seen->providerReference];
        }
        if ($seen->name !== $name || $seen->owned !== true || $beforeExpiry === null || $seen->expiry === null
            || substr($seen->expiry->value, 0, 10) <= substr($beforeExpiry, 0, 10)) { return null; }
        return ['kind' => 'advanced_expiry', 'expiry' => $seen->expiry->value, 'precision' => $seen->expiry->precision->value];
    }

    /** A negative support answer requires fresh domain evidence from the original account. */
    public static function negativeRead(AccountBinding $account, string $name, ?string $baseExpiry, ?DomainSnapshot $info,
        ?DomainSnapshot $highest, bool $expiryAnswered, bool $finishedInTime): ?string
    {
        $matched = $highest !== null && $highest->binding->matches($account) && $highest->name === $name
            && $highest->owned === true && $highest->expiry !== null;
        if ($matched && $baseExpiry !== null && substr($highest->expiry->value, 0, 10) > substr($baseExpiry, 0, 10)) {
            return 'advanced';
        }
        if (!$matched || $baseExpiry === null || !$finishedInTime || $info === null || !$info->binding->matches($account)
            || $info->name !== $name || $info->owned !== true || $info->expiry === null
            || ($account->registrarKey === 'enom' && !$expiryAnswered)) { return 'unconfirmed'; }
        return null;
    }

    /** Charge and owned expiry have already been proved against this reservation. */
    public static function settlement(string $registrar, int $years, string $actual, string $authorized,
        string $cap, ?string $retail, bool $corrections): array
    {
        $change = WriteMoney::compare($actual, $authorized);
        $over = WriteMoney::compare($actual, $cap) > 0;
        $belowCost = $retail !== null && WriteMoney::compare($actual, $retail) > 0;
        $reason = match (true) {
            $over => 'actual_cost_overrun',
            $change !== 0 => 'actual_charge_changed',
            $belowCost => 'below_cost',
            default => 'confirmed',
        };
        $review = RegistrarRegistry::yearlyRateOnly($registrar) && $years > 1 && $change > 0;
        return ['state' => $review ? 'uncertain' : 'succeeded',
            'safe_code' => $review ? $reason : ($change !== 0 ? 'actual_charge_changed' : null),
            'pause' => $review || $over, 'renewal_execution' => ['reason' => $reason,
                'staff_alert' => $over || $change !== 0 || $belowCost || $corrections, 'refundable_later' => false]];
    }

    public static function requireFunding(int $totalMinor, int $netMinor): void
    {
        if ($totalMinor <= 0) {
            throw new \DomainException('Invalid renewal invoice total.');
        }
        if ($netMinor < $totalMinor) {
            throw new RenewalHold('renewal_invoice_unpaid', self::INVOICE_UNPAID);
        }
    }
}
