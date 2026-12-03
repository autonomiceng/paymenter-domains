<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Jobs\{RunOperation, SyncDomainRecords};

require __DIR__.'/owner-forms.php';

$manage = static function (string $action, array $values) use ($ownerForm, $ownerPage, $owner, $http) {
    $url = $ownerPage.'/manage/'.$action;
    $form = $ownerForm($owner, $ownerPage, $url);
    return $http->post($url, [...$form, ...$values]);
};
$scenario('Staff sync reads current registrar settings for the owner', static function () use ($staff, $ownerPage, $registrar, $name): void {
    $before = $registrar->count('GetDNS', $name);
    $record = basename(parse_url($ownerPage, PHP_URL_PATH));
    Livewire::actingAs($staff)->test(ViewDomain::class, ['record' => $record])
        ->assertActionVisible('sync_now')->callAction('sync_now')->assertHasNoActionErrors();
    $job = Queue::pushed(SyncDomainRecords::class)->last();
    expect($job !== null, 'Staff sync queues a read');
    app()->call([$job, 'handle']);
    expect($registrar->count('GetDNS', $name) > $before, 'Sync reads the registered domain nameservers');
    expect($registrar->count('GetContacts', $name) > 0, 'Sync reads registrar contacts');
});

$scenario('Nameserver edits require confirmation before the registrar can write', static function () use ($manage, $registrar, $name): void {
    $manage('nameservers', ['nameservers' => "ns1.customer.example.com\nns2.customer.example.com"])->assertUnprocessable();
    same(0, $registrar->count('ModifyNS', $name), 'No registrar write before customer confirmation');
});
$scenario('Invalid nameservers cannot be queued even with confirmation', static function () use ($manage, $registrar, $name, $ownerPage): void {
    $before = Queue::pushed(RunOperation::class)->count();
    $manage('nameservers', ['nameservers' => "invalid host\nns2.customer.example.com", 'confirmed' => '1'])
        ->assertRedirect($ownerPage)->assertSessionHasErrors('nameservers');
    same($before, Queue::pushed(RunOperation::class)->count(), 'Invalid nameservers queue no changes');
    same(0, $registrar->count('ModifyNS', $name), 'Invalid nameservers cannot reach the registrar');
});
$nameserverRequest = null;
$scenario('Confirmed nameserver edits send once and show the registrar readback', static function () use (
    &$nameserverRequest, $ownerForm, $owner, $registrar, $name, $http, $ownerPage, $runNewJobs
): void {
    $url = $ownerPage.'/manage/nameservers';
    $nameserverRequest = [...$ownerForm($owner, $ownerPage, $url),
        'nameservers' => "ns1.customer.example.com\nns2.customer.example.com", 'confirmed' => '1'];
    $before = Queue::pushed(RunOperation::class)->count();
    $http->post($url, $nameserverRequest)->assertRedirect($ownerPage)->assertSessionHasNoErrors();
    $runNewJobs($before);
    same(1, $registrar->count('ModifyNS', $name), 'One registrar write');
    same(['ns1.customer.example.com', 'ns2.customer.example.com'], $registrar->nameservers[$name], 'The registrar stores the requested hosts');
    $http->get($ownerPage)->assertOk()->assertSee('ns1.customer.example.com')->assertSee('ns2.customer.example.com');
});
$scenario('A used management form cannot enqueue a duplicate change', static function () use (
    &$nameserverRequest, $ownerPage, $http, $registrar, $name
): void {
    expect($nameserverRequest !== null, 'The previous nameserver edit must succeed');
    $before = Queue::pushed(RunOperation::class)->count();
    $http->post($ownerPage.'/manage/nameservers', $nameserverRequest)->assertStatus(419);
    same($before, Queue::pushed(RunOperation::class)->count(), 'The replay queues no changes');
    same(1, $registrar->count('ModifyNS', $name), 'The replay adds no registrar write');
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
    expect($registrar->count('GetContacts', $name) > 0, 'The registrar confirms the contact');
    $http->get($ownerPage)->assertOk()->assertSee('updated-owner@example.com');
});
$scenario('An unconfirmed request cannot email the transfer-out code', static function () use ($manage, $registrar, $name): void {
    $manage('auth_code_email', [])->assertUnprocessable();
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
});
