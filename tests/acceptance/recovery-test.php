<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

require __DIR__.'/installed-acceptance.php';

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
    $order, $pay, $tick, $registrar, $staffRecord, $action, $outcome
): void {
    [, $invoice, , $name] = $order('lost-reply-placeholder');
    $expiry = now()->addYear()->toDateString();
    $registrar->outcomes[$name] = 'lost';
    $pay($invoice);
    $tick();
    $staffRecord($name)->assertActionVisible($action('recheck'))->callAction($action('recheck'))->assertHasNoActionErrors();
    $tick('+7 minutes');
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'History activates the original holding once');
});

$scenario('Missing registrar evidence cannot trigger a refund or another purchase', static function () use (
    $order, $pay, $tick, $registrar, $staffRecord, $action, $outcome
): void {
    [, $invoice, , $name] = $order('unconfirmed-charge-placeholder');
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

$finish();
