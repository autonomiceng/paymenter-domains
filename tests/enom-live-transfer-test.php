<?php
// Native checkout, funding and transfer admission; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionOffers, SaleSelection};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Environment as WireEnvironment;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer as Policy;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;

$transferEnvironment='live';
require __DIR__.'/Support/enom-transfer-setup.php';
$deny=static function(callable $work):void {try{$work();throw new RuntimeException('Expected refusal');}catch(DomainException){}};
$deny(fn()=>$write('live_transfer',['accept'=>true,'verified'=>true]));
expect(!Policy::accepted($binding),'Activate is required even with verified input');
$publicOffers=static function(bool $expected,string $stage):void {
    $store=app(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class);$calls=$GLOBALS['enomWire']['forms'];Cache::flush();
    same($expected,$store->hasTransferOffers(),$stage.' cold Live transfer offer');
    $rows=array_column($store->endings(),null,'tld');same($expected,($rows['com']['transfer']??null)!==null,$stage.' full Live transfer price');
    same($expected,($rows['com']['transfersOn']??false),$stage.' Live transfer entry fallback');
    same($expected,$store->hasTransferOffers(),$stage.' warm Live transfer offer');
    same($calls,$GLOBALS['enomWire']['forms'],$stage.' public projection never calls provider');
};
$publicOffers(false,'Before acceptance');
$selection=new SaleSelection('com',$server->id,'enom',$binding->fingerprint,0,'transfer',1,'USD',0,0);
$deny(fn()=>TransferPrecheck::rules($selection));
$accept=static function(string $key,array $protocol)use($server,$binding):void {
    $server->settings()->updateOrCreate(['key'=>$key],['encrypted'=>true,'type'=>'string','value'=>json_encode(['fingerprint'=>$binding->fingerprint,...$protocol],JSON_THROW_ON_ERROR)]);
};
$protocol=['route'=>WireEnvironment::Live->origin(),'command'=>'TP_CreateOrder','interval'=>25];
$accept(Policy::KEY,$protocol);expect(!Policy::accepted($binding),'TEST acceptance cannot authorize Live');
$accept('domains_enom_live_transfer',[...$protocol,'route'=>'https://resellertest.enom.com/interface.asp']);expect(!Policy::accepted($binding),'TEST route cannot authorize Live');
$deny(fn()=>$write('test_transfer',['accept'=>true,'verified'=>true]));
config(['domains.enom_live.accounts.live-uid.evidence.history.transfer'=>null]);
$deny($activate);expect(!Policy::accepted($binding),'Missing transfer history still refuses activation without a pilot veto');
config(['domains.enom_live.accounts.live-uid.evidence'=>$evidence]);
$activate();expect(Policy::accepted($binding),'Independent Live acceptance');$write('publish',[],$tld->id);$transferProduct=app(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::class)->product($tld,'transfer');expect($transferProduct!==null,'Reviewed active Live transfer has its published native product');$publicOffers(true,'After acceptance');config(['domains.enom_live.transfer'=>false]);$publicOffers(false,'Deployment off');config(['domains.enom_live.transfer'=>true]);$publicOffers(true,'Deployment restored');
$liveStore = app(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class);
$livePrice = $transferProduct->plans()->sole()->prices()->sole()->getRawOriginal();
DB::table('prices')->where('id', $livePrice['id'])->delete();
Cache::flush();
$liveCalls = $GLOBALS['enomWire']['forms'];
same([], $liveStore->endings(), 'A Live quote-only seller does not publish a transfer price');
$entry = Illuminate\Http\Request::create('/domains/transfer');
$entry->setLaravelSession(app('session')->driver());
$page = (new \Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedTransferController($liveStore))->show($entry)->getData();
same(true, $page['quote'], 'Accepted Live quote-only seller enables the generic request');
same('transfer_quote', $liveStore->check('example.com', true)['status'], 'Live lookup uses the same quote availability');
same($liveCalls, $GLOBALS['enomWire']['forms'], 'The Live quote path never contacts the registrar');
DB::table('prices')->insert($livePrice);
Cache::flush();
$write('live_transfer',['accept'=>false]);expect(!Policy::accepted($binding),'Live acceptance can be revoked');same(false,app(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class)->hasTransferOffers(),'Revocation invalidates the warm Live offer');$publicOffers(false,'After revoke');
same(false,\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\EnomLiveActivation::defaults($a->fresh())['transfer'],'Saved Enom transfer Off remains the proposed choice');
$write('activate',[...\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\EnomLiveActivation::defaults($a->fresh()),'confirmed'=>true]);
expect(!Policy::accepted($binding),'Reconfirming defaults preserves deliberate account Off');
$write('live_transfer',['accept'=>true]);
same([60,60],TransferPrecheck::rules($selection),'What you sell is used only after Live acceptance');
$server->settings()->create(['key'=>'domains_transfer_endings','value'=>'net']);
$deny(fn()=>TransferPrecheck::rules($selection));
$server->settings()->where('key','domains_transfer_endings')->delete();
foreach(['feature_off','evidence_removed'] as $missing){
    $blockedCart=commerceCart($user);commerceAdd($blockedCart,$transferProduct,placeholderComFixtureName('live-transfer-'.str_replace('_','-',$missing).'-placeholder.com'));
    $sale=CallerRouting::resolve(AcquisitionOffers::class)->selection('com','transfer',1);
    if($missing==='feature_off'){$write('live_transfer',['accept'=>false]);}else{config(['domains.enom_live.accounts.live-uid.evidence'=>null]);}
    $debts=[App\Models\Order::count(),App\Models\Invoice::count(),Operation::count()];
    commerceCheckout($user,$blockedCart)->assertDispatched('notify',fn($event,$params)=>$params[0]['type']==='error');
    same($debts,[App\Models\Order::count(),App\Models\Invoice::count(),Operation::count()],$missing.' transfer has no payable debt');
    try{DB::transaction(fn()=>CallerRouting::resolve(AcquisitionOffers::class)->admit([$sale]));throw new LogicException('Locked transfer admission must refuse');}catch(DomainException){}
    config(['domains.enom_live.accounts.live-uid.evidence'=>$evidence]);if($missing==='feature_off'){$write('live_transfer',['accept'=>true]);}
}
$cart=commerceCart($user);commerceAdd($cart,$transferProduct,placeholderComFixtureName('live-transfer-placeholder.com'));commerceCheckout($user,$cart)->assertHasNoErrors();
$op=Domain::where('domain',placeholderComFixtureName('live-transfer-placeholder.com'))->sole()->operations()->sole();
foreach(['feature_off','evidence_removed'] as $missing){
    if($missing==='feature_off'){$write('live_transfer',['accept'=>false]);}else{config(['domains.enom_live.accounts.live-uid.evidence'=>null]);}
    $calls=count($GLOBALS['enomWire']['forms']);
    expect(app(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::class)->stop(App\Models\Invoice::findOrFail($op->invoice_id))!==null,$missing.' blocks payment on an issued transfer invoice');
    same($calls,count($GLOBALS['enomWire']['forms']),'Transfer payment refusal uses local facts only');
    config(['domains.enom_live.accounts.live-uid.evidence'=>$evidence]);if($missing==='feature_off'){$write('live_transfer',['accept'=>true]);}
}
// Partial credit must not authorize collecting the rest after Live acceptance is removed.
$pay=static fn()=>Livewire\Livewire::actingAs($user)->test(App\Livewire\Invoices\Show::class,['invoice'=>App\Models\Invoice::findOrFail($op->invoice_id)])->set('selectedMethod','credit')->call('processPayment');
App\Models\Credit::updateOrCreate(['user_id'=>$user->id,'currency_code'=>'USD'],['amount'=>'0.01']);$pay();
same(['pending',1],[App\Models\Invoice::findOrFail($op->invoice_id)->status,App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->count()],'Native credit pays only part of the Live invoice');
App\Models\Credit::where('user_id',$user->id)->update(['amount'=>'500.00']);$write('live_transfer',['accept'=>false]);
$paymentRows=static fn()=>[App\Models\Invoice::findOrFail($op->invoice_id)->getRawOriginal(),App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->orderBy('id')->get()->map(fn($r)=>$r->getRawOriginal())->all(),$op->fresh()->getRawOriginal(),App\Models\Credit::where('user_id',$user->id)->sole()->getRawOriginal()];
$beforePayment=$paymentRows();$calls=count($GLOBALS['enomWire']['forms']);$refusedPayment=$pay();
same($beforePayment,$paymentRows(),'Refused remainder preserves the invoice, partial receipt, operation and credit');
$refusedPayment->assertDispatched('notify',fn($event,$params)=>$params[0]===['message'=>'Domains can’t be ordered right now. Please try again later.','type'=>'error']);
same($calls,count($GLOBALS['enomWire']['forms']),'Partial-payment refusal makes no name read');
$write('live_transfer',['accept'=>true]);$pay();same('paid',App\Models\Invoice::findOrFail($op->invoice_id)->status,'Restored acceptance allows the remaining native credit payment');
$write('live_transfer',['accept'=>false]);$calls=count($GLOBALS['enomWire']['forms']);
same(null,app(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::class)->stop(App\Models\Invoice::findOrFail($op->invoice_id)),'A fully paid Live invoice stays outside the pay gate');
same($calls,count($GLOBALS['enomWire']['forms']),'A fully paid Live invoice makes no name read');$write('live_transfer',['accept'=>true]);
$write('live_transfer',['accept'=>false]);
$write('tld_settings',['enabled'=>true,'register'=>true,'transfer'=>false,'renew'=>true,'max_years'=>1],$tld->id);
$offIntent=$tld->fresh()->catalogue_intent;
$write('activate',[...\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\EnomLiveActivation::defaults($a->fresh()),'confirmed'=>true]);
same($offIntent,$tld->fresh()->catalogue_intent,'Activation preserves deliberate TLD transfer Off');
$publicOffers(false,'Retained account and TLD Off');
echo "Live transfer admission and partial-payment refusals passed without sockets.\n";$nativeSuccessful=true;
