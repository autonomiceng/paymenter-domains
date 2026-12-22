<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real Livewire snapshots and native invoice writes are needed to prove price acceptance and rollback.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require_once __DIR__.'/Support/fixture-cases.php';
require_once __DIR__.'/Support/money-receipt.php';
class CartDisputeGateway extends MoneyReceiptGateway {
    public static array $accountRows=[];
    public function accountDisputes(App\Models\User $user):array {return self::$accountRows[(int)$user->id]??[];}
}
class_alias(CartDisputeGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
use App\Models\{CartItem, Coupon, Invoice, Order, Service};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RetailLine;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
extract(commerceFixture(true)); $clock ??= new FakeClock($now);
// Native carts, invoices and timestamps read Carbon and random ULIDs: pin both, so case effects compare across runs.
Carbon\Carbon::setTestNow($now);Carbon\CarbonImmutable::setTestNow($now);nativeCaseUlids('PR');
$diverge = false;$expireTransferAtOrder=false;
Illuminate\Support\Facades\Event::listen(App\Events\Order\Creating::class, static function () use (&$diverge,&$expireTransferAtOrder,$clock): void {
    if($expireTransferAtOrder){$expireTransferAtOrder=false;$clock->instant=$clock->now()->modify('+6 minutes');}
    if ($diverge) { App\Classes\Cart::get()->items->first()->plan->prices->first()->price = '1.00'; }
});
$transfers = new TransferPrecheck(new Rdap(static fn () => throw new RuntimeException('Synthetic offline lookup')));
$adapter = activeFixtureAdmission($native, $offers, activeFixtureEligibility($bindings, $clock, $offers, $transfers)); $adapter->boot(); $adapter->boot();
$invoiceBinding=new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding($adapter,$native,$clock);$invoiceBinding->boot();app()->instance(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding::class,$invoiceBinding);
$user = commerceUser(); $cart = commerceCart($user); $product = $native->product($tlds[0], 'register');
// Every case starts from the same booted admission adapter, invoice binding, customer and empty cart. The reset
// restores rows, schema, listeners, container, auth, request and the fake reads before the next case.
// Pin each case to the prepared read and Carbon clocks explicitly, whatever a reset restores.
$pinned=[$clock->now(),Carbon\Carbon::getTestNow(),Carbon\CarbonImmutable::getTestNow()];
$pin=static function()use($clock,$pinned):void{[$clock->instant,$mutable,$immutable]=$pinned;Carbon\Carbon::setTestNow($mutable);Carbon\CarbonImmutable::setTestNow($immutable);nativeCaseUlids('CS');};
$fixed=compact('native','bindings','prices','now','tlds','reads','clock','ports','offers','fixturePorts','fixtureClock','adapter','invoiceBinding','user','cart','product','pin');

$cases['basics']=static function()use($fixed,&$diverge):void{extract($fixed);$pin();
    same('domain', $adapter->fields($product)[0]['name'], 'Neutral native domain checkout field');
    $beforeFields=$reads->calls;
    foreach ($tlds as $tld) {
        same(['domain'],array_column($adapter->fields($native->product($tld,'register')),'name'),'Neither registrar offers privacy at checkout');
    }
    same($beforeFields,$reads->calls,'Checkout display fields do not call a registrar');
    $line = commerceAdd($cart, $product, ' First-placeholder.COM. ', 3);
    same(['domain', 'domains_check', CartAdmission::PRICE], array_keys($line->checkout_config), 'Only the name, eligibility receipt and comparison price are retained');
    same('first-placeholder.com', $line->checkout_config['domain'], 'Canonical cart name');
    commerceReject(static fn () => commerceAdd($cart, $product, placeholderComFixtureName('first-placeholder.com')));
    commerceAdd($cart, $product, placeholderComFixtureName('second-placeholder.com')); $hosting = commerceHosting(); commerceAdd($cart, $hosting, 'hosting');
    $beforeReads = $reads->calls;
    commerceCheckout($user, $cart)->assertHasNoErrors();
    same(1, Order::count(), 'Real native checkout admitted a mixed order');
    same(1, Invoice::count(), 'Hosting and distinct domains share one invoice');
    same(3, Service::count(), 'Separated domain products preserve hosting semantics');
    same($beforeReads, $reads->calls, 'No provider reads during locked checkout');
    same(9, $hosting->fresh()->stock, 'Native hosting stock behavior retained');
    // Native coupon values are already removed from total. Positive below-cost discounts stay eligible.
    $cart = commerceCart($user); commerceAdd($cart, $product, placeholderComFixtureName('discount-placeholder.com'));
    $coupon = Coupon::create(['code' => 'HALF', 'type' => 'percentage', 'value' => 50, 'applies_to' => 'price']);
    $cart->update(['coupon_id' => $coupon->id]); commerceCheckout($user, $cart);
    same(2, Order::count(), 'Positive discounted below-cost domain accepted');
    same('3.90', number_format((float) Invoice::latest('id')->first()->items()->sole()->price, 2, '.', ''), 'Native discount applied exactly once');
    $cart = commerceCart($user); $line = commerceAdd($cart, $product, placeholderComFixtureName('stale-placeholder.com')); commerceAdd($cart, $hosting, 'hosting');
    $stock = $hosting->fresh()->stock;
    // Keep the same mounted cart while signup/email verification outlasts the receipt.
    $checkout = Livewire\Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits', false);
    $beforeReads = $reads->calls; $clock->instant = $now->modify('+6 minutes');
    Illuminate\Support\Once::flush(); $checkout->call('checkout',['contact'=>commerceOrderContact($user),'save_account'=>false]);
    same(3, Order::count(), 'Expired eligibility refreshes without sending the customer back');
    same($beforeReads + 1, $reads->calls, 'Expired check costs one unlocked registrar read');
    same($stock - 1, $hosting->fresh()->stock, 'Mixed checkout continues normally');
    $refreshed = (activeFixtureEligibility($bindings, $clock, $offers))->refresh($line->checkout_config['domains_check'], $line->checkout_config['domain'], $offers->selection('com', 'register', 1), [(int)$cart->id, (int)$line->product_id, (int)$line->plan_id]);
    // Two requests can still hold the expired token. Both must join the already refreshed read.
    foreach ([activeFixtureEligibility($bindings, $clock, $offers), activeFixtureEligibility($bindings, $clock, $offers)] as $otherTab) {
        same($refreshed, $otherTab->refresh($line->checkout_config['domains_check'], $line->checkout_config['domain'], $offers->selection('com', 'register', 1), [(int)$cart->id, (int)$line->product_id, (int)$line->plan_id]), 'Stale tabs coalesce on the same receipt');
    }
    same($beforeReads + 1, $reads->calls, 'Repeated requests cost no extra registrar reads');

    $clock->instant = $now; $cart = commerceCart($user); $line = commerceAdd($cart, $product, placeholderComFixtureName('seller-change-placeholder.com'));
    activeFixtureSeller($fixturePorts,'com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->value('revision'), $tlds[1]->server_id, true, true); commerceCheckout($user, $cart);
    same(3, Order::count(), 'Seller switch invalidates old link and receipt');
    commerceReject(static fn () => commerceAdd(commerceCart($user), $product, placeholderComFixtureName('old-link-placeholder.com')));
    activeFixtureSeller($fixturePorts,'com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->value('revision'), $tlds[0]->server_id, true, true);
    $cart = commerceCart($user); $line = commerceAdd($cart, $product, placeholderComFixtureName('quantity-placeholder.com'));
    foreach ([['quantity' => 2], ['quantity' => 1.5], ['checkout_config' => ['domain' => ['bad']]], ['config_options' => [['option_id' => 1]]]] as $bad) {
        commerceReject(static function () use ($line, $bad): void { $copy = $line->fresh(); $copy->fill($bad)->save(); });
    }
    $reads->premium = null; commerceReject(static fn () => commerceAdd(commerceCart($user), $product, placeholderComFixtureName('unknown-premium-placeholder.com')));
    $reads->premium = true; commerceReject(static fn () => commerceAdd(commerceCart($user), $product, placeholderComFixtureName('premium-placeholder.com')));
    $reads->premium = false; $reads->available = false; commerceReject(static fn () => commerceAdd(commerceCart($user), $product, placeholderComFixtureName('taken-placeholder.com'))); $reads->available = true;
    commerceReject(static fn () => commerceAdd(commerceCart($user), $native->product($tlds[0], 'transfer'), 'transfer-placeholder.com'));
    // Tampering persisted cart data cannot manufacture a trusted receipt or locked admission.
    $cart = commerceCart($user); $line = commerceAdd($cart, $product, placeholderComFixtureName('tamper-placeholder.com'));
    DB::table('cart_items')->where('id', $line->id)->update(['checkout_config' => json_encode(['domain' => 'other-placeholder.com', 'domains_check' => $line->checkout_config['domains_check']])]);
    commerceCheckout($user, $cart); same(3, Order::count(), 'Receipt cannot be reused for another name');
    $cart = commerceCart($user); commerceAdd($cart, $product, placeholderComFixtureName('free-placeholder.com')); $coupon->update(['value' => 100]); $cart->update(['coupon_id' => $coupon->id]);
    commerceCheckout($user, $cart); same(3, Order::count(), 'Zero domain net rejects checkout');
    // An earlier native listener simulates a price relation cached before publication.
    $diverge = true;
    $cart = commerceCart($user); commerceAdd($cart, $product, placeholderComFixtureName('cached-price-placeholder.com')); commerceCheckout($user, $cart);
    same(3, Order::count(), 'Cached native list mismatch rolls back all checkout writes');
    $diverge = false;
    $nativePrice = new App\Classes\Price(['price' => 12, 'currency' => App\Models\Currency::find('USD')]);
    $nativePrice->tax = 2; $nativePrice->price = 8; $nativePrice->setDiscount(4);
    same('6.00', RetailLine::native($nativePrice)['net'], 'Tax-exclusive positive net uses final native total, no double discount');
    $nativePrice->price = 2; commerceReject(static fn () => RetailLine::native($nativePrice));
    commerceReject(static fn () => $adapter->take(Service::firstOrFail()));
    // Vanilla login attaches the guest cart; receipt authority remains cart-bound across that handoff.
    Illuminate\Support\Facades\Auth::logout(); Illuminate\Support\Once::flush();
    $guest = App\Models\Cart::create(['currency_code' => 'USD']); commerceAdd($guest, $product, placeholderComFixtureName('guest-login-placeholder.com'));
    app('request')->cookies->set('cart', $guest->ulid); Illuminate\Support\Facades\Auth::login($user);
    (new App\Listeners\UserAuthListener)->handle(new App\Events\Auth\Login($user));
    same($user->id, $guest->fresh()->user_id, 'Native login adopts guest cart');
    commerceCheckout($user, $guest); same(4, Order::count(), 'Guest eligibility survives native login and checkout');
    // A dispute on a hosting-only account holds every new order, without waiting for the recovery scan.
    $owner=commerceUser();$cart=commerceCart($owner);commerceAdd($cart,$hosting,'hosting');
    commerceCheckout($owner,$cart)->assertHasNoErrors();
    $original=Invoice::latest('id')->firstOrFail();
    $bill=Invoice::create(['user_id'=>$owner->id,'currency_code'=>'USD','status'=>'pending','due_at'=>now()]);
    App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic Stripe','type'=>'gateway','enabled'=>true]);
    $before=Order::count();
    $dispute=['invoice_id'=>(int)$original->id,'dispute'=>'stripe:dispute:synthetic_cart_hold','amount_minor'=>500,'state'=>'open','bill_invoice_id'=>null];
    foreach(['open','lost'] as $state){
        CartDisputeGateway::$accountRows[$owner->id]=[[...$dispute,'state'=>$state,'bill_invoice_id'=>$state==='lost'?(int)$bill->id:null]];
        foreach([$hosting,$product] as $item){
            $cart=commerceCart($owner);commerceAdd($cart,$item,$item===$hosting?'hosting':'money-held-placeholder.com');
            $page=commerceCheckout($owner,$cart);
            same($before,Order::count(),'Live dispute refuses every new order');
            if($state==='lost'){$page->assertDispatched('notify',fn($event,$params)=>$params[0]['type']==='error'
                && str_contains($params[0]['message'],(string)($bill->number?:$bill->id))
                && str_contains(strtolower($params[0]['message']),'pay') && str_contains(strtolower($params[0]['message']),'open a ticket'));}
        }
    }
    // Paying one bill would not lift a second hold, so the refusal names no bill to pay.
    $names=fn(Invoice $i)=>\Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds::invoiceName((int)$i->id);
    CartDisputeGateway::$accountRows[$owner->id]=[[...$dispute,'state'=>'lost','bill_invoice_id'=>(int)$bill->id],[...$dispute,'dispute'=>'stripe:dispute:synthetic_cart_second']];
    $cart=commerceCart($owner);commerceAdd($cart,$hosting,'hosting');
    commerceCheckout($owner,$cart)->assertDispatched('notify',fn($event,$params)=>$params[0]['type']==='error'
        && str_contains($params[0]['message'],$names($original)) && !str_contains($params[0]['message'],$names($bill)));
    foreach(['won','closed'] as $state){
        CartDisputeGateway::$accountRows[$owner->id]=[[...$dispute,'state'=>$state]];
        $cart=commerceCart($owner);commerceAdd($cart,$hosting,'hosting');commerceCheckout($owner,$cart)->assertHasNoErrors();
        same(++$before,Order::count(),'Closed dispute allows new orders without staff release');
    }
    CartDisputeGateway::$accountRows=[];
};
$cases['pricing']=static function()use($fixed):void{extract($fixed);$pin();
    // Preserve issued domain and hosting history while testing later price publication.
    $cart=commerceCart($user);commerceAdd($cart,$product,'pricing-history-placeholder.com',3);
    $hosting=commerceHosting();commerceAdd($cart,$hosting,'hosting');commerceCheckout($user,$cart)->assertHasNoErrors();
    $ordersBefore=Order::count();
    // A retained cart must not silently accept a synced price, even with freshly loaded native relations.
    // Real checkout is needed to verify invoice amounts and rollback, rather than just price calculations.
    $cart = commerceCart($user); $line = commerceAdd($cart, $product, placeholderComFixtureName('synced-price-placeholder.com'));
    $history = [DB::table('invoices')->orderBy('id')->get()->toJson(),DB::table('invoice_items')->orderBy('id')->get()->toJson()];
    $services = DB::table('services')->orderBy('id')->get()->toJson();
    $binding = \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$tlds[0]->server_id)->sole());
    $accepted = fixtureOfferFacts($binding);
    Illuminate\Support\Once::flush();
    $checkout = Livewire\Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits', false);
    Illuminate\Support\Once::flush();
    $otherTab = Livewire\Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits', false);
    foreach (['8.00','5.00'] as $cost) {
        $rates = [];
        foreach ([['register',1],['register',3],['renew',1],['transfer',1]] as [$action,$term]) {
            $rates[] = new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\CatalogueRate($action,$term,$cost,'synthetic',$now,$now->modify('+1 day'));
        }
        fixtureObserveOfferEntry($fixturePorts,$fixtureClock,$binding,'com',$rates);
        Illuminate\Support\Once::flush(); $checkout->call('checkout',['contact'=>commerceOrderContact($user),'save_account'=>false]);
        same($ordersBefore,Order::count(),'A retained cart cannot charge an unseen synced price');
        same($history,[DB::table('invoices')->orderBy('id')->get()->toJson(),DB::table('invoice_items')->orderBy('id')->get()->toJson()],'Sync and refused checkout preserve issued invoices');
        same($services,DB::table('services')->orderBy('id')->get()->toJson(),'Sync leaves existing service prices to the renewal billing projection');
        same(number_format((float)$cost * 1.3, 2, '.', ''), $checkout->get('total')->total, 'Changed total is shown before acceptance');
        same($line->id, $cart->items()->sole()->id, 'Price changes keep the cart line in place');
        $beforeReads = $reads->calls; Illuminate\Support\Once::flush(); $otherTab->call('checkout',['contact'=>commerceOrderContact($user),'save_account'=>false]);
        same($ordersBefore,Order::count(), 'Another tab must accept its own changed offer');
        same($checkout->get('total')->total, $otherTab->get('total')->total, 'Each tab shows the changed total');
        same($beforeReads, $reads->calls, 'Other tabs reuse the same fresh price check');
    }
    // A new active offer revision refreshes evidence once even when the visible retail is unchanged.
    // Only the transfer cost moves here: a read that repeats every price keeps the revision and the cart's check.
    $beforeReads = $reads->calls;
    $rates[3] = new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\CatalogueRate('transfer',1,'5.10','synthetic',$now,$now->modify('+1 day'));
    fixtureObserveOfferEntry($fixturePorts,$fixtureClock,$binding,'com',$rates);
    Illuminate\Support\Once::flush(); $checkout->call('checkout',['contact'=>commerceOrderContact($user),'save_account'=>false]);
    same($ordersBefore+1,Order::count(),'A refreshed cart sells at the synced price');
    same($beforeReads+1, $reads->calls, 'Current active revision receives one refreshed provider check');
    same('6.50',number_format((float)Invoice::latest('id')->first()->items()->sole()->price,2,'.',''),'Customer invoice equals the refreshed native offer after a falling cost');
    // Native mount must also repair an evicted receipt; subsequent clicks reuse it.
    $cart = commerceCart($user); $line = commerceAdd($cart, $product, placeholderComFixtureName('missing-check-placeholder.com'));
    Illuminate\Support\Facades\Cache::forget('domains.checkout.'.$line->checkout_config['domains_check']);
    $beforeReads = $reads->calls; Illuminate\Support\Once::flush();
    $checkout = Livewire\Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits', false);
    same($beforeReads + 1, $reads->calls, 'Cart load repairs missing eligibility');
    // A failed refresh keeps the cart and money untouched, and repeated clicks do not burn reads.
    $clock->instant = $now->modify('+6 minutes'); $reads->available = false;
    Illuminate\Support\Once::flush(); $checkout->call('checkout',['contact'=>commerceOrderContact($user),'save_account'=>false]);
    same($ordersBefore+1,Order::count(), 'Failed eligibility cannot create an order');
    same($line->id, $cart->items()->sole()->id, 'Failed check keeps the cart for retry or editing');
    same($beforeReads + 2, $reads->calls, 'Expired receipt tries to repair itself before refusing');
    Illuminate\Support\Once::flush(); $checkout->call('checkout',['contact'=>commerceOrderContact($user),'save_account'=>false]);
    same($beforeReads + 2, $reads->calls, 'Repeated failed checks share the short backoff');
    $reads->available = true;
    Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::now()->addSeconds(11));
    Illuminate\Support\Once::flush(); $checkout->call('checkout',['contact'=>commerceOrderContact($user),'save_account'=>false]);
    same($ordersBefore+2,Order::count(), 'Retry after a temporary check failure completes checkout');
    Illuminate\Support\Carbon::setTestNow();
};
$cases['transfer']=static function()use($fixed,&$expireTransferAtOrder):void{extract($fixed);$pin();
    $ordersBefore=Order::count();
    // Independent transfer/age scenarios start with a known two-day synthetic observation window.
    // Expire the transfer receipt after its unlocked automatic refresh, at the native order boundary.
    // Locked admission must refuse and offer a working edit-or-remove path.
    $now=$now->modify('+1 second');$clock->instant = $now;activeCommerceFacts($now,$now->modify('+2 days'),$ports);
    activeCommerceCostObservations($now,$now->modify('+2 days'),$ports);
    App\Models\Server::find($tlds[0]->server_id)->settings()->create(['key' => 'domains_transfer_endings', 'value' => 'com']);
    $cart = commerceCart($user); $transfer = $native->product($tlds[0], 'transfer');
    $line = commerceAdd($cart, $transfer, placeholderComFixtureName('expired-transfer-placeholder.com'));
    $checkout = Livewire\Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits', false);
    $beforeReads = $reads->calls; $clock->instant = $now->modify('+6 minutes');$expireTransferAtOrder=true;
    Illuminate\Support\Once::flush(); $checkout->call('checkout',['contact'=>commerceOrderContact($user),'save_account'=>false]);
    same($ordersBefore,Order::count(), 'Expired transfer creates no order');
    same($beforeReads+1,$reads->calls,'Transfer refreshes once before the order; expired locked proof never triggers provider reads');
    same($line->id, $cart->items()->sole()->id, 'Expired transfer stays available to edit or remove');
    $notice = strtolower(collect($checkout->effects['dispatches'])->firstWhere('name', 'notify')['params'][0]['message'] ?? '');
    expect(str_contains($notice, 'edit') && str_contains($notice, 'remove') && str_contains($notice, 'transfer'),
        'Expired transfer must offer a working edit-or-remove action; got: '.$notice);
    $line->fresh()->update(['checkout_config' => ['domain' => $line->checkout_config['domain']]]);
    commerceCheckout($user, $cart);
    same($ordersBefore+1,Order::count(), 'Editing the transfer obtains fresh proof and completes checkout');
    same(0, DB::transactionLevel(), 'Native checkout leaves no partial transaction');
    // Native configuration must turn a direct-route refusal into its normal error notice, before any cart line or invoice.
    // A service-level exception test cannot exercise Livewire's exception handler.
    app()->instance(CartAdmission::class,$adapter);
    $plan=$product->plans()->where('billing_period',1)->sole();
    foreach ([172799=>true,172800=>false] as $age=>$allowed) {
        $clock->instant=$now->modify('+'.$age.' seconds');$cart=commerceCart($user);$before=Invoice::count();
        $configure=Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])
            ->withQueryParams(['plan'=>$plan->id,'config'=>['domain'=>placeholderComFixtureName('direct-age-'.$age.'-placeholder.com')]])
            ->test(App\Livewire\Products\Checkout::class,['category'=>$product->category,'product'=>$product->slug])->call('checkout',['contact'=>commerceOrderContact($user),'save_account'=>false]);
        same($allowed?1:0,$cart->items()->count(),'Direct configuration respects the exact 48-hour price limit');
        same($before,Invoice::count(),'Configuration never creates an invoice on either side of the limit');
        if (!$allowed) {
            $notice=collect($configure->effects['dispatches']??[])->firstWhere('name','notify')['params'][0]??[];
            expect(($notice['type']??null)==='error'&&str_contains($notice['message']??'','Search again'),'Expired direct offer gives the native plain refusal');
        }
    }
    Livewire\Livewire::withQueryParams([]);$clock->instant=$now;
};
$cases['contact']=static function()use($fixed):void{extract($fixed);$pin();
    // Products\Checkout registered the runtime above; wire its invoice hooks to this partial fixture's adapter and clock.
    $binder=$invoiceBinding;
    app()->instance(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding::class,$binder);$binder->boot();
    // The real stock theme has no order-contact form: its no-argument button needs an account repair path.
    // Native rendering, notifications and invoice rollback cannot be proved with a service-only unit fixture.
    PHPUnit\TextUI\Configuration\Registry::init((new PHPUnit\TextUI\CliArguments\Builder)->fromParameters([]),PHPUnit\TextUI\XmlConfiguration\DefaultConfiguration::create());
    $stockUser=commerceUser();$cart=commerceCart($stockUser);
    $stockUser->properties()->create(['key'=>'address','value'=>'42 Original Street']);
    $line=commerceAdd($cart,$product,placeholderComFixtureName('stock-contact-placeholder.com'));
    $before=[Order::count(),Invoice::count(),Service::count()];
    $stock=Livewire\Livewire::actingAs($stockUser)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits',false);
    $stock->assertSeeHtml('wire:click="checkout"')->assertDontSeeHtml('id="domains-checkout-contact"');
    Illuminate\Support\Once::flush();$stock->call('checkout');
    same($before,[Order::count(),Invoice::count(),Service::count()],'Stock contact refusal creates no order, invoice or service');
    same($line->id,$cart->items()->sole()->id,'Stock contact refusal retains the cart for account repair');
    $stock->assertDispatched('notify',static fn($event,$params)=>($params[0]['type']??null)==='error'
        &&str_contains($params[0]['message'],'Account')&&str_contains($params[0]['message'],'phone')
        &&str_contains($params[0]['message'],'cart')&&!str_contains($params[0]['message'],'below'));
    foreach(['city'=>'Seattle','state'=>'WA','zip'=>'98101','country'=>'United States','phone'=>'+1.2065550100'] as $key=>$value){
        $stockUser->properties()->create(['key'=>$key,'value'=>$value]);
    }
    Illuminate\Support\Once::flush();$stock=Livewire\Livewire::actingAs($stockUser)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits',false);
    Illuminate\Support\Once::flush();$stock->call('checkout');
    same([$before[0]+1,$before[1]+1,$before[2]+1],[Order::count(),Invoice::count(),Service::count()],'Stock checkout succeeds after account repair without a theme change');
    same('+1.2065550100',\Paymenter\Extensions\Servers\Domains\Models\Operation::latest('id')->firstOrFail()->payload['contacts']['registrant']['phone'],'Stock account repair freezes the corrected contact on the order');
    // One saved property must not suppress ordinary fixtures' generated whole order contact.
    $partialUser=commerceUser();$cart=commerceCart($partialUser);
    $partialUser->properties()->create(['key'=>'phone','value'=>'+1.2025550100']);
    commerceAdd($cart,$product,placeholderComFixtureName('partial-account-fixture-placeholder.com'));
    commerceCheckout($partialUser,$cart);
    same($before[0]+2,Order::count(),'Partial-account commerce fixtures still submit a complete order contact');
    same(1,$partialUser->properties()->count(),'Generated fixture contacts do not save missing account details');
};
nativeFixtureCases($cases, compact('clock','reads','adapter','invoiceBinding','user','cart','product','native','prices','bindings','ports','offers','fixturePorts','fixtureClock','tlds'));
$nativeSuccessful = true; echo "Native cart batch admission, mixed invoices, stale selections and eligibility refusals passed.\n";
