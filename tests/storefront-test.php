<?php
// Storefront search: offers, the search list, catalogue integrity and query parity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/storefront.php';
require __DIR__.'/Support/storefront-reader.php';
require __DIR__.'/Support/storefront-catalogue.php';
require __DIR__.'/Support/storefront-queries.php';
require dirname(__DIR__).'/Domains/routes/web.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedTransferController;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Models\Price;
use Paymenter\Extensions\Servers\Domains\Models\SalesPolicy;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\DeadlineTransport;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment as WireEnvironment;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\RegistrarRequest;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\RequestContext as WireContext;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\TransportResponse;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Client;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Driver;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
$cases = [];
// Enom 444f31c search/pricing scenarios
$cases['search'] = static function () use (&$clock, &$now, &$eligibility, &$bindings, &$offers, &$store, &$native, &$controller, &$session, &$req, &$input, &$method, &$user, &$ip, &$r, &$invalidName, &$transferOnly, &$originalFacts, &$tlds, &$facts, &$longerOnly, &$key, &$check, &$name, &$prices, &$fixturePorts, &$fixtureClock, &$policies, &$transfer, &$checked, &$query, &$forged, &$typed, &$transferred, &$linked, &$displayRows, &$slowRows, &$before, &$reads, &$product, &$result, &$secret, &$premium, &$available, &$state, &$data, &$invalid, &$raw, &$transferState, &$transferBindings, &$termWire, &$min, &$max, &$calls, &$environment, &$command, &$parameters, &$uid, &$token, &$timeoutMs, &$termRegistry, &$credentials, &$binding, &$termBindings, &$termEligibility, &$termStore, &$allowed, &$years, &$selection, &$identity, &$transferEligibility, &$transferController, &$failure, &$intent, &$intentKey, &$stale, &$e, &$other, &$order, &$service, &$domain, &$guest, &$transferCheck, &$actor, &$own, &$ownRow, &$ownRegistration, &$links, &$href, &$holdingAccount, &$holdingEnvironment, &$admission, &$cart, &$orderKey, &$response, &$item, &$failKey, &$guestKey, &$guestCart, &$savedEndings, &$holder, &$tld, &$ipKey, &$limited, &$userKey, &$limitedOrder, &$orderRoute, &$transferRoute, &$kernel, &$csrf, &$html, &$dom, &$pricing, &$terms, &$render, &$rows, &$test, &$i, &$row, &$cells, &$flags, &$dtos, &$flag, &$paginator, &$tests, &$emptyFiltered, &$strings, &$dto, &$kind, &$registration, &$states, &$summaries, &$pills, &$context, &$span, &$adopting, &$adoptingList, &$offRow, &$pendingOff, &$pendingRow, &$search, &$described, &$example, &$parsed): void {
    same('-$1,234.56',\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge('-1234.56'),'Negative money retains grouping and exact cents');
    expect(!Route::has('domains.domains.search'), 'Storefront remains dormant before explicit test registration');
    require dirname(__DIR__).'/Domains/routes/web.php';
    extract(commerceFixture(true)); $clock ??= new FakeClock($now);
    $eligibility = activeFixtureEligibility($bindings, $clock, $offers, new TransferPrecheck(new Rdap(static fn () => ['status' => 503, 'body' => ''])));
    $store = activeFixtureStorefront($offers, $native, $bindings, $eligibility, $clock);
    $controller = new StorefrontController($store); app()->instance(Storefront::class, $store);
    storefrontViews(); $session = app('request')->session();
    $req = static function (array $input = [], string $method = 'POST', ?App\Models\User $user = null, string $ip = '192.0.2.32') use ($session): Request {
        $r = Request::create('/domains/check', $method, $input, server: ['REMOTE_ADDR' => $ip]);
        $r->setLaravelSession($session); $r->setUserResolver(static fn () => $user); return $r;
    };
    // Registration choices exclude transfer-only offers, including a forged selected ending.
    Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->update(['register_enabled'=>false]);
    Illuminate\Support\Facades\Cache::flush();
    $invalidName = $controller->search($req(['name'=>'example..name'], 'GET'))->getData();
    expect(str_contains($invalidName['error'] ?? '', 'example.com'), 'Suggest a corrected domain using the original label.');
    $transferOnly = $controller->search($req(['name'=>'example.com','tld'=>'com'], 'GET'));
    same([], $transferOnly->getData()['endings'], 'Transfer-only endings are not registration choices');
    same([], $transferOnly->getData()['results'], 'Transfer-only endings get no registration search result');
    expect(str_contains($transferOnly->render(), 'Domain registration isn’t available right now. Please check back later.'), 'Empty registration copy does not claim the shop never opened');
    same(true, $transferOnly->getData()['transfersOffered'], 'Transfer-only catalogue keeps the transfer entry point');
    Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->update(['register_enabled'=>true]);
    Illuminate\Support\Facades\Cache::flush();
    $originalFacts=$tlds[0]->fresh()->catalogue_facts;
    $facts=Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($originalFacts);$facts['terms']['register']=[3];
    $tlds[0]->update(['catalogue_facts'=>json_encode($facts)]);
    Illuminate\Support\Facades\Cache::flush();
    $longerOnly=$controller->search($req(['name'=>'example'], 'GET'))->getData();
    same([3],$longerOnly['endings'][0]['terms'],'Registration choices retain a longer-term-only offer');
    same('com',$longerOnly['results'][0]['tld'],'Longer-term-only ending remains searchable');
    $tlds[0]->update(['catalogue_facts'=>$originalFacts]);
    Illuminate\Support\Facades\Cache::flush();
    $key = FormKeys::issue($req(), 'search');
    $check = static fn ($name) => $controller->check($req(['domain' => $name, '_request_key' => $key]));
    same(['com'], array_column($store->endings(), 'tld'), 'Only selected seller ending is published');
    // A TLD that sorts before .com must not take the default, and a forged tld is never searched.
    (static function () use ($controller, $store, $req, $bindings, $prices, $native, $now, $fixturePorts, $fixtureClock): void {
        $policies = Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::class;
        storefrontCatalogueFixture(compact('bindings', 'prices', 'native', 'now', 'fixturePorts', 'fixtureClock'), ['app', 'io'], [1]);
        Illuminate\Support\Facades\Cache::flush();
        $transfer = new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedTransferController($store);
        same(['app', 'com', 'io'], array_column($store->endings(), 'tld'), 'Fixture sells a TLD that sorts before .com');
        same('com', $controller->search($req([], 'GET'))->getData()['preferred'], 'Register defaults to .com when it is on sale');
        same('com', $transfer->show($req([], 'GET'))->getData()['preferred'], 'Transfer defaults to .com when it is on sale');
        $checked = static fn (array $query): array => array_column($controller->search($req($query, 'GET'))->getData()['results'], 'tld');
        same(['com', 'io', 'app'], $checked(['name' => 'example']), 'The default list leads with .com, then follows its order');
        // The saved list alone decides: its first TLD on sale leads a bare name, a saved TLD not on sale and an unsaved one on sale are left out.
        Paymenter\Extensions\Servers\Domains\Storefront\Search\SuggestedEndings::save(['.IO', 'unsold', 'com']);
        same(['io', 'com'], $checked(['name' => 'example']), 'Saved suggestions set which TLDs are checked and their order');
        same(['app', 'io', 'com'], $checked(['name' => 'example.app']), 'A typed TLD leads, then the saved list in its order');
        App\Models\Setting::where('key', 'domains_suggested_endings')->delete();
        same('app', $controller->search($req(['tld' => 'app'], 'GET'))->getData()['preferred'], 'A chosen TLD beats the default');
        $forged = $controller->search($req(['name' => 'example', 'tld' => 'unsold'], 'GET'))->getData();
        same('com', $forged['preferred'], 'An unsold tld is not selected');
        same(['com', 'io', 'app'], array_column($forged['results'], 'tld'), 'An unsold tld is never searched');
        $typed = $controller->search($req(['name' => 'example.unsold'], 'GET'))->getData();
        expect(str_contains((string) $typed['notice'], '.unsold isn’t available here.') && !in_array('unsold', array_column($typed['results'], 'tld'), true), 'A typed unsold TLD is refused');
        $transferred = $transfer->show($req(['name' => 'example.unsold'], 'GET'))->getData();
        same(['We don’t offer transfers for .unsold domains. Contact support for help transferring this domain.', []], [$transferred['error'], $transferred['results']], 'Transfer names the unsupported TLD and gives a next step');
        // A link that names an ending we do not transfer gets that answer, never a verdict on the same name at .com.
        $linked = $transfer->show($req(['name' => 'example', 'tld' => 'unsold'], 'GET'))->getData();
        same(['We don’t offer transfers for .unsold domains. Contact support for help transferring this domain.', []], [$linked['error'], $linked['results']], 'A transfer link with an unsupported ending says so instead of checking .com');
        expect(str_contains((string) $forged['notice'], '.unsold isn’t available here.'), 'Register says a linked unsold ending is not offered');
        same('We don’t offer transfers for this ending. Contact support for help transferring this domain.', $transfer->show($req(['name' => 'example', 'tld' => '<b>'], 'GET'))->getData()['error'], 'A malformed ending is not echoed');
        $policies::where('tld', 'com')->update(['register_enabled' => false]);
        Illuminate\Support\Facades\Cache::flush();
        same('io', $controller->search($req([], 'GET'))->getData()['preferred'], 'Without .com the next listed TLD on sale is the default');
        $policies::where('tld', 'com')->update(['register_enabled' => true]);
        activeFixtureSeller($fixturePorts,'app', $policies::where('tld', 'app')->value('revision'), null, false, false);
        activeFixtureSeller($fixturePorts,'io', $policies::where('tld', 'io')->value('revision'), null, false, false);
        Illuminate\Support\Facades\Cache::flush();
    })();
    same(true, $store->endings()[0]['testEnvironment'], 'D7 public catalogue carries only a test boolean');
    same('$7.80', $store->endings()[0]['register'], 'Selected Enom retail, not cost or other account');
    $displayRows = $store->endings(); Illuminate\Support\Facades\Cache::flush();
    $slowRows = (new \Paymenter\Extensions\Servers\Domains\Storefront\StorefrontCatalogueCache($clock))->remember(function () use ($clock, $now, $displayRows) {
        $clock->instant = $now->modify('+31 seconds'); return $displayRows;
    });
    same($displayRows, $slowRows, 'Slow public projection returns rows uncached instead of falsely closing'); $clock->instant = $now;
    $before = $reads->calls; $bindings->setProcessing($tlds[0]->server_id, false);
    same([], $store->endings(), 'Processing pause invalidates cached catalogue');
    same('held', $store->check('paused-placeholder.com')['status'], 'Engine processing guard already protects selection');
    same($before, $reads->calls, 'Paused seller never reads availability'); $bindings->setProcessing($tlds[0]->server_id, true, syntheticActivation());
    $product = $native->product($tlds[0], 'register');activeFixtureStops($fixturePorts,$tlds[0],['register']);
    same(null, $store->endings()[0]['register'], 'Owned withdrawal invalidates cached registration');
    activeFixtureStops($fixturePorts,$tlds[0],[]);
    same('$7.80', $store->endings()[0]['register'], 'Owned publication restoration is visible');
    storefrontFixtureEdit($fixturePorts,$tlds[1],rule:storefrontFixtureRule('9.00','11.00','10.00'));
    activeFixtureSeller($fixturePorts,'com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->value('revision'), $tlds[1]->server_id, true, true);
    same('$9.00', $store->endings()[0]['register'], 'Switched selected seller table');
    activeFixtureSeller($fixturePorts,'com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->value('revision'), $tlds[0]->server_id, true, true);
    $result = $check('EXAMPLE.COM.')->getData(true);
    // Every TLD on sale is Test here, so the store notice says so once and the checked result carries no tag of its own.
    same(0, storefrontDom($result['html'])->query('//li[@data-domains-result]//*[normalize-space(text()[1])="Test"]')->length, 'Checked result in an all-Test store has no Test tag');
    same('available', $result['status'], 'Canonical ordinary explicit false premium gets offer');
    expect(str_contains($result['html'], 'name="action" value="register"'), 'Offer is a neutral CSRF/form-key POST');
    foreach (['enom', 'namesilo', 'fingerprint', 'wholesale', 'server_id', 'account-'] as $secret) {
        expect(!str_contains(strtolower(json_encode($result)), $secret), 'No seller/financial identity in result: '.$secret);
    }
    foreach ([[true, true, 'premium'], [null, true, 'error'], [false, null, 'error'], [false, false, 'taken']] as [$premium, $available, $state]) {
        $reads->premium = $premium; $reads->available = $available;
        $data = $check('example.com')->getData(true);
        same($state, $data['status'], 'Premium/unavailable/unknown retained');
        // An answer that left out a flag is incomplete, not missing.
        if ($state === 'error') { expect(str_contains(html_entity_decode($data['html'], ENT_QUOTES), 'The registrar’s answer for this name was incomplete. Retry in a minute.'), 'Incomplete answer words'); }
    }
    $reads->premium = false; $reads->available = true;
    foreach (['xn--example.com', 'éxample.com', str_repeat('a', 64).'.com', 'sub.example.com', '<script>.com', ['com']] as $invalid) {
        same(422, $check($invalid)->getStatusCode(), 'Unsupported/IDN/long/malformed input has neutral error');
    }
    same('available', $check(placeholderComFixtureName((str_repeat('a',51).'-placeholder').'.com'))->getData(true)['status'], '63-char label works');
    foreach (['https://www.example.com/path', 'www.example.com', 'example.unoffered'] as $raw) {
        $data = $controller->search($req(['name' => $raw], 'GET'))->getData();
        same('example', $data['sld'], 'Approved pasted-name parsing'); expect(count($data['results']) === 1, 'Safe alternative ending');
    }
    same('The name can be at most 63 characters.', StorefrontController::parseName(str_repeat('a', 64))['error'], 'Approved long-label copy');
    expect($controller->search($req(['name' => 'example'], 'GET'))->getData()['results'][0]['testEnvironment'], 'D7 initial idle result carries test flag');
    expect($controller->search($req([], 'GET'))->getData()['testEnvironment'] === true, 'Test mode flag without seller identity');
    $transferState = (object) ['calls' => 0, 'fail' => false]; $transferBindings = storefrontTransferReader($transferState);

    // The Enom Check response supplies name-specific terms, independently of the ending's sparse [1,3] offers.
    $termWire = new class implements Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Transport {
        public int $min = 1, $max = 1, $calls = 0;
        public function send($environment, $command, #[SensitiveParameter] array $parameters,
            #[SensitiveParameter] string $uid, #[SensitiveParameter] string $token, int $timeoutMs): string
        {
            $this->calls++;
            return '<interface-response><Command>'.$command->value.'</Command><ErrCount>0</ErrCount><Done>true</Done><Domains><Domain><Name>terms-placeholder.com</Name><RRPCode>210</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP><Properties><MinRegYear>'.$this->min.'</MinRegYear><MaxRegYear>'.$this->max.'</MaxRegYear></Properties></Domain></Domains></interface-response>';
        }
    };
    $termRegistry = new Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
    $termRegistry->register('enom', ['token'], new class implements Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier {
        public function verify($environment, #[SensitiveParameter] array $credentials): string { return $credentials['token']; }
    }, static fn ($binding, $credentials) => new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver(
        new Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter($binding, $credentials['token'], 'synthetic', $termWire), ['com']));
    $termBindings = new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($termRegistry);
    $termEligibility = activeFixtureEligibility($termBindings, $clock, $offers);
    $termStore = activeFixtureStorefront($offers, $native, $termBindings, $termEligibility, $clock);
    foreach ([[1,1,[1]], [2,5,[3]], [4,5,[]]] as [$min,$max,$allowed]) {
        $termWire->min = $min; $termWire->max = $max; $before = $termWire->calls;
        $result = $termStore->check('terms-placeholder.com');
        same($allowed ? 'available' : 'held', $result['status'], 'Search reflects whether the name allows a sold term');
        same($allowed, array_keys($result['terms'] ?? []), 'Search offers exactly the name-specific intersection');
        same($allowed[0] ?? null, $result['term'] ?? null, 'Search selects the shortest allowed sold term');
        same($before + 1, $termWire->calls, 'Search uses one physical read for all terms');
        foreach ([1,3] as $years) {
            $selection = $offers->selection('com', 'register', $years);
            $identity = ['term-test', $min, $years];
            try {
                $token = $termEligibility->observe('terms-placeholder.com', $selection, $identity);
                expect(in_array($years, $allowed, true), 'Checkout admitted an unsupported name-specific term');
                same($years, $termEligibility->require($token, 'terms-placeholder.com', $identity)->term, 'Checkout receipt binds the offered term');
            } catch (\Paymenter\Extensions\Servers\Domains\Registration\Checkout\EligibilityUnconfirmed) {
                expect(!in_array($years, $allowed, true), 'Checkout refused an offered name-specific term');
            }
        }
    }

    // The transfer reader swaps only the provider driver; offers stay on the shared active fixture.
    $transferEligibility = activeFixtureEligibility($transferBindings, $clock, $offers, new TransferPrecheck(new Rdap(static fn () => ['status' => 503, 'body' => ''])));
    $transferController = new StorefrontController(activeFixtureStorefront($offers, $native, $transferBindings, $transferEligibility, $clock));
    fixtureTestTransfers($tlds[0]->server_id);
    $transfer = $transferController->check($req(['domain' => 'transfer-placeholder.com', '_request_key' => $key]))->getData(true);
    same('transferable', $transfer['status'], 'Controller requires independent ordinary transfer proof');
    expect(str_contains($transfer['html'], $store->offer('com', 'transfer', 1)['price']), 'Transfer result renders the admitted transfer price');
    same(2, $transferState->calls, 'One register plus one transfer synthetic read');
    expect(str_contains($transfer['html'], 'value="transfer"'), 'Verified transfer action offered');
    $transferState->fail = true;
    $failure = $transferController->check($req(['domain' => 'transfer-placeholder.com', '_request_key' => $key]));
    same(503, $failure->getStatusCode(), 'Provider exception becomes neutral failure');
    same(['status' => 'error', 'message' => 'Couldn’t check this name.'], $failure->getData(true), 'No captured vendor/account exception detail');
    // An expired session lock cannot replay an atomic one-use claim, even with the old session snapshot.
    $intent = $req(); $intentKey = FormKeys::issue($intent, 'order:replay-placeholder.com');
    $stale = $session->get('domains.form_keys'); $intent->merge(['_request_key' => $intentKey]);
    FormKeys::consume($intent, 'order:replay-placeholder.com'); $session->put('domains.form_keys', $stale);
    try { FormKeys::consume($intent, 'order:replay-placeholder.com'); expect(false, 'Concurrent stale session must not replay'); }
    catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { same(419, $e->getStatusCode(), 'Atomic claim remains after simulated slow read'); }
    // Actual reserved holding: strangers and guests get the exact same result and no read.
    // The environment boolean follows the public selected seller, never a reserved holding's account.
    $user = commerceUser(); $other = commerceUser(); $product = $native->product($tlds[0], 'register');
    $order = App\Models\Order::create(['user_id' => $user->id, 'currency_code' => 'USD', 'status' => 'pending']);
    // This retained reservation predates checkout; later cart assertions use genuine admission.
    $service = App\Models\Service::withoutEvents(fn()=>App\Models\Service::create(['order_id' => $order->id, 'user_id' => $user->id, 'product_id' => $product->id,
        'plan_id' => $product->plans()->where('billing_period', 1)->sole()->id, 'price' => 10, 'quantity' => 1, 'currency_code' => 'USD', 'status' => 'pending']));
    $domain = Domain::create(['domain' => 'private-placeholder.com', 'sld' => 'private-placeholder', 'tld' => 'com', 'reservation_name' => 'private-placeholder.com',
        'user_id' => $user->id, 'service_id' => $service->id, 'server_id' => $tlds[0]->server_id, 'registrar_key' => 'enom',
        'account_fingerprint' => $tlds[0]->account_fingerprint, 'authority_generation' => 1, 'status' => 'registration_pending']);
    $before = $reads->calls; $guest = $check('private-placeholder.com')->getData(true);
    same($guest, $controller->check($req(['domain' => 'private-placeholder.com', '_request_key' => $key], user: $other))->getData(true), 'Cross-owner/held record privacy');
    same($before, $reads->calls, 'Reservations never trigger provider lookup or disclose holding state');
    // A transfer check of a name in the customer's own account says so and links to its page; anyone else gets the reserved answer.
    require dirname(__DIR__).'/Domains/routes/owned.php'; app('router')->getRoutes()->refreshNameLookups();
    $transferCheck = static fn (?App\Models\User $actor) => $controller->check($req(['domain' => 'private-placeholder.com', 'mode' => 'transfer', '_request_key' => $key], user: $actor))->getData(true);
    $own = $transferCheck($user); $ownRow = storefrontDom($own['html']);
    same('in_account', $own['status'], 'Own domain transfer check answers In your account');
    same(['In your account', route('domains.domains.show', $domain->id)], [trim($ownRow->query('//*[contains(@class,"domains-result__status")]')->item(0)->textContent),
        $ownRow->query('//*[contains(@class,"domains-result__action")]//a[normalize-space()="Go to domain"]/@href')->item(0)?->value], 'Own domain transfer links to the domain page');
    $ownRegistration = $controller->check($req(['domain' => 'private-placeholder.com', '_request_key' => $key], user: $user))->getData(true);
    same('in_account', $ownRegistration['status'], 'Registration search recognizes the owner');
    $links = storefrontDom($ownRegistration['html'])->query('//li//a/@href');
    same([route('domains.domains.show', $domain->id)], array_map(static fn ($href) => $href->value, iterator_to_array($links)),
        'The registration result links only to the owned domain page');
    same($transferCheck(null), $transferCheck($other), 'Another customer gets the reserved transfer answer, as a guest does');
    same('transfer_refused', $transferCheck($other)['status'], 'Another customer cannot see the holding');
    same($before, $reads->calls, 'Own and reserved transfer checks need no registrar read');
    same(0, storefrontDom($guest['html'])->query('//li[@data-domains-result]//*[normalize-space(text()[1])="Test"]')->length, 'Reserved result follows the all-Test store: no tag of its own');
    // Change only the private holder environment: its existence must not affect a public test label.
    $holdingAccount = Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $tlds[1]->server_id)->firstOrFail();
    $holdingEnvironment = $holdingAccount->environment;
    Illuminate\Support\Facades\DB::table('domains_domains')->where('id', $domain->id)->update(['server_id' => $tlds[1]->server_id]);
    Illuminate\Support\Facades\DB::table('domains_accounts')->where('id', $holdingAccount->id)->update(['environment' => 'live']);
    same($guest, $check('private-placeholder.com')->getData(true), 'D7 private live holding cannot change public test result');
    Illuminate\Support\Facades\DB::table('domains_accounts')->where('id', $holdingAccount->id)->update(['environment' => $holdingEnvironment]);
    Illuminate\Support\Facades\DB::table('domains_domains')->where('id', $domain->id)->update(['server_id' => $tlds[0]->server_id]);
    // Actual native cart hook is explicitly booted only by this fixture.
    $admission = activeFixtureAdmission($native, $offers, $eligibility); $admission->boot();
    $cart = commerceCart($user); $orderKey = FormKeys::issue($req(), 'order:purchase-placeholder.com');
    $response = $controller->order($req(['domain' => 'purchase-placeholder.com', 'action' => 'register', 'term' => '3', 'quoted_total' => '2860', '_request_key' => $orderKey], user: $user));
    same(route('cart'), $response->getTargetUrl(), 'Neutral handoff reaches native cart');
    $cart = App\Models\Cart::where('user_id', $user->id)->latest('id')->firstOrFail();
    $item = $cart->items()->sole(); same('purchase-placeholder.com', $item->checkout_config['domain'], 'Native admitted name');
    expect(isset($item->checkout_config['domains_check']), 'Native eligibility receipt retained');
    same(3, $item->plan->billing_period, 'Only independently offered exact term selected');
    try { $controller->order($req(['domain' => 'purchase-placeholder.com', '_request_key' => $orderKey], user: $user)); expect(false, 'Order replay refused'); }
    catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { same(419, $e->getStatusCode(), 'Order replay requires new intent'); }
    $reads->premium = null; $failKey = FormKeys::issue($req(), 'order:unknown-placeholder.com');
    $response = $controller->order($req(['domain' => 'unknown-placeholder.com', 'action' => 'register', 'term' => '1', 'quoted_total' => '780', '_request_key' => $failKey], user: $user));
    same(302, $response->getStatusCode(), 'Native eligibility failure returns to search');
    same('We couldn’t confirm this name right now. Try again.', $session->get('domains_notice'), 'Unknown eligibility says the name could not be confirmed');
    same(1, $cart->items()->count(), 'Unknown cannot add a line'); $reads->premium = false;
    Illuminate\Support\Facades\Auth::logout(); Illuminate\Support\Once::flush();
    $guestKey = FormKeys::issue($req(), 'order:guest-placeholder.com');
    $response = $controller->order($req(['domain' => 'guest-placeholder.com', 'action' => 'register', 'term' => '1', 'quoted_total' => '780', '_request_key' => $guestKey], ip: '192.0.2.33'));
    same(route('cart'), $response->getTargetUrl(), 'Guest reaches native cart before authentication');
    $guestCart = App\Models\Cart::whereNull('user_id')->latest('id')->firstOrFail();
    expect(isset($guestCart->items()->sole()->checkout_config['domains_check']), 'Guest native cart retains admission receipt');
    $savedEndings = $store->endings(); $before = $reads->calls;
    $clock->instant = Price::where('action', 'renew')->firstOrFail()->fresh_until->toDateTimeImmutable();
    same([], $store->endings(), 'Expired costs and facts close new acquisition after display TTL');
    $holder=$fixturePorts->readOffers(new Paymenter\Extensions\Servers\Domains\Catalogue\Query(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$tlds[0]->server_id)->sole()),['com'],'renew'),Paymenter\Extensions\Servers\Domains\Catalogue\Context::Holder)[0];
    same('10.40',$holder->retail,'Expired acquisition evidence preserves contractual holder renewal retail');
    same($before, $reads->calls, 'Older display prices do not trigger provider reads'); $clock->instant = $now;
    foreach($tlds as $tld){storefrontCorruptCost($tld->server_id,'com',['register','transfer'],['total'=>'999.0000']);}
    same('held', $store->check('held-placeholder.com')['status'], 'Engine held terms have no offer');
    Illuminate\Support\Facades\Cache::flush();
    same([], $store->endings(), 'Fresh display renders no held retail');
    $clock->instant = $now->modify('+2 days'); same([], $store->endings(), 'Age never revives held prices'); $clock->instant = $now;
    // Explicit boundary protection, middleware and limiter short circuit.
    try { $controller->check($req(['domain' => 'example.com'])); expect(false, 'Missing form key refused'); }
    catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { same(419, $e->getStatusCode(), 'Session key required'); }
    $ipKey = 'domains.search.ip:'.hash('sha256', '192.0.2.99');
    RateLimiter::increment($ipKey, 60, 48);
    $before = $reads->calls;
    $limited = $controller->check($req(['domain' => 'example.com', '_request_key' => $key], ip: '192.0.2.99'));
    same(429, $limited->getStatusCode(), 'Per-IP rate limit'); expect($limited->headers->has('Retry-After'), 'Retry-After supplied');
    same($before, $reads->calls, 'Rate-limited requests make zero reads');
    same(200, $controller->check($req(['domain' => 'example.com', 'mode' => 'transfer', '_request_key' => $key], ip: '192.0.2.99'))->getStatusCode(), 'A full search quota leaves the transfer check');
    $userKey = 'domains.search.user:'.$user->id;
    RateLimiter::clear($userKey);
    RateLimiter::increment($userKey, 60, 59);
    same(200, $controller->check($req(['domain' => 'example.com', '_request_key' => $key], user: $user, ip: '192.0.2.99'))->getStatusCode(), 'A full guest quota leaves the customer their last search');
    same(48, RateLimiter::attempts($ipKey), 'A signed-in search does not spend guest quota');
    same(429, $controller->check($req(['domain' => 'example.com', '_request_key' => $key], user: $user, ip: '192.0.2.100'))->getStatusCode(), 'User budget spans IPs');
    RateLimiter::increment($userKey, 60, 10);
    $orderKey = FormKeys::issue($req(), 'order:example.com');
    $limitedOrder = $req(['domain' => 'example.com', 'action' => 'register', 'term' => '1', '_request_key' => $orderKey], user: $user);
    $response = $controller->order($limitedOrder);
    same(302, $response->getStatusCode(), 'Limited HTML order returns to search');
    same($orderKey, FormKeys::verify($limitedOrder, 'order:example.com'), 'Throttling preserves intent for retry');
    expect(str_contains($response->getTargetUrl(), '/domains/register'), 'Search is the recovery path');
    $orderRoute = Route::getRoutes()->getByName('domains.domains.order');
    expect(!in_array('auth', $orderRoute->gatherMiddleware(), true) && in_array('web', $orderRoute->gatherMiddleware(), true), 'Guest native cart uses web CSRF, as source registration did');
    $transferRoute=Route::getRoutes()->getByName('domains.domains.transfer');
    expect($transferRoute!==null&&!in_array('auth',$transferRoute->gatherMiddleware(),true),'Dedicated transfer entry is public and retains its own proof before ordering');
    // Exercise the native HTTP boundary (CSRF is normally bypassed in the testing environment).
    Illuminate\Support\Facades\Auth::logout(); app()->instance('env', 'production'); config(['app.debug' => false]);
    // Discard earlier controller-test intent keys so this kernel request has a fresh session.
    app('session')->driver()->flush();
    $kernel = app(Illuminate\Contracts\Http\Kernel::class);
    $before = $reads->calls;
    $csrf = $kernel->handle(Request::create('/domains/check', 'POST', ['domain' => 'example.com', '_request_key' => $key], server: ['HTTP_ACCEPT' => 'application/json']));
    same(419, $csrf->getStatusCode(), 'Native HTTP rejects missing CSRF before provider read');
    same($before, $reads->calls, 'Missing CSRF makes zero provider reads');
    // A bare FormKeys abort(419) renders an empty message, so status alone cannot prove CSRF ran.
    same(['message' => 'CSRF token mismatch.'], json_decode($csrf->getContent(), true), 'Native CSRF middleware caused the rejection');
    app()->instance('env', 'testing');
    $data = storefrontData(); $html = view('domains::search', $data)->render(); $dom = storefrontDom($html);
    same(7, $dom->query('//li[@data-domains-result]')->length, 'Real Blade renders every state');
    same(1, $dom->query('//li[@data-domains-result]//form[@method="POST"]')->length, 'Only the available typed name offers an action; a suggestion shows only when available');
    same(1, $dom->query('//input[@name="_token"]')->length, 'Offered forms contain native CSRF');
    same(1, $dom->query('//input[@name="_request_key"]')->length, 'Offered forms contain session keys');
    same((str_repeat('a',51).'-placeholder'), $dom->query('//li[@data-domains-result][1]//div[@class="domains-result__name"]/span[1]')->item(0)?->textContent, 'Real view keeps long names');
    $data['results'][0]['sld'] = '<img src=x onerror=alert(1)>';
    same(0, storefrontDom(view('domains::search', $data)->render())->query('//img')->length, 'Names are escaped');
    $pricing = view('domains::pricing', ['rows' => $data['endings'], 'guest' => true, 'testEnvironment' => false])->render();
    same(3, storefrontDom($pricing)->query('//tbody/tr')->length, 'Selected seller pricing table renders');
    foreach (['1 or 3 years', '1 to 10 years', '1 year'] as $terms) { expect(str_contains($pricing, $terms), 'Approved exact term list: '.$terms); }
    same(1, $dom->query('//*[@aria-live="polite"]')->length, 'One aggregate search announcement');
    same(0, $dom->query('//li[@data-domains-result]//*[@role="status"]')->length, 'No noisy per-result live regions');
    $data['endings'] = []; $data['results'] = [];
    expect(str_contains(view('domains::search', $data)->render(), 'Domain registration isn’t available right now. Please check back later.'), 'Closed storefront view');
    same('$9,999,999,999.99', \Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge('9999999999.99'), 'Exact large-money display');
    // FU-D-money-negative: a refund or credit is negative. The sign goes in front of the dollar sign and never reaches the price rules.
    same(['-$10.99', '-$1,234.50', '-$0.07', '$0.00'], [\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge('-10.99'), \Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge('-1234.5'), \Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge('-0.07'), \Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge('-0.00')], 'Refund amounts read -$10.99');
    require __DIR__.'/Support/customer-polish-views.php';
     echo "Dormant storefront native controller, DOM states, privacy and budget checks passed.\n";
};
// One search request; a NameSilo seller answers its names in one list call.
$cases['search-list'] = static function () use (&$store, &$offers, &$native, &$bindings, &$clock, &$seller, &$tlds, &$wire, &$calls, &$reply, &$environment, &$context, &$request, &$apiKey, &$timeoutMs, &$registry, &$binding, &$controller, &$session, &$search, &$names, &$response, &$ending, &$rows, &$index, &$key, &$order, &$limit, &$after, &$counted, &$fixturePorts, &$free, &$endings, &$tiles, &$row, &$asked, &$offer, &$taken, &$three): void {
    extract(commerceFixture(true));
    $store = activeFixtureStorefront($offers, $native, $bindings, activeFixtureEligibility($bindings, $clock, $offers), $clock);
    $seller = AccountBindings::binding(Account::where('server_id', $tlds[1]->server_id)->sole());
    same('namesilo', $seller->registrarKey, 'The fixture has a NameSilo account');
    storefrontCatalogueFixture(compact('bindings', 'prices', 'native', 'now', 'fixturePorts', 'fixtureClock'), ['net', 'org', 'io', 'co'], [1], $seller);
    Illuminate\Support\Facades\Cache::flush();
    $wire = new class implements DeadlineTransport {
        public array $calls = []; public array $reply = [];
        public function send(WireEnvironment $environment, WireContext $context, RegistrarRequest $request, string $apiKey): TransportResponse
        { throw new LogicException('Reads use their deadline.'); }
        public function sendWithin(WireEnvironment $environment, WireContext $context, RegistrarRequest $request, string $apiKey, int $timeoutMs): TransportResponse
        {
            $this->calls[] = [$request->command, $request->parameters()];
            return new TransportResponse(200, json_encode(['request' => ['operation' => $request->command], 'reply' => ['code' => 300, 'detail' => 'success'] + $this->reply]));
        }
    };
    $registry = (new ReflectionProperty($bindings, 'registry'))->getValue($bindings);
    $registry->registerBoundReader($seller, static fn ($binding) => new Driver(new Client($binding, 'synthetic-key', $wire), [], $clock));
    storefrontViews(); $controller = new StorefrontController($store); $session = app('request')->session();
    $search = static function (array $names) use ($controller, $session): array {
        $request = Request::create('/domains/check', 'POST', ['names' => $names], server: ['REMOTE_ADDR' => '192.0.2.41']);
        $request->setLaravelSession($session); $request->request->set('_request_key', FormKeys::issue($request, 'search'));
        $response = $controller->check($request);
        same(200, $response->getStatusCode(), 'A search with names left in the guest quota is admitted');
        return $response->getData(true)['rows'];
    };
    $names = [['domain' => 'example.com'], ...array_map(static fn ($ending) => ['domain' => 'example.'.$ending, 'tile' => 1], ['net', 'org', 'io'])];
    // The reply leaves out .io: only that name is unchecked.
    $wire->reply = ['available' => [['domain' => 'example.net', 'price' => '9.99', 'premium' => 0, 'duration' => 1],
        ['domain' => 'example.org', 'price' => '9.99', 'premium' => 0, 'duration' => 1]]];
    $rows = $search($names);
    same([['checkRegisterAvailability', ['domains' => 'example.net,example.org,example.io']]], $wire->calls,
        'The NameSilo seller answers its three names in one call');
    same(['available', 'available', 'available', 'error'], array_column($rows, 'status'), 'Each name keeps its own answer; a missing row is unchecked');
    foreach (['net' => 1, 'org' => 2] as $ending => $index) {
        $key = storefrontDom($rows[$index]['html'])->evaluate('string(//input[@name="_request_key"]/@value)');
        $order = Request::create('/domains/order', 'POST', ['domain' => 'example.'.$ending, '_request_key' => $key]); $order->setLaravelSession($session);
        same($key, FormKeys::verify($order, 'order:example.'.$ending), 'The Add button of .'.$ending.' carries a key the session accepts');
    }
    // A row naming a domain that was not asked for makes the whole reply untrustworthy: every name stays unchecked, never taken.
    $wire->calls = []; $wire->reply['unavailable'] = [['domain' => 'unasked.test']];
    same(['available', 'error', 'error', 'error'], array_column($search($names), 'status'), 'An unattributable row leaves the group unchecked');
    same(1, count($wire->calls), 'Still one call');
    // The per-minute limit counts registrar requests: one for the .com name, and one for all the names of the NameSilo seller.
    $limit = 'domains.search.ip:'.hash('sha256', '192.0.2.41');
    $wire->reply = ['available' => array_map(static fn ($ending) => ['domain' => 'example.'.$ending, 'price' => '9.99', 'premium' => 0, 'duration' => 1], ['net', 'org', 'io'])];
    $after = static function (int $counted) use ($limit, $wire, $search, $names): array {
        Illuminate\Support\Facades\RateLimiter::clear($limit); Illuminate\Support\Facades\RateLimiter::increment($limit, 60, $counted);
        $wire->calls = []; $rows = $search($names);
        return [array_column($rows, 'status'), count($wire->calls), Illuminate\Support\Facades\RateLimiter::attempts($limit)];
    };
    same([array_fill(0, 4, 'available'), 1, 48], $after(46), 'Room for two requests checks all four names');
    same([['available', 'error', 'error', 'error'], 0, 48], $after(47),
        'Room for one request checks the first name and refuses the rest, unread');
    Illuminate\Support\Facades\RateLimiter::clear($limit);
    // OTE lists taken registration names as strings, without prices or premium flags.
    activeFixtureSeller($fixturePorts, 'com', (int) SalesPolicy::where('tld', 'com')->value('revision'), $seller->serverId, true, false);
    $wire->reply = ['unavailable' => ['example.com', 'example.net']];
    $rows = $search([['domain' => 'example.com'], ['domain' => 'example.net', 'tile' => 1]]);
    same(['taken', 'taken'], array_column($rows, 'status'), 'A registered .com and its suggested alternative are taken');
    // A taken name gives its card to the first available suggestion in the saved order, .co last, and keeps its way to a transfer.
    activeFixtureSeller($fixturePorts, 'com', (int) SalesPolicy::where('tld', 'com')->value('revision'), $seller->serverId, true, true);
    $free = static fn (string ...$endings): array => array_map(static fn ($ending) => ['domain' => 'example.'.$ending, 'price' => '9.99', 'premium' => 0, 'duration' => 1], $endings);
    $wire->reply = ['unavailable' => ['example.com', 'example.net'], 'available' => $free('co', 'org', 'io')];
    $tiles = static fn (string ...$endings): array => array_map(static fn ($ending) => ['domain' => 'example.'.$ending, 'tile' => 1], $endings);
    $rows = $search([['domain' => 'example.com'], ...$tiles('co', 'net', 'org', 'io')]);
    same([['org'], ['taken', 'available', 'taken', 'available', 'available']], [array_values(array_map(static fn ($row) => substr($row['html'] ? storefrontDom($row['html'])->evaluate('string(//li/@data-domain)') : '', 8),
        array_filter($rows, static fn ($row) => $row['offer'] ?? false))), array_column($rows, 'status')], 'The offer is .org, not .co');
    [$asked, $offer, $taken] = array_map(static fn ($index) => storefrontDom($rows[$index]['html']), [0, 3, 2]);
    same([route('domains.domains.transfer', ['name' => 'example', 'tld' => 'com']), 0], [$asked->evaluate('string(//a/@href)'), $asked->query('//form')->length], 'The typed name links to its transfer and sells nothing');
    same(['Add example.org', 'example.org', '1'], [trim($offer->evaluate('string(//button[@type="submit"])')), $offer->evaluate('string(//input[@name="domain"]/@value)'),
        $offer->evaluate('string(//input[@name="term"]/@value)')], 'The button names the offered name it adds');
    same(['Taken', 0], [trim($taken->evaluate('string(//li//*[contains(@class, "domains-status")])')), $taken->query('//form|//button')->length], 'A taken suggestion says so and can’t be ordered');
    $wire->reply = ['unavailable' => ['example.com'], 'available' => ['domain' => $free('co')[0]]];
    $rows = $search([['domain' => 'example.com'], ...$tiles('co')]);
    same([['taken', 'available'], []], [array_column($rows, 'status'), array_column($rows, 'offer')], 'With only .co available the typed name keeps its card');
    $wire->reply = ['available' => $free('co', 'org')];
    same([['available', null], ['available', null]], array_map(static fn ($row) => [$row['status'], $row['offer'] ?? null], $search($tiles('co', 'org'))), 'A retried suggestion takes no card');
    // Recorded 2026-12-22: exactly one free name comes wrapped in domain, and several invalid names come as strings.
    $wire->reply = ['available' => ['domain' => ['domain' => 'example.com', 'price' => 6.99, 'renew' => 8.99, 'premium' => 0, 'duration' => 1]], 'unavailable' => ['example.net', 'example.org']];
    $three = [['domain' => 'example.com'], ['domain' => 'example.net', 'tile' => 1], ['domain' => 'example.org', 'tile' => 1]];
    same(['available', 'taken', 'taken'], array_column($search($three), 'status'), 'One free name of three keeps every answer');
    $wire->reply = ['available' => ['domain' => ['domain' => 'example.com', 'price' => 6.99, 'renew' => 8.99, 'premium' => 0, 'duration' => 1]], 'invalid' => ['example.net', 'example.org']];
    same('available', $search($three)[0]['status'], 'Two invalid names leave the free one readable');
     echo "One search request and the NameSilo list call passed.\n";
};
// Native rows, guarded historical corruption and SQL growth need the installed catalogue fixture.
$cases['catalogue-integrity'] = static function () use (&$eligibility, &$bindings, &$clock, &$offers, &$store, &$native, &$shop, &$fails, &$logs, &$sql, &$values, &$entry, &$session, &$visit, &$method, &$input, &$request, &$typed, &$search, &$again, &$mode): void {
    // The corruption matrix arranges its own second Enom account; no assertion uses NameSilo.
    extract(commerceFixture(true,registrars:['enom']));
    $eligibility=activeFixtureEligibility($bindings,$clock, $offers,new TransferPrecheck(new Rdap(static fn()=>['status'=>503,'body'=>''])));
    $store=activeFixtureStorefront($offers, $native,$bindings,$eligibility,$clock);
    // A failed price read is not an empty shop: it shows nothing to buy, is logged once and is read again at the next visit.
    $shop=array_column($store->endings(),'tld');expect($shop!==[],'Fixture sells TLDs');
    $fails=null;$logs=[];Illuminate\Support\Facades\DB::connection()->beforeExecuting(static function(string $sql,array $values=[])use(&$fails):void{if($fails!==null&&(str_contains($sql,$fails)||in_array($fails,$values,true))){throw new PDOException('Synthetic private failure');}});
    Illuminate\Support\Facades\Log::listen(static function($entry)use(&$logs):void{if($entry->message==='Domains price list unavailable.'){$logs[]=$entry->context;}});
    // Nor is it a TLD we don't take: neither page, nor a check from a page opened earlier, says so.
    require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';storefrontViews();$session=app('request')->session();
    $visit=static function(string $method,array $input=[])use($session):Request{$request=Request::create('/domains',$method,$input);$request->setLaravelSession($session);return $request;};
    $typed=$visit('GET',['name'=>'example.com']);$search=new StorefrontController($store);
    // The prices themselves, then the saved key every sale checks.
    foreach(['from "domains_prices"',SettingsInventory::CREDENTIALS] as $fails){Illuminate\Support\Facades\Cache::flush();
        foreach(range(1,2) as $again){same([],$store->endings(),'A failed read offers nothing');}
        same([null,null],[$search->search($typed)->getData()['notice'],(new OwnedTransferController($store))->show($typed)->getData()['error']],'The pages name no TLD as refused');
        foreach(['transfer','register'] as $mode){same('error',$search->check($visit('POST',['domain'=>'example.com','mode'=>$mode,'_request_key'=>FormKeys::issue($typed,'search')]))->getData(true)['status'],'A '.$mode.' check says it could not check');}
        $fails=null;same($shop,array_column($store->endings(),'tld'),'The next visit reads the prices again');
    }
    same([PDOException::class,PDOException::class],array_column($logs,'exception_class'),'One log line a failure names the cause');expect(!str_contains(json_encode($logs),'Synthetic private'),'The error message stays out of the log');
    storefrontCorruptionChecks(compact('bindings', 'prices', 'native', 'now', 'reads', 'fixturePorts', 'fixtureClock', 'offers'), $store);
    echo "Native storefront catalogue corruption checks passed.\n";
};
// Native rows, guarded historical corruption and SQL growth need the installed catalogue fixture.
$cases['query-parity'] = static function () use (&$eligibility, &$bindings, &$clock, &$offers, &$store, &$native): void {
    // Parity and mutation cases use the base and a separate synthetic Enom account.
    extract(commerceFixture(true,registrars:['enom']));
    $eligibility=activeFixtureEligibility($bindings,$clock, $offers,new TransferPrecheck(new Rdap(static fn()=>['status'=>503,'body'=>''])));
    $store=activeFixtureStorefront($offers, $native,$bindings,$eligibility,$clock);
    storefrontQueryChecks(compact('bindings', 'prices', 'native', 'now', 'reads', 'fixturePorts', 'fixtureClock', 'offers'), $store);
    echo "Native storefront catalogue parity and query checks passed.\n";
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
