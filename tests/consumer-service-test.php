<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/runtime-native.php';
require_once __DIR__.'/Support/ConsumerFixtures.php';
require_once __DIR__.'/Support/stored-waits.php';

use App\Models\{Invoice, Order, Server, Service};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter;
use Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures as Fixtures;

$owner = commerceUser();
$other = commerceUser();
$server = Server::create(['name'=>'Service', 'type'=>'server', 'extension'=>'CPanel', 'enabled'=>true]);
$product = commerceHosting();
$product->updateQuietly(['server_id'=>$server->id]);
$order = Order::withoutEvents(fn()=>Order::create(['user_id'=>$owner->id, 'currency_code'=>'USD']));
$service = Service::withoutEvents(fn()=>Service::create(['user_id'=>$owner->id, 'order_id'=>$order->id,
    'product_id'=>$product->id, 'plan_id'=>$product->plans()->sole()->id, 'price'=>15, 'currency_code'=>'USD', 'quantity'=>1, 'status'=>'active']));
$change = fn(string $scenario, ?int $id=null)=>Fixtures::serviceRenewalScenario($service->id, $scenario, $id);
$presenter = app(NativePresenter::class);
$panel = fn()=>$presenter->service($owner, $service->id);
$change('dated');
same('owner', $panel()->renewalOff, 'Owner renewal starts off');
foreach (['domains_issue_days'=>30, 'domains_due_days'=>7] as $key=>$days) {
    $server->settings()->updateOrCreate(['key'=>$key], ['value'=>$days, 'type'=>'integer']);
}
$change('owner_on');
same(['expiry'=>'2027-02-01', 'issue'=>'2027-01-02', 'due'=>'2027-01-25'], $panel()->renewalSchedule, 'Registrar calendar');
foreach (['registration_pending', 'transfer_pending', 'needs_review', 'expired', 'cancelled'] as $status) {
    $change($status);
    $dto = $panel();
    same(['', '2027-02-01'], [$dto->renewal, $dto->expiry], $status.' keeps expiry but has no renewal');
}
$change('owner_off');
$invoice = Invoice::withoutEvents(fn()=>Invoice::create(['user_id'=>$owner->id, 'currency_code'=>'USD', 'due_at'=>'2027-01-25', 'status'=>'pending']));
$line = $invoice->items()->create(['quantity'=>1, 'price'=>15, 'description'=>'Retained renewal']);
$change('issued', $line->id);
$renewal = Operation::where('invoice_item_id', $line->id)->sole();
StoredWait::unpaid($renewal, 'pending')->check('Issued renewal belongs to the unpaid invoice');
same(RenewalCycles::key($renewal->domain), $renewal->operation_key, 'Issued for the current cycle');
$checkInvoice = static function (bool $test) use ($owner, $presenter, $invoice, $line, $service, $panel): void {
    $dto = $panel();
    same(['2027-01-25', route('invoices.show', $invoice), $test, false],
        [$dto->renewalDue, $dto->renewNow['invoice'], $dto->testEnvironment, $dto->demo], 'Exact invoice, payable and never demo');
    same([$line->id=>$service->id], $presenter->invoiceServices($owner, $invoice->id), 'Bound staff link');
};
$checkInvoice(false);
$change('split', $other->id);
same([null,null], [$panel(), $presenter->service($other, $service->id)], 'Neither owner sees a split ledger');
$change('restore');
$checkInvoice(false);
$testServer = Server::create(['name'=>'Test', 'type'=>'server', 'extension'=>'Domains', 'enabled'=>true]);
Fixtures::seedAccount($testServer->id, 'test_enom', ['identity'=>'invoice-fixture']);
$change('test', $testServer->id);
$checkInvoice(true);
echo "Consumer service renewals passed.\n";
$nativeSuccessful = true;
