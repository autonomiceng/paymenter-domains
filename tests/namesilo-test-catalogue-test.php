<?php
// Native installed routing/publication/checkout cannot be proven by a standalone provider fake.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/Support/namesilo-test-activation.php';
require __DIR__.'/Support/native-commerce.php';
require_once __DIR__.'/Support/site-dns-default.php';
// Checklist and checkout render the extension's scoped native views.
app('view')->addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
require_once __DIR__.'/Support/FakeRegistrar.php';
use App\Models\{Category,Currency,Invoice,Setting};
use Illuminate\Support\Facades\{Auth, DB, Queue};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDispatch, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Capabilities,CallerPorts,CallerRouting,Context,Edit,Intent,OfferReadiness,OfferScheduler,Query,CatalogueActivation};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferPorts;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\{DnsTemplate,Operation,Tld};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestHoldReasons, StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Money\Native\NativePaidHooks;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
expect(Offers::supportsSales('namesilo'),'Installed catalogue routes NameSilo sales through neutral gates');
\Illuminate\Support\Facades\Schema::create('cache',static function($t):void {
    $t->string('key')->primary();$t->mediumText('value');$t->integer('expiration');
});
function curl_init(): object {return new \stdClass;}
function curl_setopt_array($h,array $options): bool {$GLOBALS['nsCatalogueOptions']=array_replace($GLOBALS['nsCatalogueOptions']??[],$options);return true;}
function curl_getinfo($h,int $option): int {return 200;}
function curl_close($h): void {}
function curl_exec($h): bool {
    same(0,DB::transactionLevel(),'All installed catalogue and checkout reads stay outside locks');
    $o=$GLOBALS['nsCatalogueOptions'];$url=parse_url($o[CURLOPT_URL]);parse_str($url['query'],$p);$command=basename($url['path']);
    same('ote.namesilo.com',$url['host'],'Catalogue and checkout use only OTE');
    $GLOBALS['nsCatalogueCalls'][]=$command;
    if ($command === 'contactAdd') {
        $fields = ['first_name'=>'fn', 'last_name'=>'ln', 'company'=>'cp', 'address'=>'ad', 'address2'=>'ad2',
            'city'=>'cy', 'state'=>'st', 'zip'=>'zp', 'country'=>'ct', 'email'=>'em', 'phone'=>'ph'];
        $GLOBALS['nsCatalogueContact'] = array_map(static fn ($field) => $p[$field], $fields);
    }
    $reply=match($command){
        'getPrices'=>['code'=>300,'com'=>$GLOBALS['nsCatalogueRow']??['registration'=>'10.00','renew'=>'12.00','transfer'=>'11.00'],
            'ai'=>['registration'=>'80.00','renew'=>'80.00','transfer'=>'80.00'],
            'net'=>['registration'=>'13.00','renew'=>'14.00','transfer'=>'15.00']],
        'getAccountBalance'=>['code'=>300,'balance'=>'123.45'],
        'checkRegisterAvailability'=>['code'=>300,'available'=>[['domain'=>$p['domains'],'price'=>'10.00','premium'=>0,'duration'=>1]]],
        'contactAdd'=>['code'=>300,'contact_id'=>'900'],
        'contactList'=>['code'=>300,'contact'=>['contact_id'=>'900','default_profile'=>'0', ...$GLOBALS['nsCatalogueContact']]],
        default=>throw new \RuntimeException('Unexpected synthetic wire command.'),
    };
    $body=json_encode(['request'=>['operation'=>$command],'reply'=>['detail'=>'success']+$reply]);
    $GLOBALS['nsCatalogueClock']->instant=$GLOBALS['nsCatalogueClock']->now()->modify('+1 second');
    return ($o[CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
}
$clock=new FakeClock(new \DateTimeImmutable('2026-11-03T12:00:00Z'));app()->instance(Clock::class,$clock);$now=$clock->now();$GLOBALS['nsCatalogueClock']=$clock;CallerRouting::reset();
Currency::firstOrCreate(['code'=>'USD'],['name'=>'US Dollar','format'=>'1,000.00','prefix'=>'$','suffix'=>'']);
Category::create(['name'=>'Domains','slug'=>'domains']);
fixtureBusinessChoice(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRules::KEY,PricingRule::DEFAULT);
auth()->login($staff);$binding=AccountBindings::binding($account->fresh());$bindings=app(AccountBindings::class);
same('active',CatalogueActivation::routeState()['state'],'Real fresh installation has already activated current catalogue');
// This commerce fixture needs a reviewed renewal path, including both billing switches.
$writes->run($review('test_renewal'),['accept'=>true,'verified'=>true]);
$ports=CallerPorts::routed();$scheduler=OfferScheduler::routed();$storefront=app(Storefront::class);
$offerPorts=new OfferPorts($bindings,$clock);same(25,$offerPorts->allowance($binding,RequestOrigin::Background),'NameSilo TEST shares catalogue headroom');
$scheduler->sync($binding);$scheduler->tick(1);
same(['getPrices'],$GLOBALS['nsCatalogueCalls'],'One installed account feed discovers all TLDs');
same(3,Tld::where('server_id',$binding->serverId)->count(),'All priced suffixes are retained');
$revision=static fn()=>$ports->readOffers(new Query($binding,['com'],'register'),Context::Staff)[0]->revision;
$template = DB::transaction(fn () => DnsTemplate::create(['name'=>'Synthetic purchase nameservers','enabled'=>true,
    'nameservers'=>['ns1.provider.example','ns2.provider.example'], 'edited_by'=>$staff->id, 'reason'=>'Review default nameservers']));
siteDnsFixture($template->id);
$ports->apply(Edit::override($binding,'com',new Intent(sell:true,longest:10,transfers:true)),$revision());
$ports->apply(Edit::seller($binding,'com',['register','transfer']),$revision());
same('ready',$scheduler->status($binding,'com')['state'],'Price sync supplies the current terms');
$refuses=static function(callable $work):void {try{$work();}catch(\Throwable){return;}throw new \RuntimeException('Expected refusal.');};
$offer=$storefront->offer('com','register',1);
same(['$13.00','$15.60'],[$offer['price'],$offer['renew']],'Installed public route prices annual registration and retained renewal');
expect($storefront->hasTransferOffers(),'NameSilo annual transfers follow the same seller and price gates');
$readiness=OfferReadiness::routed()->review($account->fresh(),['registration'=>true,'transfer'=>true,'renewal'=>true]);
same(null,$readiness['missing'],'Neutral activation readiness accepts supported NameSilo prices');
$capabilities=Capabilities::routed();
foreach(range(1,10) as $years){
    $storefront->offer('com','register',$years);
    expect($ports->readOffers(new Query($binding,['com'],'renew',$years),Context::Staff)[0]->available,'Enabled renewal term '.$years);
}
same(range(1,10),$capabilities->requireOrder($binding,'com','register',10,nameservers:$template->nameservers),'The installed writer admits ten years');
expect($capabilities->requireRenewal($binding,'com')->renewalSafe,'The price list admits annual renewal');
$refuses(fn()=>$capabilities->requireOrder($binding,'com','register',1));
same(['com','net'],$capabilities->endings($binding,'renew'),'The account list supplies annual renewals only where supported');
$saleFailures=[];
$saleRefuses=static function(callable $work,string $label)use(&$saleFailures):void {
    try{$work();}catch(\DomainException){return;}$saleFailures[]=$label;
};
$before=count($GLOBALS['nsCatalogueCalls']);
$locked=DB::transaction(fn()=>CallerRouting::resolve(AcquisitionOffers::class)->admit([$offer['selection']]));
same('13.00',$locked[0]['snapshot']->retail,'Locked seller admission uses the same exact annual retail');
$preview=$ports->loadBatch([new Query($binding,['com'],'register',1)],Context::Staff)[0][0];
same(null,$preview->afterPublishing(['register:1'=>'13.00','renew:1'=>'15.60'],$clock->now()),
    'A staff price preview keeps the selected site nameservers');
$ten=$storefront->offer('com','register',10);
$lockedTen=DB::transaction(fn()=>CallerRouting::resolve(AcquisitionOffers::class)->admit([$ten['selection']]))[0]['snapshot'];
same([10,'118.0000','153.40'],[$lockedTen->term,$lockedTen->wholesale,$lockedTen->retail],'Ten years lock the first year and nine renewals');
$read=$ports->loadBatch([new Query($binding,['com'],'register',10)],Context::Public)[0][0];
expect($read->forOrder($read->pricingInputs(),['register:10'=>$lockedTen->retail],$clock->now())->decision->available,
    'Rechecking an order price keeps the site nameservers required by NameSilo');
same($before,count($GLOBALS['nsCatalogueCalls']),'Local readiness and locked sale admission never send');
$checklist=\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup($account->fresh(),['label'=>'Connected','reason'=>null]);
$rows=array_column($checklist,null,'label');
$processing=$account->fresh()->processing_enabled;
try {
    foreach([false,true] as $on){
        DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>$on]);
        $states=array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup($account->fresh(),['label'=>'Connected','reason'=>null]),null,'label');
        same($states['Orders']['value'],$states['Registrations']['value'],'Registration availability follows the account Orders state');
    }
} finally { DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>$processing]); }
same('On',$rows['Transfers (Experimental)']['value'],'Checklist accepts installed TEST transfer gate');
$summary=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\EnomLiveActivation::summary($account->fresh(),['registration'=>true,'renewal'=>true,'management'=>true,'transfer'=>true]);
same([10,1,2],array_values($summary['counts']),'Shared activation summary reads each retained NS16 action');
same(2,$summary['tlds'],'Renewals include both annual endings');
same('Cost + 30%',$rows['Customer pays']['value'],'Shared pricing summary uses the current default rule');
same('Used by 1 TLD',$rows['Customer pays']['cause'],'Shared pricing summary counts retained catalogue defaults');
same('.com',$rows['What you sell']['value'],'Checklist uses the current installed NS16 TLD selection');
expect(!str_contains(json_encode($offer,JSON_THROW_ON_ERROR),'experimental'),'Customer offer carries no staff Experimental label');
app(Runtime::class)->boot();
Queue::fake([RunOperation::class]);
$user=commerceUser();
foreach (['address'=>'1 Synthetic Street','city'=>'Seattle','state'=>'WA','zip'=>'98101','country'=>'US','phone'=>'(206) 555-0100'] as $key=>$value) {
    $user->properties()->create(['key'=>$key,'name'=>$key,'value'=>$value]);
}
$cart=commerceCart($user);commerceAdd($cart,$offer['product'],'ns16-checkout-placeholder.com');
commerceCheckout($user,$cart);
same(1,Operation::count(),'Real native checkout binds one NameSilo order');
$op=Operation::sole();same('namesilo',$op->registrar_key,'Checkout freezes the selected NameSilo seller');
same('13.00',$op->policy['price']['retail'],'Invoice retains the admitted price');
// Exercise the installed worker's pre-claim gate with a real purchase seal and a verified order contact.
\App\Helpers\ExtensionHelper::addPayment($op->invoice_id, null, $op->amount);
same('paid', Invoice::findOrFail($op->invoice_id)->status, 'Native payment funds the request');
same([], NativePaidHooks::serviceMissing(), 'Installed service events are ready for the paid worker');
expect($account->fresh()->processing_enabled, 'Orders remain enabled for the paid worker');
expect(app(RuntimePorts::class)->accepted($account->fresh()), 'The paid worker can compose the NameSilo runtime');
expect(app(RuntimeDispatch::class)->current($op), 'The paid worker has the current holding');

$runOrder = static fn () => (new RunOperation($op->id))->handle(app(RuntimeWork::class));
$purchases = static fn (): int => array_count_values($GLOBALS['nsCatalogueCalls'])['registerDomain'] ?? 0;
config(['domains.provider_send_guard' => static function ($provider, $environment, $command): void {
    if ($command === 'registerDomain') { throw new \RuntimeException('Synthetic local purchase refusal'); }
}]);
$runOrder();
config(['domains.provider_send_guard' => null]);
$op->refresh();
same(['held', 'acquisition_definitely_unsent', 0, 1, 1], [$op->state, $op->safe_code, $purchases(),
    array_count_values($GLOBALS['nsCatalogueCalls'])['contactAdd'] ?? 0, array_count_values($GLOBALS['nsCatalogueCalls'])['contactList'] ?? 0],
    'Local refusal with a verified order contact '.json_encode([$op->state, $op->safe_code, $GLOBALS['nsCatalogueCalls']], JSON_THROW_ON_ERROR));
$refused = $op->acquisitionAttemptFacts()->token;
$creditActor = staffUser([...array_keys(Staff::permissions()), 'admin.invoices.update']);
$reviewOrder = static function (string $action) use ($op, $clock, $creditActor): void {
    Auth::setUser($creditActor);
    $op->refresh();
    $ticket = StaffOperationReview::ticket($creditActor->id, $op->domain_id, $op->id, $action,
        StaffOperationReview::stamp($op, $op->domain), $clock);
    (new StaffOperations($clock))->run($creditActor, $op->domain_id, $op->id, $action, $ticket, 'Review the refused NameSilo purchase');
};
$clock->instant = $clock->now()->modify('+31 seconds');
Auth::setUser($creditActor);
$op->refresh();
$releaseOffer = [OperationActions::relevant('release', $op), RequestHoldReasons::releaseBlocked($op)];
same([true, null], $releaseOffer, 'The offered Release hold is enabled '.json_encode($releaseOffer, JSON_THROW_ON_ERROR));
$reviewOrder('release');
same('queued', $op->fresh()->state, 'Staff Release authorizes the retired purchase');
$config = 'domains.namesilo_test.registration';
config([$config => false]);
$runtime = app(RuntimePorts::class);
same([true, false, true], [$runtime->accepted($account->fresh()), $runtime->acquisitionGates($account->fresh())['register'],
    $account->fresh()->processing_enabled], 'Registration closes while runtime and Orders stay enabled');
$beforeGate = $GLOBALS['nsCatalogueCalls'];
$runOrder();
$op->refresh();
$held = [$op->state, $op->safe_code, $op->acquisitionAttemptFacts()->token == $refused,
    OperationActions::relevant('refund', $op), $GLOBALS['nsCatalogueCalls'] === $beforeGate];
same(['held', 'write_acceptance_required', true, true, true], $held,
    'The pre-claim gate retains the refusal and offers a refund without provider calls '.json_encode($held, JSON_THROW_ON_ERROR));
$credit = static fn (): int => PricingRule::minor((string) (\App\Models\Credit::where('user_id', $user->id)
    ->where('currency_code', 'USD')->value('amount') ?? '0.00'));
$beforeCredit = $credit();
$blockCredit = true;
\App\Models\Credit::saving(static function (\App\Models\Credit $row) use (&$blockCredit, $user): void {
    if ($blockCredit && $row->user_id === $user->id) { throw new \RuntimeException('Synthetic credit write interrupted'); }
});
try {
    $reviewOrder('refund');
    throw new \LogicException('Expected the credit write to be interrupted');
} catch (\RuntimeException $error) {
    same('Synthetic credit write interrupted', $error->getMessage(), 'Only the credit transaction was interrupted');
} finally { $blockCredit = false; }
$op->refresh();
same(['rejected', true, $beforeCredit], [$op->state, OperationTerminalProof::safe($op, $op->domain), $credit()],
    'The reviewed closure and terminal proof commit before the credit');
$reviewOrder('credit');
app(Refunds::class)->creditRejected($op->id);
$op->refresh();
same(['rejected', $creditActor->id, true, PricingRule::minor($op->amount), $beforeGate], [$op->state,
    \MoneyFacts::actorOf($op), OperationTerminalProof::safe($op, $op->domain),
    $credit() - $beforeCredit, $GLOBALS['nsCatalogueCalls']], 'The reviewed cancel and credit retry return payment once');
config([$config => true]);

// Real writer/projection proves an unusable feed retracts saved costs, including holder estimates.
auth()->login($staff);
$feedContext=static fn()=>new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(1),$clock);
$applyFeed=static function()use($offerPorts,$binding,$feedContext,$ports,$revision):void {
    foreach($offerPorts->feed($binding)->prices($feedContext()) as $command){
        if($command->tld()==='com'){$ports->apply($command,$revision());}
    }
};
$GLOBALS['nsCatalogueRow']=['registration'=>'10.00','renew'=>'broken','transfer'=>'11.00'];
$applyFeed();
foreach(['register','renew','transfer'] as $action){
    $cost=$ports->loadBatch([new Query($binding,['com'],$action)],Context::Staff)[0][0]->observation();
    if($cost?->enabled!==false||$cost->total!==null){$saleFailures[]='Unusable row retracts saved '.$action.' cost';}
}
$saleRefuses(fn()=>$storefront->offer('com','register',1),'Unusable price row refuses registration at the old cost');
$saleRefuses(fn()=>$storefront->offer('com','transfer',1),'Unusable price row refuses transfer at the old cost');
$saleRefuses(fn()=>$offerPorts->feed($binding)->facts('com',$feedContext()),'Unusable price row refuses a cold facts refresh');
if($capabilities->cost($binding,'com')!==null){$saleFailures[]='Unusable price row removes the holder renewal estimate';}
same('15.60',$capabilities->holder($binding,'com')->retail,'Unusable price row preserves retained holder retail');
$retracted=json_decode(Tld::where('server_id',$binding->serverId)->where('tld','com')->sole()->catalogue_facts,true);
same(['register'=>[],'renew'=>[],'transfer'=>[]],$retracted['terms'],'Price retraction withdraws every action and term');
unset($GLOBALS['nsCatalogueRow']);$applyFeed();
same('$13.00',$storefront->offer('com','register',1)['price'],'A usable row restores registration');
same('12.0000',$capabilities->cost($binding,'com')->total,'A usable row restores the holder cost estimate');
$before=count($GLOBALS['nsCatalogueCalls']);auth()->login($staff);
config(['domains.namesilo_test.registration'=>false]);
$refuses(fn()=>DB::transaction(fn()=>CallerRouting::resolve(AcquisitionOffers::class)->admit([$offer['selection']])));
config(['domains.namesilo_test.registration'=>true]);
$refuses(fn()=>$storefront->offer('com','transfer',2));
$refuses(fn()=>$storefront->offer('net','register',1));
$clock->instant=$clock->now()->modify('+2 days +1 second');
$refuses(fn()=>$storefront->offer('com','register',1));
same($before,count($GLOBALS['nsCatalogueCalls']),'Unsupported terms and stale prices never send');
$applyFeed();
same('$13.00',$storefront->offer('com','register',1)['price'],'A new account feed refreshes the terms');
$before=count($GLOBALS['nsCatalogueCalls']);
$writes->run($review('configure'),['registrar'=>'namesilo','environment'=>'test','credentials'=>['api_key'=>'synthetic-next-key']]);
$refuses(fn()=>DB::transaction(fn()=>CallerRouting::resolve(AcquisitionOffers::class)->admit([$offer['selection']])));
same($before,count($GLOBALS['nsCatalogueCalls']),'Rotated-key sale refusal performs no provider work');
$writes->run($review('processing'),['enabled'=>true,'confirmed'=>true]);
foreach($saleFailures as $failure){fwrite(STDERR,$failure.PHP_EOL);}
same([],$saleFailures,'Unusable prices close public and locked sales');
$nativeSuccessful=true;
