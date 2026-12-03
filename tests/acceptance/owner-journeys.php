<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains, ViewDomain};
use Paymenter\Extensions\Servers\Domains\Jobs\{RunOperation, SyncDomainRecords};

$manage = static function (string $action, array $values) use ($ownerForm, $ownerPage, $owner, $http) {
    $url = $ownerPage.'/manage/'.$action;
    $form = $ownerForm($owner, $ownerPage, $url);
    return $http->post($url, [...$form, ...$values]);
};
$scenario('Staff sync reads current registrar settings for the owner', static function () use ($staffRecord, $registrar, $name): void {
    $dnsReads = $registrar->count('GetDNS', $name);
    $contactReads = $registrar->count('GetContacts', $name);
    $before = Queue::pushed(SyncDomainRecords::class)->count();
    $staffRecord($name, ListDomains::class, ViewDomain::class)
        ->assertActionVisible('sync_now')->callAction('sync_now')->assertHasNoActionErrors();
    $job = Queue::pushed(SyncDomainRecords::class)->slice($before)->sole();
    app()->call([$job, 'handle']);
    expect($registrar->count('GetDNS', $name) > $dnsReads, 'Sync reads the registered domain nameservers');
    expect($registrar->count('GetContacts', $name) > $contactReads, 'Sync reads registrar contacts');
});

$scenario('Nameserver edits require confirmation before the registrar can write', static function () use ($manage, $registrar, $name): void {
    $before = Queue::pushed(RunOperation::class)->count();
    $manage('nameservers', ['nameservers' => "ns1.customer.example.com\nns2.customer.example.com"])->assertUnprocessable();
    same($before, Queue::pushed(RunOperation::class)->count(), 'Unconfirmed nameservers queue no changes');
    same(0, $registrar->count('ModifyNS', $name), 'No registrar write before customer confirmation');
});
$scenario('Invalid nameservers cannot be queued even with confirmation', static function () use ($manage, $registrar, $name, $ownerPage): void {
    $before = Queue::pushed(RunOperation::class)->count();
    $manage('nameservers', ['nameservers' => "invalid host\nns2.customer.example.com", 'confirmed' => '1'])
        ->assertRedirect($ownerPage)->assertSessionHasErrors('nameservers');
    same($before, Queue::pushed(RunOperation::class)->count(), 'Invalid nameservers queue no changes');
    same(0, $registrar->count('ModifyNS', $name), 'Invalid nameservers cannot reach the registrar');
});
$scenario('Confirmed nameserver edits send once and show the registrar readback', static function () use (
    $manage, $registrar, $name, $http, $ownerPage, $runNewJobs
): void {
    $before = Queue::pushed(RunOperation::class)->count();
    $manage('nameservers', ['nameservers' => "ns1.customer.example.com\nns2.customer.example.com", 'confirmed' => '1'])
        ->assertRedirect($ownerPage)->assertSessionHasNoErrors();
    $runNewJobs($before);
    same(1, $registrar->count('ModifyNS', $name), 'One registrar write');
    same(['ns1.customer.example.com', 'ns2.customer.example.com'], $registrar->nameservers[$name], 'The registrar stores the requested hosts');
    $write = array_search(['ModifyNS', $name], $registrar->calls, true);
    expect(in_array(['GetDNS', $name], array_slice($registrar->calls, $write + 1), true), 'Read the nameservers after the write');
    $http->get($ownerPage)->assertOk()->assertSee('ns1.customer.example.com')->assertSee('ns2.customer.example.com');
});
$scenario('A used management form cannot enqueue a duplicate change', static function () use (
    $ownerForm, $owner, $ownerPage, $http, $registrar, $name, $runNewJobs, $advance
): void {
    $advance('+61 seconds');
    $url = $ownerPage.'/manage/nameservers';
    $request = [...$ownerForm($owner, $ownerPage, $url),
        'nameservers' => "ns1.replay.example.com\nns2.replay.example.com", 'confirmed' => '1'];
    $before = Queue::pushed(RunOperation::class)->count();
    $writes = $registrar->count('ModifyNS', $name);
    $http->post($url, $request)->assertRedirect($ownerPage)->assertSessionHasNoErrors();
    $runNewJobs($before);
    same($writes + 1, $registrar->count('ModifyNS', $name), 'The first submission sends one registrar write');
    $queued = Queue::pushed(RunOperation::class)->count();
    $http->post($url, $request)->assertStatus(419);
    same($queued, Queue::pushed(RunOperation::class)->count(), 'The replay queues no changes');
    same($writes + 1, $registrar->count('ModifyNS', $name), 'The replay adds no registrar write');
});
$scenario('A contact edit writes the customer values and reads them back', static function () use (
    $manage, $registrar, $name, $ownerPage, $http, $runNewJobs, $advance
): void {
    $before = Queue::pushed(RunOperation::class)->count();
    $advance('+61 seconds');
    $manage('contacts', ['role' => 'all', 'contact' => [
        'first_name' => 'Updated', 'last_name' => 'Owner', 'email_address' => 'updated-owner@example.com',
        'address1' => '2 Synthetic Street', 'city' => 'Seattle', 'state_province' => 'WA', 'postal_code' => '98101',
        'country' => 'US', 'phone' => '+1.2065550101',
    ], 'confirmed' => '1'])->assertRedirect($ownerPage)->assertSessionHasNoErrors();
    $runNewJobs($before);
    same(1, $registrar->count('Contacts', $name), 'One registrar contact write');
    same('updated-owner@example.com', $registrar->contacts[$name]['Registrant']['RegistrantEmailAddress'], 'The registrar stores the requested email');
    $write = array_search(['Contacts', $name], $registrar->calls, true);
    expect(in_array(['GetContacts', $name], array_slice($registrar->calls, $write + 1), true), 'Read the contacts after the write');
    $http->get($ownerPage)->assertOk()->assertSee('updated-owner@example.com');
});
$scenario('An unconfirmed request cannot email the transfer-out code', static function () use ($manage, $registrar, $name): void {
    $before = Queue::pushed(RunOperation::class)->count();
    $manage('auth_code_email', [])->assertUnprocessable();
    same($before, Queue::pushed(RunOperation::class)->count(), 'Unconfirmed email queues no delivery');
    same(0, $registrar->count('SynchAuthInfo', $name), 'The code stays private until the owner confirms');
});
$scenario('Transfer-out auth code is emailed by the registrar', static function () use (
    $manage, $registrar, $name, $ownerPage, $runNewJobs, $advance
): void {
    $before = Queue::pushed(RunOperation::class)->count();
    $advance('+61 seconds');
    $manage('auth_code_email', ['confirmed' => '1'])->assertRedirect($ownerPage)->assertSessionHasNoErrors();
    $runNewJobs($before);
    same(1, $registrar->count('SynchAuthInfo', $name), 'One registrar request to email the transfer-out code');
    same([$name], $registrar->authCodeEmails, 'The registrar was asked to email the code for this domain');
});
