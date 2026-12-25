<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real native pricing, Livewire mount and Blade must agree across separate requests.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
require_once __DIR__.'/Support/storefront.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Edit, Intent, Query};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
extract($fixture=offerCommerceFixture());
[$secondBinding,$second]=offerCommerceSecond($fixture);
$user=commerceUser(); $com=$storefront->offer('com','register',3)['product'];
$q=new Query($binding,['com'],'register',3);
$rev=static fn()=>offerCommerceAsStaff(static fn()=>$ports->readOffers($q,Context::Staff)[0]->revision);
$cart=commerceCart($user); $line=commerceAdd($cart,$com,'reload-price-placeholder.com',3);
commerceAdd($cart,$second['product'],'example.net');
$views=getenv('PAYMENTER_TEST_FIXTURE').'/resources/views/reload-cart'; mkdir($views,0700,true);
file_put_contents($views.'/cart.blade.php', '<div>@includeIf(\'domains::cart-notice\')@foreach (\App\Classes\Cart::items() as $item)@includeIf(\'domains::cart-was\',[\'item\'=>$item]){{ $item->price->format($item->price->total) }}@endforeach<span data-current-cart-total>{{ $total?->format($total->total) }}</span></div>');
Illuminate\Support\Facades\View::getFinder()->prependLocation($views);
Illuminate\Support\Facades\View::getFinder()->flush();
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
$open=static function()use($user,$cart){Illuminate\Support\Once::flush();return Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class);};
$page=$open(); same('35.10',number_format((float)$page->get('total')->total,2,'.',''),'Original cart total');
// Native Edit keeps the id while changing the term on another page.
foreach ([1,3] as $term) {
    Illuminate\Support\Once::flush(); app('request')->cookies->set('cart',$cart->ulid);
    $edited=App\Classes\Cart::add($com,$com->plans()->where('billing_period',$term)->sole(),[],
        ['domain'=>'reload-price-placeholder.com'],1,$line->id);
    same($line->id,$edited,'Native Edit retains the cart line id');
    $page=$open(); $dom=storefrontDom($page->html());
    same(null,\Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartNotice::get($page->instance()),'Own term edit raises no cart notice');
    same(0,$dom->query('//s')->length,'Own old term price is not struck');
}
$refreshCart=commerceCart($user);commerceAdd($refreshCart,$com,'mounted-refresh-placeholder.com',3);Illuminate\Support\Once::flush();
$refreshPage=Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$refreshCart->ulid])->test(App\Livewire\Cart::class);
same('28.60',number_format((float)$refreshPage->get('total')->total,2,'.',''),'Independent mounted cart starts at the current price');
$ports->apply(Edit::override($binding,'com',new Intent(sell:true,longest:3,transfers:true),[...PricingRule::DEFAULT,'markup'=>'50.00']),$rev());
$before=[App\Models\Order::count(),App\Models\Invoice::count(),Paymenter\Extensions\Servers\Domains\Models\Operation::count(),$reads->calls];
Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$refreshCart->ulid);$refreshPage->call('$refresh');
$shown=storefrontDom($refreshPage->html());same('$33.00',trim($shown->query('//*[@data-current-cart-total]')->item(0)?->textContent??''),'Mounted refresh renders the current combined cart total');
same('33.00',number_format((float)$refreshPage->get('total')->total,2,'.',''),'Rendered and native totals agree on the existing component');
same('Your cart changed',trim($shown->query('//*[@data-domains-cart-notice]//strong')->item(0)?->textContent??''),'Mounted refresh announces the changed price');
same('Was $28.60',trim($shown->query('//s')->item(0)?->textContent??''),'Mounted refresh strikes the amount this page showed');
same($before,[App\Models\Order::count(),App\Models\Invoice::count(),Paymenter\Extensions\Servers\Domains\Models\Operation::count(),$reads->calls],'Local render creates no order, invoice or provider call');
$ports->apply(Edit::override($secondBinding,'net',new Intent(sell:false,transfers:true)),offerCommerceAsStaff(static fn()=>$ports->readOffers(new Query($secondBinding,['net'],'register'),Context::Staff)[0]->revision));
$page=$open(); $dom=storefrontDom($page->html());
same('Your cart changed',trim($dom->query('//*[@data-domains-cart-notice]//strong')->item(0)?->textContent??''),'Reload announces the changed cart even when another line was removed');
expect(str_contains($page->html(),'example.net'),'The notice still identifies the removed domain');
same('Was $28.60',trim($dom->query('//s')->item(0)?->textContent??''),'cart.price-change: Reload strikes the amount the customer last saw');
same('33.00',number_format((float)$page->get('total')->total,2,'.',''),'Reload shows the new price');
Illuminate\Support\Once::flush(); $page->call('checkout',['contact'=>commerceOrderContact($user),'save_account'=>false]);
same(1,App\Models\Order::count(),'One checkout accepts the price already shown on reload');
$hosting=commerceHosting(); $cart=commerceCart($user);
$item=commerceAdd($cart,$hosting,'unused-placeholder.test');
$open=static function()use($user,$cart){Illuminate\Support\Once::flush();return Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class);};
$open(); Illuminate\Support\Once::flush(); app('request')->cookies->set('cart',$cart->ulid); App\Classes\Cart::updateQuantity($item->id,2);
$page=$open(); $dom=storefrontDom($page->html());
same('10.00',number_format((float)$page->get('total')->total,2,'.',''),'Native quantity edit updates the total');
same(0,$dom->query('//*[@data-domains-cart-notice]')->length,'Own quantity edit is not a retail price change');
same(0,$dom->query('//s')->length,'Own old quantity price is not struck');
// A complimentary account keeps $0.00 when an unrelated update refreshes the mounted cart.
$staff=commerceUser();$staff->update(['role_id'=>App\Models\Role::create(['name'=>'Fund domains','permissions'=>['admin.domains.fund']])->id]);
require_once __DIR__.'/Support/ConsumerFixtures.php';
$comp=commerceUser();Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures::grantComplimentary((int)$comp->id,(int)$staff->id,true,'Approved gift',$clock);
$compCart=commerceCart($comp);commerceAdd($compCart,$com,'comp-refresh-placeholder.com',3);Illuminate\Support\Once::flush();
$compPage=Livewire\Livewire::actingAs($comp)->withCookies(['cart'=>$compCart->ulid])->test(App\Livewire\Cart::class);
same('0.00',number_format((float)$compPage->get('total')->total,2,'.',''),'Complimentary cart mounts at zero');
Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$compCart->ulid);$compPage->call('$refresh');
$shown=storefrontDom($compPage->html());$text=$shown->evaluate('string(//div)');
same('$0.00',trim($shown->query('//*[@data-current-cart-total]')->item(0)?->textContent??''),'Unrelated refresh keeps the zero total');
same(2,substr_count($text,'$0.00'),'Unrelated refresh keeps the zero line price');
same(0,$shown->query('//s')->length,'Unrelated refresh strikes no price');
same('0.00',number_format((float)$compPage->get('total')->total,2,'.',''),'Native total stays zero');
$orders=App\Models\Order::count();Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$compCart->ulid);
$compPage->call('checkout',['contact'=>commerceOrderContact($comp),'save_account'=>false]);
same($orders+1,App\Models\Order::count(),'Checkout accepts the zero price the refresh showed');
$nativeSuccessful=true; echo "Reload price notice passed.\n";
