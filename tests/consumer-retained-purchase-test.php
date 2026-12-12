<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/ConsumerFixtures.php';
require_once __DIR__.'/Support/reserved-fixtures.php';

use App\Models\Invoice;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Services\ObservationProjection;
use Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures as Fixtures;

$name = placeholderComFixtureName('retained-placeholder.com');
$held = placeholderComFixtureName('held-placeholder.com');
$purchase = Fixtures::retainedPurchase($name, 'held', $held);
same('2026-10-18T12:01:01+00:00', $purchase['now'], 'The retained clock advances beyond the short wait');
same($purchase['now'], app(Clock::class)->now()->format(DATE_ATOM), 'Reload can use the saved instant');
$domain = Domain::where('service_id', $purchase['service_id'])->sole();
same(['dns1.name-services.com','dns2.name-services.com'], ObservationProjection::registrationNameservers($domain)?->nameservers,
    'Retain observed nameservers from registration');
foreach (['invoice_id', 'paid_renewal_invoice_id', 'held_invoice_id'] as $key) {
    same('paid', Invoice::findOrFail($purchase[$key])->status, 'All three native receipts are settled');
}
(new Domains)->installed(checkOnly:true);
(new Domains)->boot(testConsoleOnly:true);
config(['domains.enom_identity.environment'=>'test']);
$console = new Illuminate\Console\Application(app(), app('events'), 'fixture');
same(0, $console->call('domains:test-proof', ['server'=>$purchase['server_id'], '--observe'=>true]), 'No scheduler work');
$proof = json_decode($console->output(), true, 16, JSON_THROW_ON_ERROR);
same(true, collect($proof['requests'])->sole('request', $purchase['held_request'])['never_sent'], 'Paid hold remains unsent');
same(0, $console->call('domains:test-purchase', ['name'=>$held, 'user'=>$purchase['user_id']]), 'Held purchase is readable');
$receipt = json_decode($console->output(), true, 16, JSON_THROW_ON_ERROR);
same(['stopped', $purchase['held_request'], $purchase['held_invoice_id'], null],
    [$receipt['outcome'], $receipt['candidate']['request'], $receipt['candidate']['invoice_id'], $receipt['proof']], 'Staff hold has no completion proof');
echo "Consumer paid hold passed.\n";
$nativeSuccessful = true;
