<?php
// Checkout asks the accounts of a cart side by side: one that is slow or refuses never keeps another's names from being checked.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/checkout-refresh-time.php';
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
require_once __DIR__.'/Support/storefront.php';
use App\Models\Order;
use Illuminate\Support\Facades\{DB, View};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Edit, Intent, Query};
use Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registrars\{CurlExchange, CurlGroup, Transport};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{CheckoutRefreshTimeout, EligibilityUnconfirmed};
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\{CartAdmission, CartCheckoutRefresh, CartNotice};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;

$fixture = offerCommerceFixture(); extract($fixture);
[$other, $second] = offerCommerceSecond($fixture, 'test');
ObservationSchema::install();
$budget = new AccountReadBudget($clock);
app()->instance(Runtime::class, new Runtime); app()->instance(ReadLimiter::class, $budget); app()->instance(Storefront::class, $storefront);
$user = commerceUser(); $com = $storefront->offer('com', 'register', 1)['product'];
// Account $slow takes $seconds for each read and then gives no usable answer. The other answers at once.
$slow = null; $seconds = 0; $asked = []; $during = null;
$reads->before = static function (string $method, $context) use (&$slow, &$seconds, &$asked, &$during): void {
    $context->withinClaimedWire($context->binding, static function (int $left) use ($method, $context, &$slow, &$seconds, &$asked, &$during): void {
        $asked[] = [$context->binding->serverId, $method];
        if ($during) { $during($context->binding->serverId); }
        if ($context->binding->serverId !== $slow) { return; }
        // As a real call does, it waits in its fiber while the reads beside it go on.
        for ($until = $GLOBALS['checkout_fake_tick'] + min($seconds * 1000, $left) * 1000000; $GLOBALS['checkout_fake_tick'] < $until;) {
            $GLOBALS['checkout_fake_tick'] += 5000000; if (Fiber::getCurrent()) { Fiber::suspend(null); }
        }
        throw new EligibilityUnconfirmed('500');
    });
};
// A theme that draws the lines with the notice above them and the contact form below.
$views = getenv('PAYMENTER_TEST_FIXTURE').'/resources/views/accounts-cart'; mkdir($views, 0700, true);
file_put_contents($views.'/cart.blade.php', "<div>@include('domains::cart-notice')@foreach (\App\Classes\Cart::items() as \$item)<p data-line>{{ \$item->checkout_config['domain'] }}</p>@endforeach @include('domains::checkout-contact')</div>");
View::getFinder()->prependLocation($views); View::addNamespace('domains', dirname(__DIR__).'/Domains/resources/views');
app()->instance(CartAdmission::class, $admission);
$open = static function ($cart) use ($user) {
    Illuminate\Support\Once::flush();
    return Livewire\Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits', false);
};
$click = static function ($cart, $page) use ($user, &$asked): array {
    Illuminate\Support\Once::flush(); app('request')->cookies->set('cart', $cart->ulid); $asked = [];
    $page->call('checkout', ['contact' => commerceOrderContact($user), 'save_account' => false]);
    return CartNotice::get($page->instance()) ?? [];
};
/** A cart whose every check is too old. */
$fill = static function (int $coms, string $label, bool $netFirst = false) use ($user, $com, $second, $clock): array {
    $cart = commerceCart($user); $lines = []; $net = static fn () => commerceAdd($cart, $second['product'], reservedFixtureName("$label.test"));
    if ($netFirst) { $lines['net'] = $net(); }
    for ($i = 1; $i <= $coms; $i++) { $lines[$i] = commerceAdd($cart, $com, placeholderComFixtureName("$label-$i-placeholder.com")); }
    if (!$netFirst) { $lines['net'] = $net(); }
    $clock->instant = $clock->instant->modify('+6 minutes');
    return [$cart, $lines];
};
$kept = static fn (array $lines): array => array_keys(array_filter($lines, static fn ($line) => $line->fresh()->checkout_config['domains_check'] !== $line->checkout_config['domains_check']));
$orders = Order::count();

// Seven names at an account that times out, six at a time, would take all fifteen seconds.
[$cart, $lines] = $fill(7, 'slow'); $page = $open($cart); $slow = $binding->serverId; $seconds = 10;
$started = $GLOBALS['checkout_fake_tick']; $notice = $click($cart, $page);
expect($GLOBALS['checkout_fake_tick'] - $started <= 16_000_000_000, 'The accounts share one deadline');
same([1, ['net'], $orders], [count(array_keys($asked, [$other->serverId, 'availability'])), $kept($lines), Order::count()], 'The healthy account is asked and its answer kept, and nothing is ordered');
expect(!in_array('slow.test', $notice['names'], true) && $notice['names'] !== [], 'The notice names only domains that are not confirmed');
$slow = null; $clock->instant = $clock->instant->modify('+11 seconds'); $click($cart, $page);
same([0, 7, $orders + 1], [count(array_keys($asked, [$other->serverId, 'availability'])), count($asked), Order::count()], 'The next click asks only about the rest and buys the whole cart');
echo "Slow account passed.\n";

// A refusal just learned is not asked again, and still leaves the other account its turn.
[$cart, $lines] = $fill(1, 'kept'); $page = $open($cart); $slow = $binding->serverId; $seconds = 0; $places = [];
try { while (true) { $places[] = $budget->acquire($other, RequestOrigin::Interactive); } } catch (ReadDeferred) { /* Every read place is taken. */ }
$click($cart, $page); same([[[$binding->serverId, 'availability']], []], [$asked, $kept($lines)], 'A busy account is not asked');
foreach ($places as $place) { $budget->release($other, RequestOrigin::Interactive, $place); }
$notice = $click($cart, $page);
same([[[$other->serverId, 'availability']], ['net'], [$lines[1]->checkout_config['domain']]], [$asked, $kept($lines), $notice['names']], 'The free place is used beside the kept refusal, which the notice names alone');
$slow = null; echo "Kept refusal passed.\n";

// Staff change one ending while the names are being asked.
[$cart, $lines] = $fill(2, 'moved'); $page = $open($cart);
$during = static function (int $server) use ($other): void { if ($server === $other->serverId) { DB::table('domains_sales_policies')->where('tld', 'test')->increment('revision'); } };
$notice = $click($cart, $page); $during = null; DB::table('domains_sales_policies')->where('tld', 'test')->decrement('revision');
same([[1, 2], ['moved.test']], [$kept($lines), $notice['names']], 'An offer that moved meanwhile refuses its own name only');
echo "Moved offer passed.\n";

// A price that needs a live quote and never gets one stops its own line only.
[$cart, $lines] = $fill(2, 'price', netFirst: true); $page = $open($cart);
$prices = DB::table('domains_prices')->where('server_id', $binding->serverId)->get(); $clock->instant = $clock->instant->modify('+1 minute');
foreach ($prices as $row) {
    $cost = json_decode(costEvidence($row), true);
    $cost['observed_at'] = $clock->instant->modify('-49 hours')->format(DATE_ATOM); $cost['fresh_until'] = $clock->instant->modify('-1 hour')->format(DATE_ATOM);
    DB::table('domains_prices')->where('id', $row->id)->update(costColumns(json_encode($cost)));
}
$slow = $binding->serverId; $seconds = 10; $notice = $click($cart, $page);
same([true, 1, ['net']], [in_array([$binding->serverId, 'quote'], $asked, true), count(array_keys($asked, [$other->serverId, 'availability'])), $kept($lines)], 'A quote that times out leaves the other account checked and kept');
expect($notice['names'] !== [] && !in_array('price.test', $notice['names'], true), 'The notice names the domains without a price');
foreach ($prices as $row) { DB::table('domains_prices')->where('id', $row->id)->update((array) $row); }
$slow = null; echo "Late quote passed.\n";

// A line that can't be sold as it is refuses only itself, though its price and cost are still good.
$stops = [
    'an account with new sales off' => static fn (bool $off) => DB::table('domains_accounts')->where('server_id', $other->serverId)->update(['sales_enabled' => !$off]),
    'a product that lost its ending' => static fn (bool $off) => DB::table('products')->where('id', $second['product']->id)
        ->update(['slug' => $off ? 'synthetic-moved' : $second['product']->slug]),
];
foreach ($stops as $why => $stop) {
    $label = 'stop'.array_search($why, array_keys($stops), true); [$cart, $lines] = $fill(2, $label); $stop(true); $page = $open($cart);
    $opened = CartNotice::get($page->instance()); $html = $page->html();
    same([true, 3, true], [str_contains($html, e($opened['title'])) && str_contains($html, "$label.test</span>"), substr_count($html, 'data-line'), str_contains($html, 'domains-checkout-contact')],
        "The cart with $why still shows the notice, every line and the contact form");
    $notice = $click($cart, $page);
    same([["$label.test"], ["$label.test"], 2, [1, 2], $orders + 1], [$opened['names'], $notice['names'], count(array_keys($asked, [$binding->serverId, 'availability'])), $kept($lines), Order::count()],
        "The others are checked beside $why, and the notice names that domain alone");
    $stop(false);
}
echo "Stopped line passed.\n";

// A transfer at one account is checked beside a registration another refuses.
fixtureTestTransfers(App\Models\Server::find($binding->serverId));
$transfer = $native->product($tlds[0], 'transfer'); $reads->transferable = true; $cart = commerceCart($user);
$lines = ['net' => commerceAdd($cart, $second['product'], reservedFixtureName('beside.test')), 'move' => commerceAdd($cart, $transfer, placeholderComFixtureName('moves-placeholder.com'))];
$clock->instant = $clock->instant->modify('+6 minutes'); $page = $open($cart); $slow = $other->serverId; $seconds = 0; $notice = $click($cart, $page);
same([['move'], ['beside.test']], [$kept($lines), $notice['names']], 'A refused registration leaves a transfer checked');
$slow = null; echo "Transfer beside a refusal passed.\n";

// Names refused for different reasons are all in the notice, on every try.
$cart = commerceCart($user); $names = [placeholderComFixtureName('taken-placeholder.com'), reservedFixtureName('late.test')];
commerceAdd($cart, $com, $names[0]); $late = commerceAdd($cart, $second['product'], $names[1]); $moves = commerceAdd($cart, $transfer, placeholderComFixtureName('mixed-placeholder.com'));
$clock->instant = $clock->instant->modify('+6 minutes'); $page = $open($cart); $reads->available = false;
$during = static function (int $server) use ($other): void { if ($server === $other->serverId) { throw new CheckoutRefreshTimeout; } };
$prices = DB::table('domains_prices')->where('server_id', $other->serverId)->get();
foreach ($prices as $row) {
    $cost = json_decode(costEvidence($row), true);
    $cost['observed_at'] = $clock->instant->modify('-49 hours')->format(DATE_ATOM); $cost['fresh_until'] = $clock->instant->modify('-1 hour')->format(DATE_ATOM);
    DB::table('domains_prices')->where('id', $row->id)->update(costColumns(json_encode($cost)));
}
foreach (['first', 'second'] as $try) {
    $notice = $click($cart, $page);
    same([$names, true, true], [$notice['names'], str_contains($notice['text'], $names[0]), str_contains($notice['text'], $names[1])], "The $try notice lists both refused names");
    same([CartCheckoutRefresh::PAUSED_TITLE, true], [$notice['title'], CartNotice::priceMissing($page->instance())], "The $try notice has the shared title, and the totals stay hidden without a price");
}
same(['move'], $kept(['move' => $moves]), 'The third name is confirmed');
$page->call('removeProduct', $late->id); $notice = CartNotice::get($page->instance());
same([[$names[0]], false], [$notice['names'], CartNotice::priceMissing($page->instance())], 'Without the unpriced name the totals return, and the taken name is still refused');
foreach ($prices as $row) { DB::table('domains_prices')->where('id', $row->id)->update((array) $row); }
$reads->available = true; $during = null; echo "Mixed reasons passed.\n";

// The hosting beside a domain line can keep its name when that line goes. It has its own price.
$cart = commerceCart($user); $name = placeholderComFixtureName('hosted-placeholder.com');
$moves = commerceAdd($cart, $transfer, $name); $hosted = commerceAdd($cart, commerceHosting(), $name);
$clock->instant = $clock->instant->modify('+6 minutes'); $page = $open($cart);
$late = static function (): void { throw new CheckoutRefreshTimeout; }; $during = $late; $notice = $click($cart, $page); $during = null;
same([[$name], true], [$notice['names'], CartNotice::priceMissing($page->instance())], 'A transfer without a price hides the totals');
$page->call('removeProduct', $moves->id);
same([null, false, 5.0, [$hosted->id]], [CartNotice::get($page->instance()), CartNotice::priceMissing($page->instance()), (float) $page->get('total')->total, $cart->items()->pluck('id')->all()],
    'Without the transfer the hosting on its name shows its total');
echo "Hosting on a removed name passed.\n";

// Checkout stops at a line that went off sale before it asks for prices, so a name still waits for its own.
$cart = commerceCart($user); $names = [placeholderComFixtureName('closed-placeholder.com'), reservedFixtureName('waits.test')];
commerceAdd($cart, $com, $names[0]); commerceAdd($cart, $second['product'], $names[1]);
$clock->instant = $clock->instant->modify('+6 minutes'); $page = $open($cart); $during = $late; $click($cart, $page);
$q = new Query($binding, ['com'], 'register');
$sell = static fn (bool $on) => $ports->apply(Edit::override($binding, 'com', new Intent(sell: $on, longest: 3, transfers: true)),
    offerCommerceAsStaff(static fn () => $ports->readOffers($q, Context::Staff)[0]->revision));
$sell(false); $notice = $click($cart, $page);
same(['warning', [$names[0]], true], [$notice['type'], $notice['names'], CartNotice::priceMissing($page->instance())], 'The removal is told, and the totals stay hidden');
$page->call('$refresh'); $notice = CartNotice::get($page->instance());
same([[$names[1]], true], [$notice['names'] ?? [], CartNotice::priceMissing($page->instance())], 'Then the notice names the domain that still waits');
$sell(true); $during = null; echo "Removal beside a missing price passed.\n";

// A taken name, or several names that fail, have the shared title. The totals stay: every line has its price.
foreach (['one taken' => [1, false, true], 'two unsure' => [2, true, true], 'one unsure' => [1, true, false]] as $why => [$count, $unsure, $shared]) {
    $cart = commerceCart($user);
    for ($i = 1; $i <= $count; $i++) { commerceAdd($cart, $com, placeholderComFixtureName(strtok($why, ' ').($unsure ? '-unsure' : '-taken')."-$i-placeholder.com")); }
    $clock->instant = $clock->instant->modify('+6 minutes'); $page = $open($cart); $reads->available = false;
    $during = $unsure ? static function (): void { throw new EligibilityUnconfirmed('500'); } : null;
    $notice = $click($cart, $page);
    same([$count, $shared, false], [count($notice['names']), $notice['title'] === CartCheckoutRefresh::PAUSED_TITLE, CartNotice::priceMissing($page->instance())], "The title for $why");
    $reads->available = true; $during = null;
}
echo "Shared title passed.\n";

// Transfers also ask a public service. Its answer says nothing about an account that is down.
app()->bind(Transport::class, static fn () => new class implements Transport {
    public function exchange(string $url, ?string $body, array $headers, int $timeoutMs, int $bodyLimit): array
    { return str_contains($url, 'registrar') ? ['status' => 503, 'body' => ''] : ['status' => 200, 'body' => '{"services":[]}']; }
});
$cart = commerceCart($user);
foreach (['down-1', 'down-2'] as $label) { commerceAdd($cart, $transfer, placeholderComFixtureName("$label-placeholder.com")); }
$clock->instant = $clock->instant->modify('+6 minutes'); $page = $open($cart); $public = 0;
$row = DB::table('domains_read_budgets')->where('server_id', $binding->serverId); $since = $clock->instant->getTimestamp() - 60;
(clone $row)->update(['down_since' => $since, 'down_until' => 0]);
$during = static function () use (&$public): void {
    CurlExchange::exchange('https://registrar.example.com/', null, [], 1000, 1000, static fn () => throw new LogicException('Synthetic only'));
    $public += (new Rdap)->precheck('down-placeholder.com')['allowed'] ? 1 : 0;
    throw new EligibilityUnconfirmed('500');
};
$click($cart, $page); $during = null; app()->offsetUnset(Transport::class);
same([2, $since], [$public, (int) (clone $row)->value('down_since')], 'A public answer leaves the outage mark of the account');
echo "Outage mark passed.\n";

// Whether an account answered decides if its reads pause. A neighbour's reply must not count for it.
$seen = []; CurlExchange::$answered = null;
foreach (CurlGroup::run([
    'down' => static function () use (&$seen): void { CurlExchange::$answered = false; CurlGroup::pause(20000); $seen['down'] = CurlExchange::$answered; },
    'up' => static function () use (&$seen): void { CurlGroup::pause(5000); $seen['up'] = CurlExchange::$answered; CurlExchange::$answered = true; },
], 2) as $_) { /* Both run to the end. */ }
same([['up' => null, 'down' => false], true], [$seen, CurlExchange::$answered], 'Each read keeps its own answer, and the group reports any');
$nativeSuccessful = true;
echo "Checkout accounts passed.\n";
