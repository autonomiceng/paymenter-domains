<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/stored-waits.php';
require_once __DIR__.'/reserved-fixtures.php';
require_once __DIR__.'/paired-driver.php';
use App\Models\{Invoice, Order, Service};
use Illuminate\Support\Facades\{DB, Event};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation, SalesPolicy};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;

// Deterministic schedules; concurrent database locking needs separate InnoDB acceptance.
$sellerLifecycle = static function (int $i, string $action) use ($fixturePorts, $tlds, $user, $native,
    $scenarioNew, $scenarioCompose, $state, $scenarioSends, $inputs, &$engine): void {
    if ($tlds[$i]->registrar_key === 'enom') { fixtureTestTransfers($tlds[$i]->server_id); }
    scenarioSwitch($fixturePorts, $tlds[$i]->server_id);
    $cart = commerceCart($user); commerceAdd($cart, $native->product($tlds[$i], $action), placeholderComFixtureName('stale-'.$i.'-'.$action.'-placeholder.com'));
    $checkout = Livewire\Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits', false);
    $money = scenarioMoney(); $orders = Order::count(); $services = Service::count();
    foreach ([1 - $i, $i] as $seller) {
        scenarioSwitch($fixturePorts, $tlds[$seller]->server_id);
        $checkout->call('checkout');
        same($money, scenarioMoney(), 'Old receipt stays stale even after switching back');
        same($orders, Order::count(), 'Stale checkout creates no order'); same($services, Service::count(), 'Stale checkout creates no service');
    }
    // Two valid carts exist together before either action reserves the canonical name.
    $name = placeholderComFixtureName('contended-'.$i.'-'.$action.'-placeholder.com');
    $winner = commerceCart($user); commerceAdd($winner, $native->product($tlds[$i], $action), strtoupper($name).'.');
    $loser = commerceCart($user); commerceAdd($loser, $native->product($tlds[$i], $action === 'register' ? 'transfer' : 'register'), $name);
    commerceCheckout($user, $winner); $money = scenarioMoney(); $orders = Order::count(); $services = Service::count();
    commerceCheckout($user, $loser);
    same(1, Domain::where('reservation_name', $name)->count(), 'Register/transfer carts have one canonical winner');
    same($money, scenarioMoney(), 'Losing cart creates no debt, credit or payment'); same($orders, Order::count(), 'No losing order'); same($services, Service::count(), 'No losing service');

    $op = $scenarioNew($i, $action, placeholderComFixtureName('unpaid-switch-'.$i.'-'.$action.'-placeholder.com'), false);
    $scenarioCompose($i, $action); $state->calls = [];
    $debt = Invoice::findOrFail($op->invoice_id)->getRawOriginal();
    scenarioRetained($op->domain, static fn () => scenarioSwitch($fixturePorts, $tlds[1 - $i]->server_id));
    (new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts)->operation($op->fresh());
    StoredWait::unpaid($op,'pending')->check('Native runtime leaves unpaid obligation dispatchable after future payment');
    same([], $scenarioSends(), 'Unpaid original obligation never dispatches');
    same($debt, Invoice::findOrFail($op->invoice_id)->getRawOriginal(), 'Seller change leaves unpaid debt frozen');
    scenarioFund($op);
    if ($action === 'transfer') { $inputs->paymentAccepted($op->id); }
    $money = scenarioMoney(); $result = $engine->execute($op->id);
    scenarioExecution($result); same($money, scenarioMoney(), 'Funded dispatch retains all native finance');
    same('pending', $result->state, 'Original unpaid order funds and dispatches with another seller');
    same($tlds[$i]->server_id, $result->server_id, 'Payment does not rebind old seller'); same(1, count($scenarioSends()), 'One monetary send after funding');

    foreach (['first-read', $action === 'register' ? 'before-send' : 'second-read', 'sealed-unknown'] as $phase) {
        $op = $scenarioNew($i, $action, placeholderComFixtureName($phase.'-'.$i.'-'.$action.'-placeholder.com'));
        $scenarioCompose($i, $action); $state->calls = []; $state->reads = 0; $switched = 0;
        $switch = static function () use ($fixturePorts, $tlds, $i, &$switched): void {
            same(0, DB::transactionLevel(), 'Competing seller schedule runs outside financial locks');
            scenarioSwitch($fixturePorts, $tlds[1 - $i]->server_id); $switched++;
        };
        $state->during = in_array($phase, ['sealed-unknown', 'before-send'], true) ? null : static function ($read) use ($phase, $switch): void {
            if ($read === ($phase === 'first-read' ? 1 : 2)) { $switch(); }
        };
        $state->duringWrite = $phase !== 'before-send' ? null : static function ($command) use ($switch, $op): void {
            if ($command !== 'Purchase' && $command !== 'registerDomain') { return; }
            same('sealed', ($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Send boundary retains durable seal'); $switch();
        };
        $armed = $phase === 'sealed-unknown';
        Operation::updated(static function ($saved) use (&$armed, $op, $switch): void {
            if (!$armed || $saved->id !== $op->id || (($saved->acquisitionAttempt()?->attempt() ?? [])['seal'] ?? null) !== 'sealed') { return; }
            $armed = false;
            DB::afterCommit(static function () use ($saved, $switch): void {
                same('sealed', ($saved->fresh()->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Seal is durable before seller switch'); $switch();
            });
        });
        $state->mode = $phase === 'sealed-unknown' ? 'lost' : '';
        $money = scenarioMoney(); $result = $engine->execute($op->id);
        scenarioExecution($result, $phase === 'sealed-unknown');
        same($money, scenarioMoney(), 'Read/seal switch and dispatch add no financial rows');
        $state->during = null; $state->duringWrite = null; $state->mode = '';
        same(1, $switched, 'Requested lifecycle switch actually executed');
        same($tlds[$i]->server_id, $result->server_id, 'Dispatch uses original holder');
        same(1, count($scenarioSends()), 'Exactly one write across '.$phase);
        same($phase === 'sealed-unknown' ? 'uncertain' : 'pending', $result->state, 'Conservative lifecycle result');
        $calls = $state->calls;
        foreach ([null, $i, 1 - $i, $i] as $seller) {
            scenarioRetained($result->domain, static function () use ($fixturePorts, $tlds, $seller, $engine, $op): void {
                scenarioSwitch($fixturePorts, $seller === null ? null : $tlds[$seller]->server_id); $engine->execute($op->id);
            });
        }
        same($calls, $state->calls, 'Repeated workers cannot replay after seller changes');
        commerceReject(fn () => RefundProof::requireUnsent($result->fresh(), $result->domain->fresh()));
        expect(DomainReservations::held($result->domain->domain), 'The original order still holds the name');
    }
};
