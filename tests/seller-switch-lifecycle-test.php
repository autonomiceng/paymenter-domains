<?php
// Seller switch lifecycle: one send without replay for each registrar and action; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/seller-switch-lifecycle.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Models\SalesPolicy;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
$cases = [];
$cases['one-send'] = static function () use (&$checkoutSwitch, &$hook, &$i, &$fixturePorts, &$tlds, &$guarded, &$error, &$cart, &$user, &$name, &$native, &$money, &$orders, &$services): void {
    // A post-admission switch attempt is refused by the policy lock-order guard; checkout rolls back.
    $checkoutSwitch = null;
    Event::listen(App\Events\Order\Created::class, static function () use (&$checkoutSwitch): void {
        if ($checkoutSwitch) { $hook = $checkoutSwitch; $checkoutSwitch = null; $hook(); }
    });
    foreach ([0, 1] as $i) {
        scenarioSwitch($fixturePorts, $tlds[$i]->server_id);
        $guarded = false;
        $checkoutSwitch = static function () use ($fixturePorts, $tlds, $i, &$guarded): void {
            expect(DB::transactionLevel() > 0, 'Native checkout holds its transaction after admission');
            try { scenarioSwitch($fixturePorts, $tlds[1 - $i]->server_id); }
            catch (LogicException $error) { same('Offer writer owns its native-first transaction.', $error->getMessage(), 'Exact policy guard refuses nested switch'); $guarded = true; throw $error; }
        };
        $cart = commerceCart($user); $name = placeholderComFixtureName('inside-checkout-'.$i.'-placeholder.com'); commerceAdd($cart, $native->product($tlds[$i], 'register'), $name);
        $money = scenarioMoney(); $orders = Order::count(); $services = Service::count();
        commerceCheckout($user, $cart); same(null, $checkoutSwitch, 'Checkout pause actually reached'); expect($guarded, 'Policy guard actually refused the switch');
        same(0, Domain::where('reservation_name', $name)->count(), 'Refused switch before binding leaves no reservation');
        same($tlds[$i]->server_id, SalesPolicy::where('tld', 'com')->sole()->server_id, 'Refused switch leaves original policy intact');
        same($money, scenarioMoney(), 'Post-admission refusal rolls back all finance');
        same($orders, Order::count(), 'No partial order'); same($services, Service::count(), 'No partial service');
    }
    echo "Seller switch inside native checkout rolls back for both registrars\n";
};
$cases['enom-register'] = static function () use (&$sellerLifecycle): void {
    $sellerLifecycle(0, 'register');
    echo "Enom register seller-switch lifecycle passed\n";
};
$cases['namesilo-transfer'] = static function () use (&$sellerLifecycle): void {
    $sellerLifecycle(1, 'transfer');
    echo "Namesilo transfer seller-switch lifecycle passed\n";
};
$cases['enom-transfer'] = static function () use (&$sellerLifecycle): void {
    $sellerLifecycle(0, 'transfer');
    echo "Enom transfer seller-switch lifecycle passed\n";
};
$cases['namesilo-register'] = static function () use (&$sellerLifecycle): void {
    $sellerLifecycle(1, 'register');
    echo "Namesilo register seller-switch lifecycle passed\n";
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
