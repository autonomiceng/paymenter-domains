<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use App\Models\Order;
use Illuminate\Queue\Events\{JobProcessed, JobProcessing};
use Illuminate\Support\Facades\Queue;

require __DIR__.'/installed-acceptance.php';

$scenario('Native registration checkout preserves the posted price and spends only after payment', static function () use (
    $order, $pay, $tick, $outcome
): void {
    [, $invoice, , $name] = $order('checkout-price-placeholder');
    same(13.0, (float) $invoice->total, 'Checkout charges the published retail price');
    same(['pending', 'pending', 0.0, 0, 0, 0, null], $outcome($name), 'Checkout creates a payable order without spending');
    $expiry = now()->addYear()->toDateString();
    $pay($invoice);
    $tick();
    $tick();
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'The published price buys one registration');
});

$scenario('Scheduled fulfillment leaves an unpaid registration untouched', static function () use (
    $order, $pay, $tick, $outcome
): void {
    [, $invoice, , $name] = $order('unpaid-registration-placeholder');
    $tick();
    same(['pending', 'pending', 0.0, 0, 0, 0, null], $outcome($name), 'The scheduled turn cannot spend unpaid money');
    $expiry = now()->addYear()->toDateString();
    $pay($invoice);
    $tick();
    $tick();
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'The same order completes after payment');
});

$scenario('Paid registration sends once and confirms on the owner page', static function () use (
    $holding, $ownerExpiry, $outcome
): void {
    [$owner, , $name, $page, $expiry] = $holding('acceptance-register-placeholder');
    $ownerExpiry($owner, $page, $expiry);
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'The owner sees the original active holding');
});

$scenario('A duplicate fulfillment delivery cannot buy a second registration', static function () use (
    $order, $pay, $tick, $outcome, $registrar
): void {
    [, $invoice, , $name] = $order('duplicate-registration-placeholder');
    $expiry = now()->addYear()->toDateString();
    $payload = $delivery = null;
    Queue::before(static function (JobProcessing $event) use (&$payload): void {
        $payload = $event->job->getRawBody();
    });
    Queue::after(static function (JobProcessed $event) use ($registrar, $name, &$payload, &$delivery): void {
        if ($registrar->count('Purchase', $name) === 1) {
            $delivery ??= $payload;
        }
    });
    $pay($invoice);
    $tick();
    expect($delivery !== null, 'The queue delivered the original purchase');
    Queue::connection()->pushRaw($delivery);
    $tick();
    $tick();
    same(1, $invoice->transactions()->count(), 'Duplicate delivery preserves one native payment');
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'The replay cannot buy the domain again');
});

$scenario('Another customer cannot read the registered domain or its order status', static function () use (
    $holding, $buyer, $http, $outcome
): void {
    [, , $name, $page, $expiry] = $holding('private-registration-placeholder');
    $stranger = $buyer('other-acceptance-owner');
    $http->asOwner($stranger)->get($page)->assertNotFound();
    $http->asOwner($stranger)->getJson($page.'/order-status')->assertNotFound();
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'The registered holding remains with its owner');
});

$scenario('A taken name cannot enter native checkout', static function () use ($buyer, $checkout, $registrar, $outcome): void {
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
    same([null, null, 0.0, 0, 0, 0, null], $outcome($name), 'A taken name creates no native debt or registrar spend');
});

$scenario('Partial payment leaves the registration unsent', static function () use ($order, $pay, $tick, $outcome): void {
    [, $invoice, , $name] = $order('partial-payment-placeholder');
    $pay($invoice, 5.0);
    $tick();
    same(5.0, (float) $invoice->transactions()->sole()->amount, 'Partial funds stay on the original invoice');
    same(['pending', 'pending', 0.0, 0, 0, 0, null], $outcome($name), 'Partial funds cannot authorize a purchase');
    $expiry = now()->addYear()->toDateString();
    $pay($invoice, 8.0);
    $tick();
    $tick();
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Paying the remainder authorizes one purchase');
});

$scenario('A name taken after checkout cannot be purchased', static function () use (
    $order, $pay, $tick, $registrar, $outcome
): void {
    [, $invoice, , $name] = $order('taken-after-checkout-placeholder');
    $registrar->taken[$name] = true;
    $pay($invoice);
    $tick();
    $tick();
    same(['cancelled', 'paid', 13.0, 0, 0, 0, null], $outcome($name), 'A fresh availability check prevents purchase and returns the payment');
});

$scenario('A registrar rejection returns the paid order as credit without resending', static function () use (
    $order, $pay, $tick, $registrar, $outcome, $staffRecord, $action
): void {
    [, $invoice, , $name] = $order('registrar-rejected-placeholder');
    $registrar->outcomes[$name] = 'rejected';
    $pay($invoice);
    $tick();
    $staffRecord($name)->callAction($action('credit'), data: ['reason' => 'Return the payment for the confirmed registrar refusal.'])
        ->assertHasNoActionErrors();
    $tick();
    same(['cancelled', 'paid', 13.0, 1, 0, 0, null], $outcome($name), 'Definite refusal restores the paid value once');
});

$scenario('A lost registration reply is resolved by status without a second purchase', static function () use (
    $order, $pay, $tick, $registrar, $staffRecord, $action, $outcome, $ownerUrl, $ownerExpiry
): void {
    [$user, $invoice, $service, $name] = $order('lost-reply-placeholder');
    $expiry = now()->addYear()->toDateString();
    $registrar->outcomes[$name] = 'lost';
    $pay($invoice);
    $tick();
    $staffRecord($name)->assertActionVisible($action('recheck'))->callAction($action('recheck'))->assertHasNoActionErrors();
    $tick('+7 minutes');
    expect($registrar->count('GetOrderDetail', $name) > 0, 'Status recovery reads the matching registrar order');
    $ownerExpiry($user, $ownerUrl($user, $service), $expiry);
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'History activates the original holding once');
});

$scenario('Missing registrar evidence cannot trigger a refund or another purchase', static function () use (
    $order, $pay, $tick, $registrar, $staffRecord, $action, $outcome, $ownerUrl, $ownerExpiry
): void {
    [$user, $invoice, $service, $name] = $order('unconfirmed-charge-placeholder');
    $expiry = now()->addYear()->toDateString();
    $registrar->outcomes[$name] = 'missing';
    $pay($invoice);
    $tick();
    $tick('+7 minutes');
    $staffRecord($name)->assertActionHidden($action('refund'))
        ->assertActionVisible($action('recheck'))->callAction($action('recheck'))->assertHasNoActionErrors();
    $tick();
    same(['active', 'paid', 0.0, 1, 0, 0, null], $outcome($name), 'An inconclusive recheck preserves the original payment and send');
    $registrar->revealRegistration($name);
    $tick('+31 minutes');
    $ownerExpiry($user, $ownerUrl($user, $service), $expiry);
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Late evidence confirms the original registration without a refund or resend');
});

$scenario('A short registrar balance blocks a paid purchase until funds return', static function () use (
    $order, $pay, $tick, $registrar, $outcome
): void {
    [, $invoice, , $name] = $order('low-balance-placeholder');
    $expiry = now()->addYear()->toDateString();
    $registrar->balance = '0.01';
    try {
        $pay($invoice);
        $tick();
        same(['active', 'paid', 0.0, 0, 0, 0, null], $outcome($name), 'Short funds prevent the registrar charge');
    } finally {
        $registrar->balance = '100.00';
    }
    $tick('+16 minutes');
    $tick();
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Restored funds fulfill the same paid order without staff action');
});

$scenario('Staff can release an unsent held order for fulfillment', static function () use (
    $order, $pay, $tick, $staffRecord, $action, $outcome
): void {
    [, $invoice, , $name] = $order('staff-release-placeholder');
    $expiry = now()->addYear()->toDateString();
    $pay($invoice);
    $staffRecord($name)->callAction($action('hold'))->assertHasNoActionErrors();
    $tick();
    same(['active', 'paid', 0.0, 0, 0, 0, null], $outcome($name), 'A staff hold keeps the paid order unsent');
    $staffRecord($name)->callAction($action('release'))->assertHasNoActionErrors();
    $tick();
    $tick();
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Release restores fulfillment through the scheduled worker');
});

$scenario('Staff refund an unsent paid order as credit only once', static function () use (
    $order, $pay, $tick, $staffRecord, $action, $outcome
): void {
    [, $invoice, , $name] = $order('credit-return-placeholder');
    $pay($invoice);
    $staffRecord($name)->callAction($action('hold'))->assertHasNoActionErrors();
    $refund = $action('refund');
    $staffRecord($name)->mountAction($refund)->assertActionMounted($refund)
        ->setActionData(['reason' => 'The customer cancelled before registrar fulfillment.'])
        ->callMountedAction()->assertHasNoActionErrors();
    $tick();
    $tick();
    same(['cancelled', 'paid', 13.0, 0, 0, 0, null], $outcome($name), 'Delayed deliveries preserve one refund and no purchase');
});

require __DIR__.'/owner-journeys.php';
$finish();
$nativeSuccessful = true;
