<?php
// Native checkout helpers adapted from Enom 444f31c tests/enom-cart-order.php.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/reserved-fixtures.php';
require_once __DIR__.'/fixture-origin.php';
use App\Models\{Cart, Product, User};
use Illuminate\Support\Facades\Auth;
Qirolab\Theme\Theme::set('default', 'default');
function commerceUser(): User
{
    return User::create(['first_name' => 'Test', 'last_name' => 'Owner', 'email' => 'owner-'.User::count().'@example.com', 'password' => 'test-password']);
}
/** Gives the owner one kept payment from a year ago, so its paid domain orders over the new account limit send without staff review. */
function commerceEstablishedOwner(User $user, DateTimeImmutable $now): void
{
    $established = static fn () => \Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits::established($user, 60, $now);
    if ($established()) { return; }
    $old = $now->modify('-1 year');
    $invoice = App\Models\Invoice::withoutEvents(fn () => App\Models\Invoice::create(['user_id' => $user->id, 'currency_code' => 'USD', 'status' => 'paid', 'due_at' => $old]));
    $invoice->items()->create(['quantity' => 1, 'price' => '10.00', 'description' => 'Earlier order']);
    $payment = App\Models\InvoiceTransaction::withoutEvents(fn () => App\Models\InvoiceTransaction::create(['invoice_id' => $invoice->id, 'amount' => '10.00', 'fee' => '0.00', 'status' => 'succeeded']));
    Illuminate\Support\Facades\DB::table('invoice_transactions')->where('id', $payment->id)->update(['created_at' => $old, 'updated_at' => $old]);
    expect($established(), 'Fixture owner has an established payment history');
}
function commerceCart(User $user): Cart
{
    Illuminate\Support\Once::flush(); Auth::login($user);
    return Cart::create(['user_id' => $user->id, 'currency_code' => 'USD']);
}
function commerceAdd(Cart $cart, Product $product, string $name, int $term = 1): App\Models\CartItem
{
    return $cart->items()->create(['product_id' => $product->id, 'plan_id' => $product->plans()->where('billing_period', $term)->sole()->id,
        'quantity' => 1, 'config_options' => [], 'checkout_config' => ['domain' => $name, 'epp' => 'discard-me', 'authority' => 'forged']]);
}
function commerceCheckout(User $user, Cart $cart)
{
    if (class_exists(FixtureSetup::class, false)) { $fixtureTimer = new FixtureSetup; }
    Illuminate\Support\Once::flush(); fixtureOrigin();
    $page=Livewire\Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class);
    // Ordinary commerce cases supply the contact form; account-specific cases define their own properties.
    $required=['address','city','zip','country','phone'];
    $params=$user->properties()->whereIn('key',$required)->distinct()->count('key')===count($required)
        ? [] : [['contact'=>commerceOrderContact($user),'save_account'=>false]];
    // Submit the fixture credit selection with checkout in one real Livewire update.
    return $page->update(calls:[['method'=>'checkout','params'=>$params,'path'=>'']],updates:['use_credits'=>false]);
}

function commerceOrderContact(User $user): array
{
    return array_replace(\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::collect($user)['registrant'],
        ['first_name'=>'Test','last_name'=>'Owner','email_address'=>'owner@example.com','address1'=>'1 Main Street',
        'city'=>'Seattle','state_province'=>'WA','postal_code'=>'98101','country'=>'US','phone'=>'+1.2065550100']);
}

/** Synthetic retained order from before checkout required valid contacts. Never a product admission path. */
function commerceLegacyCheckout(User $user, Cart $cart)
{
    if (class_exists(FixtureSetup::class, false)) { $fixtureTimer = new FixtureSetup; }
    $beforeOrderId = App\Models\Order::max('id');
    $legacy = \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::collect($user);
    $contact = commerceOrderContact($user);
    Illuminate\Support\Once::flush(); fixtureOrigin();
    $page=Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)
        ->update(calls:[['method'=>'checkout','params'=>[['contact'=>$contact,'save_account'=>false]],'path'=>'']],updates:['use_credits'=>false]);
    expect(App\Models\Order::max('id') > $beforeOrderId, 'Legacy fixture must first complete a valid native checkout');
    foreach (\Paymenter\Extensions\Servers\Domains\Models\Operation::whereHas('domain.service',fn($q)=>$q->where('order_id',App\Models\Order::latest('id')->value('id')))->get() as $op) {
        \Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup::recoveryWrite(fn()=>$op->update(['payload'=>array_replace($op->payload,['contacts'=>$legacy,'setup_required'=>true])]));
    }
    return $page;
}
function commerceHosting(): Product
{
    $product = Product::create(['name' => 'Hosting', 'slug' => 'hosting', 'category_id' => App\Models\Category::firstOrFail()->id,
        'allow_quantity' => 'combined', 'stock' => 10]);
    $plan = $product->plans()->create(['name' => 'Monthly', 'type' => 'recurring', 'billing_period' => 1, 'billing_unit' => 'month']);
    $plan->prices()->create(['currency_code' => 'USD', 'price' => 5, 'setup_fee' => 0]);
    return $product;
}
/** Hosting the customer already has for the name, paid for or not, on a server of its own. */
function commerceHostedName(App\Models\User $owner, string $name, string $status = 'pending'): string
{
    $hosting = Product::firstWhere('slug', 'hosting') ?? commerceHosting();
    if ($hosting->server_id === null) { $hosting->update(['server_id' => App\Models\Server::create(['name' => 'Hosting', 'extension' => 'HostingFixture', 'type' => 'server', 'enabled' => true])->id]); }
    $service = App\Models\Service::withoutEvents(fn () => App\Models\Service::create(['user_id' => $owner->id, 'product_id' => $hosting->id, 'plan_id' => $hosting->plans()->sole()->id,
        'status' => $status, 'price' => '5.00', 'currency_code' => 'USD', 'quantity' => 1]));
    $service->properties()->create(['key' => 'domain', 'value' => $name]);
    return $name;
}
