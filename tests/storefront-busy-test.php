<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Real account leases, offline registrar wire.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/storefront.php';
require_once __DIR__.'/Support/native-commerce.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation;
use Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter;
use Paymenter\Extensions\Servers\Domains\Data\{Environment, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget, CallReservations};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
extract(commerceFixture(true));
$eligibility = activeFixtureEligibility($bindings, $clock, $offers);
$store = new class($native, $bindings, $eligibility, $clock) extends Storefront {
    public \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers $fixtureOffers;
    protected function catalogue(): ?\Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers { return $this->fixtureOffers; }
    public ?Closure $onWait = null;
    public int $waits = 0;
    protected function waitForRead(): void { $this->waits++; if ($this->onWait) { ($this->onWait)(); } }
};
$store->fixtureOffers = $offers;
$budget = new AccountReadBudget($clock);
app()->instance(Runtime::class, new Runtime);
app()->instance(ReadLimiter::class, $budget);
$b = AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $tlds[0]->server_id)->sole());
// The synthetic driver uses the real limiter before its single synthetic exchange.
$wire = 0; $calls = null;
$registry = (new ReflectionProperty($bindings, 'registry'))->getValue($bindings);
// AccountBindings obtains a fresh reader per check; its factory wraps the real lease boundary.
$registry->registerBoundReader($b, static function ($binding, $credentials) use (&$wire, &$calls) {
    $driver = new Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar($binding,
        new Paymenter\Extensions\Servers\Domains\Data\Capabilities($binding, []),
        new Paymenter\Extensions\Servers\Domains\Data\DriverResult($binding,
            Paymenter\Extensions\Servers\Domains\Data\Disposition::Accepted,
            Paymenter\Extensions\Servers\Domains\Data\SendState::Sent,
            Paymenter\Extensions\Servers\Domains\Data\ResultReason::Acknowledged,
            new Paymenter\Extensions\Servers\Domains\Data\Evidence(premium: false, available: true)));
    $driver->beforeRead = static function ($method, $ctx) use (&$wire, &$calls) {
        $ctx->withinClaimedWire($ctx->binding, static function () use (&$wire, &$calls, $ctx) { $calls?->reserve($ctx->binding, CallReservations::consumer()); $wire++; });
    };
    return $driver;
});
$lease = $budget->acquire($b, RequestOrigin::Background);
// Background reads run back to back on the one Enom slot, so a search can find it busy several times in a row.
$store->onWait = static function () use ($store, $budget, $b, &$lease): void {
    if ($store->waits === 3) { $budget->release($b, RequestOrigin::Background, $lease); }
};
try { $result = $store->check('busy-placeholder.com'); }
catch (Throwable $e) { throw new RuntimeException('A brief busy slot must recover instead of failing the customer search', 0, $e); }
same('available', $result['status'], 'Search succeeds when the slot frees on a later wait');
same(3, $store->waits, 'The search stops waiting once it is admitted'); same(1, $wire, 'Only one admitted exchange');
// A refused search leaves a short marker: background reads give way, so the next free slot goes to the search.
$store->onWait = null; $store->waits = 0;
$lease = $budget->acquire($b, RequestOrigin::Background);
try { $budget->acquire($b, RequestOrigin::Interactive); throw new LogicException('A held slot must refuse the search'); }
catch (\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred) {}
$budget->release($b, RequestOrigin::Background, $lease);
$refused = false;
try { $budget->acquire($b, RequestOrigin::Background); } catch (\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred) { $refused = true; }
expect($refused, 'Background reads give way while a search waits for the slot');
// The search takes the slot and clears the marker; background reads then go on as before.
$search = $budget->acquire($b, RequestOrigin::Interactive); $budget->release($b, RequestOrigin::Interactive, $search);
$budget->release($b, RequestOrigin::Background, $budget->acquire($b, RequestOrigin::Background));
$lease = $budget->acquire($b, RequestOrigin::Background);
storefrontViews(); $controller = new StorefrontController($store);
foreach (['register', 'transfer'] as $entry) {
    $r = Request::create('/domains/check', 'POST', ['domain' => $entry.'-busy-placeholder.com']);
    $r->setLaravelSession(app('request')->session());
    $r->request->set('_request_key', FormKeys::issue($r, 'search'));
    $response = $controller->check($r); $data = $response->getData(true);
    same(200, $response->getStatusCode(), 'Busy '.$entry.' check stays on the page');
    same('busy', $data['status'], 'Busy is distinct from a failed provider check');
    expect(str_contains($data['html'], 'data-domains-retry'), 'Customer can retry '.$entry);
}
same(50, $store->waits, 'Each check waits a bounded number of times'); same(1, $wire, 'Held slot admits no sends');
$budget->release($b, RequestOrigin::Background, $lease);
// A waiting marker lapses on its own. With no search admitted, background reads go on once it expires.
$clock->instant = $clock->instant->modify('+61 seconds');
$lease = $budget->acquire($b, RequestOrigin::Background);
try { $budget->acquire($b, RequestOrigin::Interactive); throw new LogicException('A held slot must refuse the search'); }
catch (\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred) {}
$budget->release($b, RequestOrigin::Background, $lease);
$leases = static fn (): array => json_decode((string) Illuminate\Support\Facades\DB::table('domains_read_budgets')->where('server_id', $b->serverId)->value('leases'), true);
same([AccountReadBudget::WAITING], array_keys($leases()), 'Fixture: only the waiting marker is left');
// The activation drain check allows the waiting marker and refuses an active reservation.
$drained = static function (): bool {
    try {
        Illuminate\Support\Facades\DB::transaction(static fn () => (new ReflectionMethod(CatalogueActivation::class, 'drained'))->invoke(null));
        return true;
    } catch (DomainException) {
        return false;
    }
};
expect($drained(), 'A waiting search marker satisfies the activation drain check');
$refused = false;
try { $budget->acquire($b, RequestOrigin::Background); } catch (\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred) { $refused = true; }
expect($refused, 'Background reads give way while the marker lasts');
$clock->instant = $clock->instant->modify('+3 seconds');
$lease = $budget->acquire($b, RequestOrigin::Background);
same([$lease], array_keys($leases()), 'Once the marker expires a background read is admitted without any search, and the marker is gone');
expect(!$drained(), 'An active read reservation fails the activation drain check');
$budget->release($b, RequestOrigin::Background, $lease);
$queue = Illuminate\Support\Facades\DB::table('domains_accounts');
$queue->where(['server_id' => $b->serverId])->update(['offer_claim' => str_repeat('a', 32), 'offer_lease' => 0]);
expect(!$drained(), 'An expired offer lease does not prove the claim has drained');
$queue->where('server_id', $b->serverId)->update(['offer_claim' => null]);
expect($drained(), 'Releasing the offer claim allows activation');
// Search stops at its share of the day's calls, at once and in the busy words, while an order's own check still goes.
$clock->instant = $clock->instant->modify('+61 seconds'); $store->waits = 0; $wire = 0;
config([TestReservationPolicy::PER_DAY => 10]);
$calls = new CallReservations(new TestReservationPolicy, Environment::Test);
for ($i = 0; $i < 4; $i++) { $calls->reserve($b, CallConsumer::Staff); }
same(['busy', 0, 0], [$store->check('share-placeholder.com')['status'], $wire, $store->waits], 'A used-up search share is busy without a send or a wait');
$selection = $offers->selection('com', 'register', 1);
$observe = static fn (): string => $eligibility->observe('share-placeholder.com', $selection, ['share-test']);
$refused = false; try { $observe(); } catch (\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred) { $refused = true; }
same([true, 0], [$refused, $wire], 'A cart without a customer stops with search');
Illuminate\Support\Facades\Auth::login(commerceUser()); $observe();
same(1, $wire, 'A signed-in customer can still order');
for ($i = 0; $i < 4; $i++) { $calls->reserve($b, CallConsumer::Staff); }
$refused = false; try { $eligibility->observe('other-share-placeholder.com', $selection, ['share-test']); } catch (\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred) { $refused = true; }
same([true, 1], [$refused, $wire], 'Carts leave the last calls to paid orders and renewals');
$nativeSuccessful = true; echo "Storefront busy-slot recovery and plain retry results passed.\n";
