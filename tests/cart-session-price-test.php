<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
require __DIR__.'/Support/storefront.php';
use App\Models\{Invoice, InvoiceItem, Order};
use Illuminate\Http\Request;
use Illuminate\Cookie\CookieValuePrefix;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,Edit,Intent,Query};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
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
$visit=static function(string $path='/cart', ?array $payload=null)use(&$jar,$app,$kernel){
    Illuminate\Support\Facades\Cookie::flushQueuedCookies();
    Illuminate\Support\Once::flush(); $app['auth']->forgetGuards(); $app['session']->forgetDrivers();
    $url='http://domains-tests.invalid'.$path;
    $req=$payload===null ? Request::create($url,'GET',[], $jar)
        : Request::create($url,'POST',[], $jar, [], ['CONTENT_TYPE'=>'application/json','HTTP_X_LIVEWIRE'=>'true'], json_encode($payload, JSON_THROW_ON_ERROR));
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
$update=static function(array $snapshot,array $changes=[],array $calls=[])use($visit):array{
    // Livewire handles redirects on the update route. Carry the same cart and session through that request.
    $response=$visit(app('livewire')->getUpdateUri(), ['_token'=>csrf_token(), 'components'=>[[
        'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR), 'updates'=>$changes, 'calls'=>$calls,
    ]]]);
    $component=json_decode($response,true,512,JSON_THROW_ON_ERROR)['components'][0];
    return [json_decode($component['snapshot'],true,512,JSON_THROW_ON_ERROR),$component['effects']];
};
$publish=static function($account,string $ending,int $term,array $rule)use($ports):void{
    $query=new Query($account,[$ending],'register',$term);
    $revision=offerCommerceAsStaff(static fn()=>$ports->readOffers($query,Context::Staff)[0]->revision);
    $ports->apply(Edit::override($account,$ending,new Intent(sell:true,longest:$term,transfers:true),
        [...PricingRule::DEFAULT,...$rule]),$revision);
};
$totals=static fn()=>[Order::count(),Invoice::count()];
$checkout=[['method'=>'checkout','params'=>[],'path'=>'']];

$html=$visit(); $oldCart=$snapshot($html);
$editLink=storefrontDom($html)->query('//a[contains(@href,"/checkout?edit=")]')->item(0)?->getAttribute('href');
expect($editLink!==null,'Native cart links to the stock term editor');
$editor=$visit(parse_url($editLink,PHP_URL_PATH).'?'.parse_url($editLink,PHP_URL_QUERY));
$oneYear=$product->plans()->where('billing_period',1)->sole()->id;
[$editorState,$effects]=$update($snapshot($editor,'products.checkout'),['plan_id'=>(string)$oneYear]);
expect(str_contains($effects['html'],'$7.80'),'Stock editor shows the chosen one-year price before publication');
$publish($binding,'com',3,['markup'=>'50.00']);
[,$save]=$update($editorState,[],$checkout);
same(route('cart'),$save['redirect']??null,'Stock editor saves to the cart');
same($oneYear,$line->fresh()->plan_id,'Native editor saved the selected plan');
[,$fromOlderTab]=$update($oldCart);
expect(substr_count($fromOlderTab['html'],'$9.00')>=2,'Older tab shows the saved line and new cart total on the first update');
$html=$visit();
expect(substr_count($html,'$9.00')>=2,'The redirect shows today’s line and total for review');
same([0,0],$totals(),'Editing and rendering cannot create an order or invoice');
$update($snapshot($html),[],$checkout);
same([1,1],$totals(),'One current cart click places one order and invoice');
same(900,(int)round(InvoiceItem::sole()->price*100),'The invoice uses the price on the destination cart');

$cart=commerceCart($user); commerceAdd($cart,$product,'equal-total-placeholder.com',3);
commerceAdd($cart,$second['product'],'example.net');
$jar['cart']=$cartCookie($cart);
$html=$visit(); $oldCart=$snapshot($html);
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

$nativeSuccessful=true;echo "HTTP cart quote passed.\n";
