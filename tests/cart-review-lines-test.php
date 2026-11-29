<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
require __DIR__.'/Support/storefront.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,Edit,Intent,Query};
use Paymenter\Extensions\Servers\Domains\Services\{CartNotice,PricingRule};
extract($fixture=offerCommerceFixture());storefrontViews();
[$secondBinding,$second]=offerCommerceSecond($fixture);
$user=commerceUser();$cart=commerceCart($user);
$product=$storefront->offer('com','register',3)['product'];
$line=commerceAdd($cart,$product,'review-lines-placeholder.com',3);
$net=commerceAdd($cart,$second['product'],'example.net');
$coupon=App\Models\Coupon::create(['code'=>'REVIEWTEN','type'=>'percentage','value'=>10,'applies_to'=>'price','recurring'=>0]);
$cart->update(['coupon_id'=>$coupon->id]);
$open=static function()use($user,$cart){
    Illuminate\Support\Once::flush();
    return Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class);
};
$oldTab=$open(); $firstTab=$open();
same('31.59',$oldTab->get('total')->total,'Original cart displays discounted prices');
$publish=static function($b,string $ending,string $markup,int $term=1)use($ports):void{
    $q=new Query($b,[$ending],'register',$term);
    $rev=offerCommerceAsStaff(static fn()=>$ports->readOffers($q,Context::Staff)[0]->revision);
    $ports->apply(Edit::override($b,$ending,new Intent(sell:true,longest:$term,transfers:true),[...PricingRule::DEFAULT,'markup'=>$markup]),$rev);
};
$resave=static function($line,int $term)use($cart):void{
    Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$cart->ulid);
    App\Classes\Cart::add($line->product,$line->product->plans()->where('billing_period',$term)->sole(),[],
        ['domain'=>$line->checkout_config['domain']],1,$line->id);
};
$refresh=static function($page)use($cart){
    Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$cart->ulid);
    return $page->call('$refresh');
};
$was=static fn($page)=>CartNotice::get($page->instance())['was']??[];
$resave($line,1);
same('12.87',$refresh($firstTab)->get('total')->total,'The first update shows the new discounted term total');
same([],$was($firstTab),'A term edit alone strikes no price');
$publish($secondBinding,'net','50.00');
same('13.77',$refresh($oldTab)->get('total')->total,'An older tab shows both the term and .net publication');
same([$net->id=>'5.85'],$was($oldTab),'An older tab strikes the discounted .net amount shown before publication');
same([$net->id=>'5.85'],$was($open()),'A fresh tab still shows the pending price change');
same([$net->id=>'5.85'],$was($refresh($firstTab)),'The other tab retains the warning after a fresh GET');
$resave($net,1);
same([$net->id=>'5.85'],$was($open()),'Saving the same .net offer retains its warning');
$nativeSuccessful=true;echo "Cart review lines passed.\n";
