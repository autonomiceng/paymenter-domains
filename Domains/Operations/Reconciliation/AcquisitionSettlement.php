<?php
// Enom 444f31c reconciliation-registration/provider-disposition; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Reconciliation;

use Paymenter\Extensions\Servers\Domains\Holding\HoldingWriter;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationWriter, Transition, OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{HoldingObservationWork, ObservationProjection};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding;

/** Native paid completion and holding assignment commit with the original read settlement. */
final class AcquisitionSettlement
{
    public static function complete(Operation $op, Domain $domain, InvoiceFunding $funding, AcquisitionRead $read,
        AcquisitionObservation $observed, array $policy, OperationWriter $writer, \DateTimeImmutable $now): void
    {
        $proof = $observed->proof ?? throw new \LogicException('Settlement needs completion proof.');
        $nameservers = $observed->nameservers;
        $funding->completeInitial($op, $domain); // Persistence failures roll back the whole native/domain decision.
        $cost = $proof['charge']; $expected = $read->attempt->expectedCharge;
        $difference = $expected && ($expected->currency !== 'USD' || rtrim($expected->amount, '0') !== rtrim($cost['amount'], '0'));
        $attempt = $op->acquisitionAttempt();
        $corrections = ($attempt?->decision()['evidence']['corrections'] ?? $attempt?->reply()['evidence']['corrections'] ?? $attempt?->reply()['evidence']['evidence']['registration']['corrections'] ?? []) !== []
            || $proof['observed_corrections'] !== [];
        $below = $op->funding_basis!=='complimentary' && WriteMoney::compare($cost['amount'], $op->amount) > 0;
        $nameserversHeld=RenewalStop::blocksExisting($funding->initialFacts($domain))||($domain->renewal_policy['automatic_spend_paused']??false);
        $staffCorrections=$op->action==='register'?array_diff(RegistrationDns::corrections($op,$proof['observed_corrections']),$nameserversHeld?[]:['nameservers'])!==[]:$corrections;
        $policy['reconciliation']['observed_corrections'] = $proof['observed_corrections']; $policy['reconciliation']['staff_alert'] = $difference || $staffCorrections || $below;
        $policy['reconciliation']['reason'] = $below ? 'below_cost' : ($difference ? 'actual_charge_changed' : ($corrections ? 'correction_required' : 'confirmed'));
        Operations::apply($op, OperationEvent::Done, ['safe_code' => $corrections ? 'registration_correction_required' : ($difference ? 'actual_charge_changed' : null),
            'cost' => [...($op->cost ?? []), 'actual' => $cost],
            'policy' => $policy, 'provider_order_id' => $proof['order_reference'], 'confirmed_expires_at' => $proof['expiry'],
            'completed_at' => $now]);
        if ($writer->settle($read->token, 'succeeded', ['reconciliation'=>$proof, 'charge_match'=>'exact'])
            !== Transition::Applied) {
            throw new \DomainException('Acquisition settlement authority changed.');
        }
        HoldingWriter::confirm($domain, $proof['expiry'], $op->operation_key, ['provider_domain_id' => $proof['provider_domain_id'],
            'observation' => ObservationProjection::acquired($domain, $op->operation_key, $nameservers), 'last_synced_at' => $now]);
        HoldingObservationWork::queueInitial($domain,$now);
        ComplimentaryInvoices::complete($op);
        // The registrar exchange has returned. Its remaining status update uses the sealed attempt.
        TransferInputs::clearTerminalCode($op);
    }
}
