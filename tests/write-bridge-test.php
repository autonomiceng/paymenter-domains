<?php
// Synthetic admitted bridges; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/write-fixture.php';
require_once __DIR__.'/Support/staff-panel.php';
use App\Models\Service;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{Action, Money, Query, RequestBudget, RequestContext, RequestOrigin};
$off = new WriteFeatures;
foreach ([Action::Register, Action::Transfer, Action::Renew] as $action) { commerceReject(fn () => $off->requireEnabled($action)); }
commerceReject(fn () => $off->requireManagement());
$op = $new(placeholderComFixtureName('write-disabled-placeholder.com')); $bridge = $build($enomBinding, $op, $off);
$result = $engine->execute($op->id); same('held', $result->state, 'Disabled writes hold'); same('write_disabled', $result->safe_code, 'Neutral reason');
same(null, $result->acquisitionAttempt()?->attempt(), 'Disabled write creates no attempt'); same(0, $preflight->calls, 'Disabled gate blocks read transport too'); same([], $transport->calls, 'No write transport');
$stale = $new(placeholderComFixtureName('disabled-stale-placeholder.com')); $claims->claim($stale->id);
$clock->instant = $clock->now()->modify('+361 seconds'); $stale = $engine->execute($stale->id);
same(['held', 'write_disabled', 'absent', null], [$stale->state, $stale->safe_code, ($stale->acquisitionAttempt()?->attempt() ?? [])['seal'], \Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations::worker($stale)],
    'Disabled writes leave the expired unsealed worker in an admission hold');
app()->instance(Clock::class, $clock);
$staff = staffUser(['admin.domains.view', 'admin.domains.manage', 'admin.invoices.update']);
$priorUser = Auth::user();
Auth::setUser($staff);
try {
    expect(OperationActions::relevant('refund', $stale), 'Staff can cancel the unsent purchase');
} finally {
    $priorUser ? Auth::setUser($priorUser) : Auth::forgetUser();
}
$refunds = new Refunds($clock);
$refunds->refundHeld($staff, $stale->id, 'staff_review');
$stale = $stale->fresh();
same(Service::STATUS_CANCELLED, $stale->domain->service->status, 'Cancel and refund closes the service');
same(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($stale->amount), MoneyFacts::returnOf($stale)['minor'] ?? null, 'The full unsent purchase payment is returned');
$returned = nativeFinancialSnapshot($stale);
same(null, $refunds->creditRejected($stale->id), 'A retry starts no second return');
same($returned, nativeFinancialSnapshot($stale), 'The settled return is unchanged after retry');
same([], $transport->calls, 'Cancellation and refund leave the purchase unsent');
$clock->instant = $clock->now()->modify('-361 seconds');
$op = $new(placeholderComFixtureName('bridge-enom-placeholder.com')); $bridge = $build($enomBinding, $op);
$result = $engine->execute($op->id); same(1, count($transport->calls), 'Enom bridge called once');
same('uncertain', $result->state, 'Bridge does not interpret outcome'); $call = $transport->calls[0];
same('https://resellertest.enom.com/interface.asp', $call['origin'], 'Fixed test origin'); same(25000, $call['timeoutMs'], 'Full bounded deadline');
same($op->payload, $call['payload'], 'Only locked frozen payload reaches wire port');
same('6.00', $call['op']->authorizedCost->amount, 'The sealed cost matches the fresh registrar quote');
commerceReject(fn () => $bridge->register($call['op'], $call['context']));
commerceReject(fn () => $bridge->register(clone $call['op'], $call['context']));
commerceReject(fn () => $bridge->register($call['op'], new RequestContext($enomBinding, RequestOrigin::Background, $call['context']->deadline, new RequestBudget(1), $clock)));
$forged = new AdmittedOperation($enomBinding, new Query('forged-placeholder.com', Action::Register, 1), 'forged', 'claim', 1, 'funding', str_repeat('a', 64), new Money('1.00', 'USD'));
commerceReject(fn () => $bridge->register($forged, $call['context']));
// Holding the transport itself is insufficient: its final entry consumes a live engine grant.
$accepted = new WriteAcceptance($enomBinding, true, true, 25,catalogue: $GLOBALS['caps']??null);
commerceReject(fn () => $protocol->register($forged, $call['context'], $engine, new WriteFeatures(registration: true), $accepted));
commerceReject(fn () => $protocol->register($call['op'], $call['context'], $engine, new WriteFeatures(registration: true), $accepted));
try { $protocol->sendRegistration($forged, $call['context'], [], 'https://invalid.example', 1); expect(false, 'Wire method must be inaccessible'); } catch (Error) {}
commerceReject(fn () => $bridge->transferIn($call['op'], $call['context']));
expect(!is_callable([$bridge, 'renew']), 'The acquisition bridge has no renewal entry point');
same(1, count($transport->calls), 'Descriptors, clones, contexts and other methods confer no authority');
$transport->fail = true; $op = $new(placeholderComFixtureName('bridge-lost-placeholder.com')); $build($enomBinding, $op); $result = $engine->execute($op->id); $transport->fail = false;
$reply = $result->acquisitionAttempt()?->reply()['evidence'] ?? [];
expect(array_key_exists('execution', $reply) && $reply['execution'] === null, 'Thrown transport retains recorded-null uncertainty');
same('uncertain', $result->state, 'No retry on transport exception');
$nativeBeforeReplay = nativeFinancialSnapshot($op);
$engine->execute($op->id); same(2, count($transport->calls), 'No replay');
same($nativeBeforeReplay, nativeFinancialSnapshot($op), 'Replay preserves native/financial state');
echo "Admitted dual-driver write bridge checks passed\n"; $nativeSuccessful = true;
