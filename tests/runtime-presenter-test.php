<?php
// Installed customer DTO ownership and binding acceptance. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
$pricingNoticeScopes=require __DIR__.'/Support/pricing-editor-notice-scopes.php';
require __DIR__.'/Support/runtime-presenter-fixture.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
// Advisory pages bound decrypt/financial history independently from complete mutation checks.
$history=DB::table('domains_operations')->where('domain_id',$d->id)->first();$history=(array)$history;unset($history['id']);$history['invoice_item_id']=null;$extras=[];
for($j=0;$j<100;$j++){$history['operation_key']=hash('sha256','advisory-history-'.$j);$extras[]=DB::table('domains_operations')->insertGetId($history);}
try{\Paymenter\Extensions\Servers\Domains\Services\HoldingLocks::take($d,null,true);expect(false,'Unbounded advisory history refused');}catch(DomainException $e){expect(str_contains($e->getMessage(),'history'),'Bounded advisory history fails closed');}
DB::table('domains_operations')->whereIn('id',$extras)->delete();
same($pairs[0],$pairs[1],'Installed holding surfaces are identical');
$batch=$presenter->services($user,Domain::pluck('service_id')->all());same(2,count($batch),'Bounded native service batch');
commerceReject(fn()=>$presenter->services($user,array_fill(0,251,1)));
$route=app('router')->getRoutes()->getByName('filament.admin.resources.servers.edit');same(\App\Admin\Resources\ServerResource\Pages\EditServer::class,explode('@',$route->getActionName())[0],'Native generic editor route unchanged');
// Cached native routes and open pages keep their vanilla classes across hydration.
$open=[\Livewire\Livewire::actingAs($staff)->test(\App\Admin\Resources\ServerResource\Pages\EditServer::class,['record'=>$server->id]),
    \Livewire\Livewire::actingAs($staff)->test(\App\Admin\Resources\ServiceResource\Pages\EditService::class,['record'=>$d->service_id])];
$router=app('router');$allRoutes=$router->getRoutes();$cached=new \Illuminate\Routing\RouteCollection;
foreach($allRoutes as $route){$r=clone $route;$r->prepareForSerialization();$cached->add($r);}
$file=$fixture.'/bootstrap/cache/domains-editor-routes.php';file_put_contents($file,'<?php return '.var_export($cached->compile(),true).';');$router->setCompiledRoutes(require $file);
foreach(['servers'=>$server->id,'services'=>$d->service_id] as $kind=>$id){
    $resource=$kind==='servers'?\App\Admin\Resources\ServerResource::class:\App\Admin\Resources\ServiceResource::class;
    $routeName=$resource::getRouteBaseName(\Filament\Facades\Filament::getCurrentPanel()).'.edit';$matched=$router->getRoutes()->match(\Illuminate\Http\Request::create(route($routeName,['record'=>$id],false)));
    $class=explode('@',$matched->getActionName())[0];same($kind==='servers'?\App\Admin\Resources\ServerResource\Pages\EditServer::class:\App\Admin\Resources\ServiceResource\Pages\EditService::class,$class,'Cached route resolves vanilla editor');
    \Livewire\Livewire::actingAs($staff)->test($class,['record'=>$id])->assertSuccessful()->call('$refresh')->assertSuccessful();
}
foreach($open as $page){$page->call('$refresh')->assertSuccessful();} // Pages mounted before the cache change still hydrate.
$router->setRoutes($allRoutes);app('url')->setRoutes($allRoutes);
expect($router->getRoutes()->getByName('filament.admin.resources.domains.view')!==null,'Native discovered domain route survives cache fixture');
// Published reads answer from the owner's records and never for another account.
use App\Models\Service;
use Paymenter\Extensions\Servers\Domains\Contracts\{NoticeChanged,Notices,Reads};
$service=Service::findOrFail($d->service_id);$op=$op->fresh();
expect(Reads::ownsHolding($user,$d->id)&&!Reads::ownsHolding($foreign,$d->id),'Holding ownership needs the native owner');
expect(Reads::ownsInvoice((int)$op->invoice_id)&&!Reads::ownsInvoice(0),'Issued request binds its invoice');
expect(Reads::hasHoldingForServices([0,$d->service_id])&&!Reads::hasHoldingForServices([0]),'Holding found by native service');
same(['pending','reserved',null],[Reads::reservationStatus($d->domain,$user),Reads::reservationStatus($d->domain,$foreign),Reads::reservationStatus('free-'.$d->domain,$user)],'Unfinished order reserves its name');
same([null,null],[Reads::effectiveExpiry($service),Service::whereKey($service->id)->selectRaw(Reads::effectiveExpirySql().' as e')->value('e')],'No expiry before the registrar confirms one');
DB::table('domains_domains')->where('id',$d->id)->update(['status'=>'active','provider_expires_at'=>'2027-03-04']);
same(['2027-03-04','2027-03-04'],[Reads::effectiveExpiry($service),substr((string)Service::whereKey($service->id)->selectRaw(Reads::effectiveExpirySql().' as e')->value('e'),0,10)],'Registrar expiry replaces the service date');
same([[strtolower($d->domain)],[],null],[Reads::activeNames($user),Reads::activeNames($foreign),Reads::reservationStatus($d->domain,$user)],'Active names are the owner\'s only');
// No owner change exists; a raw move of the service and order makes the native rows name another user.
$move=fn(int $to)=>[DB::table('services')->where('id',$service->id)->update(['user_id'=>$to]),DB::table('orders')->where('id',$service->order_id)->update(['user_id'=>$to])];
$move((int)$foreign->id);
same([[strtolower($d->domain)],[],false,false],[Reads::activeNames($foreign),Reads::activeNames($user),Reads::ownsHolding($foreign,$d->id),Reads::ownsHolding($user,$d->id)],'Live names follow the native owner; the holding page and its history stay closed to both');
$move((int)$user->id);
DB::table('domains_domains')->where('id',$d->id)->update(['status'=>$d->status,'provider_expires_at'=>null]);
$account=DB::table('domains_accounts')->where('server_id',$d->server_id)->first();same(false,Reads::hasLiveAccount(),'Test accounts are not live');
DB::table('domains_accounts')->where('id',$account->id)->update(['environment'=>'live','processing_enabled'=>false]);same(true,Reads::hasLiveAccount(),'A disabled live account still counts');
DB::table('domains_accounts')->where('id',$account->id)->update(['environment'=>$account->environment,'processing_enabled'=>$account->processing_enabled]);
$reader=auth()->user();auth()->setUser($user);same(null,Reads::staffServiceStatus($service),'Customers get no staff status');
auth()->setUser($staff);$status=\Paymenter\Extensions\Servers\Domains\Admin\Support\DomainFacts::status($d->fresh());
same(['label'=>$status['label'],'tone'=>$status['tone'],'tooltip'=>\Paymenter\Extensions\Servers\Domains\Admin\Support\DomainFacts::statusLine($status)],Reads::staffServiceStatus($service),'Staff status matches the Domains page');
$reader?auth()->setUser($reader):auth()->forgetUser();
same(false,Reads::complimentary($user),'No complimentary grant');
// Notice facts: after-commit change, then a locked read inside the sender's transaction.
$seen=[];\Illuminate\Support\Facades\Event::listen(NoticeChanged::class,function(NoticeChanged $e)use(&$seen){$seen[]=[$e->serviceId,$e->kind,$e->ref];});
DB::transaction(function()use($op,&$seen){$op->update(['safe_code'=>'contact_details_required']);same([],$seen,'No notice event before commit');});
same([[(int)$d->service_id,'domain',(int)$d->id]],$seen,'Registration change publishes its holding after commit');
try{Notices::noticeFacts($service,'domain',$d->id);expect(false,'Notice facts outside the sender transaction refused');}catch(LogicException){}
DB::transaction(function()use($d,$op,$service,$user){
    same(['key'=>(int)$op->id,'domain'=>$d->domain,'domain_id'=>(int)$d->id,'notice'=>'details_required'],Notices::noticeFacts($service,'domain',$d->id),'Contact hold notice facts');
    $other=Service::where('user_id',$user->id)->whereKeyNot($service->id)->firstOrFail();
    same([null,null,null],[Notices::noticeFacts($other,'domain',$d->id),Notices::noticeFacts($service,'renewed',$op->id),Notices::noticeFacts($service,'hosting',$d->id)],'Another service, kind or request gets no facts');
});
$seen=[];DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Services\ContactSetup::recoveryWrite(fn()=>$op->update(['safe_code'=>'staff_review_required'])));same(1,count($seen),'Each committed change publishes once');
DB::transaction(fn()=>same(null,Notices::noticeFacts($service,'domain',$d->id),'A staff hold sends no notice'));
$pricingNoticeScopes();
// Consumer fixture adapter: each method once, as the consumer's demo seed, flows and paused-site check call it.
require_once __DIR__.'/Support/ConsumerFixtures.php';
use Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures as Fixtures;
$demoServer=\App\Models\Server::withoutEvents(fn()=>\App\Models\Server::create(['name'=>'Synthetic demo','type'=>'server','extension'=>'Domains','enabled'=>true]));
same(['server_id'=>$demoServer->id,'registrar'=>'enom','environment'=>'test'],Fixtures::seedAccount($demoServer->id,'enom',['token'=>'demo-enom']),'Demo account seeded');
expect(\Paymenter\Extensions\Servers\Domains\Support\DemoData::is(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$demoServer->id)->sole())
    &&$demoServer->settings()->where('key','domains_billing_enabled')->sole()->value===false,'Demo account has the demo identity and renewal billing off');
$offer=Fixtures::seedOffer($demoServer->id,'net',['retail'=>'15.99','sell'=>false,'longest'=>3,'transfers'=>true,'fixed'=>['register'=>'15.99','renew'=>'15.99','transfer'=>'15.99'],'retained'=>true]);same(['net','15.99'],[$offer['ending'],$offer['retail']],'Demo offer keeps its retail');
$demoTld=\Paymenter\Extensions\Servers\Domains\Models\Tld::where('server_id',$demoServer->id)->where('tld','net')->sole();
same('15.99',\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing::own($demoTld)['fixed']['register'],'Fixed offer uses the native catalogue writer');
same(false,\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($demoTld->catalogue_intent)['sell'],'Fixture cannot confer saleability from cost alone');
$fixtureProduct=$native->product($tlds[1],'register');$fixtureOrder=\App\Models\Order::withoutEvents(fn()=>\App\Models\Order::create(['user_id'=>$user->id,'currency_code'=>'USD']));
$fixtureService=Service::withoutEvents(fn()=>Service::create(['user_id'=>$user->id,'order_id'=>$fixtureOrder->id,'product_id'=>$fixtureProduct->id,'plan_id'=>$native->annualPlan($fixtureProduct)->id,'quantity'=>1,'price'=>'10.40','currency_code'=>'USD','status'=>'active']));
\App\Models\Property::withoutEvents(fn()=>$fixtureService->properties()->create(['key'=>'domain','value'=>'consumer-placeholder.com']));
$holding=Fixtures::seedHolding($fixtureService->id,'expiring');Fixtures::observeNameservers($holding['holding'],Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence::observed(['ns1.example.com'],'enom_getdns',$clock->now()));
$observed=Paymenter\Extensions\Servers\Domains\Services\ObservationProjection::registrationNameservers(Domain::where('service_id',$fixtureService->id)->sole());
same(['ns1.example.com'],$observed?->toArray()['nameservers'],'Fixture records observed nameservers under holding identity');
$request=Fixtures::seedRequest($holding['holding'],'held');
same(['held','configuration_unavailable'],[$request['state'],$request['safe_code']],'Held demo request seeded');
same(['request'=>$request['request'],'state'=>'succeeded'],Fixtures::complete($request['request'],'succeeded'),'Open demo request completes');
$again=Fixtures::seedRequest($holding['holding'],'held');same([$request['request'],'succeeded'],[$again['request'],$again['state']],'A repeated seed returns the request as it is now');
$seen=Fixtures::inspect(['users'=>[$user->id],'names'=>['consumer-placeholder.com'],'servers'=>[$demoServer->id,(int)$tlds[1]->server_id]]);
same([$holding['holding'],'active',$clock->now()->modify('+10 days')->format('Y-m-d'),true,[[$request['request'],'transfer','succeeded']]],
    [$seen['holdings'][0]['holding'],$seen['holdings'][0]['status'],$seen['holdings'][0]['expires'],$seen['holdings'][0]['demo'],array_map(fn($r)=>[$r['request'],$r['action'],$r['state']],$seen['holdings'][0]['requests'])],'Inspect reports the fixture outcome');
// A synthetic driver reads its demo holding on exactly its own account, never through another identity on that server.
$fixtureBinding=Fixtures::binding((int)$tlds[1]->server_id);
same([['status'=>'active','expires'=>$seen['holdings'][0]['expires']],null,null],[Fixtures::demoHolding($fixtureBinding,'consumer-placeholder.com'),
    Fixtures::demoHolding(new \Paymenter\Extensions\Servers\Domains\Data\AccountBinding($fixtureBinding->registrarKey,$fixtureBinding->serverId,$fixtureBinding->environment,'another-identity'),'consumer-placeholder.com'),
    Fixtures::demoHolding($fixtureBinding,Domain::where('server_id',$fixtureBinding->serverId)->where('domain','!=','consumer-placeholder.com')->value('domain'))],'Demo holding read is scoped to its account and to demo holdings');
same([[$demoServer->id,'net']],array_values(array_filter(array_map(fn($o)=>[$o['server_id'],$o['ending']],$seen['offers']),fn($o)=>$o[0]===$demoServer->id)),'Inspect reports the demo offer');
// Paused-site check: unpaid never-sent work is contained only while the digest still matches.
// A fresh checkout on the same account is the unpaid, never-sent order the containment closes.
$unpaidName=placeholderComFixtureName('contain-unpaid-placeholder.com');activeCommerceFacts($clock->now(),$clock->now()->modify('+1 day'),$ports);
$cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[1],'register'),$unpaidName);commerceCheckout($user,$cart)->assertHasNoErrors();
$d=Domain::where('domain',$unpaidName)->sole();$op=$d->operations()->sole();
StoredWait::unpaid($op,'pending')->check('Checkout leaves the unpaid order waiting for payment with no attempt');same(null,$op->acquisitionAttempt()?->attempt(),'Checkout leaves the unpaid order waiting for payment with no attempt');
$checkout=Fixtures::checkoutOutcome((int)$op->invoice_item_id);
same(['register',1,'waiting',(string)$op->amount,$unpaidName],[$checkout['action'],$checkout['term'],$checkout['state'],$checkout['amount'],$checkout['name']],'Checkout outcome keeps the native frozen request');
expect($checkout['reserved'] && !$checkout['retired_unpaid'],'Unpaid register reserves its name');
$beforeCancel=Fixtures::cancellationStateDigest((int)$op->invoice_id);
$scope=['servers'=>[(int)$d->server_id]];$ref='request:'.$op->id;
// The public read pool is global: an active lease in it is running work, whatever servers the scope names.
$dns=new \Paymenter\Extensions\Servers\Domains\Storefront\Search\PublicDnsQuota();$lease=$dns->acquire($clock->now()->getTimestamp());
expect($lease!==null&&!Fixtures::lifecycleSnapshot($scope)['paused'],'An active public read lease is not paused');$dns->release($lease);
$snapshot=Fixtures::lifecycleSnapshot($scope);expect($snapshot['paused'],'A released lease is paused again');
// A staff change to any protected holding column after the plan refuses the containment.
$mode=DB::table('domains_domains')->where('id',$d->id)->value('price_mode');
DB::table('domains_domains')->where('id',$d->id)->update(['price_mode'=>$mode==='complimentary'?'standard':'complimentary']);
try{DB::transaction(fn()=>Fixtures::containNeverSent($scope,$snapshot['digest'],[$ref]));expect(false,'A changed holding price mode refuses the plan');}catch(DomainException){}
DB::table('domains_domains')->where('id',$d->id)->update(['price_mode'=>$mode]);
expect(in_array(['request'=>$ref,...StoredWait::seed('payment'),'invoice_id'=>(int)$op->invoice_id,'never_sent'=>true],$snapshot['requests'],true),'Unpaid checkout request is never-sent open work');
try{DB::transaction(fn()=>Fixtures::containNeverSent($scope,hash('sha256','stale'),[$ref]));expect(false,'Stale digest refused');}catch(DomainException){}
// A payment Domains has not applied yet still refuses containment.
$status=DB::table('invoices')->where('id',$op->invoice_id)->value('status');DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'paid']);
try{DB::transaction(fn()=>Fixtures::containNeverSent($scope,$snapshot['digest'],[$ref]));expect(false,'A paid invoice refuses containment');}catch(DomainException $e){expect(str_contains($e->getMessage(),'has a payment'),'The refusal names the payment');}
DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>$status]);
// An unnamed open request on the same unpaid invoice refuses the plan before anything changes: cancelling the invoice closes it too.
$peer=(int)substr($request['request'],strlen('request:'));$peerRow=(array)DB::table('domains_operations')->where('id',$peer)->first(['invoice_id','state']);
DB::table('domains_operations')->where('id',$peer)->update(['invoice_id'=>$op->invoice_id,'state'=>'held']);
try{$shared=Fixtures::lifecycleSnapshot($scope);DB::transaction(fn()=>Fixtures::containNeverSent($scope,$shared['digest'],[$ref]));expect(false,'An unnamed open request on the shared invoice refuses containment');}
catch(DomainException $e){expect(str_contains($e->getMessage(),'open request:'.$peer),'The refusal names the other open request on the invoice');}
expect(DB::table('invoices')->where('id',$op->invoice_id)->value('status')===$status,'A refused shared invoice plan changes nothing');StoredWait::unpaid($op,'pending')->check('A refused shared invoice plan changes nothing');
DB::table('domains_operations')->where('id',$peer)->update($peerRow);
$contained=DB::transaction(fn()=>Fixtures::containNeverSent($scope,$snapshot['digest'],[$ref]));$op=$op->fresh();
same(['rejected',Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof::CODE,'cancelled','cancelled',null,$contained['digest']],
    [$op->state,$op->safe_code,DB::table('invoices')->where('id',$op->invoice_id)->value('status'),$d->fresh()->status,$d->fresh()->reservation_name,Fixtures::lifecycleSnapshot($scope)['digest']],
    'Containment closes the order through unpaid retirement and the new digest matches');
$closed=Fixtures::checkoutOutcome((int)$op->invoice_item_id);
expect(!$closed['reserved'] && $closed['retired_unpaid'] && $beforeCancel!==Fixtures::cancellationStateDigest((int)$op->invoice_id),'Retired checkout releases its reservation and changes the cancellation digest');
same(['invoice'=>null,'also'=>[$unpaidName]],Fixtures::closeUnpaid((int)$op->invoice_id,'cancelled'),'Replay of already closed unpaid checkout creates no replacement');
// A payment recorded in a second transaction, after the containment's paid check, finds the order closed and is returned once.
$credit=static fn()=>\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)(\App\Models\Credit::where('user_id',$user->id)->where('currency_code','USD')->value('amount')??'0.00'));$before=$credit();
DB::transaction(fn()=>\App\Helpers\ExtensionHelper::addPayment($op->invoice_id,null,amount:$op->amount));
$refunds=app(\Paymenter\Extensions\Servers\Domains\Services\Refunds::class);$account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->sole();
\Illuminate\Support\Facades\Cache::flush();$refunds->creditRetired($account);$refunds->creditRetired($account);$op=$op->fresh();
same(['rejected','cancelled',$before+\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)$op->amount),1],
    [$op->state,DB::table('invoices')->where('id',$op->invoice_id)->value('status'),$credit(),count(MoneyFacts::lateReturns($op))],'The late payment returns once as account credit and the order stays closed');
$digest=Fixtures::invoiceStateDigest((int)$op->invoice_id);
DB::table('domains_operations')->where('id',$op->id)->update(['safe_code'=>'staff_review_required']);
expect($digest!==Fixtures::invoiceStateDigest((int)$op->invoice_id),'Invoice request change changes its digest');
DB::table('domains_operations')->where('id',$op->id)->update(['safe_code'=>$op->safe_code]);
same($digest,Fixtures::invoiceStateDigest((int)$op->invoice_id),'Restoring invoice state restores digest');
try{DB::transaction(fn()=>Fixtures::cleanup(['users'=>[$foreign->id],'names'=>['consumer-placeholder.com']]));expect(false,'Another user\'s holding is not cleaned up');}catch(DomainException){}
$removed=DB::transaction(fn()=>Fixtures::cleanup(['users'=>[$user->id],'names'=>['consumer-placeholder.com']]));
same([1,1,[]],[$removed['holdings'],$removed['requests'],Fixtures::inspect(['names'=>['consumer-placeholder.com']])['holdings']],'Cleanup removes the fixture holding and its request');
// Consumer reader and notice cases use named fixtures, not private table mutations.
expect(!$offer['available'] && $offer['product_id'] !== null && $offer['plan_id'] !== null, 'Retained native fixture does not become saleable');
foreach (['expired', 'no_expiry', 'reader_unmarked'] as $scenario) {
    $service = Service::withoutEvents(fn()=>Service::create(['user_id'=>$user->id,'order_id'=>$fixtureOrder->id,'product_id'=>$offer['product_id'],
        'plan_id'=>$offer['plan_id'],'quantity'=>1,'price'=>'15.99','currency_code'=>'USD','status'=>'active']));
    \App\Models\Property::withoutEvents(fn()=>$service->properties()->create(['key'=>'domain','value'=>str_replace('_','-',$scenario).'-fixture.net']));
    $seed = Fixtures::seedHolding($service->id,$scenario);
    $reader = Fixtures::demoHolding(Fixtures::binding($demoServer->id),$seed['domain']);
    if ($scenario === 'reader_unmarked') { same(null,$reader,'Unmarked holding is not visible to the demo reader'); continue; }
    same($scenario==='expired'?$clock->now()->modify('-10 days')->format('Y-m-d'):null,$reader['expires'],'Reader retains the named expiry scenario');
    $stored = Domain::where('service_id',$service->id)->sole();
    $locks = DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Services\HoldingLocks::take($stored));
    same(['checkout',null,null],[$locks['identity_source']['kind'],$stored->snapshot['checkout']['invoice_id']??null,$stored->provenance],'Demo holding has structural identity, not provider or payment proof');
    commerceReject(fn()=>$service->update(['quantity'=>2]));
    commerceReject(fn()=>$service->delete());
    $invoiceCount=\App\Models\Invoice::count();
    same(false,app(\Paymenter\Extensions\Servers\Domains\Services\Reminders::class)->remind($stored->id),'Demo holding sends no renewal reminder');
    foreach ([null,$user] as $actor) {
        try { same(null,app(\Paymenter\Extensions\Servers\Domains\Services\DomainBilling::class)->invoice($stored->id,$actor),'Demo holding issues no renewal invoice'); }
        catch (DomainException) { /* No purchase anchor or enabled billing gate. */ }
    }
    same($invoiceCount,\App\Models\Invoice::count(),'Demo holding inspection leaves invoice count unchanged');
    $request=Fixtures::seedRequest($seed['holding'],'transfer_awaiting_code');
    expect(Reads::transferAwaitsCode($service),'Open transfer fixture needs the code');
    $beforeNotices=count($seen);
    $ended=Fixtures::seedRequest($seed['holding'],'nameservers_failed');
    same('rejected',$ended['state'],'Failed change supplies a notice scenario');
    expect(count($seen)>$beforeNotices,'Ending a fixture change emits the actual notice event');
}
$transferOffer=Fixtures::seedOffer((int)$tlds[0]->server_id,'com',[]);
$transferService=Service::withoutEvents(fn()=>Service::create(['user_id'=>$user->id,'order_id'=>$fixtureOrder->id,'product_id'=>$transferOffer['transfer_product_id'],
    'plan_id'=>$transferOffer['transfer_plan_id'],'quantity'=>1,'price'=>'15.99','currency_code'=>'USD','status'=>'active']));
\App\Models\Property::withoutEvents(fn()=>$transferService->properties()->create(['key'=>'domain','value'=>'fixture-transfer.com']));
$transferHolding=Fixtures::seedHolding($transferService->id,'transfer_pending')['holding'];
Fixtures::seedRequest($transferHolding,'transfer_awaiting_code');
expect(Reads::transferAwaitsCode($transferService),'Native transfer service without auth code asks for it');
Fixtures::seedRequest($transferHolding,'transfer_with_code');
expect(!Reads::transferAwaitsCode($transferService),'Native transfer service with auth code does not ask for it');
$unheld=Service::withoutEvents(fn()=>Service::create(['user_id'=>$user->id,'order_id'=>$fixtureOrder->id,'product_id'=>$offer['product_id'],
    'plan_id'=>$offer['plan_id'],'quantity'=>1,'price'=>'15.99','currency_code'=>'USD','status'=>'active']));
\App\Models\Property::withoutEvents(fn()=>$unheld->properties()->create(['key'=>'domain','value'=>'unheld-fixture.net']));
$adoptionGrant=staffUser([\Paymenter\Extensions\Servers\Domains\Admin\Support\Staff::VIEW,\Paymenter\Extensions\Servers\Domains\Admin\Support\Staff::ADOPT_PREVIEW]);
$review=app(\Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionReader::class)->preview(
    new \Paymenter\Extensions\Servers\Domains\Data\Adoption\Target('unheld-fixture.net',$unheld->id,$user->id,$demoServer->id,\Paymenter\Extensions\Servers\Domains\Data\Environment::Test),
    new \Paymenter\Extensions\Servers\Domains\Data\Adoption\StaffContext($adoptionGrant->id,'Review retained demo service'));
expect($review->code!=='ready' && $review->ticket()===null,'Synthetic account cannot authorize adoption');
echo "Installed paired native checkout, held status, service/batch/invoice DTO and foreign-owner refusal passed.\n";$nativeSuccessful=true;
