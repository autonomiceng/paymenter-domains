<?php
// Opening a cart costs the same for any number of domains and asks no registrar; checkout asks for all its names at once.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
require_once __DIR__.'/Support/storefront.php';
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\PolicyEndings;
use Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Presentation\TermChoice;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar;

$fixture = offerCommerceFixture(); extract($fixture);
[, $second] = offerCommerceSecond($fixture, 'test');
ObservationSchema::install();
app()->instance(Runtime::class, new Runtime); app()->instance(ReadLimiter::class, new AccountReadBudget($clock));
app()->instance(Storefront::class, $storefront);
// A host's cart page asks these about each line. Core's own cart view is left out.
$views = getenv('PAYMENTER_TEST_FIXTURE').'/resources/views/cart-reads-harness'; if (!is_dir($views)) { mkdir($views, 0700, true); }
file_put_contents($views.'/cart.blade.php', '<div>@foreach (\App\Classes\Cart::items() as $item)<p class="line">{{ json_encode(['
    .'app('.Storefront::class.'::class)->termFacts($item->product)["facts"]?->totals,'
    .PolicyEndings::class.'::parse($item->checkout_config["domain"])["tld"],'
    .'count(app('.Storefront::class.'::class)->endings()),'
    .TermChoice::class.'::cartTotal($item, $item->plan)]) }}</p>@endforeach</div>');
Illuminate\Support\Facades\View::getFinder()->prependLocation($views); Illuminate\Support\Facades\View::getFinder()->flush();
$user = commerceUser(); $com = $storefront->offer('com', 'register', 1)['product'];
$fill = static function (int $size) use ($user, $com, $second, $clock) {
    $cart = commerceCart($user);
    for ($i = 1; $i <= $size; $i++) {
        $clock->instant = $clock->instant->modify('+1 second');
        $i % 5 === 0 ? commerceAdd($cart, $second['product'], reservedFixtureName("open-$size-$i.test")) : commerceAdd($cart, $com, placeholderComFixtureName("open-$size-$i-placeholder.com"));
    }
    return $cart;
};
$open = static function ($cart) use ($user) {
    Illuminate\Support\Once::flush();
    return Livewire\Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits', false);
};
$measure = static function ($cart) use ($open): array {
    $open($cart); // The first draw keeps each line's shown price.
    $calls = count(FakeRegistrar::$readClaims); DB::flushQueryLog(); DB::enableQueryLog();
    try { $page = $open($cart); return [array_count_values(array_map(static fn ($read) => preg_replace(['/\bin \([?, 0-9]+\)/', '/\((\("server_id" = \? and "tld" in \(\?\)\)( or )?)+\)/'], ['in (?)', '(lines)'], $read['query']), DB::getQueryLog())), count(FakeRegistrar::$readClaims) - $calls, $page]; }
    finally { DB::disableQueryLog(); DB::flushQueryLog(); }
};
// Core's own page reads the cart again for each line it totals, before the extension runs.
$core = 'select * from "carts" where "carts"."id" = ? limit 1';
$small = $fill(5); $large = $fill(12);
$clock->instant = $clock->instant->modify('+6 minutes'); $reads->available = false;
[$few, $calls] = $measure($small); [$many, $more, $page] = $measure($large);
echo 'Queries to open a cart with 5 and 12 domains: '.array_sum($few).' and '.array_sum($many)."\n";
same([0, 0], [$calls, $more], 'cart.open: Opening a cart asks no registrar, also when every check is too old');
same([], array_filter($many, static fn (int $count, string $sql) => $sql !== $core && $count > ($few[$sql] ?? 0), ARRAY_FILTER_USE_BOTH), 'cart.open: A cart with more domains takes no more queries to open');
$dom = storefrontDom($page->html()); $lines = $dom->query('//*[@class="line"]');
same([12, '[{"1":780,"3":2860},"com",2,"$7.80"]'], [$lines->length, $lines->item(0)->textContent], 'Each line keeps its own years, ending and price');
expect(!collect($page->effects['dispatches'] ?? [])->contains('name', 'notify'), 'A registrar that would refuse holds up nothing on a page of saved prices');

// Place order asks again. Each account's names go together under one read place, and each is charged to its minute.
$reads->available = true; $clock->instant = $clock->instant->modify('+2 minutes');
// The fake sends nothing, so it asks for its read place as a real transport does.
$reads->before = static fn (string $method, $context) => $context->withinClaimedWire($context->binding, static fn () => null);
$orders = Order::count(); $calls = count(FakeRegistrar::$readClaims); $made = $reads->calls;
$checkout = static function ($cart, $page) use ($user): void {
    Illuminate\Support\Once::flush(); app('request')->cookies->set('cart', $cart->ulid);
    $page->call('checkout', ['contact' => commerceOrderContact($user), 'save_account' => false]);
};
$checkout($large, $page);
same([$orders + 1, 0], [Order::count(), $large->items()->count()], 'The whole cart is bought on one click');
same([12, 2], [count(FakeRegistrar::$readClaims) - $calls, $reads->calls - $made], 'Checkout checks every name once, through one reader for each account');
same([2, 10], DB::table('domains_read_budgets')->orderBy('used')->pluck('used')->map(intval(...))->all(), 'Every check is charged to its account');
same([], DB::table('domains_read_budgets')->pluck('leases')->flatMap(static fn ($leases) => array_diff_key(json_decode($leases, true), AccountReadBudget::NOTES))->all(), 'The read places are free again');
$nativeSuccessful = true;
echo "Cart open reads passed.\n";
