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
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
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
// A background read runs beside a search: it has its own place, so the search waits for nothing.
$lease = $budget->acquire($b, RequestOrigin::Background);
same(['available', 0, 1], [$store->check('beside-placeholder.com')['status'], $store->waits, $wire], 'A search doesn’t wait for a background read');
$refused = static function (RequestOrigin $origin) use ($budget, $b): bool {
    try { $budget->release($b, $origin, $budget->acquire($b, $origin)); return false; } catch (ReadDeferred) { return true; }
};
expect($refused(RequestOrigin::Background), 'Background reads go one at a time'); $budget->release($b, RequestOrigin::Background, $lease);
// Six searches at once are the account's most. The seventh waits its turn, and takes it when one ends.
$places = static fn (int $count): array => array_map(static fn () => $budget->forSearch()->reserve($b, RequestOrigin::Interactive, 0, $clock->now()->modify('+25 seconds')), range(1, $count));
$free = static function (array $held) use ($budget, $b): void { foreach ($held as $lease) { $budget->release($b, RequestOrigin::Interactive, $lease); } };
$held = $places(6); $wire = 0;
$store->onWait = static function () use ($store, $free, &$held): void { if ($store->waits === 3) { $free([array_pop($held)]); } };
try { $result = $store->check('busy-placeholder.com'); }
catch (Throwable $e) { throw new RuntimeException('A brief busy moment must recover instead of failing the customer search', 0, $e); }
same('available', $result['status'], 'Search succeeds when a place frees on a later wait');
same(3, $store->waits, 'The search stops waiting once it is admitted'); same(1, $wire, 'Only one admitted exchange');
$store->onWait = null; $free($held);
$held = $places(6); $cart = $budget->acquire($b, RequestOrigin::Interactive);
$budget->release($b, RequestOrigin::Interactive, $cart);
// A refused search leaves a short marker: background reads give way until a shopper is served or it expires.
$store->waits = 0; storefrontViews(); $controller = new StorefrontController($store); $wire = 0;
foreach (['register', 'transfer'] as $entry) {
    $r = Request::create('/domains/check', 'POST', ['domain' => $entry.'-busy-placeholder.com']);
    $r->setLaravelSession(app('request')->session());
    $r->request->set('_request_key', FormKeys::issue($r, 'search'));
    $response = $controller->check($r); $data = $response->getData(true);
    same(200, $response->getStatusCode(), 'Busy '.$entry.' check stays on the page');
    same('busy', $data['status'], 'Busy is distinct from a failed provider check');
    expect(str_contains($data['html'], 'data-domains-retry'), 'Customer can retry '.$entry);
}
same(50, $store->waits, 'Each check waits a bounded number of times'); same(0, $wire, 'Full places admit no sends');
same(0, max(array_map(static fn ($key) => Illuminate\Support\Facades\RateLimiter::attempts($key.'.ip:'.hash('sha256', '127.0.0.1')), ['domains.search', 'domains.day'])), 'A name nobody was asked about doesn’t count against the visitor');
// The minute ends while the search still waits: the next one keeps what other searches counted, and an empty one stays empty.
$counter = 'domains.search.ip:'.hash('sha256', '127.0.0.1');
foreach ([3, 0] as $next) {
    $store->onWait = static function () use ($store, $counter, $next): void {
        $store->onWait = null; Illuminate\Support\Facades\RateLimiter::clear($counter);
        if ($next) { Illuminate\Support\Facades\RateLimiter::increment($counter, 90, $next); }
    };
    $r = Request::create('/domains/check', 'POST', ['domain' => 'later-busy-placeholder.com']); $r->setLaravelSession(app('request')->session());
    $r->request->set('_request_key', FormKeys::issue($r, 'search'));
    same(['busy', $next], [$controller->check($r)->getData(true)['status'], (int) Illuminate\Support\Facades\RateLimiter::attempts($counter)], 'Nothing is given back to another minute');
    Illuminate\Support\Facades\RateLimiter::clear($counter);
}
$free($held);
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
try { $budget->acquire($b, RequestOrigin::Background); } catch (ReadDeferred) { $refused = true; }
expect($refused, 'Background reads give way while the marker lasts');
$clock->instant = $clock->instant->modify('+3 seconds');
$lease = $budget->acquire($b, RequestOrigin::Background);
$leases = static fn (): array => json_decode(Illuminate\Support\Facades\DB::table('domains_read_budgets')->where('server_id', $b->serverId)->value('leases'), true);
same([$lease], array_keys(array_diff_key($leases(), [AccountReadBudget::BACKGROUND => true])), 'Once the marker expires a background read is admitted without any search, and the marker is gone');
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
$refused = false; try { $observe(); } catch (ReadDeferred) { $refused = true; }
same([true, 0], [$refused, $wire], 'A cart without a customer stops with search');
Illuminate\Support\Facades\Auth::login(commerceUser()); $observe();
same(1, $wire, 'A signed-in customer can still order');
for ($i = 0; $i < 4; $i++) { $calls->reserve($b, CallConsumer::Staff); }
$refused = false; try { $eligibility->observe('other-share-placeholder.com', $selection, ['share-test']); } catch (ReadDeferred) { $refused = true; }
same([true, 1], [$refused, $wire], 'Carts leave the last calls to paid orders and renewals');
$nativeSuccessful = true; echo "Storefront busy-slot recovery and plain retry results passed.\n";
