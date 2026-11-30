<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Public entry links follow the displayed catalogue.
declare(strict_types=1);
require __DIR__.'/Support/owned.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController,StorefrontController};
use Paymenter\Extensions\Servers\Domains\Services\{Storefront,CheckoutEligibility};
// Exercise the installed customer adapter with independent local TEST deployment and transfer review premises.
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,
    'domains.enom_writes.registration'=>true,'domains.enom_writes.renewal'=>true,'domains.enom_writes.transfer'=>true]);
$binding=\Paymenter\Extensions\Servers\Domains\Services\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$tlds[0]->server_id)->sole());
foreach([\Paymenter\Extensions\Servers\Domains\Services\EnomTestRenewal::class,\Paymenter\Extensions\Servers\Domains\Services\EnomTestTransfer::class] as $type){
App\Models\Server::findOrFail($binding->serverId)->settings()->updateOrCreate(['key'=>$type::KEY],
    ['type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$binding->fingerprint,...$type::protocol($binding)])]);
}
$store=new Storefront($sellers,$prices,$native,$bindings,activeFixtureEligibility($bindings,$clock),$clock);
app()->instance(Storefront::class,$store);
$controller=new OwnedDomainController($owners);$search=new StorefrontController($store);
$request=Request::create('/domains','GET');$request->setUserResolver(fn()=>$user);$request->setLaravelSession(app('request')->session());
$newTransfer('entry-placeholder.com',0,false,false);storefrontViews();
foreach([false,true,false] as $enabled){
    $ports=activeFixturePorts($native);$query=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,['com'],'register');
    $ports->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::override($binding,'com',new \Paymenter\Extensions\Servers\Domains\Catalogue\Intent(sell:true,longest:3,transfers:$enabled)),
        $ports->readOffers($query,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
    $rows=$store->endings();same($enabled,$rows[0]['transfer']!==null,'Displayed transfer offer follows publication');
    $pricing=storefrontDom(view('domains::pricing',['rows'=>$rows,'guest'=>false,'testEnvironment'=>false])->render());
    same($enabled?[$rows[0]['transfer'],0]:[null,1],[$enabled?trim($pricing->query('//td[@data-label="Transfer"]')->item(0)->textContent):null,$pricing->query('//td[@data-label="Transfer"]//*[@data-not-for-sale]')->length],'Price list is the offer source');
    foreach(['list'=>$controller->index($request)->render(),'search'=>$search->search($request)->render()] as $page=>$html){
        same($enabled?1:0,storefrontDom($html)->query('//a[@href="'.route('domains.domains.transfer').'"]')->length,'Transfer entry follows price list: '.$page);
    }
}
foreach([[],[['transfer'=>null]], [['transfer'=>null],['transfer'=>'$0.00']]] as $offers){
    $data=storefrontData();$data['endings']=array_map(fn($row)=>[...$data['endings'][0],...$row],$offers);
    $expected=count($offers)===2?1:0;
    same($expected,storefrontDom(view('domains::search',$data)->render())->query('//a[@href="'.route('domains.domains.transfer').'"]')->length,'Any offered TLD, including a free transfer, enables the search link');
    $empty=storefrontDom(view('domains::index',['domains'=>new \Illuminate\Pagination\LengthAwarePaginator([],0,25),'transfersOffered'=>$expected===1])->render());
    same($expected,$empty->query('//a[@href="'.route('domains.domains.transfer').'"]')->length,'Empty list has only its offered transfer entry');
}
// A TLD in a transfer link matches regardless of case; unsold and non-string endings stay refused.
$ports=activeFixturePorts($native);$query=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,['com'],'register');
$ports->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::override($binding,'com',new \Paymenter\Extensions\Servers\Domains\Catalogue\Intent(sell:true,longest:3,transfers:true)),
    $ports->readOffers($query,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
$transfer=function(array $query)use($store){$r=Request::create('/domains/transfer','GET',$query);$r->setLaravelSession(app('request')->session());
    return (new \Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedTransferController($store))->show($r)->getData();};
$lower=$transfer(['name'=>'example','tld'=>'com']);
same(null,$lower['error'],'Lowercase TLD link reaches a transfer check');
same('example.com',$lower['results'][0]['domain']??null,'Lowercase TLD link checks the named domain');
foreach(['COM','Com',' com '] as $tld){
    $data=$transfer(['name'=>'example','tld'=>$tld]);
    same([$lower['error'],$lower['preferred'],$lower['results']],[$data['error'],$data['preferred'],$data['results']],'TLD link takes the lowercase path: '.$tld);
}
same('idle',$lower['results'][0]['status'],'The entry page itself sends no registrar check');
foreach(['NET'=>'We don’t offer transfers for .net domains.','net'=>'We don’t offer transfers for .net domains.','C*M'=>'We don’t offer transfers for this ending.'] as $tld=>$message){
    $data=$transfer(['name'=>'example','tld'=>$tld]);
    expect(str_starts_with((string)$data['error'],$message),'Unsold TLD link is refused: '.$tld);
    same([],$data['results'],'Unsold TLD link checks no other name: '.$tld);
}
$data=$transfer(['name'=>'example','tld'=>['COM']]);
same(['com',null],[$data['preferred'],$data['error']],'Non-string TLD input is ignored, not read as an ending');
// Remove only the online price. Staff still accept the ending, so this is a quote request.
$product = $native->product($tlds[0], 'transfer');
$product->plans()->sole()->prices()->toBase()->update(['price' => 999]);
Cache::flush();
config(['settings.tickets_disabled' => true, 'domains.support_url' => 'mailto:support@example.net']);
$show = static function (?string $name = null) use ($store): string {
    $request = Request::create('/domains/transfer', 'GET', $name === null ? [] : ['name' => $name]);
    $request->setLaravelSession(app('request')->session());
    return (new \Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedTransferController($store))->show($request)->render();
};
same(null, $store->endings()[0]['transfer'], 'The native transfer price is no longer an online offer');
$pricing = storefrontDom(view('domains::pricing', ['rows' => $store->endings(), 'guest' => false, 'testEnvironment' => false])->render());
same(1, $pricing->query('//tr[@data-tld="com"]/td[@data-label="Transfer"]//a[@href="'.route('domains.domains.transfer', ['tld' => 'com']).'"]')->length,
    'The price list leads to the same ending-specific transfer request');
$quote = $show('quote-placeholder.com');
$refused = $show('example.net');
same(1, storefrontDom($quote)->query('//a[@href="mailto:support@example.net"]')->length, 'An unpriced transfer uses the configured support destination');
same(0, storefrontDom($quote)->query('//form[.//input[@name="action"]]|//*[@data-domains-results]')->length,
    'Quote requests have no purchase or registrar check');
expect(str_contains($refused, 'We don’t offer transfers for .net domains.'), 'A refused ending keeps its reason when there are no online offers');
$setting = App\Models\Server::findOrFail($binding->serverId)->settings()->where('key', 'domains_transfer_endings')->sole();
$setting->update(['value' => 'net']);
$reason = 'We don’t offer transfers for .com domains.';
$refusals = static function () use ($search, $request, $show, $store, $reason): array {
    $price = storefrontDom($search->pricing($request)->render())->query('//tr[@data-tld="com"]/td[@data-label="Transfer"]')->item(0);
    $entry = storefrontDom($show('quote-placeholder.com'))->query('//*[@role="status"]')->item(0);
    $lookup = $store->check('quote-placeholder.com', true);
    return [str_contains($price?->textContent ?? '', $reason), str_contains($entry?->textContent ?? '', $reason),
        $lookup['status'], $lookup['message']];
};
$mismatchedPrice = $refusals();
$nativePrice = $product->plans()->sole()->prices()->sole()->getRawOriginal();
DB::table('prices')->where('id', $nativePrice['id'])->delete();
Cache::flush();
$missingPrice = $refusals();
DB::table('prices')->insert($nativePrice);
$setting->update(['value' => 'com']);

$ports->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::seller($binding, 'com', ['transfer']),
    $ports->readOffers($query, \Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
$product->plans()->sole()->prices()->toBase()->update(['price' => 999]);
Cache::flush();
same([], $store->endings(), 'A request alone does not publish a price-list offer');
$quoteOnly = storefrontDom($show('quote-placeholder.com'));
same(1, $quoteOnly->query('//a[@href="mailto:support@example.net"]')->length, 'A transfer-only ending can still request a quote');
same('transfer_quote', $store->check('quote-placeholder.com', true)['status'], 'The transfer check offers the same quote fallback');
$genericQuote = storefrontDom($show())->query('//a[@href="mailto:support@example.net"]')->length;
if ($out = $argv[1] ?? null) {
    config(['settings.tickets_disabled' => false]);
    if (!\Illuminate\Support\Facades\Route::has('tickets.create')) {
        \Illuminate\Support\Facades\Route::get('/support-transfer-fixture', fn () => 'Support')->name('tickets.create');
        app('router')->getRoutes()->refreshNameLookups();
    }
    $quote = $show('quote-placeholder.com');
    require_once __DIR__.'/Support/render-artifacts.php';
    writeRenderArtifact($out.'/transfer-quote.html', $quote);
    writeRenderArtifact($out.'/transfer-refused.html', $refused);
    writeRenderArtifact($out.'/transfer-support.json', json_encode(route('tickets.create'), JSON_THROW_ON_ERROR));
}
config(['settings.tickets_disabled' => true]);
$bindings->setProcessing($binding->serverId, false);
$pausedQuote = storefrontDom($show())->query('//a[@href="mailto:support@example.net"]')->length;
$refusedEverywhere = [true, true, 'transfer_refused', $reason];
same([$refusedEverywhere, $refusedEverywhere, 1, 0], [$mismatchedPrice, $missingPrice, $genericQuote, $pausedQuote],
    'An excluded ending has one refusal across Prices, Transfer and lookup, and the generic ticket requires a ready quote-only seller');
$nativeSuccessful=true;echo "Transfer entry links follow the public offer.\n";
