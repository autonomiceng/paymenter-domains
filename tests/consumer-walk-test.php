<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/ConsumerFixtures.php';
require_once __DIR__.'/Support/reserved-fixtures.php';

use App\Models\Invoice;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Models\{Price, Tld};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures as Fixtures;

$name = placeholderComFixtureName('retained-placeholder.com');
$purchase = Fixtures::retainedPurchase($name, 'walk');
(new Domains)->installed(checkOnly:true);
(new Domains)->boot(testConsoleOnly:true);
config(['domains.enom_identity.environment'=>'test']);
$console = new Illuminate\Console\Application(app(), app('events'), 'fixture');
same(0, $console->call('domains:test-purchase', ['name'=>$name, 'user'=>$purchase['user_id']]), 'Read saved purchase');
$receipt = json_decode($console->output(), true, 16, JSON_THROW_ON_ERROR);
same(['completed', $purchase['service_id'], $purchase['invoice_id'], $purchase['order_id'], '2028-10-18'],
    [$receipt['outcome'], $receipt['proof']['service_id'], $receipt['proof']['invoice_id'], $receipt['proof']['order_id'],
        $receipt['proof']['expires']], 'Registration and renewal both have sealed receipts');
same([$purchase['paid_renewal_invoice_id'], $purchase['renewal_invoice_id']], $receipt['renewal_invoice_ids'], 'Renewals in issue order');
same(['paid', 'paid', 'pending'], array_map(fn($key)=>Invoice::findOrFail($purchase[$key])->status,
    ['invoice_id', 'paid_renewal_invoice_id', 'renewal_invoice_id']), 'Only the walk renewal remains payable');
foreach (Tld::where('tld', 'com')->get() as $seller) {
    $transfer = app(NativeCatalogue::class)->product($seller, 'transfer');
    $priced = Price::where('server_id', $seller->server_id)->where('action', 'transfer')->exists();
    $other = $purchase['server_id'] !== $seller->server_id;
    same([$other, $other], [$transfer !== null, $priced], 'Only the purchased seller is register-only');
}
echo "Consumer retained walk passed.\n";
$nativeSuccessful = true;
