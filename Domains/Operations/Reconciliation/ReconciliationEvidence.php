<?php
// Enom 444f31c original-attempt reconciliation; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Reconciliation;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, AttemptEvidence, DateEvidence, Disposition, Evidence, ExpiryPrecision, Money, SendState,
};
use Paymenter\Extensions\Servers\Domains\Operations\{DispatchSeal, ExecutionRecord, PersistedExecution};
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\HistoryAcceptances, Accounts\WriteMoney, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionWindow, OperationClaims};
use Paymenter\Extensions\Servers\Domains\{Renewal\Execution\RenewalAttempt, Catalogue\TermSupport};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomBillZones;
final class ReconciliationEvidence
{
    /** $server and $renewal: the binding's server with settings loaded and the renewal's attempt facts, for read-only callers that batch them. */
    public static function attempt(Operation $op, Domain $domain, AccountBinding $binding, ?\App\Models\Server $server = null, ?RenewalAttempt $renewal = null): AttemptEvidence
    {
        $purchase = $op->acquisitionAttempt(); $query = OperationClaims::query($op, $domain);
        // A renewal's attempt facts come from its reader. The proof saves the window start as recorded, in its stored zone.
        $renewal = $op->action === 'renew' ? $renewal ?? RenewalAttempt::of($op) : null;
        if ($renewal) {
            if ($renewal->requestDigest() === null || $renewal->claimKey() === null
                || $renewal->windowStart() === null) { throw new \DomainException('No sealed renewal attempt.'); }
            $start = $dispatch = $renewal->windowStart();
            $end = $renewal->windowEnd() ?? throw new \DomainException('Missing renewal window.');
        } else {
            $sealed = $op->acquisitionAttemptFacts();
            if (!$sealed?->current || $sealed->sealedAt === null || !$sealed->requestDigest) {
                throw new \DomainException('No sealed acquisition attempt.');
            }
            if ($purchase?->sealFunding() === null) { throw new \DomainException('Acquisition seal funding unavailable.'); }
            $window = $op->acquisitionSealWindow() ?? throw new \DomainException('Missing sealed acquisition window.');
            $start = AcquisitionWindow::time($window['start']);
            $end = AcquisitionWindow::time($window['end']);
            $dispatch = $sealed->sealedAt;
        }
        if ($dispatch < $start || $dispatch > $end) { throw new \DomainException('Invalid original window.'); }
        $a = $purchase?->reply()['evidence'] ?? [];
        $record = $renewal?->replyRecord() ?? (!array_key_exists('execution', $a) ? ExecutionRecord::Absent : ($a['execution'] === null ? ExecutionRecord::RecordedNull : ExecutionRecord::Recorded));
        $reply = $renewal ? $renewal->reply() : $a['execution'] ?? null;
        $mode = $renewal?->mode();
        $registration = $renewal ? $renewal->acceptance() : ($purchase?->decision()['evidence']['registration'] ?? $a['registration'] ?? null);
        $raw = $op->action === 'renew' ? $registration : ($a['evidence']['registration'] ?? null);
        $ref = $registration['order_reference'] ?? $raw['orderReference'] ?? null;
        foreach ([$registration, $raw] as $facts) {
            if ($facts !== null && (($facts['query']['name'] ?? null) !== $query->name || ($facts['query']['years'] ?? null) !== $query->years
                || (isset($facts['query']['action']) && $facts['query']['action'] !== $query->action->value)
                || ($facts['order_reference'] ?? $facts['orderReference'] ?? null) !== $ref)) { throw new \DomainException('Contradictory retained acceptance.'); }
        }
        if ($op->action === 'transfer') { $registration = $raw = null; $ref = null; }
        $answer = RegistrarAnswers::answer($op, $domain);
        if ($op->action !== 'transfer' && $op->provider_order_id !== null && $op->provider_order_id !== $ref && $op->provider_order_id !== ($answer['order_reference'] ?? null)) { throw new \DomainException('Order reference changed.'); }
        $execution = null;
        if ($record === ExecutionRecord::Recorded && $raw !== null) {
            $disposition = Disposition::from($reply['disposition']); $send = SendState::from($reply['send_state']);
            if ($send === SendState::Sent && (in_array($disposition, [Disposition::Accepted, Disposition::AcceptedWithDiscrepancy], true)
                || ($disposition === Disposition::Unknown && Profiles::of($binding->registrarKey)?->orderOnUnknownReply && $op->action === 'register' && $ref !== null && ($raw['query']['action'] ?? null) === 'register'))) {
                $execution = new PersistedExecution($binding, $query, $op->operation_key, $disposition, $send, $ref, $mode);
            }
        }
        if(($answer['outcome']??null)==='accepted'&&$op->action!=='transfer'&&!$execution?->capturedUnknown()){
            if($ref!==null&&$ref!==$answer['order_reference']){throw new \DomainException('Support answer conflicts with original order.');}
            $ref=$answer['order_reference'];$record=ExecutionRecord::StaffAnswer;
            $execution=new PersistedExecution($binding,$query,$op->operation_key,Disposition::Accepted,SendState::Sent,$ref,$mode);
        }
        $cost = $renewal ? $renewal->authorizedCost() : (($cost = $purchase?->authorizedCost()) ? new Money($cost['amount'], $cost['currency']) : null);
        $admission = $op->action === 'transfer' ? $purchase?->transferAdmission() : null;
        return new AttemptEvidence($binding, $query, $op->operation_key, $op->authority_generation, $record, $execution ? SendState::Sent : SendState::PossiblySent,
            $dispatch, $end, expectedCharge: $cost,
            seal: DispatchSeal::Sealed, providerReference: $ref, expectedExpiry: $op->expected_expires_at ? new DateEvidence($op->expected_expires_at->format('Y-m-d'), ExpiryPrecision::Date, 'original_expected') : null,
            beforeExpiry: in_array($op->action, ['renew', 'transfer'], true) && ($op->base_expires_at || ($admission['base_expiry'] ?? null)) ? new DateEvidence($op->action === 'transfer' ? $admission['base_expiry'] : $op->base_expires_at->format('Y-m-d'), ExpiryPrecision::Date, 'acquisition_base') : null, executionFacts: $execution, historyAcceptance: $execution && $ref !== null ? null : HistoryAcceptances::load($binding, $query->action, $server), transferReference: $op->action === 'transfer' ? ($a['evidence']['transferReference'] ?? null) : null,
            expectedPrivacy: $op->action === 'transfer' ? ($admission['privacy'] ?? null) : ($op->action === 'register' ? ($op->payload['privacy'] ?? null) : null),
            supportedOrderDate: $binding->registrarKey==='namesilo'&&($answer['outcome']??null)==='accepted'
                ?RegistrarAnswers::processedAt($answer['processed_at']):null,
            historyScan: \Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryScan::load($op->policy['history_scan'] ?? null),
            billZone: $binding->registrarKey === 'enom' ? EnomBillZones::measured($binding, $server) : null,
            expiryUnread: $admission !== null && array_key_exists('base_expiry', $admission) && $admission['base_expiry'] === null,
            grantConsumedAt: $renewal ? null : $sealed->grantConsumedAt);
    }
    /** Exactly one charged original order AND owned full-term expiry; neither read alone is completion. */
    public static function completion(AttemptEvidence $attempt, Evidence $facts, \DateTimeImmutable $now, ?Money &$matchedCharge = null): ?array
    {
        $matchedCharge = null;
        if ($attempt->query->action === \Paymenter\Extensions\Servers\Domains\Data\Action::Transfer
            && ($facts->transfer !== \Paymenter\Extensions\Servers\Domains\Data\TransferStatus::Completed
                || (Profiles::of($attempt->binding->registrarKey)?->transferNumber && (!$attempt->transferReference || $facts->transferReference !== $attempt->transferReference)))) { return null; }
        if ($attempt->query->action === \Paymenter\Extensions\Servers\Domains\Data\Action::Transfer && $attempt->binding->registrarKey === 'namesilo'
            && ($facts->domain?->active !== true || $facts->domain->providerAutoRenew !== false
                || $attempt->expectedPrivacy === null || $facts->domain->privacy === null)) { return null; }
        if (count($facts->candidates) !== 1) { return null; }
        try { $attempt->executionFacts?->requireAttempt($attempt); } catch (\InvalidArgumentException) { return null; }
        $history = $facts->historyComplete && ($attempt->historyAcceptance?->covers($attempt, $now) ?? false);
        $order = $facts->candidates[0]; $domain = $facts->domain; $date = $order->processedAt;
        if (!$order->query->matches($attempt->query) || !$order->binding->matches($attempt->binding)
            || !$domain || !$domain->binding->matches($attempt->binding) || $domain->name !== $attempt->query->name
            || ($attempt->providerReference !== null && $order->providerReference !== $attempt->providerReference)
            || !$order->charge || $order->charge->currency !== 'USD' || !$date || !self::processedWithin($attempt, $date, $order->providerReference, $now)
            || (!$attempt->executionFacts && !$history)
            || ($attempt->providerReference === null && !$history)
            || $domain->owned !== true || !$domain->expiry) { return null; }
        // The matched order can stop further spending even when its amount or expiry cannot settle this attempt.
        $matchedCharge = $order->charge;
        $late = $date->precision === ExpiryPrecision::Instant && new \DateTimeImmutable($date->value) > $attempt->windowEnd;
        if ($late && (!$attempt->expectedExpiry || $domain->providerAutoRenew !== false)) { return null; }
        // A late renewal or an unknown charge must match the original authorized amount exactly.
        if (($late || $attempt->executionFacts?->capturedUnknown()) && (!$attempt->expectedCharge || $attempt->expectedCharge->currency !== 'USD'
            || WriteMoney::compare($order->charge->amount, $attempt->expectedCharge->amount) !== 0)) { return null; }
        $expiry = substr($domain->expiry->value, 0, 10);
        $base = $attempt->beforeExpiry ? new \DateTimeImmutable($attempt->beforeExpiry->value) : $attempt->windowStart;
        $earliest = $base->modify('+'.$attempt->query->years.' years')->modify('-2 days')->format('Y-m-d');
        $latest = ($attempt->beforeExpiry ? $base : $attempt->windowEnd)->modify('+'.$attempt->query->years.' years')->modify('+2 days')->format('Y-m-d');
        if ($attempt->query->action === \Paymenter\Extensions\Servers\Domains\Data\Action::Transfer) {
            if (!self::yearAdded($attempt, $expiry, $date->value, $order->charge->amount)) { return null; }
            if ($attempt->expiryUnread) { $latest = $expiry; }
        }
        // Provider dates may differ by a timezone boundary, but never by a missing year/term.
        if ($expiry < $earliest || $expiry > $latest || ($attempt->expectedExpiry && substr($attempt->expectedExpiry->value, 0, 10) !== $expiry)) { return null; }
        if ($attempt->binding->registrarKey === 'enom') {
            if (!$order->afterExpiry || substr($order->afterExpiry->value, 0, 10) !== $expiry) { return null; }
            if ($order->afterExpiry->precision === ExpiryPrecision::Instant && $domain->expiry->precision === ExpiryPrecision::Instant
                && new \DateTimeImmutable($order->afterExpiry->value) != new \DateTimeImmutable($domain->expiry->value)) { return null; }
        }
        return [...($late ? ['history_lag' => $attempt->historyAcceptance->lagSeconds] : []),
            'transfer_status' => $facts->transfer->value, 'base_expiry' => $attempt->beforeExpiry?->value, 'order_reference' => $order->providerReference, 'charge' => ['amount' => $order->charge->amount, 'currency' => 'USD'],
            'processed_at' => $date->value, 'processed_precision' => $date->precision->value,
            'processed_source' => $date->source, 'processed_timezone' => $date->timezone, 'expiry' => $expiry, 'provider_domain_id' => $domain->providerReference,
            'operation_key' => $attempt->operationKey, 'generation' => $attempt->authorityGeneration,
            'fingerprint' => $attempt->binding->fingerprint, 'query' => ['name' => $attempt->query->name, 'action' => $attempt->query->action->value, 'years' => $attempt->query->years],
            'source' => $attempt->execution===ExecutionRecord::StaffAnswer?'staff_answer':($attempt->executionFacts && $attempt->providerReference !== null ? 'captured_order' : 'accepted_history'),
            'expiry_precision' => $domain->expiry->precision->value, 'observed_corrections' => [
                ...($domain->providerAutoRenew === false ? [] : ['auto_renew']),
                ...($attempt->expectedPrivacy === true && $domain->privacy !== true ? ['privacy'] : []),
            ], 'window_start' => $attempt->windowStart->format(DATE_ATOM),
            'window_end' => $attempt->windowEnd->format(DATE_ATOM)];
    }
    /**
     * A transfer ends exactly its term after the old expiry. Some registries don't publish that date. The registrar's own
     * date then counts when it is at least the term after the order and the charge is exactly the one we authorized.
     */
    public static function yearAdded(AttemptEvidence $attempt, string $expiry, string $processedAt, string $charge): bool
    {
        $ends = static fn (string $from): string => TermSupport::extend(new \DateTimeImmutable($from), $attempt->query->years)->format('Y-m-d');
        if ($attempt->beforeExpiry) { return $expiry === $ends($attempt->beforeExpiry->value); }
        return $attempt->expiryUnread && $attempt->expectedCharge?->currency === 'USD'
            && WriteMoney::compare($charge, $attempt->expectedCharge->amount) === 0 && $expiry >= $ends($processedAt);
    }
    /** Local = UTC + offset: some offset in [-12h, +14h] must fit the sealed window. An instant may follow it only as latestOrder allows. */
    public static function processedWithin(AttemptEvidence $attempt, DateEvidence $date, ?string $reference, ?\DateTimeImmutable $observed = null, int $settledLag = 0): bool
    {
        $zone = new \DateTimeZone('UTC');
        $start = $attempt->windowStart->setTimezone($zone); $end = $attempt->windowEnd->setTimezone($zone);
        if ($date->precision === ExpiryPrecision::Instant) {
            $instant = new \DateTimeImmutable($date->value);
            return $instant >= $start && $instant <= $attempt->latestOrder($observed, $settledLag);
        }
        if ($date->precision !== ExpiryPrecision::Local || $date->source !== 'enom_order_bill_date'
            || $attempt->binding->registrarKey !== 'enom' || !$attempt->executionFacts
            || $attempt->providerReference === null || $reference !== $attempt->providerReference) { return false; }
        try { $attempt->executionFacts->requireAttempt($attempt); } catch (\InvalidArgumentException) { return false; }
        // A coordinate for comparing wall clocks, not an assertion that the observation was UTC.
        $local = new \DateTimeImmutable($date->value, $zone);
        return $local >= $start->modify('-12 hours') && $local <= $end->modify('+14 hours');
    }
}
