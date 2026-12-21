<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting, Capabilities, OfferScheduler, CatalogueActivation};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationWork;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionOffers, CheckoutEligibility};
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;

// Real installed container seams are necessary: a caller-supplied adapter matrix cannot prove cutover.
(new Installation)->install(); extract(commerceFixture(true,active:true));
app()->instance(AccountBindings::class, $bindings); app()->instance(NativeCatalogue::class, $native);
app()->instance(Clock::class, new FakeClock($now));
// Exercise the runtime attachment on fresh ports, before checking duplicate registration below.
app()->instance(RuntimePorts::class, new RuntimePorts); Runtime::register();
same(true, is_callable([CallerRouting::class, 'contract']), 'Installed routing must expose its compiled construction-only contract');
$before = DB::table('domains_tlds')->orderBy('id')->get()->toJson(); $calls = $reads->calls;
$contract = CallerRouting::contract();
same(14, count($contract['routes']), 'Contract covers every installed caller family and initial-record producer');
expect(preg_match('/^[a-f0-9]{64}$/D', $contract['id']) === 1, 'Contract identifier is digest-only');
$identify = new ReflectionMethod(CallerRouting::class, 'identify');
$id = static fn (array $routes): string => $identify->invoke(null, $routes)['id'];
$routes = ['Old\\Cart' => 'Old\\Offers', 'Old\\Prices' => 'Old\\Ports'];
same($id($routes), $id(['New\\Prices' => 'New\\Ports', 'New\\Cart' => 'New\\Offers']), 'Moving classes to other folders keeps the contract');
foreach (['route' => ['Old\\Basket' => 'Old\\Offers', 'Old\\Prices' => 'Old\\Ports'],
    'adapter' => ['Old\\Cart' => 'Old\\Writer', 'Old\\Prices' => 'Old\\Ports'],
    'pairing' => ['Old\\Cart' => 'Old\\Ports', 'Old\\Prices' => 'Old\\Offers']] as $change => $changed) {
    expect($id($changed) !== $id($routes), "A changed $change changes the contract");
}
commerceReject(fn () => $id(['Old\\Cart' => 'Old\\Offers', 'New\\Cart' => 'Old\\Ports']));
commerceReject(fn () => $id(['Old\\Cart' => 'Old\\Offers', 'Old\\Prices' => 'New\\Cart']));
expect(Capabilities::routed() instanceof Capabilities,'Actual fresh lifecycle retains active capabilities outside construction probe');
expect(OfferScheduler::routed() instanceof OfferScheduler,'Fresh lifecycle selects shared scheduler');
same(OfferScheduler::routed(),Runtime::observations(),'Installed runtime shares the active scheduler');
same($before, DB::table('domains_tlds')->orderBy('id')->get()->toJson(), 'Inspection writes no catalogue rows');
same($calls, $reads->calls, 'Inspection does not resolve a provider');
$storefront = app(Storefront::class);
app()->instance(Storefront::class, new class($native, $bindings, app(CheckoutEligibility::class), app(Clock::class)) extends Storefront {
    protected function catalogue(): ?AcquisitionOffers { return null; }
});
commerceReject(fn () => CallerRouting::contract());
expect(Capabilities::routed() instanceof Capabilities,'Failed inspection cannot erase actual lifecycle authority');
app()->instance(Storefront::class, $storefront);
same($contract, CallerRouting::contract(), 'Restored installed adapters reproduce the compiled contract');
commerceReject(fn () => app(RuntimePorts::class)->registerInitialManagedRecordObservations(static fn () => null));
same($calls, $reads->calls, 'Paused inspection and duplicate callback refusal send nothing');
expect(Capabilities::routed() instanceof Capabilities,'Refused legacy transition preserves actual active composition');
$nativeSuccessful = true;
echo "Installed dormant routing contract and probe isolation passed.\n";
