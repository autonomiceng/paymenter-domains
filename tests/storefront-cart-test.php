<?php
// Storefront cart: handoff to checkout, the cart owner and replacing a line; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/storefront.php';
require __DIR__.'/Support/enom-wire.php';
require dirname(__DIR__).'/Domains/routes/web.php';
require_once __DIR__.'/Support/fixture-cases.php';
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Paymenter\Extensions\Servers\Domains\Catalogue\Context;
use Paymenter\Extensions\Servers\Domains\Catalogue\Edit;
use Paymenter\Extensions\Servers\Domains\Catalogue\Intent;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Catalogue\Query;
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Presentation\TermChoice;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartHandoffFailure;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartLines;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
$cases = [];
// Native cart, real parser/transport, synthetic wire only.
$cases['handoff'] = static function () use (&$registry, &$environment, &$credentials, &$binding, &$bindings, &$clock, &$eligibility, &$offers, &$store, &$native, &$controller, &$admission, &$logger, &$warnings, &$level, &$message, &$context, &$user, &$cart, &$session, &$request, &$input, &$order, &$name, &$term, &$searches, &$key, &$req, &$reply, &$form, &$response, &$used, &$unconfirmed, &$generic, &$error, &$mode, &$now, &$xml, &$product, &$tlds, &$fillReadBudget, &$account, &$searchLimit, &$line, &$plan, &$changed, &$selection, &$secret, &$faultStore, &$fault, &$names, &$transferOnly, &$failureController, &$failure, &$expected, &$checkout): void {
    extract(commerceFixture(true));
    $registry = new RegistrarRegistry;
    $registry->register('enom', ['token'], new class implements AccountVerifier {
        public function verify(Environment $environment, #[SensitiveParameter] array $credentials): string { return $credentials['token']; }
    }, static fn ($binding, $credentials) => new Driver(new ReadAdapter($binding, $credentials['token'], 'synthetic'), ['com']));
    $bindings = new AccountBindings($registry); app()->instance(Clock::class, $clock);
    $eligibility = activeFixtureEligibility($bindings, $clock, $offers);
    $store = activeFixtureStorefront($offers, $native, $bindings, $eligibility, $clock);
    $controller = new StorefrontController($store); storefrontViews();
    $admission = activeFixtureAdmission($native, $offers, $eligibility);
    $admission->boot();
     config(['domains.enom_test_sends_per_day' => 200, 'domains.enom_test_sends_per_minute' => 100000]);
    $logger = new class extends Psr\Log\AbstractLogger {
        public array $warnings = [];
        public function log($level, string|Stringable $message, array $context = []): void {
            if ($level === 'warning') { $this->warnings[] = [$message, $context]; }
        }
    };
    Log::swap($logger); $user = commerceUser(); $cart = commerceCart($user);
    app('request')->cookies->set('cart', $cart->ulid);
    $session = app('request')->session();
    $request = static function (array $input = []) use ($session, $user): Request {
        $request = Request::create('/domains/order', 'POST', $input, server: ['REMOTE_ADDR' => '192.0.2.32']);
        $request->setLaravelSession($session); $request->setUserResolver(static fn () => $user); return $request;
    };
    $order = static function (string $name, string $term = '1', int $searches = 0) use ($controller, $request, $user): array {
        RateLimiter::clear('cart-add:user:'.$user->id);
        RateLimiter::clear('domains.order.user:'.$user->id);
        RateLimiter::clear('domains.search.ip:'.hash('sha256', '192.0.2.32'));
        RateLimiter::clear('domains.search.user:'.$user->id);
        if ($searches) { RateLimiter::increment('domains.search.user:'.$user->id, 60, $searches); }
        $key = FormKeys::issue($request(), 'order:'.$name);
        $req = $request(['domain' => $name, 'action' => 'register', 'term' => $term, 'quoted_total' => '780', '_request_key' => $key]);
        return [$controller->order($req), $req];
    };
    $reply = static fn ($form) => '<interface-response><Command>Check</Command><ErrCount>0</ErrCount><Done>true</Done>'
        .'<Domains><Domain><Name>'.$form['SLD'].'.'.$form['TLD'].'</Name><RRPCode>210</RRPCode>'
        .'<IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP></Domain></Domains></interface-response>';
    $name = 'handoff-placeholder.com';
    resetWire(['reply' => $reply]); same('available', $store->check($name)['status'], 'First real parsed Check offers registration');
    resetWire(['timeout' => true]); [$response, $used] = $order($name);
    same(route('domains.domains.search', ['name' => $name]), $response->getTargetUrl(), 'Failed second Check returns to search');
    same(0, $cart->items()->count(), 'shop.changed-price: No native cart item after failed fresh Check');
    same(1, count($GLOBALS['enomWire']['forms']), 'Exactly one physical fresh Check, no automatic retry');
    $unconfirmed = 'We couldn’t confirm this name right now. Try again.';
    $generic = 'We couldn’t add that name to your cart. Check the latest results below and try again.';
    same($unconfirmed, $session->get('domains_notice'), 'An unconfirmed name says so in plain words');
    same('eligibility_unconfirmed', end($logger->warnings)[1]['exception_message_key'], 'Fixed key identifies the refusal without raw exception text');
    same('eligibility_unconfirmed', end($logger->warnings)[1]['cause'] ?? null, 'Cart logs retain a structured safe cause');
    same('cart_handoff', end($logger->warnings)[1]['phase'] ?? null, 'Cart logs identify the failed phase');
    try { FormKeys::verify($used, 'order:'.$name); expect(false, 'Failed handoff key cannot replay'); }
    catch (Symfony\Component\HttpKernel\Exception\HttpException $error) { same(419, $error->getStatusCode(), 'Retry needs fresh search intent'); }
    foreach (['missing_flag', 'wrong_name', 'late_success'] as $mode) {
        // Separate transport cases must outlast the shared failed-check backoff.
        Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::now()->addSeconds(11));
        $clock->instant = $now;
        resetWire(['reply' => static function ($form) use ($reply, $mode, $clock, $now): string {
            if ($mode === 'late_success') { $clock->instant = $now->modify('+10 seconds'); }
            $xml = $reply($form);
            return match ($mode) {
                'missing_flag' => str_replace('<IsEAP>0</IsEAP>', '', $xml),
                'wrong_name' => str_replace($form['SLD'].'.'.$form['TLD'], 'other-placeholder.com', $xml),
                default => $xml,
            };
        }]);
        $order($name);
        same(0, $cart->items()->count(), $mode.' leaves no cart item');
        same('eligibility_unconfirmed', end($logger->warnings)[1]['exception_message_key'], $mode.' uses an allowlisted refusal');
        same($unconfirmed, $session->get('domains_notice'), $mode.' says the name could not be confirmed');
        same(1, count($GLOBALS['enomWire']['forms']), $mode.' has one physical Check');
    }
    $clock->instant = $now; resetWire(['reply' => $reply]);
    Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::now()->addSeconds(11));
    $order($name, '01'); same('invalid_action_or_term', end($logger->warnings)[1]['exception_message_key'], 'Bare DomainException is distinguished');
    same($generic, $session->get('domains_notice'), 'Other refusals keep the general notice');
    same([], $GLOBALS['enomWire']['forms'], 'Invalid term never reads provider');
    $product = $native->product($tlds[0], 'register'); // Retained invalid stock bypasses today's guard so the real handoff refusal remains covered.
    Illuminate\Support\Facades\DB::table('products')->where('id',$product->id)->update(['stock'=>0]);
    $order($name); same('offer_unavailable', end($logger->warnings)[1]['exception_message_key'], 'Withdrawn offer is distinct');
    same($generic, $session->get('domains_notice'), 'A withdrawn offer keeps the general notice');
    Illuminate\Support\Facades\DB::table('products')->where('id',$product->id)->update(['stock'=>null]);
    // A used-up account read budget says to wait a minute, not the general notice: the name had passed its check.
    // The real account read budget, with this minute's 100,000 reads used up, as the installed runtime reads it.
    $fillReadBudget = static function (int $used = 100000) use ($clock): void {
        app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class, new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime);
        app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class, new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock));
        foreach (Paymenter\Extensions\Servers\Domains\Models\Account::all() as $account) {
            Illuminate\Support\Facades\DB::table('domains_read_budgets')->updateOrInsert(['server_id' => $account->server_id],
                ['account_fingerprint' => $account->account_fingerprint, 'window_at' => (int) $clock->now()->format('U') * 1000000, 'used' => $used, 'leases' => '[]', 'next_api_at' => 0]);
        }
    };
    $fillReadBudget();
    resetWire(['reply' => $reply]); $session->forget('domains_notice'); $order($name);
    same('We couldn’t recheck this name just now. Wait a minute, then try again.', $session->get('domains_notice'), 'A busy read budget says to wait a minute, then try again');
    same([0, []], [$cart->items()->count(), $GLOBALS['enomWire']['forms']], 'A busy read budget adds nothing and sends no read');
    // A used-up share of the day doesn't end in a minute.
    $fillReadBudget(0); $perDay = config('domains.enom_test_sends_per_day'); config(['domains.enom_test_sends_per_day' => 1]); $order($name);
    same([Storefront::LIMIT_REACHED, 0, []], [$session->get('domains_notice'), $cart->items()->count(), $GLOBALS['enomWire']['forms']], 'Adding to the cart asks for no short wait when today’s calls are used');
    config(['domains.enom_test_sends_per_day' => $perDay]);
    $fillReadBudget(80000);
    resetWire(['reply' => $reply]); [$response] = $order($name, searches: 60);
    same(route('cart'), $response->getTargetUrl(), 'Add can recheck after both customer and registrar search quotas are full');
    same(1, $cart->items()->count(), 'Retry adds exactly one native item');
    same(1, count($GLOBALS['enomWire']['forms']), 'Retry makes one independent fresh Check');
    $order($name); same('domain_already_in_cart', end($logger->warnings)[1]['exception_message_key'], 'Duplicate cart admission is distinct');

    $fillReadBudget();
    $searchLimit = 'domains.search.user:'.$user->id;
    RateLimiter::clear($searchLimit);
    RateLimiter::increment($searchLimit, 60, 60);
    $line = $cart->items()->sole();
    $plan = $product->plans()->where('billing_period', 3)->sole();
    resetWire(['reply' => $reply]);
    App\Classes\Cart::add($product, $plan, [], $line->checkout_config, 1, $line->id);
    $changed = $line->fresh();
    same($plan->id, $changed->plan_id, 'Years change saves the new plan when the search and account read budgets are full');
    $selection = $eligibility->require($changed->checkout_config['domains_check'], $name, [(int) $cart->id, (int) $product->id, (int) $plan->id], true);
    same(3, $selection->term, 'Years change leaves checkout a valid receipt for the new term');
    same([60, []], [RateLimiter::attempts($searchLimit), $GLOBALS['enomWire']['forms']], 'Years change spends neither search quota nor a registrar call');

    $clock->instant = $now->modify('+6 minutes');
    $fillReadBudget();
    App\Classes\Cart::add($product, $line->plan, [], $changed->checkout_config, 1, $line->id);
    same($line->plan_id, $line->fresh()->plan_id, 'An expired observation does not block saving Years');
    try { $admission->refresh(); expect(false, 'Checkout must recheck expired availability before proceeding'); }
    catch (\Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartLinesUnconfirmed $busy) {
        expect($busy->getPrevious() instanceof \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred, 'The full budget is the reason');
        same([], $GLOBALS['enomWire']['forms'], 'Checkout still respects the registrar budget');
    }
    $fillReadBudget(59);
    $admission->refresh();
    same(1, count($GLOBALS['enomWire']['forms']), 'Checkout rechecks with the last read of the minute');
    Illuminate\Support\Facades\DB::table('domains_read_budgets')->delete();
    $clock->instant = $now;

    config(['domains.enom_test_sends_per_minute' => 0]); resetWire(['reply' => $reply]);
    $order('budget-placeholder.com');
    same('test_call_limit', end($logger->warnings)[1]['exception_message_key'], 'Native TEST send limit refusal has its own typed key');
    same([], $GLOBALS['enomWire']['forms'], 'Native send limit refusal makes zero physical sends');
    config(['domains.enom_test_sends_per_minute' => 100000]);
    $secret = 'private-placeholder.com credential-placeholder provider-reference-placeholder';
    foreach ([new DomainException($secret), new DomainException('Domain already in cart. '.$secret),
        new RuntimeException('Domain already in cart.'), new class('Domain already in cart.') extends DomainException {},
        new DomainException($secret, previous: new DomainException('Domain already in cart.'))] as $error) {
        same('unclassified', CartHandoffFailure::key($error), 'Unknown text/class/previous cause cannot enter diagnostics');
    }
    resetWire(['reply'=>static fn()=>'<interface-response><Command>Check</Command><ErrCount>1</ErrCount><Done>true</Done><RRPCode>545</RRPCode></interface-response>']);
    same('error',$store->check('registrar-code-placeholder.com')['status'],'Rejected registrar read remains an error');
    same('545',end($logger->warnings)[1]['registrar_code']??null,'Real Enom parser code reaches the search log');
    // Search keeps typed safe causes; raw messages and nested errors stay private across search and handoff.
    $faultStore=new class extends Storefront {
        public Throwable $fault;
        public function __construct() {}
        public function checkAll(array $names,bool $transferOnly=false,?\Paymenter\Extensions\Servers\Domains\Storefront\Search\SearchAnswers $answers=null,?\Closure $reserveRead=null): array { return array_map(fn()=>$this->fault,$names); }
    };
    $failureController=new StorefrontController($faultStore);
    foreach([new \Paymenter\Extensions\Servers\Domains\Operations\WriteHeld('registrar_read_failed'),new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred($secret),new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\EligibilityUnconfirmed('115')] as $failure){
     $faultStore->fault=$failure;$req=$request(['domain'=>'diagnostic-placeholder.com']);$req->request->set('_request_key',FormKeys::issue($req,'search'));$failureController->check($req);
     $context=end($logger->warnings)[1];same('search',$context['phase'],'Search failure carries its phase');
     $expected=$failure instanceof \Paymenter\Extensions\Servers\Domains\Operations\WriteHeld?'registrar_read_failed':($failure instanceof \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred?'read_deferred':'eligibility_unconfirmed');
     same($expected,$context['cause'],'Search logs keep structured safe cause');expect(!str_contains(json_encode($context),$secret),'Search logs contain no arbitrary message');
     $checkout=CartHandoffFailure::context($failure,'checkout_check');
     same(['checkout_check',$expected],[$checkout['phase'],$checkout['cause']],'Checkout diagnostics keep the same structured cause');
    }
    Illuminate\Support\Facades\Event::listen(App\Events\CartItem\Creating::class, static function () use ($secret): never {
        throw new DomainException($secret, previous: new RuntimeException($secret));
    });
    resetWire(['reply' => $reply]); $order('private-placeholder.com');
    same(['Domains cart handoff failed.', ['exception_class' => DomainException::class, 'exception_message_key' => 'unclassified', 'phase'=>'cart_handoff', 'cause'=>'unclassified', 'disposition'=>'refused']], end($logger->warnings), 'Actual catch path withholds raw message and nested cause');
    same(1, $cart->items()->count(), 'Unknown failure cannot create a second cart item');
    Illuminate\Support\Carbon::setTestNow();
    echo "Storefront handoff transport, strict evidence, timing and retry checks passed.\n";
};
// Names already in the cart, and replacing a cart line from search.
$cases['owner'] = static function () use (&$clock, &$now, &$eligibility, &$bindings, &$offers, &$store, &$native, &$controller, &$user, &$cart, &$session, &$first, &$product, &$tlds, &$original, &$who, &$visitor, &$newName, &$req, &$newCookie, &$newCart): void {
    extract(commerceFixture(true)); $clock ??= new FakeClock($now); app()->instance(Clock::class, $clock);
    $eligibility = activeFixtureEligibility($bindings, $clock, $offers);
    $store = activeFixtureStorefront($offers, $native, $bindings, $eligibility, $clock);
    $controller = new StorefrontController($store, new CartLines($native)); storefrontViews();
    (activeFixtureAdmission($native, $offers, $eligibility))->boot();
    $user=commerceUser();$cart=commerceCart($user);
    app('request')->cookies->set('cart',$cart->ulid);
    $session=app('request')->session();
    $first=placeholderComFixtureName('retained-owner-placeholder.com');
    $product=$native->product($tlds[0],'register');
    commerceAdd($cart,$product,$first);
    // Expired login or a different account can leave an account-owned native cart cookie behind.
    // The native add helper trusts that cookie; storefront handoff must not write another owner's cart.
    $original = $cart->items()->get()->map->getAttributes()->all();
    foreach (['guest' => null, 'different account' => commerceUser()] as $who => $visitor) {
        Illuminate\Support\Facades\Auth::logout();
        if ($visitor) { Illuminate\Support\Facades\Auth::login($visitor); }
        Illuminate\Support\Once::flush();
        app('request')->cookies->set('cart', $cart->ulid);
        Illuminate\Support\Facades\Cookie::flushQueuedCookies();
        $newName = placeholderComFixtureName($visitor ? 'other-owner-placeholder.com' : 'guest-owner-placeholder.com');
        $req = Request::create('/domains/order', 'POST', ['domain' => $newName, 'action' => 'register', 'term' => '1', 'quoted_total' => '780'], server: ['REMOTE_ADDR' => '192.0.2.34']);
        $req->setLaravelSession($session); $req->setUserResolver(static fn () => $visitor);
        $req->merge(['_request_key' => FormKeys::issue($req, 'order:'.$newName)]);
        same(route('cart'), $controller->order($req)->getTargetUrl(), $who.' domain handoff succeeds');
        $newCookie = Illuminate\Support\Facades\Cookie::queued('cart')?->getValue();
        expect(is_string($newCookie) && $newCookie !== $cart->ulid, $who.' receives a cart for the current owner');
        $newCart = App\Models\Cart::where('ulid', $newCookie)->sole();
        same($visitor?->id, $newCart->user_id, $who.' cart belongs to the visitor');
        same($newName, $newCart->items()->sole()->checkout_config['domain'], $who.' domain is in the new cart');
        same($original, $cart->items()->get()->map->getAttributes()->all(), $who.' leaves the prior cart untouched');
    }

    echo "Storefront cart owner isolation checks passed.\n";
};
// Names already in the cart, and replacing a cart line from search.
$cases['replace'] = static function () use (&$clock, &$now, &$eligibility, &$bindings, &$offers, &$store, &$native, &$controller, &$user, &$cart, &$session, &$request, &$path, &$input, &$method, &$quote, &$term, &$order, &$name, &$extra, &$key, &$checkKey, &$check, &$binding, &$tlds, &$revision, &$account, &$ports, &$publish, &$markup, &$fields, &$dom, &$form, &$field, &$refresh, &$response, &$page, &$row, &$first, &$second, &$oldTotal, &$calls, &$reads, &$stale, &$refreshed, &$json, &$line, &$result, &$options, &$option, &$facts, &$three, &$two, &$twoPrice, &$plans, &$discounted, &$renewalResult, &$amount, &$sent, &$searchFacts, &$pricing, &$plan, &$taxConfig, &$rate, &$adjusted, &$sale, &$salePlans, &$years, &$coupon, &$couponLine, &$charged, &$item, &$case, &$enabled, &$type, &$totals, &$discountedTotals, &$sld, &$tld, &$index, &$query, &$html, &$bogus, &$nativePrice, &$tile, &$transfer, &$moving, &$before, &$hosting, &$other, &$otherBefore, &$search, &$handoff, &$hit, &$limited, &$intact, &$retry, &$swapped, &$retained, &$nextSeller, &$publicOffer, &$current): void {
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
        RateLimiter::clear('domains.order.user:'.$user->id);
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
    same(['33.00'], json_decode($line->checkout_config[CartAdmission::PRICE], true), 'shop.order: Admission records the server amount');
    expect(!array_key_exists(CartAdmission::QUOTED_TOTAL, $line->checkout_config), 'The submitted comparison is discarded');

    // A name already in the cart reads "In your cart" with a way there, and never asks the registrar.
    $calls = $reads->calls;
    $result = $check($first)->getData(true);
    same('in_cart', $result['status'], 'A name in the cart has its own state');
    $dom = storefrontDom($result['html']);
    same('In your cart', trim($dom->query('//*[contains(@class,"domains-result__status")]/span')->item(0)->textContent), 'Badge says In your cart');
    same(1, $dom->query('//a[@href="'.route('cart').'"][normalize-space()="Go to cart"]')->length, 'Row links to the cart');
    same([$first], array_map(static fn ($field) => $field->getAttribute('value'), iterator_to_array($dom->query('//form[@action="'.route('domains.domains.remove').'"]//input[@name="domain"]'))), 'shop.remove: The card takes its own name out');
    same([1, '$33.00'], [$dom->query('//form')->length, $dom->evaluate('string(//*[@data-register-total])')], 'A name in the cart shows what its line costs and sells nothing');
    // A host theme with a strip to the cart shows one button to it, not two. The replace page has no strip.
    $strip = getenv('PAYMENTER_TEST_FIXTURE').'/resources/views/domains-harness/components/cart-strip.blade.php';
    is_dir(dirname($strip)) || mkdir(dirname($strip), 0700, true); file_put_contents($strip, '');
    $toCart = static fn (array $with = []) => storefrontDom($check($first, $with)->getData(true)['html'])->query('//a[@href="'.route('cart').'"]')->length;
    same(0, $toCart(), 'The card leaves the way to the cart to the theme');
    unlink($strip); app('view')->flushFinderCache();
    same(1, $toCart(), 'Without the strip the card has it again');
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
        'a lower renewal' => [900, [[1 => '12.00'], '9.00']],
        'a transfer' => [null, [[1 => '7.99'], '82.99', 'transfer']],
        'two years only, below the renewal' => [1500, [[2 => '29.99'], '15.00']],
        'two years only, at the renewal' => [null, [[2 => '30.00'], '15.00']],
    ] as $case => [$shown, $terms]) {
        same($shown, storefrontTermFacts(...$terms)->changedRenewal(), 'The renewal price to show for '.$case);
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
    same([['$82.99'], ['$82.99'], ['$82.99']], $shownRenewals('82.99'), 'shop.renewal-price: A higher renewal shows once in every search view');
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
    same('3', $fields($dom)['term'], 'shop.replace-years: The line keeps its 3-year term');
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
    RateLimiter::increment('domains.order.user:'.$user->id, 60, 10);
    $limited = $controller->order($handoff);
    same($search, $limited->getTargetUrl(), 'A rate-limited order retains the chosen term');
    RateLimiter::clear('domains.order.user:'.$user->id);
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
    same([$line->id, $second, 3], [$swapped->id, $swapped->checkout_config['domain'], (int) $swapped->plan->billing_period], 'shop.replace: The line was replaced in place');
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
    // Remove on a name in the search takes out only that name. A name that is not in the cart changes nothing.
    $remove = static fn (string $name) => $controller->remove(tap($request('/domains/remove', ['domain' => $name]), static fn ($r) => $r->headers->set('Accept', 'application/json')))->getData(true);
    foreach ([placeholderComFixtureName('unknown-placeholder.com'), $second] as $name) {
        same(['removed' => true], $remove($name), 'The search page hears the name is out of the cart');
    }
    same([$other->id, $retained->id], $cart->items()->orderBy('id')->pluck('id')->all(), 'shop.remove: Only the removed name left the cart');
    // What the registrar said is kept for the next search; the price is not, and Add to cart still asks.
    $third = placeholderComFixtureName('third-placeholder.com');
    $shown = static fn (): array => [($row = $check($third)->getData(true))['status'], storefrontDom($row['html'])->evaluate('string(//*[@data-register-total])')];
    $before = $shown(); $calls = $reads->calls;
    $publish('60.00');
    $after = $shown();
    same([['available', $quote(1)], $calls], [[$after[0], str_replace(['$', '.'], '', $after[1])], $reads->calls], 'A second search reads no registrar and shows the new price');
    expect($before[1] !== $after[1], 'The price did change');
    $reads->available = false;
    $response = $order($third);
    same([$calls + 1, 2], [$reads->calls, $cart->items()->count()], 'Add to cart asks the registrar and refuses a name taken since');
    same('taken', $shown()[0], 'After the refusal the search asks again');
    $reads->available = true;
    // So does a refusal over a changed price, though the registrar's answer is the same.
    $store->forgetAnswer($third); $shown(); $calls = $reads->calls;
    $order($third, '1', ['quoted_total' => '1']); $asked = $reads->calls;
    same(['available', 1, 2], [$shown()[0], $reads->calls - $asked, $cart->items()->count()], 'After a refused price the search asks again');
    $nextSeller = AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $tlds[1]->server_id)->sole());
    $ports->apply(Edit::seller($nextSeller, 'com', ['register', 'transfer']), $revision($nextSeller));
    $publicOffer = $store->offer('com', 'register', 1);
    expect($publicOffer['product']->id !== $retained->product_id, 'The new seller also offers one year on its own product');
    $current = storefrontDom($check($first, ['replace' => (string) $retained->id])->getData(true)['html']);
    same('', $current->evaluate('string(//*[@data-register-total])'), 'An old seller line without an offered term shows no price');
    Illuminate\Support\Facades\Auth::login($user);
    DB::table('domains_complimentary_accounts')->insert(['user_id' => $user->id, 'revision' => 1, 'enabled' => true, 'actor_id' => $user->id,
        'reason' => 'Synthetic grant', 'changed_at' => $clock->now()->getTimestamp()]);
    same(null, storefrontTermFacts([1 => '7.99'], '82.99')->changedRenewal(), 'A complimentary account renews free');
    DB::table('domains_complimentary_accounts')->where('user_id', $user->id)->delete();
    same(8299, storefrontTermFacts([1 => '7.99'], '82.99')->changedRenewal(), 'A signed-in customer without a grant sees the renewal price');
    echo "Storefront in-cart and replace checks passed.\n";
    Illuminate\Support\Carbon::setTestNow();
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
