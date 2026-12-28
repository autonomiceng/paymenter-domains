<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Staff publication never empties a customer's cart: a new price is shown once, a TLD off sale drops only its line.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
require_once __DIR__.'/Support/storefront.php';
use App\Models\{Invoice, Order};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Edit, Intent, Query};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;

$fixture = offerCommerceFixture(); extract($fixture);
[$secondBinding, $second] = offerCommerceSecond($fixture);
$user = commerceUser(); $com = $storefront->offer('com', 'register', 3)['product'];
$q = new Query($binding, ['com'], 'register', 3);
$rev = static fn () => offerCommerceAsStaff(static fn () => $ports->readOffers($q, Context::Staff)[0]->revision);
$counts = static fn (): array => [Order::count(), Invoice::count(), Operation::count()];
$notice = static fn ($page): string => collect($page->effects['dispatches'] ?? [])->firstWhere('name', 'notify')['params'][0]['message'] ?? '';
$total = static fn ($page): ?string => $page->get('total') === null ? null : number_format((float) $page->get('total')->total, 2, '.', '');
$open = static function ($cart) use ($user) {
    Illuminate\Support\Once::flush();
    return Livewire\Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits', false);
};
// Livewire test calls reuse the last request's cookies (Testable::update), so name the page's own cart.
$checkout = static function ($page, $cart) use ($user) {
    Illuminate\Support\Once::flush(); app('request')->cookies->set('cart', $cart->ulid);
    return $page->call('checkout', ['contact' => commerceOrderContact($user), 'save_account' => false]);
};
$changed = 'Your cart changed. Review the total, then check out again.';

// Save and publish with the same price: the line stays and one click checks out silently.
$cart = commerceCart($user); $line = commerceAdd($cart, $com, 'same-price-placeholder.com', 3);
$page = $open($cart); $before = $counts();
$ports->apply(Edit::republish($binding, 'com'), $rev());
expect($cart->items()->whereKey($line->id)->exists(), 'Same-price publish keeps the cart line');
$checkout($page, $cart);
expect(!collect($page->effects['dispatches'] ?? [])->contains('name', 'notify'), 'Same price shows no notice');
same($before[2] + 1, Operation::count(), 'Same price checks out on the first click');
same('28.60', Operation::latest('id')->first()->policy['price']['retail'], 'Same price keeps the shown total');

// A published markup change keeps the line, shows the new total once, and the next click buys at that total.
$cart = commerceCart($user); $line = commerceAdd($cart, $com, 'changed-price-placeholder.com', 3);
$page = $open($cart); same('28.60', $total($page), 'Held page shows the old total');
$ports->apply(Edit::override($binding, 'com', new Intent(sell: true, longest: 3, transfers: true), [...PricingRule::DEFAULT, 'markup' => '50.00']), $rev());
expect($cart->items()->whereKey($line->id)->exists(), 'Published price change keeps the cart line');
$before = $counts(); $checkout($page, $cart);
same($before, $counts(), 'First click after a price change places no order');
same($changed, $notice($page), 'Changed price shows the changed-cart notice');
same('33.00', $total($page), 'Changed price shows the new total');
$checkout($page, $cart);
same($before[2] + 1, Operation::count(), 'Second click checks out');
same('33.00', Operation::latest('id')->first()->policy['price']['retail'], 'Second click buys at the new total');

// Staff take .com off sale: only that line goes, in plain words, on page load and at checkout.
$cart = commerceCart($user); $closed = commerceAdd($cart, $com, 'closed-sale-placeholder.com', 3);
$kept = commerceAdd($cart, $second['product'], 'example.net');
$page = $open($cart);
$loaded = commerceCart($user); $loadedLine = commerceAdd($loaded, $com, 'closed-load-placeholder.com', 3);
// Mixed carts: .com goes off sale and the .net account is paused later; the removal notice must still arrive.
$mixedLoad = commerceCart($user); $mixedLoadCom = commerceAdd($mixedLoad, $com, 'mixed-load-placeholder.com', 3);
$mixedLoadNet = commerceAdd($mixedLoad, $second['product'], 'example.net');
$mixedCart = commerceCart($user); $mixedCom = commerceAdd($mixedCart, $com, 'mixed-checkout-placeholder.com', 3);
$mixedNet = commerceAdd($mixedCart, $second['product'], 'example.net');
$mixedPage = $open($mixedCart);
// A line that can't be read must not keep an off-sale removal beside it from being reported.
$scanCart = commerceCart($user); $scanCom = commerceAdd($scanCart, $com, 'scan-placeholder.com', 3);
$scanNet = commerceAdd($scanCart, $second['product'], 'example.net');
$raceCart = commerceCart($user); $raceLine = commerceAdd($raceCart, $com, 'race-placeholder.com', 3);
$replacement = commerceHosting();
// Ordinary hosting lines go through the same mapping checks on cart load, offer review and contact display.
$cartReads = static function (int $rows) use ($user, $replacement, $admission): int {
    $cart = commerceCart($user);
    foreach (range(1, $rows) as $i) { commerceAdd($cart, $replacement, "site-$i.example.com"); }
    Illuminate\Support\Once::flush(); app('request')->cookies->set('cart', $cart->ulid);
    same($rows, App\Classes\Cart::items()->count(), 'The native cart has every hosting line');
    DB::flushQueryLog(); DB::enableQueryLog();
    try {
        $admission->refresh();
        same([[], []], [$admission->offers(), $admission->contactLines()], 'Hosting has no domain offers or contacts');
        return count(DB::getQueryLog());
    } finally { DB::disableQueryLog(); DB::flushQueryLog(); }
};
$small = $cartReads(3); $large = $cartReads(12);
echo "Cart mapping reads for 3 and 12 hosting lines: $small and $large\n";
same($small, $large, 'Cart mapping reads do not grow with hosting lines');
$ports->apply(Edit::override($binding, 'com', new Intent(sell: false, longest: 3, transfers: true)), $rev());
$netRow = Paymenter\Extensions\Servers\Domains\Models\Tld::where('server_id', $secondBinding->serverId)->where('tld', 'net')->sole();
$savedIntent = $netRow->catalogue_intent;
Illuminate\Support\Facades\DB::table('domains_tlds')->where('id', $netRow->id)->update(['catalogue_intent' => '{']);
Illuminate\Support\Once::flush(); app('request')->cookies->set('cart', $scanCart->ulid);
$scanned = [];
foreach (['removal', 'refusal'] as $step) {
    try { $admission->refresh(); }
    catch (\Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartLinesRemoved $removed) { $scanned[$step] = $removed->names; }
    catch (\Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartLinesUnconfirmed $refused) { $scanned[$step] = array_keys($refused->refused); }
}
same([['removal' => ['scan-placeholder.com'], 'refusal' => ['example.net']], [$scanNet->id]], [$scanned, $scanCart->items()->pluck('id')->all()],
    'Beside a line that cannot be read, a removal is reported by name, and the next check reports that line');
Illuminate\Support\Facades\DB::table('domains_tlds')->where('id', $netRow->id)->update(['catalogue_intent' => $savedIntent]);
// Simulate another tab replacing the observed line between mapping and the removal write.
$raceNative = new class extends Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue {
    public Closure $replace;
    public function mappings(Illuminate\Support\Collection $products): array {
        $mappings = parent::mappings($products); ($this->replace)(); return $mappings;
    }
};
$raceNative->replace = static function () use ($raceLine, $replacement): void {
    Illuminate\Support\Facades\DB::table('cart_items')->where('id', $raceLine->id)->update([
        'product_id' => $replacement->id, 'plan_id' => $replacement->plans()->sole()->id, 'checkout_config' => '{}']);
};
$raceAdmission = new class($raceNative, $eligibility) extends \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission {
    use OfferCommerceRoute;
};
$raceAdmission->fixtureOffers = $offers;
Illuminate\Support\Once::flush(); app('request')->cookies->set('cart', $raceCart->ulid);
try { $raceAdmission->refresh(); } catch (\Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartLinesRemoved) {}
$replacementLine = $raceCart->items()->find($raceLine->id);
expect($replacementLine !== null && (int) $replacementLine->product_id === (int) $replacement->id,
    'Off-sale removal preserves a concurrently replaced purchasable cart line');
$before = $counts(); $checkout($page, $cart);
same($before, $counts(), 'Removing a line places no order');
expect(!$cart->items()->whereKey($closed->id)->exists(), 'The TLD off sale loses only its own line');
expect($cart->items()->whereKey($kept->id)->exists(), 'Other cart lines stay');
same('closed-sale-placeholder.com is no longer for sale, so we removed it from your cart. Search again to find another domain.',
    $notice($page), 'Off-sale checkout says what happened and what to do next');
same(ltrim($second['price'], '$'), $total($page), 'Total now covers only the remaining line');
$checkout($page, $cart);
same($before[2] + 1, Operation::count(), 'Remaining line checks out on the next click');
same('net', Operation::latest('id')->first()->domain->tld, 'Only the remaining line is bought');
Illuminate\Support\Once::flush();
$page = Livewire\Livewire::actingAs($user)->withCookies(['cart' => $loaded->ulid])->test(App\Livewire\Cart::class);
expect(!$loaded->items()->whereKey($loadedLine->id)->exists(), 'Page load also removes the off-sale line');
same('closed-load-placeholder.com is no longer for sale, so we removed it from your cart. Search again to find another domain.',
    $notice($page), 'Page load uses the same words');
same(null, $total($page), 'Empty cart after removal has no total');
$bindings->setProcessing($secondBinding->serverId, false);
Illuminate\Support\Once::flush();
$page = Livewire\Livewire::actingAs($user)->withCookies(['cart' => $mixedLoad->ulid])->test(App\Livewire\Cart::class);
expect(!$mixedLoad->items()->whereKey($mixedLoadCom->id)->exists() && $mixedLoad->items()->whereKey($mixedLoadNet->id)->exists(),
    'Mixed page load removes only the off-sale line');
same('mixed-load-placeholder.com is no longer for sale, so we removed it from your cart. Search again to find another domain.',
    $notice($page), 'A paused line cannot swallow the page-load removal notice');
$before = $counts(); $checkout($mixedPage, $mixedCart);
same($before, $counts(), 'Mixed checkout with a removal places no order');
expect(!$mixedCart->items()->whereKey($mixedCom->id)->exists() && $mixedCart->items()->whereKey($mixedNet->id)->exists(),
    'Mixed checkout removes only the off-sale line');
same('mixed-checkout-placeholder.com is no longer for sale, so we removed it from your cart. Search again to find another domain.',
    $notice($mixedPage), 'A paused line cannot swallow the checkout removal notice');
// A theme that includes the notice strikes the old line price beside the new one.
$views = getenv('PAYMENTER_TEST_FIXTURE').'/resources/views/cart-notice-harness'; if (!is_dir($views)) { mkdir($views, 0700, true); }
// Same branching as the Landing cart: the notice shows above the lines and above an empty cart.
file_put_contents($views.'/cart.blade.php', '<div>@includeIf(\'domains::cart-notice\')@if (\App\Classes\Cart::items()->count() === 0)<p class="empty">Empty</p>@else '
    .'@foreach (\App\Classes\Cart::items() as $item)<div class="line">@includeIf(\'domains::cart-was\', [\'item\' => $item])'
    .'{{ $item->price->format($item->price->total * $item->quantity) }}</div>@endforeach @endif</div>');
Illuminate\Support\Facades\View::getFinder()->prependLocation($views); Illuminate\Support\Facades\View::getFinder()->flush();
Illuminate\Support\Facades\View::addNamespace('domains', dirname(__DIR__).'/Domains/resources/views');
$ports->apply(Edit::override($binding, 'com', new Intent(sell: true, longest: 3, transfers: true), [...PricingRule::DEFAULT, 'markup' => '50.00']), $rev());
$cart = commerceCart($user); commerceAdd($cart, $com, 'themed-notice-placeholder.com', 3);
$page = $open($cart); same('33.00', $total($page), 'Themed page shows the held total');
$ports->apply(Edit::override($binding, 'com', new Intent(sell: true, longest: 3, transfers: true), [...PricingRule::DEFAULT, 'markup' => '70.00']), $rev());
$before = $counts(); $checkout($page, $cart); $dom = storefrontDom($page->html());
same($before, $counts(), 'Themed price change places no order');
same(['Was $33.00', true], [trim($dom->query('//*[@class="line"]/s')->item(0)?->textContent ?? ''),
    str_contains($dom->query('//*[@class="line"]')->item(0)->textContent, '$'.$total($page))], 'See the old and the new price when a price in the cart changed.');

// Invoke the registered extension mount listener with native cart totals, gateway lookup and notification storage.
// A stub admission supplies the already-covered removal result without calling unrelated native mount hooks.
$noticeCart = commerceCart($user); commerceAdd($noticeCart, $replacement, 'unused.example');
Illuminate\Support\Once::flush(); app('request')->cookies->set('cart', $noticeCart->ulid);
$missingGateway = App\Models\Gateway::create(['name' => 'Synthetic missing gateway', 'type' => 'gateway', 'extension' => 'MissingFixtureGateway', 'enabled' => true]);
$noticeAdmission = new class($native, $eligibility) extends \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission {
    public function open(): void { throw new \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartLinesRemoved(['notice-placeholder.com']); }
};
\Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartCheckoutRefresh::boot($noticeAdmission);
$listeners = (new ReflectionProperty(Livewire\EventBus::class, 'listeners'))->getValue(app(Livewire\EventBus::class));
$mount = end($listeners['mount']); $component = new App\Livewire\Cart; $escaped = null;
try { $mount($component); } catch (Throwable $error) { $escaped = $error; }
expect($escaped === null, 'Gateway recalculation failure cannot escape the removal-notice listener');
$render = end($listeners['render']); $render($component,Illuminate\Support\Facades\View::file(dirname(__DIR__).'/Domains/resources/views/partials/styles.blade.php'))('<div></div>');
$dispatches = array_map(static fn ($event) => $event->serialize(), Livewire\store($component)->get('dispatched', []));
$notification = collect($dispatches)->firstWhere('name', 'notify');
expect(str_contains($notification['params'][0]['message'] ?? '', 'notice-placeholder.com'), 'Removal notice survives a failing gateway recalculation');
$missingGateway->delete();

$nativeSuccessful = true;
echo "Cart price change: ok\n";
