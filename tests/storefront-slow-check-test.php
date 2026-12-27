<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Real account leases, offline registrar wire.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/storefront.php';
require __DIR__.'/Support/storefront-catalogue.php';
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget, CallReservations};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
require dirname(__DIR__).'/Domains/routes/web.php';
extract(commerceFixture(true));
$eligibility = activeFixtureEligibility($bindings, $clock, $offers);
$store = new class($native, $bindings, $eligibility, $clock) extends Storefront {
    public \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers $fixtureOffers;
    protected function catalogue(): ?\Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers { return $this->fixtureOffers; }
    protected function waitForRead(): void {}
};
$store->fixtureOffers = $offers;
app()->instance(Runtime::class, new Runtime);
app()->instance(ReadLimiter::class, $budget = new AccountReadBudget($clock));
$b = AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $tlds[0]->server_id)->sole());
// Each synthetic Check takes $seconds on the shared clock, as a slow registrar answer does. Inside a search group a
// Check stays in flight until the group has started the others it may run beside ($wire counts and can fail one).
$seconds = 0; $wire = ['sent' => 0, 'flying' => 0, 'most' => 0, 'fail' => 0];
$registry = (new ReflectionProperty($bindings, 'registry'))->getValue($bindings);
$disposition = Paymenter\Extensions\Servers\Domains\Data\Disposition::Accepted;
$registry->registerBoundReader($b, static function ($binding, $credentials) use (&$seconds, &$disposition, &$wire, $clock) {
    $driver = new Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar($binding,
        new Paymenter\Extensions\Servers\Domains\Data\Capabilities($binding, []),
        new Paymenter\Extensions\Servers\Domains\Data\DriverResult($binding,
            $disposition,
            Paymenter\Extensions\Servers\Domains\Data\SendState::Sent,
            $disposition === Paymenter\Extensions\Servers\Domains\Data\Disposition::Accepted
                ? Paymenter\Extensions\Servers\Domains\Data\ResultReason::Acknowledged : Paymenter\Extensions\Servers\Domains\Data\ResultReason::Unresolved,
            new Paymenter\Extensions\Servers\Domains\Data\Evidence(premium: false, available: true)));
    $driver->beforeRead = static function ($method, $ctx) use (&$seconds, &$wire, $clock) {
        $ctx->withinClaimedWire($ctx->binding, static function () use (&$seconds, &$wire, $clock, $ctx) {
            if ($wire['book'] ?? false) { (new CallReservations(new TestReservationPolicy, Environment::Test))->reserve($ctx->binding, CallReservations::consumer()); }
            if (++$wire['sent'] === $wire['fail']) { throw new RuntimeException('Synthetic transport failure.'); }
            if (Fiber::getCurrent()) { $wire['most'] = max($wire['most'], ++$wire['flying']); Fiber::suspend(); $wire['flying']--; }
            $clock->instant = $clock->instant->modify('+'.(is_array($seconds) ? array_shift($seconds) : $seconds).' seconds');
        });
    };
    return $driver;
});
// The demo's Enom TEST Checks that failed were cut off 10 seconds after sending; good ones took 3 to 4 seconds.
$seconds = 12;
try { $status = $store->check('slow-placeholder.com')['status']; } catch (Throwable $e) { $status = 'refused: '.$e->getMessage(); }
same('available', $status, 'A Check that answers after 12 seconds still finds the name available');
// The search allows 20 seconds in all: an answer just inside counts. Past it the wire refuses the late answer, and the
// check request fails with the reply covered below.
foreach ([19 => 'available', 21 => 'refused: Registrar request deadline reached.'] as $seconds => $expected) {
    try { $status = $store->check('slow-'.$seconds.'-placeholder.com')['status']; } catch (Throwable $e) { $status = 'refused: '.$e->getMessage(); }
    same($expected, $status, 'A Check that answers after '.$seconds.' seconds');
}
// A Check cut off by the deadline comes back unknown from the transport; the row says why and what to do next.
$seconds = 0; $disposition = Paymenter\Extensions\Servers\Domains\Data\Disposition::Unknown;
config(['settings.tickets_disabled' => true, 'domains.support_url' => 'https://support.example.test/help']);
storefrontViews(); $controller = new StorefrontController($store);
$r = Request::create('/domains/check', 'POST', ['domain' => 'late-placeholder.com']);
$r->setLaravelSession(app('request')->session());
$r->request->set('_request_key', FormKeys::issue($r, 'search'));
$data = $controller->check($r)->getData(true);
same('error', $data['status'], 'A late answer is a failed check');
expect(str_contains($data['html'], 'Couldn’t check'), 'The row says it could not check');
expect(str_contains($data['html'], 'We couldn’t get an answer from the registrar for this name. Retry in a minute.'), 'The row gives the reason and the next step');
expect(str_contains($data['html'], 'https://support.example.test/help'), 'The row links to support');
expect(str_contains($data['html'], 'data-domains-retry'), 'shop.retry: The row keeps Retry');
// When the check request itself fails, the page gives the same reason and support link.
$script = file_get_contents(dirname(__DIR__).'/Domains/resources/views/partials/client-script.blade.php');
expect(str_contains($script, ": 'We couldn’t check this name right now. Retry in a minute.'"), 'A failed request names the next step');
expect(str_contains(file_get_contents(dirname(__DIR__).'/Domains/resources/views/search.blade.php'), 'data-support-url='), 'The search list carries the support link');
// One search request (a list of $seconds delays its reads in order): a row that answered in time keeps its answer and
// Add button while a later row runs past the deadline.
$seconds = [2, 25]; $disposition = Paymenter\Extensions\Servers\Domains\Data\Disposition::Accepted;
$r = Request::create('/domains/check', 'POST', ['names' => [['domain' => 'early-placeholder.com'], ['domain' => 'later-placeholder.com', 'tile' => 1]]]);
$r->setLaravelSession(app('request')->session()); $r->request->set('_request_key', FormKeys::issue($r, 'search'));
$rows = $controller->check($r)->getData(true)['rows'];
same(['available', 'error'], array_column($rows, 'status'), 'The early answer stays available; only the late row is unchecked');
$dom = storefrontDom($rows[0]['html']);
same(1, $dom->query('//button[@data-register-order]')->length, 'The early row keeps its Add button');
$order = Request::create('/domains/order', 'POST', ['domain' => 'early-placeholder.com', '_request_key' => $dom->evaluate('string(//input[@name="_request_key"]/@value)')]);
$order->setLaravelSession(app('request')->session()); FormKeys::verify($order, 'order:early-placeholder.com');
// A 12-name search on one Enom account: at most 6 Checks in flight, every wire counted in the account's minute, the
// failed one too, and that failure leaves only its own row unchecked.
storefrontCatalogueFixture(compact('bindings', 'prices', 'native', 'now', 'fixturePorts', 'fixtureClock'), ['net', 'org'], [1, 3], $b);
Illuminate\Support\Facades\Cache::flush();
$search = static function (array $names) use ($controller): array {
    $r = Request::create('/domains/check', 'POST', ['names' => $names]); $r->setLaravelSession(app('request')->session());
    $r->request->set('_request_key', FormKeys::issue($r, 'search')); return $controller->check($r)->getData(true)['rows'];
};
$used = static fn (): int => (int) Illuminate\Support\Facades\DB::table('domains_read_budgets')->where('server_id', $b->serverId)->value('used');
$names = array_map(static fn ($i) => ['domain' => 'group-'.$i.'-placeholder.'.['com', 'net', 'org'][$i % 3]] + ($i ? ['tile' => 1] : []), range(0, 11));
$clock->instant = $clock->instant->modify('+61 seconds'); $seconds = 0; $wire = ['sent' => 0, 'flying' => 0, 'most' => 0, 'fail' => 8];
$rows = $search($names);
same([...array_fill(0, 7, 'available'), 'error', ...array_fill(0, 4, 'available')], array_column($rows, 'status'), 'Only the failed eighth Check is unchecked');
same([12, 6, 12], [$wire['sent'], $wire['most'], $used()], 'Twelve wires, at most 6 at once, each counted');
// Two available suggestions keep every registration term and an Add button whose key the session accepts.
$rows = $search([['domain' => 'example.com'], ['domain' => 'example.net', 'tile' => 1], ['domain' => 'example.org', 'tile' => 1]]);
same(['available', 'available', 'available'], array_column($rows, 'status'), 'The typed name and both suggestions are available');
same([[1, 3], [1, 3]], array_map(static fn ($result) => array_keys($result['terms']), $store->checkAll([['example.net', true], ['example.org', true]])), 'Both suggestions keep 1 and 3 years');
foreach (['net' => 1, 'org' => 2] as $ending => $index) {
    $key = storefrontDom($rows[$index]['html'])->evaluate('string(//input[@name="_request_key"]/@value)');
    $order = Request::create('/domains/order', 'POST', ['domain' => 'example.'.$ending, '_request_key' => $key]); $order->setLaravelSession(app('request')->session());
    same($key, FormKeys::verify($order, 'order:example.'.$ending), 'The Add button of .'.$ending.' carries a key the session accepts');
}
// Each wire of a group takes its call from search's share as it starts, so the group stops exactly at the share.
config([TestReservationPolicy::PER_DAY => 20]); Illuminate\Support\Facades\Cache::flush();
$clock->instant = $clock->instant->modify('+61 seconds'); $wire = ['sent' => 0, 'flying' => 0, 'most' => 0, 'fail' => 0, 'book' => true];
$rows = $search(array_map(static fn ($name) => ['domain' => 'share-'.$name['domain']] + $name, $names));
same([[...array_fill(0, 8, 'available'), ...array_fill(0, 4, 'busy')], 8], [array_column($rows, 'status'), $wire['sent']], 'Twelve names, but only the 8 calls of the share are sent');
config([TestReservationPolicy::PER_DAY => 500]); $wire['book'] = false;
same([Storefront::LIMIT_REACHED, true], [$rows[11]['message'] ?? null, $rows[11]['ended'] ?? null], 'The rest say that today’s checks are used up, so the page doesn’t ask again');
// Six searches at once are the account's most; the next one waits, then reads busy. Requests that died with their
// leases held free their places when the short leases end.
for ($i = 0; $i < 6; $i++) { $budget->forSearch()->reserve($b, Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Interactive, 0, $clock->now()->modify('+25 seconds')); }
Illuminate\Support\Facades\Cache::flush(); $wire['sent'] = 0; $rows = $search([['domain' => 'example.com'], ['domain' => 'example.net', 'tile' => 1]]);
same(['busy', 'busy'], array_column($rows, 'status'), 'A seventh search waits, then reads busy');
expect(!isset($rows[0]['ended']) && str_contains($rows[0]['html'], 'data-domains-retry'), 'The busy row can be asked again'); same(0, $wire['sent'], 'No wire while the account is held');
$clock->instant = $clock->instant->modify('+26 seconds');
same(['available', 'available'], array_column($search([['domain' => 'example.com'], ['domain' => 'example.net', 'tile' => 1]]), 'status'), 'The lapsed leases free the account');
// One search read remains. The second grouped Check and a lone Check must leave the rest for checkout.
Illuminate\Support\Facades\DB::table('domains_read_budgets')->where('server_id', $b->serverId)->update(['used' => 479]);
$wire['sent'] = 0;
$rows = $search(array_slice($names, 0, 2));
same(['available', 'busy'], array_column($rows, 'status'), 'Only the first grouped Check fits before the checkout reserve');
same('busy', $store->check('single-placeholder.com')['status'], 'A lone Check also respects the reserve');
same([1, 480], [$wire['sent'], $used()], 'The refused searches spend no calls');
// A busy minute: 30 visitors each search a new name with 14 endings while background reads take every turn they can get.
// All 30 get every answer, and the background reads neither wait for them nor take from them.
[$interactive, $background] = [Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Interactive, Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background];
Illuminate\Support\Facades\DB::table('domains_read_budgets')->where('server_id', $b->serverId)->update(['leases' => '[]']);
$clock->instant = $clock->instant->modify('+61 seconds'); $wire['sent'] = 0; $counts = []; $turns = 0;
$visit = static function (int $visitor) use ($controller): array {
    $names = array_map(static fn ($i) => ['domain' => 'visitor-'.$visitor.'-'.$i.'-placeholder.'.['com', 'net', 'org'][$i % 3]] + ($i ? ['tile' => 1] : []), range(0, 13));
    $r = Request::create('/domains/check', 'POST', ['names' => $names], server: ['REMOTE_ADDR' => '192.0.2.'.$visitor]); $r->setLaravelSession(app('request')->session());
    $r->request->set('_request_key', FormKeys::issue($r, 'search')); return array_count_values(array_column($controller->check($r)->getData(true)['rows'], 'status'));
};
for ($visitor = 1; $visitor <= 30; $visitor++) {
    try { $lease = $budget->acquire($b, $background); $turns++; } catch (Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred) { $lease = null; }
    $counts[] = $visit($visitor); if ($lease) { $budget->release($b, $background, $lease); }
}
same([array_fill(0, 30, ['available' => 14]), 420, 420, 30], [$counts, $wire['sent'], $used(), $turns], 'Thirty visitors in one minute get every answer beside background reads');
// Past the account's own limit search says so, staff see when that happened, and cart and checkout keep their part.
for ($visitor = 31; $visitor <= 34; $visitor++) { $visit($visitor); }
same([null, 476], [AccountReadBudget::minute($b->serverId)['reached'], $used()], 'Nobody waited yet');
same(['available' => 4, 'busy' => 10], $visit(35), 'The next visitor gets the last answers of the minute');
same([['at' => $clock->now()->getTimestamp(), 'limit' => 600], 480], [AccountReadBudget::minute($b->serverId)['reached'], AccountReadBudget::minute($b->serverId)['used']], 'Staff see that visitors waited, and the minute without background reads, which have their own count');
$account = static fn () => Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $b->serverId)->sole();
$waited = static fn (): bool => Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::minute($account())['waited'] !== null;
expect($waited(), 'The account page says so');
config([TestReservationPolicy::PER_MINUTE => 900]); expect(!$waited(), 'A raised limit answers it'); config([TestReservationPolicy::PER_MINUTE => 600]);
$budget->release($b, $interactive, $budget->acquire($b, $interactive)); same(481, $used(), 'A cart still gets its read');
$clock->instant = $clock->instant->modify('+61 seconds');
same(['available' => 14], $visit(35), 'The same visitor gets every answer in the next minute');
$nativeSuccessful = true; echo "Storefront slow registrar Check passed.\n";
