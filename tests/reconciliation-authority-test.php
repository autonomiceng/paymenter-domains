<?php
// Enom 444f31c uncertain disposition/automatic-refresh; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require_once __DIR__.'/Support/staff-panel.php';
$fixtureReadyRegistration = true;
require __DIR__.'/Support/reconciliation-fixture.php';
use Illuminate\Support\Facades\{Auth, Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Admin\Support\RequestFacts;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts;
use Paymenter\Extensions\Servers\Domains\Services\RegistrarCheck;
same(5,Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation::POLL_LIMIT,'Shared engine poll limit stays five');
foreach (['generation', 'cancelled', 'reversal', 'changed', 'paused'] as $race) {
    // These cases share the catalogue at the same fixture instant until processing is re-enabled.
    [$op, $binding] = $prepare(placeholderComFixtureName('authority-'.$race.'-placeholder.com'), refreshCatalogue: $race === 'generation');
    $observation->during = static function () use ($op, $race, $readBindings, $binding): void {
        if ($race === 'generation') { DB::table('domains_domains')->where('id', $op->domain_id)->update(['authority_generation' => 2]); }
        if ($race === 'cancelled') { DB::table('services')->where('id', $op->service_id)->update(['status' => 'cancelled']); }
        if ($race === 'reversal') { App\Models\InvoiceTransaction::create(['invoice_id' => $op->invoice_id, 'amount' => '-1000.00', 'fee' => '0.00', 'status' => 'succeeded']); }
        if ($race === 'changed') { $op->fresh()->update(['safe_code' => 'staff_review']); }
        if ($race === 'paused') { $readBindings->setProcessing($binding->serverId, false); }
    };
    $result = $reconcile->run($op->id);
    $allowsCompletion = in_array($race, ['paused', 'reversal'], true);
    same($allowsCompletion ? 'succeeded' : 'pending', $result->state, 'Fresh authority blocks stale reads; pause and post-send loss allow completion');
    if (!$allowsCompletion) { same(null, $result->domain->provider_expires_at, 'No resurrection or anchoring after authority change'); }
    if ($race === 'paused') { $readBindings->setProcessing($binding->serverId, true, syntheticActivation()); }
}
// Re-enabling processing advanced the publication revision. Refresh before the next checkout.
[$op] = $prepare(placeholderComFixtureName('bounded-poll-placeholder.com')); $observation->fault = 'term';
for ($i = 0; $i < 7; $i++) { $reconcile->run($op->id); }
same(5, $op->fresh()->policy['reconciliation']['polls'], 'Unresolved cost poll capped at five');
same(35, count($observation->calls), 'Bounded covered polls; never a registrar write');
same('poll_limit_reached', $op->fresh()->policy['reconciliation']['reason'], 'Distinct durable limit alert');
$reconcile->resume($op->id, 'provider_facts_updated'); $observation->fault = '';
same('succeeded', $reconcile->run($op->id)->state, 'Audited resume permits later decisive observation without replay');
commerceReject(fn () => $op->fresh()->update(['policy' => [...$op->fresh()->policy, 'reconciliation_resumptions' => []]]));
foreach (['info_missing', 'expiry_missing'] as $missing) {
    [$op] = $prepare(placeholderComFixtureName('retry-'.str_replace('_', '-', $missing).'-placeholder.com'), refreshCatalogue: false); $observation->fault = $missing;
    for ($i = 0; $i < 6; $i++) { $reconcile->run($op->id); }
    same(0, $op->fresh()->policy['reconciliation']['polls'], 'Failed required ownership/expiry reads never consume covered polls');
    $observation->fault = ''; same('succeeded', $reconcile->run($op->id)->state, 'Recovered required read completes without manual resume');
}
[$op] = $prepare(placeholderComFixtureName('active-lease-placeholder.com'), 'absent', refreshCatalogue: false);
$reconcile->run($op->id); same([], $observation->calls, 'Live sealed worker cannot race reconciliation');
[$op, $binding] = $prepare(placeholderComFixtureName('before-dispatch-placeholder.com'), 'preseal', refreshCatalogue: false);
$clock->instant = new DateTimeImmutable('2026-10-18T12:06:01Z');
\Paymenter\Extensions\Servers\Domains\Services\HistoryAcceptances::save(new \Paymenter\Extensions\Servers\Domains\Data\HistoryAcceptance($binding, 'America/Los_Angeles', 0, 86400, 'enom_registration_v1'));
same('uncertain', $reconcile->run($op->id)->state, 'Charge before sealed dispatch cannot belong to original attempt');
[$op] = $prepare(placeholderComFixtureName('atomic-completion-placeholder.com'), refreshCatalogue: false); $failOnce = true;
App\Models\Service::updated(static function ($service) use ($op, &$failOnce): void {
    if ($failOnce && $service->id === $op->service_id && $service->status === 'active') { $failOnce = false; throw new RuntimeException('Synthetic completion persistence failure'); }
});
try { $reconcile->run($op->id); expect(false, 'Persistence failure propagated'); } catch (RuntimeException) {}
same('pending', App\Models\Service::find($op->service_id)->status, 'Native activation rolled back with operation/domain decision');
same('pending', $op->fresh()->state, 'Operation remains unresolved after failed atomic completion');
same(null, $op->fresh()->domain->provider_expires_at, 'No partial anchor after persistence failure');

// An inline request with an otherwise valid claim key has no registrar-read authority.
[$op] = $prepare(placeholderComFixtureName('legacy-adoption-refused-placeholder.com'), 'captured', refreshCatalogue: false);
$legacy = $op->acquisitionAttempt()?->attempt();
restoreAcquisitionFixture([...$op->getRawOriginal(), 'attempt' => Crypt::encryptString(json_encode($legacy, JSON_THROW_ON_ERROR)),
    'funding' => Crypt::encryptString(json_encode($op->funding, JSON_THROW_ON_ERROR)),
    'started_at' => OperationAttempts::at($op->started_at), 'request_fingerprint' => $op->request_fingerprint]);
$clock->instant = $clock->now()->modify('+1 second');
$result = $reconcile->run($op->id);
same([], $observation->calls, 'A refused adoption grants no registrar read');
same(['uncertain', true, 'attempt_adoption_refused'], [$result->state, $result->policy['reconciliation']['staff_alert'],
    $result->policy['reconciliation']['reason']], 'Staff can see why the original attempt could not be checked');
$check = RegistrarCheck::status($result);
app()->instance(Clock::class, $clock);
Auth::setUser(staffUser(['admin.domains.view']));
$notice = RequestFacts::notice($result);
same(['unavailable', 'attempt_adoption_refused', false], [$check['outcome'] ?? null, $check['reason'] ?? null,
    $check['read_attempted'] ?? null], 'The result distinguishes a local refusal from a registrar check');
same([null, null], [$notice['action'] ?? null, $notice['primary'] ?? null], 'The local refusal offers no registrar next step');

echo "Reconciliation authority, cancellation, payment reversal and bounded alerts passed\n"; $nativeSuccessful = true;
