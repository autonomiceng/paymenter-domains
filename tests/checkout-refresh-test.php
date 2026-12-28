<?php
// Checkout refresh: expired prices refresh with the real limiter and the hard caps keep the cart and place no order; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/checkout-refresh.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
$cases = [];
// Full native checkout refresh contracts.
$cases['refresh'] = static function () use (&$cart, &$user, &$i, &$product, &$clock, &$page, &$mount, &$before, &$wire, &$click, &$a, &$b, &$line, &$expireDuringAdmission, &$event, &$params): void {
    $cart = commerceCart($user);
    for ($i = 0; $i < 3; $i++) { commerceAdd($cart, $product, placeholderComFixtureName('paced-'.$i.'-placeholder.com')); $clock->advance(1); }
    $page = $mount($cart); $before = count($wire->calls); $clock->advance(301); $page = $mount($cart);
    same($before, count($wire->calls), 'Opening a cart with expired checks asks the registrar nothing');
    $paced = (int)$clock->now()->format('U') * 1000000 + (int)$clock->now()->format('u') + 400000;
    DB::table('domains_read_budgets')->update(['next_api_at' => $paced]); $click($page);
    same(1, App\Models\Order::count(), 'One checkout click automatically refreshes all expired NameSilo lines');
    same($before + 1, count($wire->calls), 'One guarded physical read asks for every expired line');
    expect(end($wire->calls) - 1000000 >= $paced, 'The read waits for the account pacing between real reservations');
    same(1, (int)DB::table('domains_read_budgets')->value('used'), 'Real limiter charges the refresh once');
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
// A name taken since it joined the cart stops the order, and what the same answer confirmed is not asked again.
$cases['taken'] = static function () use (&$cart, &$user, &$product, &$clock, &$mount, &$wire, &$click): void {
    $orders = App\Models\Order::count(); $clock->advance(61); $cart = commerceCart($user); $lines = [];
    foreach (['free-a', 'gone', 'free-b'] as $label) { $lines[$label] = commerceAdd($cart, $product, placeholderComFixtureName($label.'-placeholder.com')); $clock->advance(1); }
    $clock->advance(301); $wire->takenName = $lines['gone']->checkout_config['domain']; $page = $mount($cart);
    $before = count($wire->calls); $click($page);
    same([$orders, $before + 1, 3], [App\Models\Order::count(), count($wire->calls), $cart->items()->count()], 'A taken name stops the whole order and keeps the cart');
    $changed = array_map(static fn ($line) => $line->fresh()->checkout_config['domains_check'] !== $line->checkout_config['domains_check'], $lines);
    same(['free-a' => true, 'gone' => false, 'free-b' => true], $changed, 'The names confirmed beside it keep their check');
    $lines['gone']->delete(); $clock->advance(11); $page = $mount($cart); $click($page);
    same([$orders + 1, $before + 1], [App\Models\Order::count(), count($wire->calls)], 'Without the taken name the rest is bought and nothing is asked twice');
    $wire->takenName = null; echo "A taken name in a batch passed.\n";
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
    DB::table('domains_read_budgets')->update(['window_at' => $micros, 'used' => 600]);
    $binding = \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $tlds[0]->server_id)->sole());
    try { $limiter->acquire($binding, RequestOrigin::Interactive); expect(false, 'Minute cap must refuse'); }
    catch (ReadDeferred $e) { same(null, $e->retryAfterMicros, 'Minute cap retains a hard refusal even while pacing is active'); }
    same(600, (int)DB::table('domains_read_budgets')->value('used'), 'Refused wire never changes the minute reservation');
     echo "Native checkout interval and minute-cap refusals preserve cart, money and limiter reservations.\n";
};
nativeFixtureCases($cases, compact('clock'));
$nativeSuccessful = true;
