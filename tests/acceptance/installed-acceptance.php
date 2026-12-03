<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

require dirname(__DIR__).'/native-app.php';
require dirname(__DIR__).'/Support/installed.php';
require __DIR__.'/acceptance-enom.php';

use App\Models\{Cart, Currency, Invoice, Order, Product, Role, Server, Service, User, UserSession};
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\{Facades\Queue, Facades\Schema, Once};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\{ListOperations, ViewOperation};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\{ListTlds, SetUpSales};
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Jobs\{RunOperation, RunRuntime};

config([
    'domains.enom_identity.environment' => 'test',
    'domains.enom_catalogue.enabled' => true,
    'domains.enom_writes.registration' => true,
    'domains.enom_writes.renewal' => true,
    'domains.enom_writes.transfer' => true,
    'domains.enom_writes.management' => true,
    'domains.enom_test_sends_per_minute' => 1000,
    'domains.enom_test_sends_per_day' => 1000,
]);

$registrar = new AcceptanceRegistrar();
$extension = new Domains();
$extension->installed();
$extension->boot();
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
Queue::fake();

Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'format' => '1,000.00', 'prefix' => '$', 'suffix' => '']);
$role = Role::create(['name' => 'Acceptance administrator', 'permissions' => ['*']]);
$staff = User::create(['first_name' => 'Test', 'last_name' => 'Staff', 'email' => 'acceptance-staff@example.test',
    'password' => 'synthetic-password', 'role_id' => $role->id]);
$account = static fn () => Livewire::actingAs($staff)->test(RegistrarAccount::class, ['account' => $server->id]);
$settings = static function (string $action, array $fields = []) use ($account, $server) {
    $name = $action.'_'.$server->id;
    if ($action !== 'configure') {
        $name = TestAction::make($name)->schemaComponent('sheet', 'content');
    }
    $page = $account()->mountAction($name)->assertActionMounted($name);
    if ($fields !== []) {
        $page->setActionData($fields);
    }
    return $page->callMountedAction()->assertHasNoActionErrors();
};
$settings('configure', ['registrar' => 'enom', 'environment' => 'test', 'uid' => 'test-uid', 'token' => 'fixture-token',
    'reason' => 'Connect the synthetic registrar account.']);
same(1, $registrar->count('GetBalance'), 'Connecting checks the registrar balance');
$settings('probe', ['reason' => 'Verify the synthetic registrar account.']);
$settings('processing');
$settings('test_renewal');
$settings('test_management');
// The first worker turn enrolls the account and schedules its price feed.
Carbon\CarbonImmutable::setTestNow(now()->toImmutable());
$advance = static function (string $interval): void {
    $at = Carbon\CarbonImmutable::now()->modify($interval);
    Carbon\CarbonImmutable::setTestNow($at);
    Carbon\Carbon::setTestNow($at);
};
$runScheduler = static fn () => app()->call([new RunRuntime(), 'handle']);
$runScheduler();
$advance('+61 seconds');
$runScheduler();
expect($registrar->count('PE_GetRetailPricing') > 0, 'Scheduled worker discovers wholesale prices');

$table = Livewire::actingAs($staff)->test(ListTlds::class)->searchTable('com')->instance()->getTableRecords();
same(1, count($table), 'Price discovery creates one staff TLD listing');
$tld = $table->sole()->getKey();
$sales = Livewire::actingAs($staff)->withQueryParams(['record' => $tld])->test(SetUpSales::class);
$sales->set('draft', [...$sales->get('draft'), 'server' => $server->id, 'register' => true, 'transfer' => false, 'longest' => 1,
    'pricing' => 'custom', 'mode' => 'markup_percent', 'markup' => '30', 'round_up' => 'none'])
    ->call('reviewChanges')->assertHasNoErrors()->set('confirmation.reason', 'Publish the synthetic retail offer.')
    ->call('save')->assertHasNoErrors();
expect($sales->get('outcome') !== null, 'Staff sales setup saves: '.($sales->get('problem') ?? 'no outcome'));
$advance('+61 seconds');
$runScheduler();
$product = Product::where('server_id', $server->id)->sole();
echo "Public staff setup publishes a native registration product: ok\n";

$buyer = static function (string $name): User {
    $user = User::create(['first_name' => 'Test', 'last_name' => 'Owner', 'email' => $name.'@example.com', 'password' => 'synthetic-password']);
    $user->forceFill(['email_verified_at' => now()])->save();
    foreach (['address' => '1 Synthetic Street', 'city' => 'Seattle', 'state' => 'WA', 'zip' => '98101',
        'country' => 'US', 'phone' => '(206) 555-0100'] as $key => $value) {
        $user->properties()->create(['key' => $key, 'name' => $key, 'value' => $value]);
    }
    return $user;
};
$checkout = static function (User $user, string $name, ?Product $offer = null) use ($product) {
    $product = $offer ?? $product;
    $cart = Cart::create(['user_id' => $user->id, 'currency_code' => 'USD']);
    $cart->items()->create(['product_id' => $product->id, 'plan_id' => $product->plans()->sole()->id,
        'quantity' => 1, 'config_options' => [], 'checkout_config' => ['domain' => $name]]);
    Once::flush();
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
$order = static function (string $name, ?Product $offer = null) use ($buyer, $checkout, $advance): array {
    $advance('+61 seconds');
    $user = $buyer($name);
    $checkout($user, $name.'.com', $offer)->assertHasNoErrors();
    expect(Order::whereBelongsTo($user)->exists(), 'Checkout creates a native order for '.$name);
    return [$user, Invoice::whereBelongsTo($user)->sole(), Service::whereBelongsTo($user)->sole()];
};
$pay = static function (Invoice $invoice): RunOperation {
    $before = Queue::pushed(RunOperation::class)->count();
    App\Helpers\ExtensionHelper::addPayment($invoice->id, null, $invoice->total);
    same('paid', $invoice->fresh()->status, 'Payment settles the same invoice');
    $jobs = Queue::pushed(RunOperation::class);
    expect($jobs->count() > $before, 'Payment queues registrar fulfillment');
    return $jobs->last();
};
$run = static function (RunOperation $job): void {
    try {
        app()->call([$job, 'handle']);
    } finally {
        // QueueFake captures deliveries but never lets Laravel release the completed worker lock.
        app(Illuminate\Bus\UniqueLock::class)->release($job);
    }
};
$ownerUrl = static function (User $user, Service $service) use ($extension): string {
    Illuminate\Support\Facades\Auth::setUser($user);
    $action = collect($extension->getActions($service))->firstWhere('type', 'button');
    expect(is_string($action['url'] ?? null), 'Native service links to its customer domain');
    return $action['url'];
};
$staffRequests = static function (string $name) use ($staff) {
    $listing = Livewire::actingAs($staff)->test(ListOperations::class)->searchTable($name);
    return $listing->instance()->getTableRecords()->modelKeys();
};
$staffRequest = static function (string $name) use ($staff, $staffRequests) {
    $records = $staffRequests($name);
    same(1, count($records), 'Staff can find the one registrar request for '.$name);
    return Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $records[0]])->assertSee($name);
};
$deliverRequest = static function (int $record) use ($run): void {
    $job = Queue::pushed(RunOperation::class, static fn (RunOperation $candidate) => $candidate->operationId === $record)->last();
    expect($job !== null, 'The application queued this registrar request');
    $run($job);
};

$finish = static function () use (&$failures): void {
    expect($failures === [], 'Acceptance failures: '.implode(', ', $failures));
};
