<?php
// Checkout refresh: expired prices refresh with the real limiter and the hard caps keep the cart and place no order; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/checkout-refresh.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\DeadlineTransport;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\RegistrarRequest;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\TransportResponse;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Client;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Driver;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
$cases = [];
// Full native checkout refresh contracts.
$cases['refresh'] = static function () use (&$cart, &$user, &$i, &$product, &$clock, &$page, &$mount, &$before, &$wire, &$click, &$a, &$b, &$line, &$expireDuringAdmission, &$event, &$params): void {
    $cart = commerceCart($user);
    for ($i = 0; $i < 3; $i++) { commerceAdd($cart, $product, placeholderComFixtureName('paced-'.$i.'-placeholder.com')); $clock->advance(1); }
    $page = $mount($cart); $before = count($wire->calls); $clock->advance(301); $click($page);
    same(1, App\Models\Order::count(), 'One checkout click automatically refreshes all expired NameSilo lines');
    same($before + 3, count($wire->calls), 'One guarded physical read per expired line');
    for ($i = $before + 1; $i < count($wire->calls); $i++) { expect($wire->calls[$i] - $wire->calls[$i - 1] >= 1000000, 'One-second pacing remains enforced between real reservations'); }
    same(3, (int)DB::table('domains_read_budgets')->value('used'), 'Real limiter charges every refresh');
    // A valid line with one second left must not expire behind a slower sibling.
    $clock->advance(1); $cart = commerceCart($user);
    $a = commerceAdd($cart, $product, placeholderComFixtureName('headroom-a-placeholder.com')); $clock->advance(1);
    $b = commerceAdd($cart, $product, placeholderComFixtureName('headroom-b-placeholder.com')); $page = $mount($cart);
    $clock->advance(Cache::get('domains.checkout.'.$a->checkout_config['domains_check'])['expires'] - $clock->now()->getTimestamp() - 1);
    Cache::forget('domains.checkout.'.$b->checkout_config['domains_check']); $wire->slowName = $b->checkout_config['domain'];
    $click($page);
    same(2, App\Models\Order::count(), 'Near-expiry proof is refreshed before a slower sibling and locked checkout');
    $wire->slowName = null;
    // Lock waits can still exceed headroom: reject expired proof, keep the cart, offer a truthful retry.
    $clock->advance(1); $cart = commerceCart($user); $line = commerceAdd($cart, $product, placeholderComFixtureName('lock-wait-placeholder.com')); $page = $mount($cart);
    $expireDuringAdmission = true; $before = count($wire->calls); $click($page); $expireDuringAdmission = false;
    same(2, App\Models\Order::count(), 'Five-minute rule rejects proof expiring during admission');
    same($before, count($wire->calls), 'TTL rollback never reads under native locks');
    same($line->id, $cart->items()->sole()->id, 'TTL rollback keeps the unchanged cart');
    $page->assertDispatched('notify', static fn($event, $params) => str_contains(strtolower($params[0]['message']), 'try checkout again') && !str_contains(strtolower($params[0]['message']), 'remove'));
    $click($page); same(3, App\Models\Order::count(), 'Next checkout repairs TTL rollback without a new search');
     echo "Real-limiter checkout pacing, receipt headroom and TTL rollback passed.\n";
};
// Full native checkout refresh contracts.
$cases['hard-caps'] = static function () use (&$initialOrders, &$initialInvoices, &$clock, &$cart, &$user, &$line, &$product, &$page, &$mount, &$micros, &$before, &$wire, &$click, &$event, &$params, &$binding, &$tlds, &$limiter, &$e): void {
    $initialOrders=App\Models\Order::count();$initialInvoices=App\Models\Invoice::count();same([0,0],[$initialOrders,$initialInvoices],'Batch fixture starts without native obligations');
    // A deferred interval exceeding the request wait budget must stop without dispatch or cart loss.
    $clock->advance(1); $cart = commerceCart($user); $line = commerceAdd($cart, $product, placeholderComFixtureName('wait-budget-placeholder.com')); $page = $mount($cart); $clock->advance(301);
    $micros = (int)$clock->now()->format('U') * 1000000 + (int)$clock->now()->format('u');
    DB::table('domains_read_budgets')->update(['next_api_at' => $micros + 20000000]);
    $before = count($wire->calls); $click($page);
    same($before, count($wire->calls), 'Wait budget exhaustion does not bypass the pacing guard');
    same($initialOrders, App\Models\Order::count(), 'Wait budget exhaustion cannot create an order');
    same($line->id, $cart->items()->sole()->id, 'Wait budget exhaustion keeps the cart');
    $page->assertDispatched('notify', static fn($event, $params) => str_contains($params[0]['message'], 'We could not get your price') && str_contains($params[0]['message'], 'Try again shortly.'));
    // Pacing must never make a minute-cap refusal retryable or charge a refused wire.
    DB::table('domains_read_budgets')->update(['window_at' => $micros, 'used' => 60]);
    $binding = \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $tlds[0]->server_id)->sole());
    try { $limiter->acquire($binding, RequestOrigin::Interactive); expect(false, 'Minute cap must refuse'); }
    catch (ReadDeferred $e) { same(null, $e->retryAfterMicros, 'Minute cap retains a hard refusal even while pacing is active'); }
    same(60, (int)DB::table('domains_read_budgets')->value('used'), 'Refused wire never changes the minute reservation');
     echo "Native checkout interval and minute-cap refusals preserve cart, money and limiter reservations.\n";
};
nativeFixtureCases($cases, compact('clock'));
$nativeSuccessful = true;
