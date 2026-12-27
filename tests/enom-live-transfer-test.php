<?php
// Native checkout, funding and transfer admission; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionOffers, SaleSelection};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;

$transferEnvironment='live';
require __DIR__.'/Support/enom-transfer-setup.php';
$deny=static function(callable $work):void {try{$work();throw new RuntimeException('Expected refusal');}catch(DomainException){}};
$off=static fn()=>$write('processing',['enabled'=>false,'confirmed'=>true]);
expect(!(new Accounts($binding))->featureAccepted('transfer'),'A connected Live account takes no transfers before requests are on');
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
config(['domains.enom_live.accounts.live-uid.evidence.history.transfer'=>null]);
$activate();expect(!(new Accounts($binding))->featureAccepted('transfer'),'Requests on take no transfers without the dated transfer answer');$publicOffers(false,'Without the dated answer');
config(['domains.enom_live.accounts.live-uid.evidence'=>$evidence]);
// A dated answer added while requests are on: nothing is sold or sent until the worker has saved the History that proves the charge.
expect(!(new Accounts($binding))->featureAccepted('transfer'),'An answer added later takes no transfers before its History is saved');$publicOffers(false,'Answer added, History not saved');$deny(fn()=>TransferPrecheck::rules($selection));
$deny(fn()=>\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomPurchaseSend::withPurchase($binding,static fn()=>null,null,'transfer'));
$turn=static function()use($server):void {
    DB::table('domains_runtime_turns')->where(['producer'=>'operation','server_id'=>$server->id])->delete(); // The fixture parks the worker an hour ahead.
    app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class)->tickOperations();
};
$turn();
expect((new Accounts($binding))->featureAccepted('transfer'),'The worker saves the History and transfers open without a toggle');$write('publish',[],$tld->id);$transferProduct=app(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::class)->product($tld,'transfer');expect($transferProduct!==null,'Reviewed active Live transfer has its published native product');$publicOffers(true,'After acceptance');$listed=config('domains.enom_live.accounts');config(['domains.enom_live.accounts'=>[]]);$publicOffers(false,'Off the site list');config(['domains.enom_live.accounts'=>$listed]);$publicOffers(true,'Listed again');
$liveStore = app(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class);
$livePrice = $transferProduct->plans()->sole()->prices()->sole()->getRawOriginal();
DB::table('prices')->where('id', $livePrice['id'])->delete();
Cache::flush();
$liveCalls = $GLOBALS['enomWire']['forms'];
same(null, array_column($liveStore->endings(), null, 'tld')['com']['transfer'] ?? null, 'A Live quote-only seller does not publish a transfer price');
$entry = Illuminate\Http\Request::create('/domains/transfer');
$entry->setLaravelSession(app('session')->driver());
$page = (new \Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedTransferController($liveStore))->show($entry)->getData();
same(true, $page['quote'], 'Accepted Live quote-only seller enables the generic request');
same('transfer_quote', $liveStore->check('example.com', true)['status'], 'Live lookup uses the same quote availability');
same($liveCalls, $GLOBALS['enomWire']['forms'], 'The Live quote path never contacts the registrar');
DB::table('prices')->insert($livePrice);
Cache::flush();
$off();$publicOffers(false,'Requests off');
$activate();$publicOffers(true,'Requests back on');
same([60,60],TransferPrecheck::rules($selection),'TLDs for sale are used only after Live acceptance');
// Another answer about the order history: the saved History no longer proves a charge, so transfers wait until the worker has saved the new one.
$lag=$evidence['history']['transfer']['lag'];
foreach([$lag+60,$lag] as $answered){
    config(['domains.enom_live.accounts.live-uid.evidence.history.transfer.lag'=>$answered]);
    expect(!(new Accounts($binding))->featureAccepted('transfer'),'A changed answer takes no transfers before its History is saved');$turn();
    expect((new Accounts($binding))->featureAccepted('transfer'),'The worker saves the changed History and transfers open again');
}
foreach(['requests_off','evidence_removed'] as $missing){
    $blockedCart=commerceCart($user);commerceAdd($blockedCart,$transferProduct,placeholderComFixtureName('live-transfer-'.str_replace('_','-',$missing).'-placeholder.com'));
    $sale=CallerRouting::resolve(AcquisitionOffers::class)->selection('com','transfer',1);
    if($missing==='requests_off'){$off();}else{config(['domains.enom_live.accounts.live-uid.evidence'=>null]);}
    $debts=[App\Models\Order::count(),App\Models\Invoice::count(),Operation::count()];
    commerceCheckout($user,$blockedCart)->assertDispatched('notify',fn($event,$params)=>$params[0]['type']==='error');
    same($debts,[App\Models\Order::count(),App\Models\Invoice::count(),Operation::count()],$missing.' transfer has no payable debt');
    try{DB::transaction(fn()=>CallerRouting::resolve(AcquisitionOffers::class)->admit([$sale]));throw new LogicException('Locked transfer admission must refuse');}catch(DomainException){}
    config(['domains.enom_live.accounts.live-uid.evidence'=>$evidence]);$activate();
}
$cart=commerceCart($user);commerceAdd($cart,$transferProduct,placeholderComFixtureName('live-transfer-placeholder.com'));commerceCheckout($user,$cart)->assertHasNoErrors();
$op=Domain::where('domain',placeholderComFixtureName('live-transfer-placeholder.com'))->sole()->operations()->sole();
$withdraw=static fn()=>config(['domains.enom_live.accounts.live-uid.evidence'=>null]);$restore=static fn()=>config(['domains.enom_live.accounts.live-uid.evidence'=>$evidence]);
$withdraw();$calls=count($GLOBALS['enomWire']['forms']);
expect(app(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::class)->stop(App\Models\Invoice::findOrFail($op->invoice_id))!==null,'A withdrawn dated answer blocks payment on an issued transfer invoice');
same($calls,count($GLOBALS['enomWire']['forms']),'Transfer payment refusal uses local facts only');$restore();
// Partial credit must not authorize collecting the rest after the dated answer is withdrawn.
$pay=static fn()=>Livewire\Livewire::actingAs($user)->test(App\Livewire\Invoices\Show::class,['invoice'=>App\Models\Invoice::findOrFail($op->invoice_id)])->set('selectedMethod','credit')->call('processPayment');
App\Models\Credit::updateOrCreate(['user_id'=>$user->id,'currency_code'=>'USD'],['amount'=>'0.01']);$pay();
same(['pending',1],[App\Models\Invoice::findOrFail($op->invoice_id)->status,App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->count()],'Native credit pays only part of the Live invoice');
App\Models\Credit::where('user_id',$user->id)->update(['amount'=>'500.00']);$withdraw();
$paymentRows=static fn()=>[App\Models\Invoice::findOrFail($op->invoice_id)->getRawOriginal(),App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->orderBy('id')->get()->map(fn($r)=>$r->getRawOriginal())->all(),$op->fresh()->getRawOriginal(),App\Models\Credit::where('user_id',$user->id)->sole()->getRawOriginal()];
$beforePayment=$paymentRows();$calls=count($GLOBALS['enomWire']['forms']);$refusedPayment=$pay();
same($beforePayment,$paymentRows(),'Refused remainder preserves the invoice, partial receipt, operation and credit');
$refusedPayment->assertDispatched('notify',fn($event,$params)=>$params[0]===['message'=>'Domains can’t be ordered right now. Please try again later.','type'=>'error']);
same($calls,count($GLOBALS['enomWire']['forms']),'Partial-payment refusal makes no name read');
$restore();$pay();same('paid',App\Models\Invoice::findOrFail($op->invoice_id)->status,'The restored answer allows the remaining native credit payment');
$withdraw();$calls=count($GLOBALS['enomWire']['forms']);
same(null,app(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::class)->stop(App\Models\Invoice::findOrFail($op->invoice_id)),'A fully paid Live invoice stays outside the pay gate');
same($calls,count($GLOBALS['enomWire']['forms']),'A fully paid Live invoice makes no name read');$restore();
$write('tld_settings',['enabled'=>true,'register'=>true,'transfer'=>false,'renew'=>true,'max_years'=>1],$tld->id);
$offIntent=$tld->fresh()->catalogue_intent;
$publicOffers(false,'Requests on and the TLD’s Transfers off');
echo "Live transfer admission and partial-payment refusals passed without sockets.\n";$nativeSuccessful=true;
