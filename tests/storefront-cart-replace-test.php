<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Names already in the cart, and replacing a cart line from search.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/storefront.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, RateLimiter};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Edit, Intent, Query};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Presentation\TermChoice;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\{CartAdmission, CartLines};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
require dirname(__DIR__).'/Domains/routes/web.php';
extract(commerceFixture(true)); $clock ??= new FakeClock($now); app()->instance(Clock::class, $clock);
$eligibility = activeFixtureEligibility($bindings, $clock, $offers, new TransferPrecheck(new Rdap(static fn () => ['status' => 503, 'body' => ''])));
$store = activeFixtureStorefront($offers, $native, $bindings, $eligibility, $clock);
$controller = new StorefrontController($store, new CartLines($native)); storefrontViews();
(activeFixtureAdmission($native, $offers, $eligibility))->boot();
$user = commerceUser(); $cart = commerceCart($user);
app('request')->cookies->set('cart', $cart->ulid);
$session = app('request')->session();
$request = static function (string $path, array $input = [], string $method = 'POST') use ($session, $user): Request {
    RateLimiter::clear('cart-add:user:'.$user->id);
    RateLimiter::clear('domains.search.ip:'.hash('sha256', '192.0.2.33'));
    RateLimiter::clear('domains.search.user:'.$user->id);
    Illuminate\Support\Once::flush();
    $request = Request::create($path, $method, $input, server: ['REMOTE_ADDR' => '192.0.2.33']);
    $request->setLaravelSession($session); $request->setUserResolver(static fn () => $user); return $request;
};
$quote = static fn (int $term): string => (string) PricingRule::units($store->offer('com', 'register', $term)['selection']->catalogue['retail'], 2);
$order = static function (string $name, string $term = '1', array $extra = []) use ($controller, $request, $quote) {
    $key = FormKeys::issue($request('/domains/order'), 'order:'.$name);
    return $controller->order($request('/domains/order', ['domain' => $name, 'action' => 'register', 'term' => $term,
        'quoted_total' => $quote((int) $term), '_request_key' => $key, ...$extra]));
};
$checkKey = FormKeys::issue($request('/domains/check'), 'search');
$check = static fn (string $name, array $extra = []) => $controller->check($request('/domains/check', ['domain' => $name, '_request_key' => $checkKey, ...$extra]));
$binding = AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $tlds[0]->server_id)->sole());
$revision = static fn ($account) => $ports->readOffers(new Query($account, ['com'], 'register'), Context::Staff)[0]->revision;
$publish = static fn (string $markup) => $ports->apply(Edit::override($binding, 'com', new Intent(sell: true, longest: 3, transfers: true),
    [...PricingRule::DEFAULT, 'markup' => $markup]), $revision($binding));
$fields = static function (DOMXPath $dom): array {
    $form = [];
    foreach ($dom->query('//form//input[@name] | //select[@name="term"]/option[@selected]') as $field) {
        $form[$field->getAttribute('name') ?: 'term'] = $field->getAttribute('value');
    }
    return $form;
};
$refresh = static function ($response) use ($controller, $request, $check): DOMXPath {
    $page = $controller->search($request($response->getTargetUrl(), method: 'GET'));
    $row = storefrontDom($page->render())->query('//li[@data-domains-result]')->item(0);
    return storefrontDom($check($row->getAttribute('data-domain'), array_filter([
        'term' => $row->getAttribute('data-term'), 'replace' => (string) ($page->getData()['replace']['id'] ?? ''),
    ]))->getData(true)['html']);
};
$first = placeholderComFixtureName('first-placeholder.com'); $second = placeholderComFixtureName('second-placeholder.com');
$oldTotal = $quote(3);
same(['domain' => $first, CartAdmission::QUOTED_TOTAL => $oldTotal], Storefront::registrationConfig($first, $oldTotal),
    'A host checkout passes the same domain and checked cents to native cart admission');
$publish('50.00');
$calls = $reads->calls;
$order($first, '3', ['quoted_total' => (int) $quote(3)]);
same([0, $calls, CartAdmission::QUOTE_CHANGED], [$cart->items()->count(), $reads->calls, $session->get('domains_notice')],
    'A non-string quote is refused even if it contains the current number of cents');
same(true, $session->get('domains_refused'), 'A refused cart change must announce an error.');
$stale = $order($first, '3', ['quoted_total' => $oldTotal]);
same(0, $cart->items()->count(), 'Publishing a new price before Add leaves the cart intact');
same($calls, $reads->calls, 'A stale Add stops before checking the registrar');
$refreshed = $refresh($stale);
same(['3', '3300', '$33.00'], [$fields($refreshed)['term'], $fields($refreshed)['quoted_total'],
    $refreshed->evaluate('string(//*[@data-register-total])')], 'Retry shows and submits the updated total for the same three years');
$json = $request('/domains/order', $fields($refreshed)); $json->headers->set('Accept', 'application/json');
same(['added' => true, 'to' => route('cart')], $controller->order($json)->getData(true), 'A refreshed 3-year line goes into the cart, and the search page hears so');
$line = $cart->items()->sole();
same(['33.00'], json_decode($line->checkout_config[CartAdmission::PRICE], true), 'Admission records the server amount');
expect(!array_key_exists(CartAdmission::QUOTED_TOTAL, $line->checkout_config), 'The submitted comparison is discarded');

// A name already in the cart reads "In your cart" with a way there, and never asks the registrar.
$calls = $reads->calls;
$result = $check($first)->getData(true);
same('in_cart', $result['status'], 'A name in the cart has its own state');
$dom = storefrontDom($result['html']);
same('In your cart', trim($dom->query('//*[contains(@class,"domains-result__status")]')->item(0)->textContent), 'Badge says In your cart');
same(1, $dom->query('//a[@href="'.route('cart').'"][normalize-space()="Go to cart"]')->length, 'Row links to the cart');
same([0, '$33.00'], [$dom->query('//form')->length, $dom->evaluate('string(//*[@data-register-total])')], 'A name in the cart shows what its line costs and sells nothing');
same($calls, $reads->calls, 'In-cart state is decided before any registrar read');
$result = $check($second)->getData(true);
same('available', $result['status'], 'Other names still check normally');
$options = storefrontDom($result['html'])->query('//select[@name="term"]/option');
same(['1', '3'], array_map(static fn ($option) => $option->getAttribute('value'), iterator_to_array($options)), 'Search only offers years on sale');

$facts = $store->termFacts($line->product)['facts'];
same([1, 3], $facts->years(), 'Only the years on sale are offered');
same(1, $facts->pick(2), 'A term that is not on sale falls back to the shortest one');
same(3, $facts->pick(3), 'A term on sale is kept');
$three = $facts->term(3);
same($store->offer('com', 'register', 3)['price'], \Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge(PricingRule::decimal($three['total'])), 'The 3 year total is the offered price');
expect($three['firstYear'] !== null && $three['firstYear'] !== $three['laterYears'], 'A first year priced apart from renewal is split');
same($three['total'], $three['firstYear'] + 2 * $three['laterYears'], 'The split adds up to the offered total');
same([4, $facts->renewal], [$three['renewsFrom'], $three['laterYears']], 'Renewals start in year 4 at the yearly renewal price');
same(null, $facts->registrationSaving(), 'One and three years alone do not establish the second-year price');
// Insert a synthetic two-year plan in the picker only. No database change or new term sold.
$two = $facts->plans[3]->replicate();
$two->billing_period = 2;
$twoPrice = $facts->plans[3]->prices->firstWhere('currency_code', 'USD')->replicate();
$twoPrice->price = '21.00';
$two->setRelation('prices', collect([$twoPrice]));
$plans = $facts->plans + [2 => $two];
same('$21.00', TermChoice::cartTotal($line, $two), 'The cart prices the new term on the same domain');
same(300, TermChoice::cartSaving($line, $plans), 'The cart uses the same registration calculation on its selectable totals');
$discounted = (clone $line)->setRelation('cart', (clone $cart)->forceFill(['coupon_id' => 1]));
same(null, TermChoice::cartSaving($discounted, $plans), 'Coupon savings stay separate from registration comparisons');
$promotion = storefrontTermFacts([1 => '1.99', 2 => '12.98', 3 => '23.97'], '19.99');
same(900, $promotion->registrationSaving(), 'The same registration saving applies once, independent of the renewal rate');
foreach ([
    [1 => '1.99'],
    [1 => '1.99', 2 => '12.98', 3 => '24.01'],
    [1 => '10.99', 2 => '21.98'],
    [1 => '17.99', 2 => '21.98', 3 => '32.97'],
] as $totals) {
    same(null, storefrontTermFacts($totals)->registrationSaving(), 'Only a lower first year with consistent quotes has a saving');
}
foreach ([
    'a higher renewal' => [8299, [[1 => '7.99', 2 => '90.98'], '82.99']],
    'an equal renewal' => [null, [[1 => '12.00', 2 => '24.00'], '12.00']],
    'a lower renewal' => [null, [[1 => '12.00'], '9.00']],
    'a transfer' => [null, [[1 => '7.99'], '82.99', 'transfer']],
    'two years only, below the renewal' => [1500, [[2 => '29.99'], '15.00']],
    'two years only, at the renewal' => [null, [[2 => '30.00'], '15.00']],
] as $case => [$shown, $terms]) {
    same($shown, storefrontTermFacts(...$terms)->higherRenewal(), 'The renewal price to show for '.$case);
}
// The badge's percent, on the first year only: nearest whole number, an exact half down, none below 1%.
foreach ([
    'two terms' => [[1 => '82%', 2 => null], [1 => '1.99', 2 => '12.98']],
    'an exact half' => [[1 => '12%', 2 => null], [1 => '8.75', 2 => '18.75']],
    'just over a half' => [[1 => '13%', 2 => null], [1 => '8.74', 2 => '18.74']],
    'one percent' => [[1 => '1%', 2 => null], [1 => '99.00', 2 => '199.00']],
    'less than one percent' => [[1 => null, 2 => null], [1 => '199.00', 2 => '399.00']],
    'no saving' => [[1 => null, 2 => null], [1 => '10.00', 2 => '20.00']],
] as $case => [$shown, $totals]) {
    $terms = storefrontTermFacts($totals);
    same($shown, array_combine($terms->years(), array_map($terms->savingPercent(...), $terms->years())), 'The percent per term for '.$case);
}
// Each search view shows the rule's answer once: the typed name, a suggestion and a replacement.
$shownRenewals = static function (string $renewal) use ($second): array {
    $result = ['domain' => $second, 'sld' => 'second', 'tld' => 'com', 'status' => 'available', 'term' => 1, 'key' => 'synthetic',
        'facts' => storefrontTermFacts([1 => '7.99', 2 => '90.98'], $renewal)];
    $replace = ['id' => 1, 'name' => 'old.example'];
    return array_map(static function (array $view) use ($result) {
        $lines = storefrontDom(view('domains::partials.result', ['result' => $result, ...$view])->render())->query('//*[@data-renewal][not(ancestor::*[@hidden])]');
        return array_map(static fn ($line) => preg_match('/\$[\d.]+/', $line->textContent, $amount) ? $amount[0] : null, iterator_to_array($lines));
    }, [[], ['tile' => true], ['replace' => $replace]]);
};
same([['$82.99'], ['$82.99'], ['$82.99']], $shownRenewals('82.99'), 'A higher renewal shows once in every search view');
same([[], [], []], $shownRenewals('7.99'), 'A renewal at the first year price adds nothing');
$sent = json_decode(json_encode($facts, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
same(['USD', [1, 3]], [$sent['currency'], array_column($sent['terms'], 'years')], 'The projection exposes the currency and only the years on sale');
same($three, $sent['terms'][1], 'The term total and its split are exposed as integers');

$searchFacts = $store->check($second);
same(['available', [1, 3], [1, 3]], [$searchFacts['status'], array_keys($searchFacts['terms']), $searchFacts['facts']->years()], 'Search reads the same offered years');
$pricing = $controller->pricing($request('/domains/pricing', method: 'GET'))->getData()['rows'];
same([1, 3], collect($pricing)->firstWhere('tld', 'com')['terms'], 'The price list offers the same years');
same([1, 3], $store->checkoutPlans($line->product)->map(static fn ($plan) => (int) $plan->billing_period)->all(), 'A cart line offers the same years');

// The replacement list compares catalogue prices even when the cart applies sales tax.
$taxConfig = ['settings.tax_enabled'=>config('settings.tax_enabled'), 'settings.tax_type'=>config('settings.tax_type')];
$rate = App\Models\TaxRate::create(['name'=>'Sales tax', 'rate'=>8.25, 'country'=>'all']);
config(['settings.tax_enabled'=>true, 'settings.tax_type'=>'exclusive']);
Illuminate\Support\Once::flush();
$adjusted = $controller->search($request('/domains/register', ['name'=>$second, 'replace'=>(string)$line->id], 'GET'))->getData()['replace'];
same('$35.72', TermChoice::cartTotal($line->fresh(), $line->plan), 'The cart includes the tax on the current term');
same('$33.00', $adjusted['price'], 'The current domain uses the same base as the other offers');
// Tax changes what a cart line costs, never the saving search shows for it.
$sale = [1 => '1.99', 2 => '12.98', 3 => '23.97', 5 => '45.95'];
$salePlans = array_map(static function (string $amount, int $years) use ($two, $twoPrice) {
    $plan = $two->replicate()->forceFill(['billing_period' => $years]);
    return $plan->setRelation('prices', collect([$twoPrice->replicate()->forceFill(['price' => $amount])]));
}, $sale, array_keys($sale));
$coupon = App\Models\Coupon::create(['code' => 'TAXTEN', 'type' => 'percentage', 'value' => 10, 'applies_to' => 'price', 'recurring' => 0]);
$couponLine = (clone $line)->setRelation('cart', (clone $cart)->forceFill(['coupon_id' => $coupon->id]));
$charged = static fn ($item): array => array_map(static fn ($plan) => TermChoice::cartTotal($item, $plan), $salePlans);
foreach ([
    'tax on top' => [true, 'exclusive', ['$2.15', '$14.05', '$25.95', '$49.74'], ['$1.93', '$12.65', '$23.36', '$44.77']],
    'tax included' => [true, 'inclusive', ['$1.99', '$12.98', '$23.97', '$45.95'], ['$1.79', '$11.68', '$21.57', '$41.36']],
    'no tax' => [false, 'inclusive', ['$1.99', '$12.98', '$23.97', '$45.95'], ['$1.79', '$11.68', '$21.57', '$41.36']],
] as $case => [$enabled, $type, $totals, $discountedTotals]) {
    config(['settings.tax_enabled' => $enabled, 'settings.tax_type' => $type]);
    Illuminate\Support\Once::flush();
    same([$totals, $discountedTotals], [$charged($line), $charged($couponLine)], 'What each term costs, then with a coupon: '.$case);
    same([storefrontTermFacts($sale)->registrationSaving(), null], [TermChoice::cartSaving($line, $salePlans), TermChoice::cartSaving($couponLine, $salePlans)],
        'The cart has the saving search shows, and none beside a coupon: '.$case);
}
config($taxConfig);
$rate->delete();
Illuminate\Support\Once::flush();
$cart->update(['coupon_id' => $coupon->id]);
same('$29.70', storefrontDom($check($first)->getData(true)['html'])->evaluate('string(//*[@data-register-total])'), 'A name in the cart shows what its line costs with the coupon');
$cart->update(['coupon_id' => null]);

// Change keeps the original cart line identifiable even after searching for another name.
[$sld, $tld] = explode('.', $first, 2);
foreach ([['name' => $sld, 'tld' => $tld], ['name' => $first], ['name' => $second]] as $index => $query) {
    $html = $controller->search($request('/domains/register', [...$query, 'replace' => (string) $line->id], 'GET'))->render();
    $dom = storefrontDom($html);
    same(1, substr_count($dom->evaluate('string(//*[@data-domains-replacing])'), $first), 'The replacement names the current line once');
    same(1, $dom->query('//*[@data-domains-replacing]//a[@href="'.route('cart').'"]')->length, 'One link returns to the cart');
    same(1, $dom->query('//form[@role="search"]//input[@type="hidden"][@name="replace"][@value="'.$line->id.'"]')->length, 'A new search stays in replace mode');
    // The cart's link opens on the name to replace. Back after a replace is a search for the name the line now has.
    same([0, 1, 0][$index], $dom->query('//li[@data-domain="'.$first.'"]')->length, 'The current name has a card when it is searched, not when the cart opens the page');
    if ($index > 0) {
        same((string) $line->id, $dom->query('//*[@data-domains-results]')->item(0)?->getAttribute('data-replace'), 'Checks carry the line being replaced');
    }
}
foreach (['999999', 'x', ''] as $bogus) {
    $html = $controller->search($request('/domains/register', ['name' => $first, 'replace' => $bogus], 'GET'))->render();
    expect(!str_contains($html, 'data-domains-replacing') && !str_contains($html, 'name="replace"'), 'Unknown line is plain search: '.$bogus);
}

// In replace mode an available name offers to take the line's place, on the line's term.
$dom = storefrontDom($check($second, ['replace' => (string) $line->id])->getData(true)['html']);
same(1, $dom->query('//form//button[@aria-label="Replace '.$first.' with '.$second.'"]')->length, 'Replace mode offers to use the name instead of the line');
same(1, $dom->query('//form//input[@type="hidden"][@name="replace"][@value="'.$line->id.'"]')->length, 'The form names the line');
same('3', $fields($dom)['term'], 'The line keeps its 3-year term');
$nativePrice = $line->plan->prices()->where('currency_code', 'USD')->sole();
try {
    DB::table('prices')->where('id', $nativePrice->id)->update(['price' => '0.01']);
    $dom = storefrontDom($check($second, ['replace' => (string) $line->id])->getData(true)['html']);
    same('1', $fields($dom)['term'], 'Replacement falls back when its current term is withdrawn');
    same(3, (int) $line->fresh()->plan->billing_period, 'Checking a replacement leaves the cart unchanged');
} finally {
    DB::table('prices')->where('id', $nativePrice->id)->update(['price' => $nativePrice->getRawOriginal('price')]);
}

// A suggested name takes the line's place too, at the line's term.
$tile = storefrontDom($check($second, ['replace' => (string) $line->id, 'tile' => 1])->getData(true)['html']);
same(1, $tile->query('//form//button[@aria-label="Replace '.$first.' with '.$second.'"]')->length, 'A suggested name says which name it replaces');
same([(string) $line->id, '3', $quote(3)], [$fields($tile)['replace'], $fields($tile)['term'], $fields($tile)['quoted_total']], 'A suggested name keeps the line and its three years');

// Nothing is ordered from the current name.
$dom = storefrontDom($check($first, ['replace' => (string) $line->id])->getData(true)['html']);
same(0, $dom->query('//form')->length, 'No order form for the current name');
same('$33.00', $dom->evaluate('string(//*[@data-register-total])'), 'The current line keeps its three-year total');
$transfer = storefrontDom($check($first, ['replace' => (string) $line->id, 'mode' => 'transfer'])->getData(true)['html']);
expect(str_contains($transfer->document->textContent, '$33.00'), 'The shared transfer result retains the current-line total');
// A replace page whose line left the cart (another tab) stays in replace mode, so the order is refused below.
$dom = storefrontDom($check($second, ['replace' => '999999'])->getData(true)['html']);
same(1, $dom->query('//form//input[@type="hidden"][@name="replace"][@value="999999"]')->length, 'A line that left the cart still replaces, never adds');
$dom = storefrontDom($check($second, ['replace' => 'x'])->getData(true)['html']);
same(1, $dom->query('//form//button[normalize-space()="Add to cart"]')->length, 'A junk replace value is the ordinary Add to cart action');

// A transfer into the line's place sends its shown price too, so a price published in between is refused and shown again.
fixtureTestTransfers($tlds[0]->server_id);
[$reads->available, $reads->transferable] = [false, true];
$moving = placeholderComFixtureName('moving-placeholder.com');
$dom = storefrontDom($check($moving, ['replace' => (string) $line->id])->getData(true)['html']);
same([1, 'transfer'], [$dom->query('//form//button[normalize-space()="Replace '.$first.'"]')->length, $fields($dom)['action']], 'A transfer’s button says which name it replaces');
$publish('60.00');
$before = $line->fresh()->getRawOriginal();
$stale = $controller->order($request('/domains/order', $fields($dom)));
same([$before, CartAdmission::QUOTE_CHANGED], [$line->fresh()->getRawOriginal(), $session->get('domains_notice')], 'A transfer at a changed price leaves the line intact');
$refreshed = $refresh($stale);
expect($fields($refreshed)['quoted_total'] !== $fields($dom)['quoted_total'], 'The transfer comes back with its new price');
same(route('domains.domains.transfer', ['name' => $moving]), $order($moving, '1', ['action' => 'transfer', 'quoted_total' => $fields($dom)['quoted_total']])->getTargetUrl(), 'A refused transfer returns to the transfer page');
$publish('50.00');
[$reads->available, $reads->transferable] = [true, false];

$hosting = commerceHosting();
$other = $cart->items()->create(['product_id' => $hosting->id, 'plan_id' => $hosting->plans()->firstOrFail()->id, 'quantity' => 1, 'config_options' => [], 'checkout_config' => []]);
$otherBefore = $other->fresh()->getRawOriginal();

// Change from three years to one. Every refusal must preserve both the target and the chosen term for a retry.
$search = route('domains.domains.search', ['name' => $second, 'replace' => $line->id, 'term' => 1]);
$reads->available = false;
same($search, $order($second, '1', ['replace' => (string) $line->id])->getTargetUrl(), 'A refused name stays in replace mode');
$reads->available = true;
$handoff = $request('/domains/order', ['domain' => $second, 'action' => 'register', 'term' => '1', 'quoted_total' => $quote(1), 'replace' => (string) $line->id, '_request_key' => FormKeys::issue($request('/domains/order'), 'order:'.$second)]);
foreach (range(1, 10) as $hit) { RateLimiter::hit('cart-add:user:'.$user->id, 60); }
same($search, $controller->order($handoff)->getTargetUrl(), 'A refused cart handoff stays in replace mode');
RateLimiter::clear('cart-add:user:'.$user->id);
$handoff = $request('/domains/order', ['domain' => $second, 'action' => 'register', 'term' => '1', 'replace' => (string) $line->id, '_request_key' => FormKeys::issue($request('/domains/order'), 'order:'.$second)]);
RateLimiter::increment('domains.search.user:'.$user->id, 60, 70);
$limited = $controller->order($handoff);
same($search, $limited->getTargetUrl(), 'A rate-limited order retains the chosen term');
RateLimiter::clear('domains.search.user:'.$user->id);
$intact = $line->fresh();
same([$first, 3], [$intact->checkout_config['domain'], (int) $intact->plan->billing_period], 'Refusals leave the line as it was');

// Picking it swaps the line in place after the failed-check backoff.
Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::now()->addSeconds(11));
$retry = $fields($refresh($limited));
same([(string) $line->id, '1', $quote(1)], [$retry['replace'], $retry['term'], $retry['quoted_total']],
    'The retry submits one year at its new quote even though the original registration still holds three years');
$dom = storefrontDom($check($second, ['replace' => (string) $line->id])->getData(true)['html']);
$publish('70.00');
$calls = $reads->calls;
$stale = $controller->order($request('/domains/order', $fields($dom)));
same($intact->getRawOriginal(), $line->fresh()->getRawOriginal(), 'Publishing a price before Replace leaves the current line intact');
same($otherBefore, $other->fresh()->getRawOriginal(), 'A stale Replace leaves the other line intact');
same($calls, $reads->calls, 'A stale Replace stops before checking the registrar');
$refreshed = $refresh($stale);
same(['3', '3740', '$37.40'], [$fields($refreshed)['term'], $fields($refreshed)['quoted_total'],
    $refreshed->evaluate('string(//*[@data-register-total])')], 'Refreshed Replace shows and submits the updated three-year quote');
same(route('cart'), $controller->order($request('/domains/order', $fields($refreshed)))->getTargetUrl(), 'The refreshed replacement returns to the cart');
$swapped = $line->fresh();
same([$line->id, $second, 3], [$swapped->id, $swapped->checkout_config['domain'], (int) $swapped->plan->billing_period], 'The line was replaced in place');
same(['37.40'], json_decode($swapped->checkout_config[CartAdmission::PRICE], true), 'Replace records the current server amount');
same($otherBefore, $other->fresh()->getRawOriginal(), 'The unrelated hosting line survives replacement unchanged');
same(2, $cart->items()->count(), 'Replacement keeps the number of lines');
same('in_cart', $check($second)->getData(true)['status'], 'The new name is in the cart');
same('available', $check($first)->getData(true)['status'], 'The old name left the cart');
// A line that is not this cart's plugin line is never replaced, and nothing is written.
foreach (['999999', (string) $other->id, 'x'] as $bogus) {
    $response = $order($first, '1', ['replace' => $bogus]);
    same(route('domains.domains.search', ['name' => $first]), $response->getTargetUrl(), 'Unknown line returns to search: '.$bogus);
    same('That cart line changed. Check your cart and try again.', $session->get('domains_notice'), 'Unknown line says so');
    same([$second], $cart->items()->get()->pluck('checkout_config.domain')->filter()->values()->all(), 'Unknown line wrote nothing: '.$bogus);
}
same(route('cart'), $order($first)->getTargetUrl(), 'The old seller offers a one-year line');
$retained = $cart->items()->get()->firstWhere('checkout_config.domain', $first);
$nextSeller = AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $tlds[1]->server_id)->sole());
$ports->apply(Edit::seller($nextSeller, 'com', ['register', 'transfer']), $revision($nextSeller));
$publicOffer = $store->offer('com', 'register', 1);
expect($publicOffer['product']->id !== $retained->product_id, 'The new seller also offers one year on its own product');
$current = storefrontDom($check($first, ['replace' => (string) $retained->id])->getData(true)['html']);
same('', $current->evaluate('string(//*[@data-register-total])'), 'An old seller line without an offered term shows no price');
Illuminate\Support\Facades\Auth::login($user);
DB::table('domains_complimentary_accounts')->insert(['user_id' => $user->id, 'revision' => 1, 'enabled' => true, 'actor_id' => $user->id,
    'reason' => 'Synthetic grant', 'changed_at' => $clock->now()->getTimestamp()]);
same(null, storefrontTermFacts([1 => '7.99'], '82.99')->higherRenewal(), 'A complimentary account renews free');
DB::table('domains_complimentary_accounts')->where('user_id', $user->id)->delete();
same(8299, storefrontTermFacts([1 => '7.99'], '82.99')->higherRenewal(), 'A signed-in customer without a grant sees the renewal price');
echo "Storefront in-cart and replace checks passed.\n";
Illuminate\Support\Carbon::setTestNow();
$nativeSuccessful = true;
