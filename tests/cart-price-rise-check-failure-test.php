<?php
// A price rise shows "Your cart changed" even when the domain check on cart load fails. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/commerce.php';require __DIR__.'/Support/native-commerce.php';require __DIR__.'/Support/offer-commerce.php';
use App\Models\Order;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{CheckoutRefreshTimeout, EligibilityUnconfirmed};
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\{CartAdmission, CartCheckoutRefresh, CartNotice};
extract(offerCommerceFixture());$user=commerceUser();$cart=commerceCart($user);
$line=commerceAdd($cart,$storefront->offer('com','register',1)['product'],'risen-price-placeholder.com');
Illuminate\Support\Once::flush();app('request')->cookies->set('cart',$cart->ulid);
// The registrar check is not confirmed on this load; checkout runs it again before payment.
$admission=new class($native,$eligibility) extends CartAdmission {
    public bool $display=false; public bool $succeed=false; public ?Throwable $failure=null;
    public function open():void {$this->refresh();}
    public function refresh():void {if($this->succeed){return;}if($this->failure){throw $this->failure;}if($this->display){throw new App\Exceptions\DisplayException('Synthetic checkout refusal');}throw new EligibilityUnconfirmed(null);}
};
CartCheckoutRefresh::boot($admission);
$listeners=(new ReflectionProperty(Livewire\EventBus::class,'listeners'))->getValue(app(Livewire\EventBus::class));
$mount=end($listeners['mount']); $render=end($listeners['render']);
$show=static function($component)use($mount,$render):void{
    Illuminate\Support\Once::flush();
    $mount($component);
    $render($component,view()->file(dirname(__DIR__).'/Domains/resources/views/cart-notice.blade.php'))('<div data-domains-cart-notice></div>');
};
$baseline=static function(?string $amount)use($line):void{
    App\Models\CartItem::whereKey($line->id)->update(['checkout_config->'.CartAdmission::PRICE=>$amount===null?null:json_encode([$amount,['USD',0],$amount])]);
};
$messages=static fn($component)=>collect(array_map(static fn($event)=>$event->serialize(),Livewire\store($component)->get('dispatched',[])))
    ->where('name','notify')->map(static fn($event)=>$event['params'][0]['message']??'')->values()->all();
$amount=number_format(App\Classes\Cart::items()->first()->price->total * $line->quantity,2,'.','');
foreach(['risen','unchanged','missing'] as $case){
    $risen=$case==='risen';
    Livewire\store($component=new App\Livewire\Cart)->set('dispatched',[]);
    // The customer last saw 1.00, so the current line price is a rise.
    $baseline($case==='missing'?null:($risen?'1.00':$amount));
    $show($component);$notice=CartNotice::get($component);
    if($risen){
        same('Your cart changed',$notice['title']??null,'A price rise shows the cart changed notice when the check fails');
        same([$line->id=>'1.00'],$notice['was']??null,'The notice keeps the price the customer last saw');
        expect(!in_array('We couldn’t confirm the price and term for risen-price-placeholder.com with the registrar, so checkout is paused. Try again in a few minutes, or remove it from your cart.',$messages($component),true),'A price rise does not say the domain could not be checked');
    }else{
        expect(($notice['title']??null)!=='Your cart changed'&&($notice['was']??[])===[],'No price change shows no cart changed notice');
        same(['We couldn’t confirm your domain','We couldn’t confirm the price and term for risen-price-placeholder.com with the registrar, so checkout is paused. Try again in a few minutes, or remove it from your cart.',['risen-price-placeholder.com']],
            [$notice['title']??null,$notice['text']??null,$notice['names']??null],'A failed check with no price change says why checkout waits, in the cart notice');
        same([],$messages($component),'The reason is the cart notice, not a passing toast');
    }
}
$admission->display=true;
Livewire\store($component=new App\Livewire\Cart)->set('dispatched',[]);
$baseline('1.00');
$show($component);
same(['Synthetic checkout refusal'],$messages($component),'A displayed exception is the sole notice after a price change');
same(null,CartNotice::get($component),'A displayed exception adds no price-change notice');
same($amount,number_format((float)$component->total->total,2,'.',''),'A displayed exception still refreshes the total');

// Unrelated hydration retains a failed check separately from a pending price review.
$admission->display=false;
$baseline(null);
$show($component=new App\Livewire\Cart);
$failure=CartNotice::get($component);
same(CartCheckoutRefresh::UNCHECKED_TITLE,$failure['title'],'Failure fixture reaches the failed-check notice');
$dehydrate=end($listeners['dehydrate']);$hydrate=end($listeners['hydrate']);$call=end($listeners['call']);
$context=new class {public array $memo=[];public function addMemo($key,$value):void{$this->memo[$key]=$value;}};
$dehydrate($component,$context);
$hydrate($restored=new App\Livewire\Cart,$context->memo);
$baseline('1.00');
Illuminate\Support\Once::flush();
$render($restored,view()->file(dirname(__DIR__).'/Domains/resources/views/cart-notice.blade.php'))('<div data-domains-cart-notice></div>');
same($failure['title'],CartNotice::get($restored)['title'],'An unrelated update keeps the failed-check notice');
same([$line->id=>'1.00'],CartNotice::get($restored)['was'],'A failed check preserves the previously displayed amount');
$admission->succeed=true;$show($restored);
same([$line->id=>'1.00'],CartNotice::get($restored)['was'],'A successful check retains the price review');
$admission->succeed=false;
$call($restored,'updateQuantity',[$line->id,1],null,static function():void{});
same(null,CartNotice::get($restored),'A relevant edit clears the failed check before rendering');
commerceAdd($cart,commerceHosting(),'');
$orderCount=Order::count();
$checkout=static function(App\Livewire\Cart $component)use($call,$user,$orderCount):void{
    $stopped=false;
    $call($component,'checkout',[['contact'=>commerceOrderContact($user),'save_account'=>false]],null,static function()use(&$stopped):void{$stopped=true;});
    expect($stopped,'Checkout stops before the native action');
    same($orderCount,Order::count(),'Checkout creates no native order');
};
$offersRecovery=static function(array $notice):void{
    expect(preg_match('/\b(?:retry|try again)\b/i',$notice['text'])===1,'The notice offers a retry');
    expect(preg_match('/\bremove\b/i',$notice['text'])===1,'The notice offers domain removal');
};
Log::spy();
$admission->failure=new EligibilityUnconfirmed('115');
$checkout(new App\Livewire\Cart);
Log::shouldHaveReceived('warning')->withArgs(static fn ($message,$details)=>
    ($details['phase']??null)==='checkout_check'&&($details['cause']??null)==='eligibility_unconfirmed'&&($details['registrar_code']??null)==='115'
)->once();
$privateDetail='synthetic private checkout detail';
$admission->failure=new RuntimeException($privateDetail);
$checkout($refused=new App\Livewire\Cart);
$notice=CartNotice::get($refused);
same(['error',['risen-price-placeholder.com']],[$notice['type']??null,$notice['names']??null],'Unexpected failure marks the affected domain');
same(CartCheckoutRefresh::UNCHECKED_TITLE,$notice['title']??null,'An unexpected failure keeps the checkout refusal reason');
expect(!str_contains(json_encode($notice),$privateDetail),'The notice withholds internal error detail');
$offersRecovery($notice);

foreach ([new CheckoutRefreshTimeout,new ReadDeferred(CallReservations::SHARE_USED)] as $removeDomain=>$error) {
    $baseline(null);$admission->failure=$error;$show($restored=new App\Livewire\Cart);
    $notice=CartNotice::get($restored);
    same(['risen-price-placeholder.com'],$notice['names'],'A deferred check names the domain');
    same((bool)$removeDomain,str_starts_with($notice['text'],rtrim(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::LIMIT_REACHED,'.')),'Only a used-up day asks for more than a short wait');
    $offersRecovery($notice);
    $dehydrate($restored,$context);
    same('',$context->memo['domains_quote'],'A deferred check withholds the quote');
    same(null,$line->fresh()->checkout_config[CartAdmission::PRICE]??null,'Hidden prices cannot be remembered as displayed');
    if ($removeDomain) { $line->delete(); Illuminate\Support\Once::flush(); }
    $hydrate($retry=new App\Livewire\Cart,$context->memo);$retry->total=$restored->total;
    $admission->succeed=true;
    $checkout($retry);
    $show($retry);$dehydrate($retry,$context);
    expect($removeDomain ? $context->memo['domains_quote']===null && (float)$retry->total->total===5.0 : !empty($context->memo['domains_quote']),
        'The retry displays the recovered domain quote or the remaining hosting total before the next click');
    $admission->succeed=false;
}
$admission->failure=null;

$nativeSuccessful=true;echo "Cart price rise with a failed check passed.\n";
