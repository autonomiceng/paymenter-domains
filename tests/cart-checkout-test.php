<?php
// Cart checkout: a removed line and a session price; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
require __DIR__.'/Support/storefront.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Order;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Catalogue\Context;
use Paymenter\Extensions\Servers\Domains\Catalogue\Edit;
use Paymenter\Extensions\Servers\Domains\Catalogue\Intent;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Catalogue\Query;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
$cases = [];
$cases['removal'] = static function () use (&$user, &$cart, &$storefront, &$ports, &$binding, &$page, &$event, &$params, &$bought, &$first, &$last, &$harness, &$component, &$view, &$header, &$deliver, &$badge, &$count, &$case, &$shown, &$node, &$line, &$remaining, &$remove, &$keep, &$missing, &$caughtError, &$error, &$logged, &$orders, &$escaped, &$html, &$inject, &$thrown, &$model, &$row, &$frames, &$frame): void {
    extract(offerCommerceFixture());
    $user=commerceUser();$cart=commerceCart($user);
    commerceAdd($cart,$storefront->offer('com','register',3)['product'],'removed-load-placeholder.com',3);
    commerceAdd($cart,$storefront->offer('com','register',1)['product'],'retained-load-placeholder.com');
    // Withdraw only the three-year term; a separate account is unnecessary for this checkout boundary.
    $ports->apply(Edit::override($binding,'com',new Intent(sell:true,longest:1,transfers:true)),offerCommerceAsStaff(static fn()=>$ports->readOffers(new Query($binding,['com'],'register',3),Context::Staff)[0]->revision));
    Illuminate\Support\Once::flush();
    $page=Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class);
    $page->assertDispatched('notify',static fn($event,$params)=>str_contains($params[0]['message'],'removed'));
    Illuminate\Support\Once::flush();$page->call('checkout',['contact'=>commerceOrderContact($user),'save_account'=>false]);
    same(1,App\Models\Order::count(),'The first checkout after page-load Domain removed succeeds');
    $bought=Paymenter\Extensions\Servers\Domains\Models\Operation::latest('id')->first();
    same(['retained-load-placeholder.com',1],[$bought->domain->domain,(int)$bought->term],'Only the remaining domain and its term are bought');
    // Native removal must notify the header on this render, including the final line and a repeated stale removal.
    $cart=commerceCart($user);$first=commerceAdd($cart,$storefront->offer('com','register',1)['product'],'remove-first-placeholder.com');$last=commerceAdd($cart,$storefront->offer('com','register',1)['product'],'remove-last-placeholder.com');
    Illuminate\Support\Once::flush();
    $page=Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class);
    Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$cart->ulid);
    // Mount the native header badge through Livewire. Its theme view prints nothing at zero, which Livewire refuses
    // as a component without a root element, so this fixture wraps the same view; the native listener is unchanged.
    $harness=getenv('PAYMENTER_TEST_FIXTURE').'/resources/views/domains-harness';if(!is_dir($harness)){mkdir($harness,0700,true);}
    file_put_contents($harness.'/cart-badge.blade.php','<div data-cart-badge>@include(\'components.cart\')</div>');
    Livewire\Livewire::listen('render',static function($component,$view)use($harness):void{if($component instanceof App\Livewire\Components\Cart){$view->setPath($harness.'/cart-badge.blade.php');}});
    $header=static function(App\Models\Cart $cart)use($user){Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$cart->ulid);
        return Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Components\Cart::class);};
    // Deliver cartUpdated through the badge's registered listener, as the browser does after the response.
    $deliver=static function($badge,$cart,int $count,string $case):void{Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$cart->ulid);
        $badge->dispatch('cartUpdated');same($count,$badge->get('cartCount'),'Native header shows the remaining count without navigation: '.$case);
        $shown=storefrontDom($badge->html())->query('//*[@data-cart-badge]//a//div');
        same($count?[(string)$count]:[],array_map(static fn($node)=>trim($node->textContent),iterator_to_array($shown)),'Header badge prints the count, and nothing at zero: '.$case);};
    $badge=$header($cart);same(2,$badge->get('cartCount'),'Header starts with both cart lines');
    foreach([['ordinary',$first,1],['final line',$last,0],['repeated stale',$last,0]]as[$case,$line,$remaining]){
        Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$cart->ulid);
        $page->call('removeProduct',$line->id);
        expect(collect($page->effects['dispatches']??[])->contains('name','cartUpdated'),'Customer removal dispatches the header refresh before navigation');
        same($remaining,$cart->items()->count(),'Customer removal updates the cart immediately');
        $deliver($badge,$cart,$remaining,$case);
    }
    // A native remove commits the deletion before recalculating the remaining line's gateway choices.
    $cart=commerceCart($user);$remove=commerceAdd($cart,$storefront->offer('com','register',1)['product'],'remove-recalc-placeholder.com');$keep=commerceAdd($cart,$storefront->offer('com','register',1)['product'],'keep-recalc-placeholder.com');
    Illuminate\Support\Once::flush();$page=Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class);
    $badge=$header($cart);same(2,$badge->get('cartCount'),'Header starts with both recalculation lines');
    $missing=App\Models\Gateway::create(['name'=>'Synthetic missing gateway','type'=>'gateway','extension'=>'MissingFixtureGateway','enabled'=>true]);
    $caughtError=null;Livewire\Livewire::listen('exception',static function($component,$error)use(&$caughtError):void{if($component::class===App\Livewire\Cart::class){$caughtError=$error;}});
    $logged=[];Illuminate\Support\Facades\Log::listen(static function($event)use(&$logged):void{if($event->message==='Domains cart recalculation failed after removal.'){$logged[]=[$event->level,$event->context];}});
    Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$cart->ulid);$orders=App\Models\Order::count();
    $escaped=null;try{$page->call('removeProduct',$remove->id);}catch(Throwable $error){$escaped=$error;}
    expect($caughtError!==null,'The real native remove reached its post-delete failure');
    expect($escaped===null,'A committed deletion still gets a successful response');
    same([['warning',['exception_class'=>$caughtError::class]]],$logged,'The recalculation failure is logged once, by class only');
    same(1,$cart->items()->count(),'The item deletion committed before recalculation failed');
    // The browser applies only a successful response: check the effects it receives.
    same(1,collect($page->effects['dispatches']??[])->where('name','cartUpdated')->count(),'The response carries exactly one cart badge update');
    $html=$page->html();expect(!str_contains($html,'removeProduct('.$remove->id.')')&&str_contains($html,'removeProduct('.$keep->id.')'),'The response shows the remaining line only');
    same(App\Classes\Cart::items()->sole()->price->total,$page->get('total')->total,'The response total covers the remaining line');
    $deliver($badge,$cart,1,'gateway failure after a committed deletion');
    same($orders,App\Models\Order::count(),'Error recovery never retries checkout');$missing->delete();
    // A failed reload of the remaining lines is not a gateway failure: it keeps its error instead of an empty cart.
    $cart=commerceCart($user);$remove=commerceAdd($cart,$storefront->offer('com','register',1)['product'],'remove-reload-placeholder.com');$keep=commerceAdd($cart,$storefront->offer('com','register',1)['product'],'keep-reload-placeholder.com');
    Illuminate\Support\Once::flush();$page=Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class);
    $badge=$header($cart);same(2,$badge->get('cartCount'),'Header starts with both reload lines');
    // One shot: the first read of the named model after the committed deletion fails, as a dropped connection would.
    // The error is created where it is thrown, so its trace shows which native step failed.
    $inject=null;$thrown=null;App\Models\CartItem::deleted(static function()use(&$inject):void{if($inject){$inject['armed']=true;}});
    foreach([App\Models\CartItem::class,App\Models\Price::class]as$model){$model::retrieved(static function($row)use(&$inject,&$thrown):void{
        if(($inject['armed']??false)&&$row instanceof $inject['model']){$thrown=new RuntimeException($inject['message']);$inject=null;throw $thrown;}});}
    $frames=static fn(Throwable $error)=>array_map(static fn($frame)=>($frame['class']??'').'::'.($frame['function']??''),$error->getTrace());
    $inject=['model'=>App\Models\CartItem::class,'message'=>'Synthetic remaining line reload failure','armed'=>false];
    $caughtError=null;$logged=[];$escaped=null;
    Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$cart->ulid);
    try{$page->call('removeProduct',$remove->id);}catch(Throwable $error){$escaped=$error;}
    same(null,$inject,'The reload failure fired once');same($thrown,$caughtError,'The real native remove reached the one-shot reload failure');
    expect(in_array('App\\Classes\\Cart::remove',$frames($thrown),true)&&!in_array('App\\Livewire\\Cart::updateTotal',$frames($thrown),true),'The fixture failure is in the native line reload');
    same($thrown,$escaped,'The reload failure is not hidden behind a successful response');
    same([],$logged,'No gateway recovery is logged for a reload failure');
    same([(int)$keep->id],array_map('intval',$cart->items()->pluck('id')->all()),'The item deletion committed and the other line remains');
    $deliver($badge,$cart,1,'reload failure after a committed deletion');
    same($orders,App\Models\Order::count(),'Reload failure never retries checkout');
    // A failure after a complete reload, but outside the gateway lookup, keeps its error too.
    $cart=commerceCart($user);$remove=commerceAdd($cart,$storefront->offer('com','register',1)['product'],'remove-total-placeholder.com');$keep=commerceAdd($cart,$storefront->offer('com','register',1)['product'],'keep-total-placeholder.com');
    Illuminate\Support\Once::flush();$page=Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class);
    $thrown=null;$inject=['model'=>App\Models\Price::class,'message'=>'Synthetic plan price read failure','armed'=>false];
    $caughtError=null;$logged=[];$escaped=null;
    Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$cart->ulid);
    try{$page->call('removeProduct',$remove->id);}catch(Throwable $error){$escaped=$error;}
    same(null,$inject,'The plan price failure fired once');same($thrown,$caughtError,'The real native remove reached the one-shot failure');
    expect(in_array('App\\Livewire\\Cart::updateTotal',$frames($thrown),true)&&!in_array('App\\Helpers\\ExtensionHelper::getCheckoutGateways',$frames($thrown),true),'The fixture failure is in the native total after the reload, outside the gateway lookup');
    same($thrown,$escaped,'A non-gateway failure is not hidden behind a successful response');
    same([],$logged,'No gateway recovery is logged for a non-gateway failure');
    same([(int)$keep->id],array_map('intval',$cart->items()->pluck('id')->all()),'The item deletion committed and the other line remains');
    same($orders,App\Models\Order::count(),'A non-gateway failure never retries checkout');
    echo "First checkout after removal passed.\n";
};
$cases['session-price'] = static function () use (&$fixture, &$secondBinding, &$second, &$admission, &$user, &$key, &$value, &$product, &$storefront, &$cart, &$line, &$app, &$cartCookie, &$jar, &$kernel, &$get, &$path, &$req, &$res, &$cookie, &$componentState, &$html, &$name, &$element, &$snapshot, &$update, &$changes, &$calls, &$publish, &$account, &$ending, &$term, &$rule, &$ports, &$query, &$revision, &$totals, &$checkout, &$oldCart, &$editLink, &$editor, &$oneYear, &$editorState, &$effects, &$binding, &$save, &$fromOlderTab, &$legacy, &$legacyReview, &$fixed, &$retail, &$reviewed, &$price): void {
    extract($fixture=offerCommerceFixture()); storefrontViews();
    [$secondBinding,$second]=offerCommerceSecond($fixture);
    app()->instance(CartAdmission::class,$admission);
    $user=commerceUser();
    foreach (['address'=>'1 Main Street','city'=>'Seattle','state'=>'WA','zip'=>'98101','country'=>'United States','phone'=>'+1.2065550100'] as $key=>$value) {
        $user->properties()->create(['key'=>$key,'value'=>$value]);
    }
    $product=$storefront->offer('com','register',3)['product'];
    $cart=commerceCart($user); $line=commerceAdd($cart,$product,'session-price-placeholder.com',3);
    config(['session.driver'=>'file','session.files'=>getenv('PAYMENTER_TEST_FIXTURE').'/storage/framework/sessions']);
    $app['session']->forgetDrivers();
    $cartCookie=static fn($cart)=>$app['encrypter']->encrypt(CookieValuePrefix::create('cart',$app['encrypter']->getKey()).$cart->ulid,false);
    $jar=['cart'=>$cartCookie($cart)];
    $app['session']->driver()->start(); auth()->login($user); session()->put(['currency'=>'USD','user_session'=>App\Models\UserSession::create(['user_id'=>$user->id,'last_activity'=>now()])->ulid]); $app['session']->driver()->save();
    $jar[config('session.cookie')]=$app['encrypter']->encrypt(CookieValuePrefix::create(config('session.cookie'),$app['encrypter']->getKey()).session()->getId(),false);
    $kernel=$app->make(Illuminate\Contracts\Http\Kernel::class);
    $get=static function(string $path='/cart')use(&$jar,$app,$kernel){
        Illuminate\Support\Facades\Cookie::flushQueuedCookies();
        Illuminate\Support\Once::flush(); $app['auth']->forgetGuards(); $app['session']->forgetDrivers();
        $req=Request::create('http://domains-tests.invalid'.$path,'GET',[], $jar);
        $res=$kernel->handle($req);
        foreach($res->headers->getCookies() as $cookie){$jar[$cookie->getName()]=$cookie->getValue();}
        $kernel->terminate($req,$res);
        same(200,$res->getStatusCode(),'Native request '.$path.' renders: '.substr(strip_tags($res->getContent()),0,160));
        return $res->getContent();
    };
    $componentState=static function(string $html,string $name='cart'):DOMElement{
        foreach (storefrontDom($html)->query('//*[@*[name()="wire:snapshot"]]') as $element) {
            $snapshot=json_decode($element->getAttribute('wire:snapshot'),true,512,JSON_THROW_ON_ERROR);
            if ($snapshot['memo']['name']===$name) { return $element; }
        }
        throw new RuntimeException('Native component missing: '.$name);
    };
    $snapshot=static fn(string $html,string $name='cart')=>json_decode($componentState($html,$name)->getAttribute('wire:snapshot'),true,512,JSON_THROW_ON_ERROR);
    $update=static function(array $snapshot,array $changes=[],array $calls=[]):array{
        Illuminate\Support\Once::flush(); request()->headers->set('X-Livewire','true');
        return app('livewire')->update($snapshot,$changes,$calls);
    };
    $publish=static function($account,string $ending,int $term,array $rule)use($ports):void{
        $query=new Query($account,[$ending],'register',$term);
        $revision=offerCommerceAsStaff(static fn()=>$ports->readOffers($query,Context::Staff)[0]->revision);
        $ports->apply(Edit::override($account,$ending,new Intent(sell:true,longest:$term,transfers:true),
            [...PricingRule::DEFAULT,...$rule]),$revision);
    };
    $totals=static fn()=>[Order::count(),Invoice::count()];
    $checkout=[['method'=>'checkout','params'=>[],'path'=>'']];

    $html=$get(); $oldCart=$snapshot($html);
    $editLink=storefrontDom($html)->query('//a[contains(@href,"/checkout?edit=")]')->item(0)?->getAttribute('href');
    expect($editLink!==null,'Native cart links to the stock term editor');
    $editor=$get(parse_url($editLink,PHP_URL_PATH).'?'.parse_url($editLink,PHP_URL_QUERY));
    $oneYear=$product->plans()->where('billing_period',1)->sole()->id;
    [$editorState,$effects]=$update($snapshot($editor,'products.checkout'),['plan_id'=>(string)$oneYear]);
    expect(str_contains($effects['html'],'$7.80'),'Stock editor shows the chosen one-year price before publication');
    $publish($binding,'com',3,['markup'=>'50.00']);
    [,$save]=$update($editorState,[],$checkout);
    same(route('cart'),$save['redirect']??null,'Stock editor saves to the cart');
    same($oneYear,$line->fresh()->plan_id,'Native editor saved the selected plan');
    [,$fromOlderTab]=$update($oldCart);
    expect(substr_count($fromOlderTab['html'],'$9.00')>=2,'Older tab shows the saved line and new cart total on the first update');
    $html=$get();
    expect(substr_count($html,'$9.00')>=2,'The redirect shows today’s line and total for review');
    same([0,0],$totals(),'Editing and rendering cannot create an order or invoice');
    $update($snapshot($html),[],$checkout);
    same([1,1],$totals(),'One current cart click places one order and invoice');
    same(900,(int)round(InvoiceItem::sole()->price*100),'The invoice uses the price on the destination cart');

    $cart=commerceCart($user); commerceAdd($cart,$product,'equal-total-placeholder.com',3);
    commerceAdd($cart,$second['product'],'example.net');
    $jar['cart']=$cartCookie($cart);
    $html=$get(); $oldCart=$snapshot($html);
    expect(str_contains($html,'$33.00')&&str_contains($html,'$6.50')&&str_contains($html,'$39.50'),'Stock cart shows the original amounts and total');
    $legacy=$oldCart;
    unset($legacy['memo']['domains_quote'],$legacy['checksum']);
    $legacy['checksum']=Livewire\Mechanisms\HandleComponents\Checksum::generate($legacy);
    [,$legacyReview]=$update($legacy,[],$checkout);
    same([1,1],$totals(),'A pre-upgrade snapshot needs a render before checkout');
    expect(str_contains($legacyReview['html'],'$39.50'),'Pre-upgrade checkout returns the priced cart');
    $fixed=static fn(string $retail)=>['mode'=>'fixed','fixed'=>['register'=>$retail,'renew'=>'10.40','transfer'=>'9.10']];
    $publish($binding,'com',3,$fixed('11.45'));
    $publish($secondBinding,'net',1,$fixed('7.25'));
    [$reviewed,$effects]=$update($oldCart,[],$checkout);
    same([1,1],$totals(),'An unchanged total cannot authorize changed line amounts');
    $html=$effects['html'];
    expect(str_contains($html,'$32.25')&&str_contains($html,'$7.25')&&str_contains($html,'$39.50'),'Stock cart displays the revised lines and unchanged aggregate');
    $update($reviewed,[],$checkout);
    same([2,2],$totals(),'One click on the revised quote places one order and invoice');
    same([725,3225],Invoice::latest('id')->firstOrFail()->items()->orderBy('price')->pluck('price')
        ->map(static fn($price)=>(int)round($price*100))->all(),'The new invoice contains both displayed line amounts');

    echo "HTTP cart quote passed.\n";
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
