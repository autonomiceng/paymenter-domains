<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use App\Models\{Product, User};

require __DIR__.'/installed-acceptance.php';

$settings('transfer');
$tick();
$publish(true);
$offer = Product::where('server_id', $server->id)->whereKeyNot($product->id)->sole();
$paidTransfer = static function (string $label) use ($offer, $registrar, $order, $ownerUrl, $pay): array {
    $registrar->transfers[$label.'.com'] = 'pending';
    [$user, $invoice, $service, $name] = $order($label, $offer);
    $pay($invoice);
    return [$user, $name, $ownerUrl($user, $service)];
};
$submitCode = static function (User $user, string $page) use ($ownerForm, $http): void {
    $url = $page.'/transfer-code';
    $fields = [...$ownerForm($user, $url, $url), 'transfer_code' => AcceptanceRegistrar::TRANSFER_CODE];
    $http->call('POST', $url, $fields, server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        content: http_build_query($fields))->assertRedirect($page)->assertSessionHasNoErrors();
};
$arrive = static function (string $name) use ($registrar, $tick): void {
    same(1, $registrar->count('TP_CreateOrder', $name), 'The transfer was sent before registrar completion');
    $registrar->completeTransfer($name);
    $tick('+7 hours');
};
$expiry = (new DateTimeImmutable($registrar->transferExpiry))->modify('+1 year')->format('Y-m-d');

$scenario('Paid inbound transfer waits until the customer supplies an auth code', static function () use (
    $paidTransfer, $submitCode, $arrive, $tick, $outcome, $expiry
): void {
    [$user, $name, $page] = $paidTransfer('transfer-awaiting-code-placeholder');
    $tick();
    same(['active', 'paid', 0.0, 0, 0, 0, null], $outcome($name), 'Missing code keeps the paid transfer unsent');
    $submitCode($user, $page);
    $tick('+16 minutes');
    $arrive($name);
    same(['active', 'paid', 0.0, 0, 0, 1, $expiry], $outcome($name), 'The same transfer arrives after code submission');
});

$scenario('Another customer cannot access the paid transfer code form', static function () use (
    $paidTransfer, $submitCode, $arrive, $http, $buyer, $tick, $outcome, $expiry
): void {
    [$user, $name, $page] = $paidTransfer('transfer-private-code-placeholder');
    $http->asOwner($buyer('unrelated-transfer-owner'))->get($page.'/transfer-code')->assertNotFound();
    $submitCode($user, $page);
    $tick('+16 minutes');
    $arrive($name);
    same(['active', 'paid', 0.0, 0, 0, 1, $expiry], $outcome($name), 'The rightful owner can complete the same paid transfer');
});

$scenario('Inbound transfer sends once and reads registrar arrival', static function () use (
    $paidTransfer, $submitCode, $arrive, $registrar, $tick, $http, $outcome, $expiry
): void {
    [$user, $name, $page] = $paidTransfer('transfer-accepted-placeholder');
    $submitCode($user, $page);
    $tick('+16 minutes');
    expect($registrar->count('RDAP', $name) > 0, 'Transfer reads the public registry record for this domain');
    $http->asOwner($user)->get($page.'/transfer-code')->assertOk()->assertDontSee(AcceptanceRegistrar::TRANSFER_CODE);

    $arrive($name);
    expect($registrar->count('TP_GetOrder', $name, 'completed') > 0, 'The scheduler checks the original registrar transfer order');
    expect($registrar->count('GetDomainExp', $name) > 0, 'Arrival reads expiry from the destination account');
    $http->asOwner($user)->get($page)->assertOk()->assertDontSee(AcceptanceRegistrar::TRANSFER_CODE);
    same(['active', 'paid', 0.0, 0, 0, 1, $expiry], $outcome($name), 'Arrival activates the original native service once');
});

$scenario('Registrar rejects an inbound transfer without resubmitting it', static function () use (
    $paidTransfer, $submitCode, $registrar, $tick, $http, $outcome, $ownerDocument, $staffRecord, $action
): void {
    [$user, $name, $page] = $paidTransfer('transfer-rejected-placeholder');
    $submitCode($user, $page);
    $tick('+16 minutes');
    same(1, $registrar->count('TP_CreateOrder', $name), 'The registrar has an original transfer to reject');
    $registrar->transfers[$name] = 'rejected';
    $tick('+7 hours');
    expect($registrar->count('TP_GetOrder', $name, 'rejected') > 0, 'The scheduler reads the original transfer rejection');
    $response = $http->asOwner($user)->get($page)->assertOk();
    $links = $ownerDocument($response->getContent())->query('//*[@role="status"]//a[@href="'.route('tickets.create').'"]');
    expect($links->length > 0, 'The owner can contact support about the rejected transfer');
    same(['active', 'paid', 0.0, 0, 0, 1, null], $outcome($name), 'Unreconciled rejection preserves one send and the original funding');
    $staffRecord($name)->mountAction($action('answer'))->assertActionMounted($action('answer'))->setActionData([
        'outcome' => 'transfer_rejected', 'order_reference' => $registrar->transferReference($name),
        'charge' => '10.00', 'registrar_refund' => '0.00', 'case_reference' => 'synthetic-transfer-case', 'confirmed' => true,
        'evidence' => 'The synthetic registrar confirmed the final result and fee for this transfer.',
    ])->callMountedAction()->assertHasNoActionErrors();
    $staffRecord($name)->callAction($action('credit'), data: ['reason' => 'Return the payment for the confirmed failed transfer.'])
        ->assertHasNoActionErrors();
    $tick();
    same(['cancelled', 'paid', 13.0, 0, 0, 1, null], $outcome($name), 'Final evidence permits one full credit without resending');
});

$finish();
$nativeSuccessful = true;
