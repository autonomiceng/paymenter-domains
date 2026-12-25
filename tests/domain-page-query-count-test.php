<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Offline query counts, not a latency benchmark.
// The customer and staff domain pages, the two that read the most, read the same with 2 requests on the domain as with 40.
declare(strict_types=1);
require __DIR__.'/Support/owned-page-controller.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;

// The app's own billing, as OwnedDomains resolves it: no test catalogue.
$owners = new OwnedDomains($clock, $ports, new DomainManagement($bindings, $clock),
    new DomainBilling($bindings, new NativeDomainGuard(new HolderPricing(), $clock), $clock));
$controller = new OwnedDomainController($owners);
staffPanel(); storefrontViews();
$staff = staffUser([Staff::VIEW, Staff::COSTS, 'admin.domains.manage']);
$count = static function (callable $draw): int {
    DB::flushQueryLog(); DB::enableQueryLog();
    try { $draw(); return count(DB::getQueryLog()); } finally { DB::disableQueryLog(); DB::flushQueryLog(); }
};
foreach (['enom', 'namesilo'] as $i => $key) {
    $op = $newTransfer(placeholderComFixtureName('count-'.$key.'-placeholder.com'), $i, true, true); $d = $op->domain;
    same($key, $d->registrar_key, 'Fixture order');
    $op->update(['state' => 'succeeded', 'safe_code' => null]);
    $d->update(['status' => 'active', 'provider_expires_at' => $clock->now()->modify('+200 days')->format('Y-m-d')]); $d->service->update(['status' => 'active']);
    $d->update(['last_synced_at' => $clock->now()->format('Y-m-d H:i:s'), 'observation' => ['facts' => ['owned' => true, 'auto_renew' => false,
        'locked' => true, 'privacy' => false, 'name' => $d->domain, 'generation' => $d->authority_generation,
        'account_fingerprint' => $d->account_fingerprint, 'at' => $clock->now()->format(DATE_ATOM)]]]);
    // Finished renewals: requests the page lists in History.
    $row = (array) DB::table('domains_operations')->where('id', $op->id)->first(); unset($row['id']);
    $requests = static function (int $from, int $to) use ($row, $d): void {
        for ($n = $from; $n < $to; $n++) {
            DB::table('domains_operations')->insert([...$row, 'action' => 'renew', 'operation_key' => 'renew:'.$d->id.':count-'.$n,
                'invoice_id' => null, 'invoice_item_id' => null]);
        }
    };
    $pages = [
        'customer' => function () use ($controller, $request, $user, $d): void { Auth::setUser($user); $controller->show($request($user), $d->id)->render(); },
        'staff' => function () use ($staff, $d): void { Auth::setUser($staff); Livewire::actingAs($staff)->test(ViewDomain::class, ['record' => $d->id])->assertSuccessful(); },
    ];
    $requests(1, 2);
    same(2, DB::table('domains_operations')->where('domain_id', $d->id)->count(), 'Two requests');
    $two = [];
    foreach ($pages as $page => $draw) { $draw(); $two[$page] = $count($draw); }
    $requests(2, 40);
    same(40, DB::table('domains_operations')->where('domain_id', $d->id)->count(), 'Forty requests');
    foreach ($pages as $page => $draw) {
        same($two[$page], $count($draw), 'The '.$key.' '.$page.' domain page reads no more for 40 requests than for 2');
    }
    // The holding is read once, as one advisory snapshot and one set of state inputs. These are the rest of each page.
    expect($two['customer'] <= 95, 'The '.$key.' customer domain page stays bounded: '.$two['customer'].' reads');
    expect($two['staff'] <= 140, 'The '.$key.' staff domain page stays bounded: '.$two['staff'].' reads');
}
$nativeSuccessful = true;
