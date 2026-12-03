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
$offer = $transferOffer();
$paidTransfer = static function (string $label) use ($offer, $registrar, $order, $ownerUrl): array {
    $name = $label.'.com';
    $registrar->transfers[$name] = 'pending';
    [$user, $invoice, $service] = $order($label, $offer);
    ExtensionHelper::addPayment($invoice->id, null, $invoice->total);
    same('paid', $invoice->fresh()->status, 'Native checkout pays the transfer invoice');
    return [$user, $service, $ownerUrl($user, $service)];
};

$scenario('Paid inbound transfer waits until the customer supplies an auth code', static function () use (
    $paidTransfer, $registrar, $runScheduler, $advance, $runNewJobs
): void {
    $before = Queue::pushed(RunOperation::class)->count();
    $paidTransfer('transfer-awaiting-code-placeholder');
    $advance('+61 seconds');
    $runScheduler();
    $runNewJobs($before);
    same(0, $registrar->count('TP_CreateOrder', 'transfer-awaiting-code-placeholder.com'), 'Missing transfer code leaves transfer unsent');
});
$scenario('Another customer cannot access the paid transfer code form', static function () use ($paidTransfer, $http, $buyer): void {
    [$user, , $page] = $paidTransfer('transfer-private-code-placeholder');
    $http->asOwner($user)->get($page.'/transfer-code')->assertOk();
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
    $paidTransfer, $submitCode, $registrar, $runScheduler, $runNewJobs, $advance, $http, &$rdapRequests
): void {
    [$user, $service, $page] = $paidTransfer('transfer-accepted-placeholder');
    $name = 'transfer-accepted-placeholder.com';
    $before = Queue::pushed(RunOperation::class)->count();
    $submitCode($user, $page);
    $advance('+16 minutes');
    $runScheduler();
    $runNewJobs($before);
    expect(in_array('https://rdap.example.com/domain/'.$name, $rdapRequests, true), 'Transfer reads its public registry record');
    same(1, $registrar->count('TP_CreateOrder', $name), 'One provider transfer after code submission');
    $http->asOwner($user)->get($page.'/transfer-code')->assertOk()->assertDontSee(AcceptanceRegistrar::TRANSFER_CODE);

    $registrar->completeTransfer($name);
    $expiryReads = $registrar->count('GetDomainExp', $name);
    $polls = $registrar->count('TP_GetOrder', $name);
    $advance('+7 hours');
    $before = Queue::pushed(RunOperation::class)->count();
    $runScheduler();
    $runNewJobs($before);
    same(1, $registrar->count('TP_CreateOrder', $name), 'Status checks cannot resubmit an accepted transfer');
    expect($registrar->count('TP_GetOrder', $name) > $polls, 'The scheduler queues a new poll of the original transfer');
    expect($registrar->count('GetDomainExp', $name) > $expiryReads, 'Arrival reads the registered expiry from the destination account');
    same('active', $service->fresh()->status, 'Arrival activates the original native service');
    $http->asOwner($user)->get($page)->assertOk()->assertDontSee(AcceptanceRegistrar::TRANSFER_CODE);
});
$scenario('Registrar rejects an inbound transfer without resubmitting it', static function () use (
    $paidTransfer, $submitCode, $registrar, $runScheduler, $runNewJobs, $advance, $http
): void {
    $name = 'transfer-rejected-placeholder.com';
    [$user, , $page] = $paidTransfer('transfer-rejected-placeholder');
    $before = Queue::pushed(RunOperation::class)->count();
    $submitCode($user, $page);
    $advance('+16 minutes');
    $runScheduler();
    $runNewJobs($before);
    same(1, $registrar->count('TP_CreateOrder', $name), 'One provider transfer enters polling');
    $registrar->transfers[$name] = 'rejected';
    $polls = $registrar->count('TP_GetOrder', $name);
    $advance('+7 hours');
    $before = Queue::pushed(RunOperation::class)->count();
    $runScheduler();
    $runNewJobs($before);
    expect($registrar->count('TP_GetOrder', $name) > $polls, 'The scheduler queues a new poll that reads the rejection');
    same(1, $registrar->count('TP_CreateOrder', $name), 'Provider rejection does not create a second order');
    $http->asOwner($user)->get($page)->assertOk()->assertSeeText('Registrar rejected the transfer');
});

$finish();
$nativeSuccessful = true;
