<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use App\Models\{Product, User};

require __DIR__.'/installed-acceptance.php';

$settings('transfer');
// Seed accepted history for the synthetic account so the worker can match the transfer charge.
$transferSetting = $server->settings()->where('key', 'domains_enom_test_transfer')->sole();
$fingerprint = json_decode($transferSetting->value, true, flags: JSON_THROW_ON_ERROR)['fingerprint'];
$server->settings()->create(['key' => 'domains_history_acceptance_transfer', 'type' => 'string', 'encrypted' => true,
    'value' => json_encode(['fingerprint' => $fingerprint, 'complete' => true, 'currency' => 'USD',
        'timezone' => 'America/Los_Angeles', 'lag' => 60, 'retention' => 86400, 'vocabulary' => 'enom_transfer_v1'], JSON_THROW_ON_ERROR)]);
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
    $paidTransfer, $submitCode, $arrive, $tick, $http, $ownerPage, $outcome, $expiry
): void {
    [$user, $name, $page] = $paidTransfer('transfer-accepted-placeholder');
    $submitCode($user, $page);
    $tick('+16 minutes');
    $http->asOwner($user)->get($page.'/transfer-code')->assertOk()->assertDontSee(AcceptanceRegistrar::TRANSFER_CODE);

    $arrive($name);
    $ownerPage($user, $page)->assertDontSee(AcceptanceRegistrar::TRANSFER_CODE);
    same(['active', 'paid', 0.0, 0, 0, 1, $expiry], $outcome($name), 'Arrival activates the original native service once');
});

$scenario('Registrar rejects an inbound transfer without resubmitting it', static function () use (
    $paidTransfer, $submitCode, $registrar, $tick, $ownerPage, $outcome, $ownerDocument, $staffRecord, $action
): void {
    [$user, $name, $page] = $paidTransfer('transfer-rejected-placeholder');
    $submitCode($user, $page);
    $tick('+16 minutes');
    same(1, $registrar->count('TP_CreateOrder', $name), 'The registrar has an original transfer to reject');
    $registrar->transfers[$name] = 'rejected';
    $tick('+7 hours');
    $response = $ownerPage($user, $page);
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

$scenario('An unconfirmed request cannot email the transfer-out code', static function () use (
    $holding, $manage, $tick, $outcome, $registrar
): void {
    [$owner, , $name, $page, $expiry] = $holding('unconfirmed-email-placeholder');
    $manage($owner, $page, 'auth_code_email', [])->assertUnprocessable();
    $tick();
    same(0, $registrar->count('SynchAuthInfo', $name), 'The registrar is never asked to send an unconfirmed code');
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Refusal preserves the original holding');
});

$scenario('Transfer-out auth code is emailed by the registrar', static function () use (
    $holding, $manage, $tick, $outcome, $registrar
): void {
    [$owner, , $name, $page, $expiry] = $holding('confirmed-email-placeholder');
    $manage($owner, $page, 'auth_code_email', ['confirmed' => '1'])->assertRedirect($page)->assertSessionHasNoErrors();
    $tick();
    same(1, $registrar->count('SynchAuthInfo', $name), 'One registrar request to send the code');
    expect(in_array($name, $registrar->authCodeEmails, true), 'The request includes the email delivery flag');
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Emailing the code preserves the native holding');
});

$finish();
