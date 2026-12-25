<?php
// Enom 444f31c reconciliation-registration/provider-disposition/automatic-refresh; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureEnding = 'example.com';
require __DIR__.'/Support/reconciliation-fixture.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
use Paymenter\Extensions\Servers\Domains\Data\{
    DateEvidence, Disposition, DriverResult, Evidence, ExpiryPrecision, RegistrationEvidence, ResultReason,
    SendState,
};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{Environment as EnomEnvironment, ReadCommand, Transport};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
// A sealed unknown attempt is otherwise eligible; current native funding must refuse before any read.
foreach (['pending', 'paid'] as $invoiceStatus) {
    [$op, $binding] = $prepare(reservedFixtureName('initially-unfunded-'.$invoiceStatus.'.example.com'), 'null');
    HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 0, 86400, 'enom_registration_v1'));
    $clock->instant = new DateTimeImmutable('2026-10-18T12:06:01Z');
    $attempt = ReconciliationEvidence::attempt($op, $op->domain, $binding);
    expect($attempt->historyAcceptance?->covers($attempt, $clock->now()), 'M9 '.$invoiceStatus.' history gate permits observation');
    Illuminate\Support\Facades\DB::table('invoice_transactions')->where('invoice_id', $op->invoice_id)->delete();
    Illuminate\Support\Facades\DB::table('invoices')->where('id', $op->invoice_id)->update(['status' => $invoiceStatus]);
    $money = $nativeMoney(); $writes = $writer->calls;
    $result = $reconcile->run($op->id);
    same([[], $writes], [$observation->calls, $writer->calls], 'M9 '.$invoiceStatus.' reconciliation makes zero provider calls');
    same(['uncertain', 'reconciliation_required', 'registration_pending', $op->domain->domain, null, null, null, null],
        [$result->state, $result->safe_code, $result->domain->status, $result->domain->reservation_name,
            $result->domain->provider_expires_at, $result->confirmed_expires_at, $result->cost['actual'] ?? null,
            $result->domain->renewal_policy['billing_anchor'] ?? null], 'M9 '.$invoiceStatus.' remains unresolved and reserved');
    same($money, $nativeMoney(), 'M9 '.$invoiceStatus.' preserves invoices, items, transactions, credits and jobs');
}
[$op] = $prepare(reservedFixtureName('unique-completion.example.com'));
same('registration_correction_required', $op->safe_code, 'Correction selector retained');
$result = $reconcile->run($op->id);
same('succeeded', $result->state, 'Unique original ID and actual charge complete');
same('8.95', $result->cost['actual']['amount'], 'Actual charge differs from authorized cost without floor');
same('active', $result->domain->status, 'Owned only on financial proof');
same('2027-10-18', $result->domain->provider_expires_at->format('Y-m-d'), 'Dedicated expiry and order corroborate despite purchase discrepancy');
same('2027-10-18', $result->domain->renewal_policy['billing_anchor']['expiry'], 'Financial anchor uses proven expiry');
same(null, App\Models\Service::find($op->service_id)->expires_at, 'Native annual expiry remains disabled');
same('paid', App\Models\Invoice::find($op->invoice_id)->status, 'Invoice untouched');
same(true, $result->policy['reconciliation']['staff_alert'], 'Corrections/changed cost alert staff');
same('authorization_required', ($result->acquisitionAttempt()?->attempt() ?? [])['corrections']['nameservers']['state'], 'No implicit management write');
$before = $observation->calls; $reconcile->run($op->id); same($before, $observation->calls, 'Completed operation repeats without provider calls');
commerceReject(fn () => operationWrite($result->fresh(), ['cost' => [...$result->cost, 'actual' => ['amount' => '0.00', 'currency' => 'USD']]]));
foreach (['zero', 'multiple', 'term'] as $fault) {
    [$op] = $prepare(reservedFixtureName('unresolved-'.$fault.'.example.com')); $observation->fault = $fault;
    $result = $reconcile->run($op->id); same('pending', $result->state, 'Missing/ambiguous/wrong-term evidence stays pending');
    same(null, $result->cost['actual'] ?? null, 'No manufactured actual charge');
    same(null, $result->domain->provider_expires_at, 'No anchor from provider observation alone');
    same(true, $result->policy['reconciliation']['staff_alert'], 'Durable unresolved alert');
}
// An unavailable optional DNS read after a proven, charged registration still completes it once, with no second Purchase.
require_once __DIR__.'/Support/WireLimit.php';
$dnsDown = new class($wire, $observation) implements Transport {
    public function __construct(private $inner, private $state) {}
    public function send(EnomEnvironment $env, ReadCommand $command, array $parameters, string $uid, string $token, int $timeoutMs): string {
        if ($command !== ReadCommand::Nameservers) { return $this->inner->send($env, $command, $parameters, $uid, $token, $timeoutMs); }
        $this->state->calls[] = $command; throw new RuntimeException('Synthetic transport failure');
    }
};
$dnsRegistry = new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$dnsRegistry->register('enom', ['token'], $verify, fn ($b, $c) => new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver(
    new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter($b, 'account-enom', $c['token'], $dnsDown), [$fixtureEnding]));
$dnsReconcile = new \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation($claims,
    new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($dnsRegistry), $clock);
// A busy read slot at the DNS read after exact payment proof also leaves the registration to complete, with no DNS wire.
$runtimeClass = \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class;
$limiterClass = \Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class;
foreach (['unavailable' => 8, 'busy' => 7] as $fault => $slots) {
    [$op] = $prepare(reservedFixtureName('dns-'.$fault.'.example.com')); $observation->fault = ''; $observation->calls = [];
    $savedBindings = app()->getBindings(); $savedInstances = [];
    foreach ([$runtimeClass, $limiterClass] as $class) { if (app()->bound($class)) { $savedInstances[$class] = app($class); } }
    $limiter = new WireLimit($slots);
    app()->instance($runtimeClass, new stdClass); app()->instance($limiterClass, $limiter);
    try {
        $money = $nativeMoney(); $writes = $writer->calls;
        $result = $dnsReconcile->run($op->id);
        if ($fault === 'unavailable') { same(ReadCommand::Nameservers, end($observation->calls), 'The optional DNS read was tried and failed'); }
        else { same([8, false], [$limiter->calls, in_array(ReadCommand::Nameservers, $observation->calls, true)], 'The busy slot refuses the DNS read after the payment proof, before any DNS wire'); }
        same('succeeded', $result->fresh()->state, 'A DNS read that is '.$fault.' does not stop the paid registration from completing');
        same(['9001', ['amount' => '8.95', 'currency' => 'USD'], '2027-10-18', '456'],
            [$result->provider_order_id, $result->cost['actual'], $result->confirmed_expires_at->format('Y-m-d'), $result->domain->fresh()->provider_domain_id],
            'The completed registration keeps its order, charge, expiry and registrar domain ID: '.$fault);
        same([$money, $writes], [$nativeMoney(), $writer->calls], 'The registration keeps its money and is never purchased again: '.$fault);
    } finally {
        foreach ([$runtimeClass, $limiterClass] as $class) {
            app()->offsetUnset($class);
            if (isset($savedBindings[$class])) { app()->bind($class, $savedBindings[$class]['concrete'], $savedBindings[$class]['shared']); }
            if (isset($savedInstances[$class])) { app()->instance($class, $savedInstances[$class]); }
        }
    }
}
$nativeSuccessful=true;echo "Native reconciliation scenario passed.\n";
