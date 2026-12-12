<?php
// Installed staff editors and compiled routes. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use App\Admin\Resources\{ServerResource, ServiceResource};
use App\Admin\Resources\ServerResource\Pages\{CreateServer, EditServer};
use App\Admin\Resources\ServiceResource\Pages\EditService;
use App\Models\{Category, Currency, Order, Product, Property, Server, Service};
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\{DB, View};
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Support\NativeEditorNotice;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};
use Paymenter\Extensions\Servers\Domains\Services\DomainReservations;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;

require __DIR__.'/native-app.php';
require __DIR__.'/Support/installed.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/native-commerce.php';
fixtureOrigin();

// The native editor needs a managed service with a retained price and no registrar expiry.
$entry = new Domains;
$entry->installed();
$server = Server::withoutEvents(fn () => Server::create([
    'name' => 'Synthetic registrar', 'type' => 'server', 'extension' => 'Domains', 'enabled' => true,
]));
$account = Account::withVerifiedBindingWrite(fn () => Account::create([
    'server_id' => $server->id, 'registrar_key' => 'enom', 'environment' => 'test',
    'stable_identity' => 'editor-fixture',
]));
Account::withVerifiedBindingWrite(fn () => $account->update(['processing_enabled' => true]));
$binding = ['server_id' => $server->id, 'registrar_key' => $account->registrar_key,
    'account_fingerprint' => $account->account_fingerprint];
$tld = Tld::create(['tld' => 'com', ...$binding]);
Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'format' => '1,000.00', 'prefix' => '$', 'suffix' => '']);
$category = Category::firstOrCreate(['slug' => 'domains'], ['name' => 'Domains']);
$product = Product::create([
    'name' => 'Retained .com', 'slug' => NativeCatalogue::slug($tld, 'register'),
    'category_id' => $category->id, 'server_id' => $server->id, 'hidden' => true, 'allow_quantity' => 'separated',
]);
foreach (['domains_catalogue' => '1', 'domains_tld_id' => (string) $tld->id, 'domains_action' => 'register',
    'domains_registrar' => $account->registrar_key] as $key => $value) {
    $product->settings()->create(['key' => $key, 'value' => $value, 'type' => 'string', 'encrypted' => false]);
}
$plan = $product->plans()->create(['name' => '1 year', 'type' => 'recurring', 'billing_period' => 1, 'billing_unit' => 'year']);
$user = commerceUser();
$order = Order::withoutEvents(fn () => Order::create(['user_id' => $user->id, 'currency_code' => 'USD']));
$service = Service::withoutEvents(fn () => Service::create([
    'user_id' => $user->id,
    'order_id' => $order->id,
    'product_id' => $product->id,
    'plan_id' => $plan->id,
    'quantity' => 1,
    'price' => '10.40',
    'currency_code' => 'USD',
    'status' => 'pending',
]));
$name = placeholderComFixtureName('native-editor-placeholder.com');
Property::withoutEvents(fn () => $service->properties()->create(['key' => 'domain', 'value' => $name]));
DomainReservations::reserve([
    ...$binding,
    'domain' => $name, 'service_id' => $service->id, 'user_id' => $user->id,
    'status' => 'registration_pending', 'billing_managed' => true,
    'snapshot' => ['checkout' => [
        'name' => $name, 'action' => 'register', 'user_id' => $user->id, 'order_id' => $order->id,
        'service_id' => $service->id, 'product_id' => $product->id, 'annual_plan_id' => $plan->id,
    ]],
], ['com']);
$service->refresh();
app(NativeDomainGuard::class)->boot();
View::addNamespace('domains', dirname(__DIR__).'/Domains/resources/views');
NativeEditorNotice::boot();
installedPanel();

$staff = staffUser([...array_keys(Staff::permissions()), 'admin.servers.viewAny', 'admin.services.viewAny',
    'admin.servers.view', 'admin.servers.create', 'admin.servers.update', 'admin.services.view', 'admin.services.update']);
$server->settings()->create(['key' => 'private_synthetic_secret', 'value' => 'SECRET-NEVER-IN-SNAPSHOT', 'encrypted' => true]);
$legacy = Server::create(['name' => 'Paused legacy', 'type' => 'server', 'extension' => 'Enom', 'enabled' => false]);
$setting = $legacy->settings()->create(['key' => 'operations_enabled', 'type' => 'boolean', 'value' => false]);
$oldRequest = app('request');
app()->instance('request', Request::create('/livewire/update', 'POST'));
try {
    $setting->update(['value' => true]);
    expect(false, 'Legacy toggle refused');
} catch (ValidationException $e) {
    expect(isset($e->errors()['data.settings.operations_enabled']), 'Legacy refusal has native field feedback');
} finally {
    app()->instance('request', $oldRequest);
}

DB::table('settings')->where('id', $setting->id)->update(['value' => '1']);
$createServer = Livewire::actingAs($staff)->test(CreateServer::class);
$createServer->fillForm(['name' => 'Refused native registrar', 'extension' => 'Domains'])->call('create')->assertHasFormErrors(['extension']);
expect(!Server::where('name', 'Refused native registrar')->exists(), 'Active legacy refusal precedes persistence');
DB::table('settings')->where('id', $setting->id)->update(['value' => '0']);

$createServer->fillForm(['name' => 'New installed registrar', 'extension' => 'Domains'])->call('create')->assertHasNoFormErrors();
expect(Server::where('name', 'New installed registrar')->exists(), 'Native create form installs before persistence');

$router = app('router');
$route = $router->getRoutes()->getByName('filament.admin.resources.servers.edit');
same(EditServer::class, explode('@', $route->getActionName())[0], 'Native generic editor route unchanged');

$exerciseCachedEditor = static function (string $resource, string $editor, int $id, Testable $open) use ($router, $staff): void {
    // Compile the editor routes and keep the other native routes available for Filament.
    (static function () use ($router): void {
        $cached = new RouteCollection;
        $routes = $router->getRoutes();
        $names = ['filament.admin.resources.servers.edit', 'filament.admin.resources.services.edit',
            'filament.admin.resources.domains.view', '*livewire.update'];
        foreach ($routes as $route) {
            if ($route->named(...$names)) {
                $copy = clone $route;
                $copy->prepareForSerialization();
                $cached->add($copy);
            }
        }
        $router->setCompiledRoutes($cached->compile());
        foreach ($routes as $route) {
            if (!$route->named(...$names)) {
                $router->getRoutes()->add($route);
            }
        }
    })();

    $routeName = $resource::getRouteBaseName(Filament::getCurrentPanel()).'.edit';
    $matched = $router->getRoutes()->match(Request::create(route($routeName, ['record' => $id], false)));
    $class = explode('@', $matched->getActionName())[0];
    same($editor, $class, 'Cached route resolves vanilla editor');

    // A test mount adds a temporary route and replaces the collection, so refresh the open page first.
    $open->call('$refresh')->assertSuccessful();
    Livewire::actingAs($staff)->test($class, ['record' => $id])->assertSuccessful()->call('$refresh')->assertSuccessful();
};

$edit = Livewire::actingAs($staff)->test(EditServer::class, ['record' => $server->id])->assertSuccessful();
expect(str_contains(json_encode($edit->snapshot), 'SECRET-NEVER-IN-SNAPSHOT'), 'Native server-edit access includes saved credentials');
$processing = Account::where('server_id', $server->id)->sole()->processing_enabled;
$edit->fillForm(['name' => 'Reviewed native registrar'])->call('save')->assertHasNoFormErrors();
same($processing, Account::where('server_id', $server->id)->sole()->processing_enabled, 'Name-only native save preserves processing');

$exerciseCachedEditor(ServerResource::class, EditServer::class, $server->id, $edit);

$price = $service->getRawOriginal('price');
$serviceEditor = Livewire::actingAs($staff)->test(EditService::class, ['record' => $service->id]);
$serviceEditor->call('save')->assertHasNoFormErrors();
same($price, $service->fresh()->getRawOriginal('price'), 'Native unchanged price save keeps financial identity');
same(null, $service->fresh()->expires_at, 'Native expiry remains absent');

$exerciseCachedEditor(ServiceResource::class, EditService::class, $service->id, $serviceEditor);
expect($router->getRoutes()->getByName('filament.admin.resources.domains.view') !== null, 'Native discovered domain route survives cache fixture');

printf("PHP memory limit=%s peak_reserved=%d bytes\n", ini_get('memory_limit'), memory_get_peak_usage(true));
echo "Installed staff editors and cached routes passed.\n";
$nativeSuccessful = true;
