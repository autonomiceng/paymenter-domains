<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

// Independent holdings retain more installed panel state than a single-journey test.
ini_set('memory_limit', '256M');
$nativeFixedClock = true;
require dirname(__DIR__).'/native-app.php';
require dirname(__DIR__).'/Support/installed.php';
require __DIR__.'/acceptance-enom.php';

use App\Models\{Cart, Currency, Invoice, Order, Product, Role, Server, Service, User, UserSession};
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\{Facades\Artisan, Facades\Auth, Facades\DB, Facades\Schema, Once};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Registrars\Transport;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;

$live ??= false;
$environment = $live ? 'live' : 'test';
$site = 'https://billing.example.test';
$panel = [
    'account' => '/admin/registrar-account/',
    'tlds' => '/admin/tlds',
    'sales' => '/admin/tlds/set-up-sales',
    'requests' => '/admin/registrar-requests',
    'holdings' => '/admin/domains',
];
config(['domains.enom_identity.environment' => $environment, ...($live ? ['app.url' => $site, 'domains.enom_live.transfer' => true] : [
    'domains.enom_catalogue.enabled' => true,
    'domains.enom_writes.registration' => true,
    'domains.enom_writes.renewal' => true,
    'domains.enom_writes.management' => true,
    'domains.enom_test_sends_per_minute' => 1000,
    'domains.enom_test_sends_per_day' => 1000,
])]);
$historyTimezone = $live ? 'America/Los_Angeles' : 'America/Denver';
$registrar = new AcceptanceRegistrar($live, $historyTimezone);
app()->instance(Transport::class, $registrar);
$extension = new Domains();
$extension->installed();
$extension->boot();
config(['domains.enom_live.transfer' => false]); // Boot wires transfer checkout; staff verify with Live actions off.
$server = Server::create(['name' => 'Acceptance registrar', 'type' => 'server', 'extension' => 'Domains', 'enabled' => true]);
installedPanel();
require_once app_path('Classes/helpers.php');
$hot = storage_path('framework/domains-assets-hot');
file_put_contents($hot, 'http://assets.example.test');
app(Illuminate\Foundation\Vite::class)->useHotFile($hot);
$session = app('session')->driver();
$session->start();
app('request')->setLaravelSession($session);
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

foreach (['cache', 'cache_locks'] as $table) {
    if (Schema::hasTable($table)) {
        continue;
    }
    Schema::create($table, static function ($schema) use ($table): void {
        $schema->string('key')->primary();
        $table === 'cache' ? $schema->mediumText('value') : $schema->string('owner');
        $schema->integer('expiration');
    });
}
config(['cache.default' => 'database', 'session.driver' => 'database', 'queue.default' => 'database', 'queue.connections.database.retry_after' => 900]);

$tick = static function (string $interval = '+61 seconds'): void {
    $at = Carbon\CarbonImmutable::now()->modify($interval);
    Carbon\CarbonImmutable::setTestNow($at);
    Carbon\Carbon::setTestNow($at);
    same(0, Artisan::call('schedule:run', ['--quiet' => true]), 'The native scheduler runs');
    same(0, Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--quiet' => true, '--memory' => 256]), 'The database queue drains');
    same(0, DB::table('failed_jobs')->count(), 'No worker delivery failed');
    same(0, DB::table('jobs')->where('available_at', '<=', $at->getTimestamp())->count(), 'All available deliveries ran');
};

Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'format' => '1,000.00', 'prefix' => '$', 'suffix' => '']);
$role = Role::create(['name' => 'Acceptance administrator', 'permissions' => ['*']]);
$staff = User::create(['first_name' => 'Test', 'last_name' => 'Staff', 'email' => 'acceptance-staff@example.test',
    'password' => 'synthetic-password', 'role_id' => $role->id]);
$staffPage = static function (string $url) use ($staff) {
    fixtureOrigin();
    $request = Illuminate\Http\Request::create($url);
    $route = app('router')->getRoutes()->match($request);
    return Livewire::actingAs($staff)->withQueryParams($request->query())->test($route->getControllerClass(), $route->parameters());
};
$ownerDocument = static function (string $html): DOMXPath {
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($document);
};
$action = static fn (string $key): string => match ($key) {
    'renewal', 'management', 'transfer' => ($live ? 'live_' : 'test_').$key,
    'sync' => 'sync_now', 'answer' => 'enom_answer', default => $key,
};
$settings = static function (string $key, array $fields = []) use ($staffPage, $panel, $action, $server): void {
    if ($key === 'billing') {
        $rule = static fn (string $name) => TestAction::make($name)->schemaComponent('sheet', 'content');
        $staffPage('/admin/domain-settings')->callAction($rule('renewal_billing'), data: $fields)->assertHasNoActionErrors()
            ->callAction($rule('early_renewal_switch'))->assertHasNoActionErrors();
        return;
    }
    $name = $action($key).'_'.$server->id;
    if ($key !== 'configure') {
        $name = TestAction::make($name)->schemaComponent('sheet', 'content');
    }
    $staffPage($panel['account'].$server->id)->callAction($name, data: $fields)->assertHasNoActionErrors();
};
$settings('configure', ['registrar' => 'enom', 'environment' => $environment, 'uid' => 'acceptance-uid', 'token' => 'fixture-token',
    'reason' => 'Connect the synthetic registrar account.']);
same(1, $registrar->count('GetBalance'), 'Connecting reaches the synthetic registrar');
$settings('probe', ['reason' => 'Verify the synthetic registrar account.']);
if ($live) {
    $account = $ownerDocument($staffPage($panel['account'].$server->id)->html());
    $fingerprint = $account->evaluate('normalize-space(//*[normalize-space(text())="Live account ID"]/following-sibling::*[1])');
    expect($fingerprint !== '', 'The staff page shows the Live account ID');
    $features = array_fill_keys(['registration', 'renewal', 'transfer', 'management'], true);
    $reference = 'Synthetic offline Enom history';
    $history = ['timezone' => $historyTimezone, 'lag' => 60, 'retention' => 86400];
    config(['domains.enom_live' => ['site' => $site, 'catalogue' => true, ...$features, 'accounts' => ['acceptance-uid' => [
        'fingerprint' => $fingerprint, 'daily_call_cap' => 1000, 'daily_spend_limit_usd' => '100.00',
        'evidence' => ['fingerprint' => $fingerprint, 'site' => $site, 'confirmed_on' => now()->toDateString(),
            'reference' => $reference, 'sha256' => hash('sha256', $reference), 'currency' => 'USD', 'complete_history' => true,
            'history' => array_fill_keys(['registration', 'renewal', 'transfer'], $history)],
    ]]]]);
    $staffPage($panel['tlds'])->callAction('sync_now')->assertHasNoActionErrors();
} else {
    foreach (['processing', 'renewal', 'management'] as $key) {
        $settings($key);
    }
}
$tick();
$tick();

$tld = $staffPage($panel['tlds'])->searchTable('com')->instance()->getTableRecords()->sole()->getKey();
$publish = static function () use ($staffPage, $panel, $tld, $server, $live, $tick): void {
    $sales = $staffPage($panel['sales'].'?record='.$tld);
    $sales->set('draft', [...$sales->get('draft'), 'server' => $server->id, 'register' => true, 'transfer' => $live,
        'longest' => 1, 'pricing' => 'custom', 'mode' => 'markup_percent', 'markup' => '30', 'round_up' => 'none'])
        ->call('reviewChanges')->assertHasNoErrors()->set('confirmation.reason', 'Publish the synthetic retail offer.')
        ->call('save')->assertHasNoErrors();
    expect($sales->get('outcome') !== null, 'Staff sales setup saves: '.($sales->get('problem') ?? 'no outcome'));
    $tick();
};
$publish();
if ($live) {
    // Registrar requests first: at a Live account that switch is the approval the other three need.
    foreach (['processing', 'renewal', 'transfer', 'management'] as $key) {
        $settings($key);
    }
}
$product = Product::where('slug', 'domains-enom-s'.$server->id.'-com-registration')->sole();

$buyer = static function (string $name): User {
    $user = User::create(['first_name' => 'Test', 'last_name' => 'Owner', 'email' => $name.'@example.com', 'password' => 'synthetic-password']);
    $user->forceFill(['email_verified_at' => now()])->save();
    foreach (['address' => '1 Synthetic Street', 'city' => 'Seattle', 'state' => 'WA', 'zip' => '98101',
        'country' => 'US', 'phone' => '(206) 555-0100'] as $key => $value) {
        $user->properties()->create(['key' => $key, 'name' => $key, 'value' => $value]);
    }
    return $user;
};
$customers = [];
$checkout = static function (User $user, string $name, ?Product $offer = null) use ($product, &$customers) {
    $customers[$name] = $user;
    $product = $offer ?? $product;
    $cart = Cart::create(['user_id' => $user->id, 'currency_code' => 'USD']);
    $cart->items()->create(['product_id' => $product->id, 'plan_id' => $product->plans()->where('billing_period', 1)->sole()->id,
        'quantity' => 1, 'config_options' => [], 'checkout_config' => ['domain' => $name]]);
    Once::flush(); fixtureOrigin();
    return Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)
        ->update(calls: [['method' => 'checkout', 'params' => [], 'path' => '']], updates: ['use_credits' => false]);
};
$http = new class('domains acceptance') extends Illuminate\Foundation\Testing\TestCase {
    public function useFixture(): void
    {
        $this->app = app();
    }

    public function asOwner(User $user): self
    {
        $token = UserSession::create(['user_id' => $user->id, 'last_activity' => now()]);
        $session = app('session')->driver();
        $session->start();
        $session->put(['user_session' => $token->ulid, 'currency' => 'USD']);
        $session->save();
        return $this->withCookie($session->getName(), $session->getId());
    }
};
$http->useFixture();

$failures = [];
$scenario = static function (string $name, Closure $check) use (&$failures): void {
    try {
        $check();
        echo $name.": ok\n";
    } catch (Throwable $error) {
        $failures[] = $name;
        echo $name.": FAILED (".get_class($error).') '.strtok($error->getMessage(), "\n")."\n";
    } finally {
        gc_collect_cycles();
    }
};
$order = static function (string $label, ?Product $offer = null) use ($buyer, $checkout): array {
    $name = $label.'.com';
    $user = $buyer($label);
    $checkout($user, $name, $offer)->assertHasNoErrors();
    expect(Order::whereBelongsTo($user)->exists(), 'Native checkout creates an order for '.$name);
    return [$user, Invoice::whereBelongsTo($user)->sole(), Service::whereBelongsTo($user)->sole(), $name];
};
$pay = static function (Invoice $invoice, ?float $amount = null) {
    App\Helpers\ExtensionHelper::addPayment($invoice->id, null, $amount ?? $invoice->total);
};
$ownerUrl = static function (User $user, Service $service) use ($extension): string {
    Auth::setUser($user);
    $action = collect($extension->getActions($service))->firstWhere('type', 'button');
    expect(is_string($action['url'] ?? null), 'Native service links to its customer domain');
    return $action['url'];
};
$staffRecord = static function (string $name, string $list = 'requests') use ($panel, $staffPage) {
    $listing = $staffPage($panel[$list])->searchTable($name)->instance();
    $url = $listing->getTable()->getRecordUrl($listing->getTableRecords()->sole());
    expect(is_string($url), 'Staff can open the result for '.$name);
    return $staffPage($url)->assertSee($name);
};

$ownerPage = static function (User $user, string $url) use ($http, $registrar) {
    $registrar->sealed = true;
    try {
        return $http->asOwner($user)->get($url)->assertOk();
    } finally {
        $registrar->sealed = false;
    }
};

$outcome = static function (string $name) use (&$customers, $registrar, $ownerUrl, $ownerPage, $ownerDocument): array {
    $user = $customers[$name];
    $service = Service::whereBelongsTo($user)->first();
    $expiry = $registrar->registered[$name] ?? null;
    $observedExpiry = null;
    if ($expiry !== null) {
        $page = $ownerPage($user, $ownerUrl($user, $service));
        $shown = $ownerDocument($page->getContent())->query('//*[@data-domains-key="expires"]//time/@datetime')->item(0)?->value;
        $observedExpiry = $shown === substr($expiry, 0, 10) ? $expiry : 'shown as '.$shown;
    }
    return [
        $service?->status,
        Invoice::whereBelongsTo($user)->latest('id')->value('status'),
        (float) $user->credits()->sum('amount'),
        $registrar->count('Purchase', $name),
        $registrar->count('Extend', $name),
        $registrar->count('TP_CreateOrder', $name),
        $observedExpiry,
    ];
};
$holding = static function (string $label) use ($order, $pay, $tick, $outcome, $ownerUrl): array {
    [$user, $invoice, $service, $name] = $order($label);
    $expiry = now()->addYear()->toDateString();
    $pay($invoice);
    $tick();
    $tick();
    same(['active', 'paid', 0.0, 1, 0, 0, $expiry], $outcome($name), 'The original service has a paid registrar holding');
    return [$user, $service, $name, $ownerUrl($user, $service), $expiry];
};
// Use the rendered form's signed intent and the same session for its next request.
$ownerForm = static function (User $user, string $page, string $action) use ($http, $ownerDocument): array {
    $response = $http->asOwner($user)->get($page)->assertOk();
    $cookieName = config('session.cookie');
    $cookie = $response->getCookie($cookieName);
    expect($cookie !== null, 'Owner page sets a session cookie');
    $http->withCookie($cookieName, $cookie->getValue());
    $query = $ownerDocument($response->getContent());
    $forms = $query->query('//form[@action="'.$action.'"]');
    expect($forms !== false && $forms->length > 0, 'Owner form exists for '.$action);
    $input = [];
    foreach ($query->query('.//input[@type="hidden"][@name]', $forms->item(0)) as $field) {
        $input[] = urlencode($field->getAttribute('name')).'='.urlencode($field->getAttribute('value'));
    }
    parse_str(implode('&', $input), $input); // Names with brackets nest, as in a browser's post.
    return $input;
};
$manage = static function (User $owner, string $page, string $action, array $values) use ($ownerForm, $http) {
    $url = $page.'/manage/'.$action;
    return $http->post($url, [...$ownerForm($owner, $page, $url), ...$values]);
};

$finish = static function () use (&$failures, &$nativeSuccessful): void {
    expect($failures === [], 'Acceptance failures: '.implode(', ', $failures));
    $nativeSuccessful = true;
};
