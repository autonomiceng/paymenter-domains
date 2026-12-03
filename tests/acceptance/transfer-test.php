<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use App\Helpers\ExtensionHelper;
use App\Models\Product;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\SetUpSales;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;

require __DIR__.'/installed-acceptance.php';
require __DIR__.'/owner-forms.php';
require __DIR__.'/acceptance-rdap.php';

$transferOffer = static function () use ($settings, $staff, $server, $tld, $product, $advance, $runScheduler): Product {
    $settings('test_transfer');
    $advance('+61 seconds');
    $runScheduler();
    $page = Livewire::actingAs($staff)->withQueryParams(['record' => $tld])->test(SetUpSales::class);
    $page->set('draft', [...$page->get('draft'), 'server' => $server->id, 'register' => true, 'transfer' => true,
        'longest' => 1, 'pricing' => 'custom', 'mode' => 'markup_percent', 'markup' => '30', 'round_up' => 'none'])->call('reviewChanges')->assertHasNoErrors();
    expect($page->get('review.review_key') !== null, 'Staff can review transfers: '
        .($page->get('review.rows.com.reason') ?? $page->get('problem') ?? 'no review key'));
    $page->set('confirmation.reason', 'Publish the transfer offer for the synthetic registrar.')->call('save')->assertHasNoErrors();
    expect($page->get('outcome') !== null, 'Staff publishes inbound transfer pricing: '.($page->get('problem') ?? 'no outcome'));
    $advance('+61 seconds');
    $runScheduler();
    return Product::where('server_id', $server->id)->whereKeyNot($product->id)->sole();
};
$transferOrder = static function (string $label, Product $offer) use ($registrar, $order, $ownerUrl): array {
    $name = $label.'.com';
    $registrar->transfers[$name] = 'pending';
    [$user, $invoice, $service] = $order($label, $offer);
    return [$user, $invoice, $service, $ownerUrl($user, $service)];
};

$transfer = null;
$scenario('Paid inbound transfer waits until the customer supplies an auth code', static function () use (
    &$transfer, $transferOffer, $transferOrder, $registrar, $runScheduler, $advance, $runNewJobs
): void {
    $offer = $transferOffer();
    [$user, $invoice, , $page] = $transferOrder('transfer-accepted-placeholder', $offer);
    $transfer = [$offer, $user, $invoice, $page];
    $before = Queue::pushed(RunOperation::class)->count();
    ExtensionHelper::addPayment($invoice->id, null, $invoice->total);
    same('paid', $invoice->fresh()->status, 'Native checkout pays the transfer invoice');
    $advance('+61 seconds');
    $runScheduler();
    $runNewJobs($before);
    same(0, $registrar->count('TP_CreateOrder', 'transfer-accepted-placeholder.com'), 'Missing transfer code leaves transfer unsent');
});
$scenario('Another customer cannot access the paid transfer code form', static function () use (&$transfer, $http, $buyer): void {
    expect($transfer !== null, 'The paid transfer setup must succeed');
    [, , , $page] = $transfer;
    $http->asOwner($buyer('unrelated-transfer-owner'))->get($page.'/transfer-code')->assertNotFound();
});
$submitCode = static function ($user, string $page) use ($ownerForm, $http): void {
    $url = $page.'/transfer-code';
    $form = $ownerForm($user, $url, $url);
    $fields = [...$form, 'transfer_code' => AcceptanceRegistrar::TRANSFER_CODE];
    $http->call('POST', $url, $fields, server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        content: http_build_query($fields))->assertRedirect($page)->assertSessionHasNoErrors();
};
$scenario('Inbound transfer sends once and reads registrar arrival', static function () use (
    &$transfer, $submitCode, $registrar, $runScheduler, $staffRequests, $deliverRequest, $advance, $http
): void {
    expect($transfer !== null, 'The paid transfer setup must succeed');
    [, $user, , $page] = $transfer;
    $name = 'transfer-accepted-placeholder.com';
    $submitCode($user, $page);
    $advance('+16 minutes');
    $runScheduler();
    $record = $staffRequests($name)[0];
    $deliverRequest($record);
    same(1, $registrar->count('TP_CreateOrder', $name), 'One provider transfer after code submission');
    $http->asOwner($user)->get($page.'/transfer-code')->assertOk()->assertDontSee(AcceptanceRegistrar::TRANSFER_CODE);

    $registrar->completeTransfer($name);
    $expiryReads = $registrar->count('GetDomainExp', $name);
    $advance('+7 hours');
    $runScheduler();
    $deliverRequest($record);
    same(1, $registrar->count('TP_CreateOrder', $name), 'Status checks cannot resubmit an accepted transfer');
    expect($registrar->count('TP_GetOrder', $name) > 0, 'Arrival checks the original transfer reference');
    expect($registrar->count('GetDomainExp', $name) > $expiryReads, 'Arrival reads the registered expiry from the destination account');
    $http->asOwner($user)->get($page)->assertOk()->assertDontSee(AcceptanceRegistrar::TRANSFER_CODE);
});
$scenario('Registrar rejects an inbound transfer without resubmitting it', static function () use (
    &$transfer, $transferOrder, $submitCode, $registrar, $runScheduler, $runNewJobs, $advance, $staffRequest
): void {
    expect($transfer !== null, 'The transfer catalogue setup must succeed');
    [$offer] = $transfer;
    $name = 'transfer-rejected-placeholder.com';
    [$user, $invoice, , $page] = $transferOrder('transfer-rejected-placeholder', $offer);
    $before = Queue::pushed(RunOperation::class)->count();
    ExtensionHelper::addPayment($invoice->id, null, $invoice->total);
    $submitCode($user, $page);
    $advance('+16 minutes');
    $runScheduler();
    $runNewJobs($before);
    same(1, $registrar->count('TP_CreateOrder', $name), 'One provider transfer enters polling');
    $registrar->transfers[$name] = 'rejected';
    $advance('+7 hours');
    $runScheduler();
    $runNewJobs($before);
    expect($registrar->count('TP_GetOrder', $name) > 0, 'Staff has evidence from the provider rejection');
    same(1, $registrar->count('TP_CreateOrder', $name), 'Provider rejection does not create a second order');
    $staffRequest($name)->assertActionHidden('hold');
});

$finish();
$nativeSuccessful = true;
