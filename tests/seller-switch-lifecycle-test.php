<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/paired-driver.php';
use App\Models\{Invoice, Order, Service};
use Illuminate\Support\Facades\{DB, Event};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation, SalesPolicy};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;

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
// Each registrar's register and transfer schedules then run on the same fixture: stale carts, contention, unpaid
// funding, reads, seals and unknown workers. Every name is its own, so earlier schedules leave nothing a later one reads.
require __DIR__.'/Support/seller-switch-lifecycle.php';
foreach ([0, 1] as $i) { foreach (['register', 'transfer'] as $action) { $sellerLifecycle($i, $action); } }
echo "Seller switch inside native checkout rolls back, and every lifecycle schedule passed for both registrars\n";
$nativeSuccessful = true;
