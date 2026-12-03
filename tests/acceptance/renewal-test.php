<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Invoice};
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;

require __DIR__.'/installed-acceptance.php';
require __DIR__.'/owner-forms.php';

$issueDays = 30;
$settings('renewal_billing', ['issue_days' => $issueDays, 'due_days' => 10,
    'reason' => 'Set the schedule for the synthetic annual renewal.']);

final class AcceptanceGateway
{
    public static array $charges = [];

    public function __construct(array $settings)
    {
    }

    public function charge(Invoice $invoice, $amount, BillingAgreement $agreement): bool
    {
        self::$charges[] = [$invoice->id, (float) $amount, $agreement->user_id];
        ExtensionHelper::addPayment($invoice, null, $amount, transactionId: 'scheduled-renewal-'.$invoice->id);
        return true;
    }
}
class_alias(AcceptanceGateway::class, 'Paymenter\\Extensions\\Gateways\\Acceptance\\Acceptance');

$registerForRenewal = static function (string $label) use ($order, $pay, $run, $advance): array {
    $name = $label.'.com';
    [$owner, $invoice, $service] = $order($label);
    $job = $pay($invoice);
    $run($job);
    $advance('+61 seconds');
    $run($job);
    return [$owner, $service, $name];
};

$scenario('Manual renewal issues a native invoice and extends only after it is paid', static function () use (
    $registerForRenewal, $ownerUrl, $ownerForm, $http, $pay, $run, $registrar, $advance, $ownerDocument
): void {
    [$user, $service, $name] = $registerForRenewal('manual-renewal-placeholder');
    $page = $ownerUrl($user, $service);
    $url = $page.'/renew';
    $form = $ownerForm($user, $page.'?edit=renew', $url);
    $payment = $http->post($url, [...$form, 'years' => '1'])->assertSessionHasNoErrors();
    $invoice = Invoice::whereBelongsTo($user)->where('status', 'pending')->sole();
    $payment->assertRedirect(route('invoices.show', $invoice));
    same(13.0, (float) $invoice->total, 'One annual renewal at published retail');
    same(0, $registrar->count('Extend', $name), 'Unpaid renewal cannot extend at the registrar');
    $job = $pay($invoice);
    $run($job);
    $advance('+61 seconds');
    $run($job);
    same(1, $registrar->count('Extend', $name), 'One successful registrar renewal');
    $response = $http->asOwner($user)->get($page)->assertOk();
    $dates = [];
    foreach ($ownerDocument($response->getContent())->query('//time[@datetime]') as $time) {
        $dates[] = (new DateTimeImmutable($time->getAttribute('datetime')))->format('Y-m-d');
    }
    expect(in_array($registrar->registered[$name], $dates, true), 'The domain page shows the confirmed registrar expiry');
    same(null, $service->fresh()->expires_at, 'Native cron does not own registrar expiry');
});

$scenario('An unpaid manual renewal remains payable from the owner page', static function () use (
    $registerForRenewal, $ownerUrl, $ownerForm, $http, $registrar
): void {
    [$user, $service, $name] = $registerForRenewal('repeat-renewal-placeholder');
    $page = $ownerUrl($user, $service);
    $url = $page.'/renew';
    $http->post($url, [...$ownerForm($user, $page.'?edit=renew', $url), 'years' => '1'])->assertSessionHasNoErrors();
    $invoice = Invoice::whereBelongsTo($user)->where('status', 'pending')->sole();
    $http->asOwner($user)->get($page)->assertOk()->assertSee(route('invoices.show', $invoice));
    same($invoice->id, Invoice::whereBelongsTo($user)->where('status', 'pending')->sole()->id, 'Returning to the domain preserves the same payable invoice');
    same(0, $registrar->count('Extend', $name), 'Repeat requests still require payment');
});

$scenario('Scheduled Auto Pay settles the renewal once and fulfills the paid invoice', static function () use (
    $registerForRenewal, $ownerUrl, $ownerForm, $http, $registrar, $runScheduler, $runNewJobs, $advance, $issueDays
): void {
    [$user, $service, $name] = $registerForRenewal('autopay-renewal-placeholder');
    Gateway::create(['extension' => 'Acceptance', 'type' => 'gateway', 'name' => 'Acceptance gateway', 'enabled' => true]);
    $agreement = ExtensionHelper::makeBillingAgreement($user, 'Acceptance', 'Test account', 'fixture-agreement', 'card', now()->addYear());
    $service->update(['billing_agreement_id' => $agreement->id]);

    $page = $ownerUrl($user, $service);
    $url = $page.'/auto-renew';
    $http->post($url, [...$ownerForm($user, $page, $url), 'enabled' => '1'])->assertRedirect($page)->assertSessionHasNoErrors();

    // Refresh the annual price before invoice day so the issued debt freezes a current spending limit.
    $expiry = new DateTimeImmutable($registrar->registered[$name]);
    $advance($expiry->modify('-'.($issueDays + 1).' days')->setTime(23, 55)->format(DATE_ATOM));
    $pricesBefore = $registrar->count('PE_GetRetailPricing');
    $runScheduler();
    $advance('+61 seconds');
    $runScheduler();
    expect($registrar->count('PE_GetRetailPricing') > $pricesBefore, 'The worker refreshes renewal costs before the issue window');
    same(1, Invoice::whereBelongsTo($user)->count(), 'The renewal invoice starts on the issue date');
    $before = Queue::pushed(RunOperation::class)->count();
    $advance($expiry->modify('-'.$issueDays.' days')->setTime(0, 1)->format(DATE_ATOM));
    $runScheduler();
    $advance('+61 seconds');
    $runScheduler();
    $invoice = Invoice::whereBelongsTo($user)->latest('id')->firstOrFail();
    same(2, Invoice::whereBelongsTo($user)->count(), 'Scheduler issues one new invoice alongside the registration');
    same('paid', $invoice->status, 'Native saved-payment charge settles the scheduled invoice');
    same([[$invoice->id, 13.0, $user->id]], AcceptanceGateway::$charges, 'Saved agreement charges the exact native amount once');
    $advance('+61 seconds');
    $runNewJobs($before);
    $advance('+61 seconds');
    $before = Queue::pushed(RunOperation::class)->count();
    $runScheduler();
    $runNewJobs($before);
    same([[$invoice->id, 13.0, $user->id]], AcceptanceGateway::$charges, 'The next scheduler turn cannot duplicate payment');
    same(1, $registrar->count('Extend', $name), 'Auto Pay reaches registrar renewal');
});

$scenario('An unpaid scheduled renewal cancels at expiry with no registrar spend', static function () use (
    $registerForRenewal, $ownerUrl, $ownerForm, $http, $registrar, $runScheduler, $advance, $issueDays
): void {
    [$user, $service, $name] = $registerForRenewal('unpaid-renewal-placeholder');
    $page = $ownerUrl($user, $service);
    $url = $page.'/auto-renew';
    $http->post($url, [...$ownerForm($user, $page, $url), 'enabled' => '1'])->assertRedirect($page)->assertSessionHasNoErrors();

    $expiry = new DateTimeImmutable($registrar->registered[$name]);
    $advance($expiry->modify('-'.($issueDays + 1).' days')->setTime(23, 55)->format(DATE_ATOM));
    $runScheduler();
    $advance('+61 seconds');
    $runScheduler();
    $advance($expiry->modify('-'.$issueDays.' days')->setTime(0, 1)->format(DATE_ATOM));
    $runScheduler();
    $advance('+61 seconds');
    $runScheduler();
    $invoice = Invoice::whereBelongsTo($user)->where('status', 'pending')->sole();

    $afterDue = $invoice->due_at->toImmutable()->addDay();
    expect($afterDue < $expiry, 'There is still time to renew after the invoice due date');
    $advance($afterDue->format(DATE_ATOM));
    $runScheduler();
    same('pending', $invoice->fresh()->status, 'The same invoice remains payable after its due date');
    $http->asOwner($user)->get($page)->assertOk()->assertSee(route('invoices.show', $invoice));

    $advance($expiry->modify('+1 day')->format(DATE_ATOM));
    $runScheduler();
    same('cancelled', $invoice->fresh()->status, 'Unpaid native invoice retires at registrar expiry');
    same(0, $registrar->count('Extend', $name), 'No registrar extension was sent');
    same(0, $user->credits()->count(), 'No credit without a payment');
});

$finish();
$nativeSuccessful = true;
