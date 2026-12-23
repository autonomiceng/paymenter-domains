<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. One search request; a NameSilo seller answers its names in one list call.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/storefront.php';
require __DIR__.'/Support/storefront-catalogue.php';
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Models\{Account, SalesPolicy};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Client, Driver};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{DeadlineTransport, Environment as WireEnvironment, RegistrarRequest,
    RequestContext as WireContext, TransportResponse};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
require dirname(__DIR__).'/Domains/routes/web.php';
extract(commerceFixture(true));
$store = activeFixtureStorefront($offers, $native, $bindings, activeFixtureEligibility($bindings, $clock, $offers), $clock);
$seller = AccountBindings::binding(Account::where('server_id', $tlds[1]->server_id)->sole());
same('namesilo', $seller->registrarKey, 'The fixture has a NameSilo account');
storefrontCatalogueFixture(compact('bindings', 'prices', 'native', 'now', 'fixturePorts', 'fixtureClock'), ['net', 'org', 'io'], [1], $seller);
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
// OTE lists taken registration names as strings, without prices or premium flags.
activeFixtureSeller($fixturePorts, 'com', (int) SalesPolicy::where('tld', 'com')->value('revision'), $seller->serverId, true, false);
$wire->reply = ['unavailable' => ['example.com', 'example.net']];
$rows = $search([['domain' => 'example.com'], ['domain' => 'example.net', 'tile' => 1]]);
same(['taken', 'taken'], array_column($rows, 'status'), 'A registered .com and its suggested alternative are taken');
// Recorded 2026-12-22: exactly one free name comes wrapped in domain, and several invalid names come as strings.
$wire->reply = ['available' => ['domain' => ['domain' => 'example.com', 'price' => 6.99, 'renew' => 8.99, 'premium' => 0, 'duration' => 1]], 'unavailable' => ['example.net', 'example.org']];
$three = [['domain' => 'example.com'], ['domain' => 'example.net', 'tile' => 1], ['domain' => 'example.org', 'tile' => 1]];
same(['available', 'taken', 'taken'], array_column($search($three), 'status'), 'One free name of three keeps every answer');
$wire->reply = ['available' => ['domain' => ['domain' => 'example.com', 'price' => 6.99, 'renew' => 8.99, 'premium' => 0, 'duration' => 1]], 'invalid' => ['example.net', 'example.org']];
same('available', $search($three)[0]['status'], 'Two invalid names leave the free one readable');
// The per-minute search limit has room for 5 of 12 names: the first 5 in page order are checked, the rest refused.
$limit = 'domains.search.ip:'.hash('sha256', '192.0.2.41');
Illuminate\Support\Facades\RateLimiter::clear($limit); Illuminate\Support\Facades\RateLimiter::increment($limit, 60, 43);
$budget = array_map(static fn ($i) => 'budget-'.$i.'-placeholder.'.['net', 'org', 'io'][$i % 3], range(0, 11));
$wire->calls = []; $wire->reply = ['available' => array_map(static fn ($name) => ['domain' => $name, 'price' => '9.99', 'premium' => 0, 'duration' => 1], array_slice($budget, 0, 5))];
$rows = $search(array_map(static fn ($name) => ['domain' => $name], $budget));
same([['checkRegisterAvailability', ['domains' => implode(',', array_slice($budget, 0, 5))]]], $wire->calls, 'Only the 5 admitted names are read');
same([...array_fill(0, 5, 'available'), ...array_fill(0, 7, 'error')], array_column($rows, 'status'), 'The first 5 are checked');
same(array_fill(0, 7, 'Too many searches. Wait a minute, then retry.'), array_column(array_slice($rows, 5), 'message'), 'The rest get the search limit refusal');
$nativeSuccessful = true; echo "One search request and the NameSilo list call passed.\n";
