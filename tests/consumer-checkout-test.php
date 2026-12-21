<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/ConsumerFixtures.php';
require_once __DIR__.'/Support/stored-waits.php';

use App\Helpers\ExtensionHelper;
use App\Models\{Invoice, Product};
use Illuminate\Support\Facades\{DB, Queue};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures as Fixtures;

$cartOffer = Fixtures::startCartCheckout();
$product = Product::findOrFail($cartOffer['product_id']);
same($cartOffer['server_id'], $product->server_id, 'Registration product belongs to this seller');
$user = commerceUser();
Fixtures::establishedCartOwner($user->id);
same(1, Invoice::where('user_id', $user->id)->where('status', 'paid')->count(), 'Established owner has a prior receipt');
$cart = commerceCart($user);
$name = placeholderComFixtureName('three-placeholder.com');
$before = Fixtures::cartReads();
$line = commerceAdd($cart, $product, $name, 3);
expect(Fixtures::cartLineEligible($line->id, $name) && !Fixtures::cartLineEligible($line->id, 'other.example'), 'Check belongs to this line and name');
// A plan change must not reuse a receipt from another term, even for the same cart and name.
DB::beginTransaction();
try {
    $line->updateQuietly(['plan_id'=>$product->plans()->where('billing_period', 1)->sole()->id]);
    expect(!Fixtures::cartLineEligible($line->id, $name), 'Three-year check cannot authorize one year');
} finally { DB::rollBack(); }
same($before+1, Fixtures::cartReads(false), 'Admission reads once');
expect(Fixtures::cartLineEligible($line->id, $name), 'Reuse a fresh check without reading again');
same($before+1, Fixtures::cartReads(advanceMinutes:5), 'Reuse has no new read');
expect(!Fixtures::cartLineEligible($line->id, $name), 'The same check expires');
commerceReject(fn()=>commerceAdd($cart, $product, placeholderComFixtureName('taken-placeholder.com')));
same($before+2, Fixtures::cartReads(true), 'The unavailable name was checked');

Fixtures::enableCartBilling();
config(['queue.default'=>'database']);
checkedAttempt([1, 1], fn()=>commerceCheckout($user, $cart),
    fn()=>[Invoice::where('status', 'pending')->count(), Operation::count()], 'Issue one invoice and registration')->assertHasNoErrors();
$invoice = Invoice::where('status', 'pending')->sole();
$item = $invoice->items()->sole();
$op = Operation::where('invoice_item_id', $item->id)->sole();
StoredWait::unpaid($op, 'pending')->check('Checkout keeps the issued line unpaid');
$outcome = Fixtures::checkoutOutcome($item->id);
same([$name, 3, '28.60'], [$outcome['name'], $outcome['term'], $outcome['amount']], 'The frozen three-year total');
$queued = count(Fixtures::queuedCheckoutRequests());
checkedWait(StoredWait::paidUnclaimed($op), fn()=>ExtensionHelper::addPayment($invoice, null, 28.60, transactionId:'fixture-checkout'),
    fn()=>Fixtures::cartReads(), 'Payment does not run the worker');
same(['native-create', $outcome['request']], array_slice(Fixtures::queuedCheckoutRequests(), $queued), 'One native job then this exact registration');

Queue::pushRaw(json_encode(['displayName'=>'OtherJob'], JSON_THROW_ON_ERROR));
same(['native-create', $outcome['request'], 'unknown'], array_slice(Fixtures::queuedCheckoutRequests(), $queued),
    'An unrelated job cannot disappear from the checkout delta');

$long = $product->plans()->where('billing_period', 3)->sole()->prices()->sole();
$storefront = app(Storefront::class);
$storefront->offer('com', 'register', 3);
Fixtures::seedOffer($cartOffer['server_id'], 'com', ['sell'=>true, 'longest'=>1, 'transfers'=>true]);
$storefront->offer('com', 'register', 1);
commerceReject(fn()=>$storefront->offer('com', 'register', 3));
same($long->getAttributes(), $long->fresh()->getAttributes(), 'Withdrawing a term keeps its native history');
echo "Consumer checkout passed.\n";
$nativeSuccessful = true;
