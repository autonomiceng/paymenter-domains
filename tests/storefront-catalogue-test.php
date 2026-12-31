<?php
// Storefront catalogue: the search list, catalogue integrity and query parity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/storefront.php';
require __DIR__.'/Support/storefront-catalogue.php';
require dirname(__DIR__).'/Domains/routes/web.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/storefront-reader.php';
require __DIR__.'/Support/storefront-queries.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedTransferController;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Models\SalesPolicy;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\DeadlineTransport;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment as WireEnvironment;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\RegistrarRequest;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\RequestContext as WireContext;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\TransportResponse;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Client;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Driver;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
$cases = [];
// One search request; a NameSilo seller answers its names in one list call.
$cases['search-list'] = static function () use (&$store, &$offers, &$native, &$bindings, &$clock, &$seller, &$tlds, &$wire, &$calls, &$reply, &$environment, &$context, &$request, &$apiKey, &$timeoutMs, &$registry, &$binding, &$controller, &$session, &$search, &$names, &$response, &$ending, &$rows, &$index, &$key, &$order, &$limit, &$after, &$counted, &$fixturePorts, &$free, &$endings, &$tiles, &$row, &$asked, &$offer, &$taken, &$three): void {
    extract(commerceFixture(true));
    $store = activeFixtureStorefront($offers, $native, $bindings, activeFixtureEligibility($bindings, $clock, $offers), $clock);
    $seller = AccountBindings::binding(Account::where('server_id', $tlds[1]->server_id)->sole());
    same('namesilo', $seller->registrarKey, 'The fixture has a NameSilo account');
    storefrontCatalogueFixture(compact('bindings', 'prices', 'native', 'now', 'fixturePorts', 'fixtureClock'), ['net', 'org', 'io', 'co'], [1], $seller);
    Illuminate\Support\Facades\Cache::flush();
    $wire = new class implements DeadlineTransport {
        public array $calls = []; public array $reply = []; public ?Closure $during = null;
        public function send(WireEnvironment $environment, WireContext $context, RegistrarRequest $request, string $apiKey): TransportResponse
        { throw new LogicException('Reads use their deadline.'); }
        public function sendWithin(WireEnvironment $environment, WireContext $context, RegistrarRequest $request, string $apiKey, int $timeoutMs): TransportResponse
        {
            if ($this->during) { ($this->during)(); }
            $this->calls[] = [$request->command, $request->parameters()];
            return new TransportResponse(200, json_encode(['request' => ['operation' => $request->command], 'reply' => ['code' => 300, 'detail' => 'success'] + $this->reply]));
        }
    };
    $registry = (new ReflectionProperty($bindings, 'registry'))->getValue($bindings);
    $registry->registerBoundReader($seller, static fn ($binding) => new Driver(new Client($binding, 'synthetic-key', $wire), [], $clock));
    storefrontViews(); $controller = new StorefrontController($store); $session = app('request')->session();
    $search = static function (array $names, bool $kept = false) use ($controller, $session, $store): array {
        // Each search here sets its own registrar reply, so only the ones about kept answers may use them.
        if (!$kept) { foreach ($names as $row) { $store->forgetAnswer($row['domain']); } }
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
    storefrontAvailableEnom($bindings, AccountBindings::binding(Account::where('server_id', $tlds[0]->server_id)->sole()));
    // The per-minute limit counts registrar requests: one for the .com name, and one for all the names of the NameSilo seller.
    $limit = 'domains.search.ip:'.hash('sha256', '192.0.2.41');
    $wire->reply = ['available' => array_map(static fn ($ending) => ['domain' => 'example.'.$ending, 'price' => '9.99', 'premium' => 0, 'duration' => 1], ['net', 'org', 'io'])];
    $after = static function (int $counted) use ($limit, $wire, $search, $names): array {
        Illuminate\Support\Facades\RateLimiter::clear($limit); Illuminate\Support\Facades\RateLimiter::increment($limit, 60, $counted);
        $wire->calls = []; $rows = $search($names);
        return [array_column($rows, 'status'), count($wire->calls), Illuminate\Support\Facades\RateLimiter::attempts($limit)];
    };
    same([array_fill(0, 4, 'available'), 1, 48], $after(46), 'Room for two requests checks all four names');
    same([['available', 'busy', 'busy', 'busy'], 0, 48], $after(47),
        'Room for one request checks the first name and refuses the rest, unread');
    Illuminate\Support\Facades\RateLimiter::clear($limit);
    // A batched lookup refused before the wire leaves the slot free for another search.
    $wire->during = static fn () => throw new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\CallRefused(1000);
    $search([['domain'=>'example.net'], ['domain'=>'example.org','tile'=>1]]);
    same(0, \Illuminate\Support\Facades\RateLimiter::attempts($limit), 'A definitely unsent list returns its visitor slot');
    $wire->during = null;
    // A day's limit stops a visitor who keeps to the minute's, whichever address of their IPv6 network they use.
    $day = static fn (string $ip): string => 'domains.day.ip:'.hash('sha256', $ip);
    $from = static function (string $ip) use ($controller, $session, $store, $names): array {
        $request = Request::create('/domains/check', 'POST', ['names' => [$names[1]]], server: ['REMOTE_ADDR' => $ip]);
        $request->setLaravelSession($session); $request->request->set('_request_key', FormKeys::issue($request, 'search'));
        $store->forgetAnswer('example.net'); $response = $controller->check($request);
        return [$response->getStatusCode(), (int) $response->headers->get('Retry-After') > 3600, $response->getData(true)['message'] ?? null];
    };
    // With the minute used up too, the answer names the day: it ends last.
    Illuminate\Support\Facades\RateLimiter::increment($day('2001:db8:1:2::'), 86400, 800); Illuminate\Support\Facades\RateLimiter::increment(str_replace('.day.', '.search.', $day('2001:db8:1:2::')), 60, 48);
    same([[429, true, Storefront::LIMIT_REACHED], [429, true, Storefront::LIMIT_REACHED], [200, false, null]], array_map($from, ['2001:db8:1:2::9', '2001:db8:1:2:ffff::1', '2001:db8:1:3::9']),
        'One network shares its day; the next network still searches');
    // A second search within five minutes asks no registrar and spends none of the visitor's searches.
    $rows = $search($names); $wire->calls = [];
    Illuminate\Support\Facades\RateLimiter::clear($limit);
    $again = $search($names, kept: true);
    same([array_column($rows, 'status'), [], 0], [array_column($again, 'status'), $wire->calls, Illuminate\Support\Facades\RateLimiter::attempts($limit)],
        'A repeated search answers the same without a registrar request, uncounted');
    // An answer the registrar never gave is asked again.
    $wire->reply = ['available' => $wire->reply['available'], 'unavailable' => [['domain' => 'unasked.test']]];
    same(['available', 'error', 'error', 'error'], array_column($search($names), 'status'), 'The group stays unchecked');
    $wire->calls = []; $wire->reply = ['available' => $wire->reply['available']];
    same([['available', 'available', 'available', 'available'], 1], [array_column($search($names, kept: true), 'status'), count($wire->calls)], 'An error is not kept');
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
    same(['example.org', '1'], [$offer->evaluate('string(//input[@name="domain"]/@value)'),
        $offer->evaluate('string(//input[@name="term"]/@value)')], 'The card adds the offered name for its first year');
    same(0, $taken->query('//form|//button')->length, 'A taken suggestion can’t be ordered');
    $wire->reply = ['unavailable' => ['example.com'], 'available' => ['domain' => $free('co')[0]]];
    $rows = $search([['domain' => 'example.com'], ...$tiles('co')]);
    same([['taken', 'available'], []], [array_column($rows, 'status'), array_column($rows, 'offer')], 'With only .co available the typed name keeps its card');
    $wire->reply = ['available' => $free('co', 'org')];
    same([['available', null], ['available', null]], array_map(static fn ($row) => [$row['status'], $row['offer'] ?? null], $search($tiles('co', 'org'))), 'A retried suggestion takes no card');
    // Recorded 2026-12-22: exactly one free name comes wrapped in domain, and several invalid names come as strings.
    $wire->reply = ['available' => ['domain' => ['domain' => 'example.com', 'price' => 6.99, 'renew' => 8.99, 'premium' => 0, 'duration' => 1]], 'unavailable' => ['example.net', 'example.org']];
    $three = [['domain' => 'example.com'], ['domain' => 'example.net', 'tile' => 1], ['domain' => 'example.org', 'tile' => 1]];
    same(['available', 'taken', 'taken'], array_column($search($three), 'status'), 'shop.search: One free name of three keeps every answer');
    $wire->reply = ['available' => ['domain' => ['domain' => 'example.com', 'price' => 6.99, 'renew' => 8.99, 'premium' => 0, 'duration' => 1]], 'invalid' => ['example.net', 'example.org']];
    same('available', $search($three)[0]['status'], 'Two invalid names leave the free one readable');
    // A second account sells .io live, so the store is mixed and a test .com says so in its one-line answer too.
    SalesPolicy::where('tld', 'io')->toBase()->update(['server_id' => $tlds[0]->server_id]);
    Account::where('server_id', $tlds[0]->server_id)->toBase()->update(['environment' => 'live']);
    same('some', $store->testMode(), 'The store sells through a test and a live account');
    $wire->reply = ['unavailable' => ['example.com'], 'available' => $free('org', 'net')];
    $asked = $search([['domain' => 'example.com'], ...$tiles('org', 'net')])[0]['html'];
    $answer = storefrontDom($asked)->query('//li[@data-domains-result][@data-domain="example.com"][@data-state="taken"]')->item(0);
    expect(str_contains($answer?->textContent ?? '', 'Test'), 'The typed name keeps its Test mark');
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
