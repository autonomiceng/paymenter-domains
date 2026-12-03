<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use App\Models\{Invoice, Order};
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;

require __DIR__.'/installed-acceptance.php';
require __DIR__.'/owner-forms.php';

[$owner, $invoice, $service] = $order('acceptance-register-placeholder');
$name = 'acceptance-register-placeholder.com';
$scenario('Unpaid registration waits for money', static function () use ($invoice, $registrar, $name): void {
    same('pending', $invoice->status, 'Checkout creates a payable native invoice');
    same(13.0, (float) $invoice->total, 'Checkout charges the published retail price');
    same(0, $registrar->count('Purchase', $name), 'Native checkout cannot spend before customer payment');
});
$scenario('Scheduled fulfillment leaves an unpaid registration untouched', static function () use ($invoice, $registrar, $name, $advance, $runScheduler, $run): void {
    $advance('+61 seconds');
    $runScheduler();
    foreach (Queue::pushed(RunOperation::class) as $job) {
        $run($job);
    }
    same('pending', $invoice->fresh()->status, 'Invoice still waits for payment after the worker turn');
    same(0, $registrar->count('Purchase', $name), 'The scheduler cannot buy the domain before payment');
});
$registration = $pay($invoice);
$ownerPage = $ownerUrl($owner, $service);
$scenario('Paid registration sends once and confirms on the owner page', static function () use (
    $run, $registration, $registrar, $name, $http, $owner, $ownerPage, $advance
): void {
    $run($registration);
    same(1, $registrar->count('Purchase', $name), 'Paid order sends exactly one registration');
    $http->asOwner($owner)->getJson($ownerPage.'/order-status')->assertOk()->assertJsonPath('pending', true);
    $advance('+61 seconds');
    $run($registration);
    $http->asOwner($owner)->getJson($ownerPage.'/order-status')->assertOk()->assertJsonPath('pending', false);
    $http->asOwner($owner)->get($ownerPage)->assertOk()->assertSee($name);
});
$scenario('A duplicate fulfillment job cannot buy a second registration', static function () use (
    $registration, $run, $registrar, $name, $invoice
): void {
    $run($registration);
    same(1, $registrar->count('Purchase', $name), 'Duplicate queue delivery must not send twice');
    same(1, $invoice->transactions()->count(), 'Duplicate queue delivery preserves the one native payment');
});
$scenario('Another customer cannot read the registered domain or its order status', static function () use ($buyer, $http, $ownerPage): void {
    $stranger = $buyer('other-acceptance-owner');
    $http->asOwner($stranger)->get($ownerPage)->assertNotFound();
    $http->asOwner($stranger)->getJson($ownerPage.'/order-status')->assertNotFound();
});

$scenario('A taken name cannot enter native checkout', static function () use ($buyer, $checkout, $registrar): void {
    $user = $buyer('taken-acceptance-owner');
    $name = 'taken-acceptance-placeholder.com';
    $registrar->taken[$name] = true;
    try {
        $checkout($user, $name);
    } catch (DomainException) {
        // The cart model can reject the registrar's availability result before checkout.
    }
    expect($registrar->count('Check', $name) > 0, 'The registrar checked this exact domain');
    same(0, Order::whereBelongsTo($user)->count(), 'Taken domain creates no native order');
    same(0, Invoice::whereBelongsTo($user)->count(), 'Taken domain creates no payable invoice');
    same(0, $registrar->count('Purchase', $name), 'Taken domain causes no registrar spend');
});

$scenario('Partial payment leaves the registration unsent', static function () use ($order, $registrar, $advance, $runScheduler, $run): void {
    $name = 'partial-payment-placeholder.com';
    [, $invoice] = $order('partial-payment-placeholder');
    $before = Queue::pushed(RunOperation::class)->count();
    App\Helpers\ExtensionHelper::addPayment($invoice->id, null, 5.0, transactionId: 'partial-fixture-payment');
    $advance('+61 seconds');
    $runScheduler();
    foreach (Queue::pushed(RunOperation::class)->slice($before) as $job) {
        $run($job);
    }
    same('pending', $invoice->fresh()->status, 'Partial payment keeps the original invoice pending');
    same(5.0, (float) $invoice->transactions()->sole()->amount, 'The partial funds stay on the native invoice');
    same(0, $registrar->count('Purchase', $name), 'Partial payment cannot authorize the registrar charge');
});

$scenario('A name taken after checkout cannot be purchased', static function () use ($order, $pay, $run, $registrar): void {
    $name = 'taken-after-checkout-placeholder.com';
    [, $invoice] = $order('taken-after-checkout-placeholder');
    $checks = $registrar->count('Check', $name);
    $registrar->taken[$name] = true;
    $run($pay($invoice));
    expect($registrar->count('Check', $name) > $checks, 'Fulfillment checks availability again after payment');
    same(0, $registrar->count('Purchase', $name), 'A taken name cannot reach the purchase call');
});

$scenario('A registrar rejection leaves the paid order recoverable without resending', static function () use (
    $order, $pay, $run, $registrar, $http, $ownerUrl, $advance
): void {
    $name = 'registrar-rejected-placeholder.com';
    [$user, $invoice, $service] = $order('registrar-rejected-placeholder');
    $registrar->outcomes[$name] = 'rejected';
    $job = $pay($invoice);
    $run($job);
    same(1, $registrar->count('Purchase', $name), 'Registrar returned a rejection to the purchase');
    $advance('+61 seconds');
    $run($job);
    same(1, $registrar->count('Purchase', $name), 'Rejected request cannot silently repurchase');
    $page = $ownerUrl($user, $service);
    $http->asOwner($user)->get($page)->assertOk()->assertSeeText('Not registered');
    same('paid', $invoice->fresh()->status, 'The original payment remains available for recovery');
});

$scenario('A lost registration reply is resolved by status, without a second purchase', static function () use (
    $order, $pay, $run, $registrar, $staffRequest, $ownerUrl, $http, $advance
): void {
    $name = 'lost-reply-placeholder.com';
    [$user, $invoice, $service] = $order('lost-reply-placeholder');
    $registrar->outcomes[$name] = 'lost';
    $job = $pay($invoice);
    $run($job);
    $url = $ownerUrl($user, $service).'/order-status';
    $http->asOwner($user)->getJson($url)->assertOk()->assertJsonPath('pending', true);
    $advance('+7 minutes');
    $historyReads = $registrar->count('GetOrderList');
    $detailReads = $registrar->count('GetOrderDetail', $name);
    $staffRequest($name)->assertActionVisible('recheck')->callAction('recheck')->assertHasNoActionErrors();
    expect($registrar->count('GetOrderList') > $historyReads, 'Recheck reads the registrar order history');
    expect($registrar->count('GetOrderDetail', $name) > $detailReads, 'Recheck reads the matching registrar order');
    same(1, $registrar->count('Purchase', $name), 'Unknown registration is never resent');
    $http->asOwner($user)->getJson($url)->assertOk()->assertJsonPath('pending', false);
    same('active', $service->fresh()->status, 'Recheck activates the original native service');
});

$scenario('Missing registrar evidence cannot trigger a refund or another purchase', static function () use (
    $order, $pay, $run, $registrar, $staffRequest, $http, $ownerUrl, $advance
): void {
    $name = 'unconfirmed-charge-placeholder.com';
    [$user, $invoice, $service] = $order('unconfirmed-charge-placeholder');
    $registrar->outcomes[$name] = 'missing';
    $run($pay($invoice));
    $advance('+7 minutes');
    $staffRequest($name)->assertActionVisible('recheck')->assertActionHidden('refund')
        ->callAction('recheck')->assertHasNoActionErrors();
    $http->asOwner($user)->getJson($ownerUrl($user, $service).'/order-status')->assertOk()->assertJsonPath('pending', true);
    same(1, $registrar->count('Purchase', $name), 'Status check cannot repurchase without a definitive answer');
    same(0, $user->credits()->count(), 'The paid customer gets no premature credit');
});

$scenario('A paid order waits when the registrar balance is short', static function () use (
    $order, $pay, $run, $registrar, $staffRequest
): void {
    $name = 'low-balance-placeholder.com';
    [, $invoice] = $order('low-balance-placeholder');
    $job = $pay($invoice);
    $before = $registrar->count('GetBalance');
    $registrar->balance = '0.01';
    $run($job);
    $registrar->balance = '100.00';
    expect($registrar->count('GetBalance') > $before, 'Worker checks current registrar funds');
    same(0, $registrar->count('Purchase', $name), 'A confirmed shortfall blocks the purchase');
    same('paid', $invoice->fresh()->status, 'Hold preserves the payment');
    $staffRequest($name)->assertActionHidden('release');
});

$scenario('Staff can release an unsent held order for fulfillment', static function () use (
    $order, $pay, $run, $registrar, $staffRequest, $advance
): void {
    $name = 'staff-release-placeholder.com';
    [, $invoice] = $order('staff-release-placeholder');
    $job = $pay($invoice);
    $staffRequest($name)->callAction('hold')->assertHasNoActionErrors();
    $run($job);
    same(0, $registrar->count('Purchase', $name), 'Held order stays unsent');
    $staffRequest($name)->callAction('release')->assertHasNoActionErrors();
    $advance('+61 seconds');
    $run($job);
    same(1, $registrar->count('Purchase', $name), 'Release restores fulfillment for the same funded order');
});

$scenario('Staff refund an unsent paid order as credit only once', static function () use (
    $order, $pay, $run, $registrar, $staffRequest, $advance
): void {
    $name = 'credit-return-placeholder.com';
    [$user, $invoice, $service] = $order('credit-return-placeholder');
    $job = $pay($invoice);
    $staffRequest($name)->callAction('hold')->assertHasNoActionErrors();
    $staffRequest($name)->mountAction('refund')->assertActionMounted('refund')
        ->setActionData(['reason' => 'The customer cancelled before registrar fulfillment.'])
        ->callMountedAction()->assertHasNoActionErrors();
    same(13.0, (float) $user->credits()->sole()->amount, 'Unrefundable native receipt returns its exact value as credit');
    same('cancelled', $service->fresh()->status, 'Staff refund cancels the unsent native service');
    $advance('+61 seconds');
    $run($job);
    $run($job);
    same(0, $registrar->count('Purchase', $name), 'Delayed jobs cannot spend a refunded payment');
    same(13.0, (float) $user->credits()->sole()->amount, 'Delayed jobs cannot credit a second time');
});

$advance('+61 seconds');
$runScheduler();
require __DIR__.'/owner-journeys.php';
$finish();
$nativeSuccessful = true;
