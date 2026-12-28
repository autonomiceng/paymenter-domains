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
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registrars\{CurlExchange, CurlGroup};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\EligibilityUnconfirmed;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartNotice;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;

$fixture = offerCommerceFixture(); extract($fixture);
[$other, $second] = offerCommerceSecond($fixture);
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
    $cart = commerceCart($user); $lines = []; $net = static fn () => commerceAdd($cart, $second['product'], "$label.net");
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
expect(!in_array('slow.net', $notice['names'], true) && $notice['names'] !== [], 'The notice names only domains that are not confirmed');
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
$during = static function (int $server) use ($other): void { if ($server === $other->serverId) { DB::table('domains_sales_policies')->where('tld', 'net')->increment('revision'); } };
$notice = $click($cart, $page); $during = null; DB::table('domains_sales_policies')->where('tld', 'net')->decrement('revision');
same([[1, 2], ['moved.net']], [$kept($lines), $notice['names']], 'An offer that moved meanwhile refuses its own name only');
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
expect($notice['names'] !== [] && !in_array('price.net', $notice['names'], true), 'The notice names the domains without a price');
foreach ($prices as $row) { DB::table('domains_prices')->where('id', $row->id)->update((array) $row); }
$slow = null; echo "Late quote passed.\n";

// A transfer at one account is checked beside a registration another refuses.
fixtureTestTransfers(App\Models\Server::find($binding->serverId));
$transfer = $native->product($tlds[0], 'transfer'); $reads->transferable = true; $cart = commerceCart($user);
$lines = ['net' => commerceAdd($cart, $second['product'], 'beside.net'), 'move' => commerceAdd($cart, $transfer, placeholderComFixtureName('moves-placeholder.com'))];
$clock->instant = $clock->instant->modify('+6 minutes'); $page = $open($cart); $slow = $other->serverId; $seconds = 0; $notice = $click($cart, $page);
same([['move'], ['beside.net']], [$kept($lines), $notice['names']], 'A refused registration leaves a transfer checked');
echo "Transfer beside a refusal passed.\n";

// Whether an account answered decides if its reads pause. A neighbour's reply must not count for it.
$seen = []; CurlExchange::$answered = null;
foreach (CurlGroup::run([
    'down' => static function () use (&$seen): void { CurlExchange::$answered = false; CurlGroup::pause(20000); $seen['down'] = CurlExchange::$answered; },
    'up' => static function () use (&$seen): void { CurlGroup::pause(5000); $seen['up'] = CurlExchange::$answered; CurlExchange::$answered = true; },
], 2) as $_) { /* Both run to the end. */ }
same([['up' => null, 'down' => false], true], [$seen, CurlExchange::$answered], 'Each read keeps its own answer, and the group reports any');
$nativeSuccessful = true;
echo "Checkout accounts passed.\n";
