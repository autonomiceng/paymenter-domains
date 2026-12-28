<?php
// Native no-ID accepted-history completion; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-no-id-sealed.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, HistoryAcceptance};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs;
use Paymenter\Extensions\Servers\Domains\Holding\History\DomainHistory;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
// No check has run yet. The passing of two hours alone does not give staff a job.
$start = $clock->now(); $pending = $op->fresh(); $d = $pending->domain;
$clock->instant = $pending->acquisitionAttempt()->sentAt()->modify('+2 hours');
same(ObligationAlerts::CLEAR, ObligationAlerts::review($pending, $d->operations()->get(), $d, $clock->now()->getTimestamp()), 'The accepted order has no staff step yet');
$registration = static fn (Reader $reader) => collect(DomainHistory::entries($d, DomainStateInputs::one($d), $reader))->firstWhere('kind', 'register');
$history = static fn (Reader $reader) => $registration($reader)['outcome'];
same(['sent', 'sent'], array_map($history, Reader::cases()), 'Both histories keep the registration in progress until staff have a step');
$named = static fn (Reader $reader) => str_contains(implode(' ', $registration($reader)['lines']), 'NameSilo');
same([false, true], [$named(Reader::Customer), $named(Reader::Staff)], 'Only staff see the registrar identity in registration history');
$clock->instant = $start;
// TEST accounts have built-in registration history; a Live deployment has none until it is saved.
$environment = config('domains.namesilo_account.environment'); config(['domains.namesilo_account.environment' => 'live']);
for ($i = 0; $i < 6; $i++) { $result = $reconcile->run($op->id); }
same('pending', $result->state, 'Unaccepted no-ID history stays pending without consuming covered polls');
same(0, $result->policy['reconciliation']['polls'], 'Absent acceptance cannot exhaust recovery');
same(0, $wire->calls, 'Absent acceptance does no provider work');
same(['awaiting_answer', 'NameSilo'], [$result->policy['status_check']['outcome'] ?? null, $result->policy['status_check']['registrar'] ?? null], 'Absent acceptance leaves the NameSilo answer step');
config(['domains.namesilo_account.environment' => $environment]);
HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 600, 86400, 'namesilo_registration_v1'));
for ($i = 0; $i < 6; $i++) { $result = $reconcile->run($op->id); }
same(0, $result->policy['reconciliation']['polls'], 'History lag cannot exhaust recovery'); same(0, $wire->calls, 'Uncovered history does no provider work');
$clock->instant = $result->acquisitionAttempt()->sentAt()->modify('+119 minutes');
$wire->orderCredit = ['credited_amount' => '8.95'];
$result = $reconcile->run($op->id);
$review = static fn () => ObligationAlerts::review($result, $result->domain->operations()->get(), $result->domain, $clock->now()->getTimestamp());
expect(in_array('orderDetails', $wire->commands, true), 'The check reads the credited registration');
same(ObligationAlerts::CLEAR, $review(), 'An accepted registration stays quiet at 1:59 even with a credit');
$clock->instant = $clock->now()->modify('+1 minute');
expect($result->policy['status_check']['next_at'] > $clock->now()->getTimestamp(), 'Another registration check is still planned');
same(ObligationAlerts::ACTIVE, $review(), 'At two hours staff must check the registration');
same(['review', 'review'], array_map($history, Reader::cases()), 'Both histories reflect the open review');
$wire->orderCredit = [];
$clock->instant = $clock->now()->setTimestamp($result->policy['status_check']['next_at']);
// Our own daily limit stops a status check the same way at either registrar: it says so, names its next check and spends no read.
$saved = $result->only(['policy', 'safe_code']); $limited = [];
foreach ([new EnomSendRefused('over_limit', 1000), new CallRefused(1000)] as $refusal) {
    $op->fresh()->update($saved); $wire->during = $refuse = static function () use ($wire, $refusal, &$refuse): never { $wire->during = $refuse; throw $refusal; };
    $result = $reconcile->run($op->id); $check = $result->policy['status_check'];
    $limited[] = [$result->state, $result->safe_code, $result->policy['reconciliation'], $check['outcome'], $check['reason'], $check['next_at'],
        RegistrarCheck::for($result)['body'], RegistrarCheck::step($result)['title']];
}
same(['pending', 'deferred', 'send_limit'], [$limited[0][0], $limited[0][3], $limited[0][4]], 'A used-up daily limit defers the check');
expect($limited[0][5] > $clock->now()->getTimestamp(), 'A deferred check names its next check');
same($limited[0], $limited[1], 'NameSilo reports its used-up daily limit as Enom does');
foreach ([6, 7] as $shown) { expect(str_contains($limited[0][$shown], '1,000'), 'Staff read which limit stopped the check'); }
expect(!str_contains(RegistrarCheck::forCustomer($result)['body'], '1,000'), 'Customers do not read our limit');
same($saved['policy']['reconciliation']['polls'], $result->policy['reconciliation']['polls'], 'A check we never sent spends no read');
$clock->instant = $clock->now()->setTimestamp($check['next_at']); $wire->during = null;
$wire->omit=['private'];
$result = $reconcile->run($op->id); same('succeeded', $result->state, 'Accepted unique history completes no-ID native operation');
same('901', $result->provider_order_id, 'Read-confirmed order persisted'); same('active', $result->domain->status, 'Final ownership');
same(null, ($result->acquisitionAttempt()?->attempt() ?? [])['registration']['order_reference'], 'Original missing order ID remains immutable');
same(['privacy'], $result->policy['reconciliation']['observed_corrections'], 'Omitted protection leaves only the free privacy correction from this read');
same('registration_correction_required', $result->safe_code, 'Correction work retained after financial completion');
$before = $wire->calls; $reconcile->run($op->id); same($before, $wire->calls, 'No replay or repeated provider read after completion');
echo "Native NameSilo no-ID accepted-history unique completion passed\n"; $nativeSuccessful = true;
