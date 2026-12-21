<?php
// Native no-ID settlement among other orders listed in the same days; MIT, Copyright (c) 2026 Autonomic Engineering.
// Settlement reads only orders listed inside the send window, so a batch of other orders neither costs reads nor stalls it.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-no-id-sealed.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, HistoryAcceptances};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 600, 86400, 'namesilo_registration_v1'));
$clock->instant = $clock->now()->modify('+301 seconds');
// Other registrations and renewals of the account, the day before this send, at times outside its window.
$others = static function (int $count): array {
    $rows = [];
    foreach (range(1, $count) as $i) { $rows[(string) (2000 + $i)] = [sprintf('2026-10-17 %02d:%02d:00', intdiv($i, 4), ($i % 4) * 15), 'other-'.$i.'-placeholder.com']; }
    return $rows;
};
$settle = static function (array $others) use ($wire, $reconcile, $op): array {
    $restore = nativeFixtureCheckpoint(); $wire->others = $others; $wire->commands = [];
    try { $result = $reconcile->run($op->id); return [$result->state, $result->provider_order_id, $wire->commands]; }
    finally { $wire->others = []; $restore(); }
};
$results = [
    // About the Dec 18 TEST batch: 12 other orders in the listed days. Each used to cost one orderDetails read.
    'among 12 other orders' => $settle($others(12)),
    // More than 20 orders in the listed days, as a renewal batch makes, used to leave every registration in it unsettled.
    'among 25 other orders' => $settle($others(25)),
];
// An order for this name listed outside the window, with none inside it: every listed order is read and history stays incomplete.
$wire->historyDate = '2026-10-18 02:00:01';
$results['own name outside the window'] = $settle($others(3));
$settled = ['succeeded', '901', ['listOrders', 'orderDetails', 'getDomainInfo']];
same(['among 12 other orders' => $settled, 'among 25 other orders' => $settled,
    'own name outside the window' => ['pending', null, ['listOrders', ...array_fill(0, 4, 'orderDetails'), 'getDomainInfo']]], $results,
    'A registration settles with one order read among other orders; an order for its name outside the window still blocks it');
// Both order batches full and no order inside the window: the order reads leave one request of the
// settlement budget for the domain read, and the history they cut short stays incomplete.
// Order 901 is a renewal here, so only the cut can leave this history incomplete.
$restore = nativeFixtureCheckpoint(); $listed = $others(39); $wire->historyAction = 'renewal';
$wire->others = array_map(static fn ($row) => [null, $row[1]], array_slice($listed, 0, 20, true)) + array_slice($listed, 20, null, true);
$wire->commands = [];
$context = new RequestContext($binding, RequestOrigin::Background, $clock->now()->modify('+300 seconds'), new RequestBudget(25), $clock);
$facts = (new AccountBindings($registry))->reader($binding->serverId)
    ->reconcile(ReconciliationEvidence::attempt($op->fresh(), $op->fresh()->domain, $binding), $context)->result()->evidence();
same([true, false, 'getDomainInfo', 25, 1], [$facts->domain?->owned, $facts->historyComplete, end($wire->commands), count($wire->commands), $context->failedExchanges()],
    'Order reads stop in time for the domain read, and the shortened history stays incomplete and reports the read as interrupted');
$wire->others = []; $wire->historyAction = 'registration'; $restore();
echo "Native NameSilo no-ID settlement among other orders passed\n"; $nativeSuccessful = true;
