<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

$manage = static function ($owner, string $page, string $action, array $values) use ($ownerForm, $http) {
    $url = $page.'/manage/'.$action;
    return $http->post($url, [...$ownerForm($owner, $page, $url), ...$values]);
};
$nameservers = static fn (array $hosts): array => ['nameservers' => implode("\n", $hosts), 'confirmed' => '1'];
$ownerHosts = ['ns1.customer.example.com', 'ns2.customer.example.com'];

$scenario('Staff sync reads current registrar settings for the owner', static function () use (
    $holding, $staffRecord, $action, $tick, $registrar, $http, $outcome
): void {
    [$owner, , $name, $page, $expiry] = $holding('staff-sync-placeholder');
    $registrarHosts = ['ns1.independent.example.com', 'ns2.independent.example.com'];
    $registrar->nameservers[$name] = $registrarHosts;
    $registrar->contacts[$name] = ['EmailAddress' => 'sync-registrant@example.com'];
    $staffRecord($name, 'holdings')->assertActionVisible($action('sync'))->callAction($action('sync'))->assertHasNoActionErrors();
    $tick();
    expect($registrar->count('GetContacts', $name, 'sync-registrant@example.com') > 0, 'Sync reads the current registrar contact');
    $http->asOwner($owner)->get($page)->assertOk()->assertSee($registrarHosts);
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Sync changes recorded facts without buying anything');
});

$scenario('Nameserver edits require confirmation before the registrar can write', static function () use (
    $holding, $manage, $tick, $outcome, $registrar, $ownerHosts
): void {
    [$owner, , $name, $page, $expiry] = $holding('unconfirmed-nameservers-placeholder');
    $manage($owner, $page, 'nameservers', ['nameservers' => implode("\n", $ownerHosts)])->assertUnprocessable();
    $tick();
    same(0, $registrar->count('ModifyNS', $name), 'No registrar write before customer confirmation');
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Refusal preserves the original holding');
});

$scenario('Invalid nameservers are refused even with confirmation', static function () use (
    $holding, $manage, $nameservers, $tick, $outcome, $registrar
): void {
    [$owner, , $name, $page, $expiry] = $holding('invalid-nameservers-placeholder');
    $manage($owner, $page, 'nameservers', $nameservers(['invalid host', 'ns2.customer.example.com']))
        ->assertRedirect($page)->assertSessionHasErrors('nameservers');
    $tick();
    same(0, $registrar->count('ModifyNS', $name), 'Invalid hosts never reach the registrar writer');
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Invalid input preserves the original holding');
});

$scenario('Confirmed nameserver edits send once and show the registrar readback', static function () use (
    $holding, $manage, $nameservers, $tick, $outcome, $registrar, $http, $ownerHosts
): void {
    [$owner, , $name, $page, $expiry] = $holding('confirmed-nameservers-placeholder');
    $registrar->nameservers[$name] = $ownerHosts;
    $manage($owner, $page, 'nameservers', $nameservers($ownerHosts))->assertRedirect($page)->assertSessionHasNoErrors();
    $tick();
    same([$ownerHosts], $registrar->sentHosts[$name] ?? [], 'The registrar receives the confirmed host set once');
    expect($registrar->readAfterWrite($name, 'ModifyNS', 'GetDNS'), 'The write is followed by a registrar read');
    $http->asOwner($owner)->get($page)->assertOk()->assertSee($ownerHosts);
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Nameserver management preserves the native holding');
});

$scenario('The owner sees registrar nameservers when readback differs from the submitted change', static function () use (
    $holding, $manage, $nameservers, $tick, $outcome, $registrar, $http, $ownerHosts, $ownerDocument
): void {
    [$owner, , $name, $page, $expiry] = $holding('divergent-nameservers-placeholder');
    // The registrar acknowledges the request but still reports the old delegation.
    $manage($owner, $page, 'nameservers', $nameservers($ownerHosts))->assertRedirect($page)->assertSessionHasNoErrors();
    $tick();
    same([$ownerHosts], $registrar->sentHosts[$name] ?? [], 'The registrar receives the requested hosts once');
    expect($registrar->readAfterWrite($name, 'ModifyNS', 'GetDNS'), 'The write is followed by a divergent registrar read');
    $response = $http->asOwner($owner)->get($page)->assertOk()->assertDontSee($ownerHosts);
    $document = $ownerDocument($response->getContent());
    foreach (AcceptanceRegistrar::DEFAULT_NAMESERVERS as $host) {
        $shown = $document->query('//*[@id="nameservers"]//*[not(*) and normalize-space(.)="'.$host.'"]');
        expect($shown->length > 0, 'The owner sees the registrar host '.$host);
    }
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Divergent readback preserves the native holding');
});

$scenario('A used management form cannot submit a duplicate change', static function () use (
    $holding, $ownerForm, $nameservers, $http, $registrar, $outcome, $tick, $ownerHosts
): void {
    [$owner, , $name, $page, $expiry] = $holding('replayed-management-form-placeholder');
    $registrar->nameservers[$name] = $ownerHosts;
    $url = $page.'/manage/nameservers';
    $request = [...$ownerForm($owner, $page, $url), ...$nameservers($ownerHosts)];
    $http->post($url, $request)->assertRedirect($page)->assertSessionHasNoErrors();
    $tick();
    $http->post($url, $request)->assertStatus(419);
    $tick();
    same([$ownerHosts], $registrar->sentHosts[$name] ?? [], 'A replay adds no registrar write');
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'A replay preserves the native holding');
});

$scenario('A contact edit writes the customer values and reads them back', static function () use (
    $holding, $manage, $tick, $outcome, $registrar, $http
): void {
    [$owner, , $name, $page, $expiry] = $holding('updated-contact-placeholder');
    $email = 'updated-owner@example.com';
    $registrar->contacts[$name] = [
        'FirstName' => 'Updated', 'Address1' => '2 Synthetic Street', 'Phone' => '+1.2065550101',
        'EmailAddress' => 'updated-owner@example.com',
    ];
    $manage($owner, $page, 'contacts', ['role' => 'all', 'contact' => [
        'first_name' => 'Updated', 'last_name' => 'Owner', 'email_address' => $email,
        'address1' => '2 Synthetic Street', 'city' => 'Seattle', 'state_province' => 'WA', 'postal_code' => '98101',
        'country' => 'US', 'phone' => '+1.2065550101',
    ], 'confirmed' => '1'])->assertRedirect($page)->assertSessionHasNoErrors();
    $tick();
    same([$email], $registrar->sentContacts[$name] ?? [], 'The registrar receives the updated contact once');
    expect($registrar->readAfterWrite($name, 'Contacts', 'GetContacts'), 'The write is followed by a registrar read');
    $http->asOwner($owner)->get($page)->assertOk()->assertSee($email);
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Contact management preserves the native holding');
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
