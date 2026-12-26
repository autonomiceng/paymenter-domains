<?php
// Pricing: the staff retail notice, the price preview and account pricing rules; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-tlds.php';
require __DIR__.'/Support/accounts.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\Server;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ViewTld;
use Paymenter\Extensions\Servers\Domains\Admin\Support\PricingEditorNotice;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRules;
use Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue;
use Paymenter\Extensions\Servers\Domains\Installation\FoundationSchema;
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
$cases = [];
$cases['notice'] = static function () use (&$now, &$permissions, &$key, &$u, &$bindings, &$native, &$enom, &$tlds, &$page, &$head, &$clock, &$store, &$offers, &$ending, &$auditBefore, &$fixturePorts, &$fixtureClock, &$published, &$r, &$publishedAt, &$history, &$product, &$edit, &$status, &$html, &$prices, &$planKey, &$plan, &$priceKey, &$price, &$hosting): void {
    extract(commerceFixture(true)); staffSalesFixture();tldPanel(); Carbon\Carbon::setTestNow($now);
    app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new Paymenter\Extensions\Servers\Domains\Tests\FakeClock($now));
    $permissions=[Staff::VIEW,Staff::POLICY,Staff::COSTS,'admin.products.viewAny','admin.products.view','admin.products.update'];
    foreach(array_keys(Review::ACTIONS) as $key){$permissions[]=Review::permission($key);}
    $u=staffUser($permissions); Auth::setUser($u);
    app()->instance(StaffSettingsWrites::class,new StaffSettingsWrites($bindings,true));
    app()->instance(Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::class,$native);
    // The page reads and saves through the installed composition: enable its synthetic Enom TEST sale gates
    // and the reviewed renewal and transfer protocols, then rebuild that composition with this fixture's account bindings.
    enomTestSite();
    $enom=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$tlds[0]->server_id)->sole());
    Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::reset();
    app('view')->addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
    same(null,PricingEditorNotice::missing(),'Pinned pricing notice hooks are available');
    PricingEditorNotice::boot();app(Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard::class)->boot();
    $page=Livewire::actingAs($u)->test(ViewTld::class,['record'=>$tlds[0]->id]);
    $head=static fn($page)=>html_entity_decode(strip_tags($page->instance()->getSubheading()->toHtml()),ENT_QUOTES);
    expect(str_contains($head($page),'For sale'),'The TLD page head shows availability');
    same('',PricingEditorNotice::render($tlds[0]->fresh()),'TLDs have no duplicate native product notice');
    same(false,Filament\Support\Facades\FilamentView::hasRenderHook(Filament\View\PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE,ViewTld::class),'No TLD notice hook is registered');
    Livewire::actingAs($u)->test(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$tlds[0]->server_id])->assertDontSee('Domain prices are set in TLDs & pricing');
    $page->mountAction('override')->setActionData(['pricing'=>'custom','mode'=>'fixed','markup'=>'0','round_up'=>'none','fixed_register'=>'20.00','fixed_renew'=>'21.00','fixed_transfer'=>'22.00','reason'=>'Reviewed retail change'])->callMountedAction()->assertHasNoActionErrors();
    // The approved pricing UX publishes on save. This notice must agree with either writer.
    $clock=app(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class);
    $store=activeFixtureStorefront($offers, $native,$bindings,new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility($bindings,$clock),$clock);
    Illuminate\Support\Facades\Cache::flush();
    expect(str_contains($head($page),'For sale'),'Successful override publishes registration for sale');
    $ending=collect($store->endings())->firstWhere('tld',$tlds[0]->tld);
    expect($ending!==null,'The edited fixture TLD remains in the storefront');
    expect($ending['terms']!==[],'The edited fixture TLD has registration terms');
    // Retained pre-publication edits must also be clear when reopening the page.
    // A saved catalogue change waits for publication (the same withdrawal a processing resume makes).
    Illuminate\Support\Facades\DB::table('domains_tlds')->where('id',$tlds[0]->id)->increment('catalogue_revision');
    $page=Livewire::actingAs($u)->test(ViewTld::class,['record'=>$tlds[0]->id]);
    expect(str_contains($head($page),'Not for sale'),'Reopening a saved unpublished rule shows paused registration');
    // The sweep puts a saved rule on sale by itself and says so in the history.
    // Bounded local work republishes it through the real writer, with no staff actor.
    $auditBefore=array_column(Review::historyRows(App\Models\Server::findOrFail($tlds[0]->server_id)),'key');
    activeFixtureRepublish($fixturePorts,$fixtureClock,$tlds[0]);
    expect(str_contains($head(Livewire::actingAs($u)->test(ViewTld::class,['record'=>$tlds[0]->id])),'For sale'),'The sweep restores sale when saved and published prices differ');
    // The catalogue clock is pinned while staff review uses the host clock; identify this publication by its new key.
    $published=collect(Review::historyRows(App\Models\Server::findOrFail($tlds[0]->server_id)))->reject(fn($r)=>in_array($r['key'],$auditBefore,true))->sole();
    same(['catalogue_republish',null,$tlds[0]->tld],[$published['action'],$published['actor_id'],$published['tld']],'The new audit entry is this system publication');
    $publishedAt=Carbon\CarbonImmutable::parse($published['at'])->utc()->toIso8601String();
    $history=collect(\Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts::history($tlds[0]->server_id,$tlds[0]->id))->first(fn($r)=>$r['time']===$publishedAt&&$r['change']==='Prices published');
    same(['Prices published','System'],[$history['change'],$history['by']],'The audit log shows the system did it');
    $product=$native->product($tlds[0],'register');
    $edit=Livewire::actingAs($u)->test(App\Admin\Resources\ProductResource\Pages\EditProduct::class,['record'=>$product->id])->assertStatus(200);
    $status=static fn(string $html):string=>preg_replace('/\s+/',' ',html_entity_decode(strip_tags($html),ENT_QUOTES));
    expect(str_contains($status(PricingEditorNotice::render($product)),'Registration For sale')&&str_contains($status(PricingEditorNotice::render($product)),'Transfer For sale'),'Native Product shows both sale states');
    expect(str_contains($status($edit->html()),'Registration For sale'),'Publication restored registration');
    // Domains publishes these prices, so the native plan editor reads only and a forced price edit saves nothing.
    $edit->assertDontSee('Add new plan');
    $prices=fn()=>App\Models\Price::whereIn('plan_id',$product->plans()->pluck('id'))->orderBy('id')->pluck('price')->all();
    $published=$prices();
    foreach($edit->get('data.plan') as $planKey=>$plan){foreach($plan['pricing'] as $priceKey=>$price){
        $edit->set('data.plan.'.$planKey.'.pricing.'.$priceKey.'.price','19.00');
    }}
    $edit->call('save')->assertSuccessful()->assertNotNotified('Price change refused');
    same($published,$prices(),'The read-only native plan editor keeps the published prices');
    // A fixed product setting is refused on the page as a notification and saves nothing.
    $edit=Livewire::actingAs($u)->test(App\Admin\Resources\ProductResource\Pages\EditProduct::class,['record'=>$product->id])->set('data.hidden',!$product->hidden);
    $edit->call('save')->assertSuccessful()->assertNotified('Product change refused');
    same((bool)$product->hidden,(bool)$product->fresh()->hidden,'A refused product setting is not saved');
    $hosting=App\Models\Product::create(['name'=>'Ordinary','slug'=>'ordinary','category_id'=>$product->category_id,'allow_quantity'=>'combined']);
    same('',PricingEditorNotice::render($hosting),'No pricing warning on unrelated products');
     echo "Pricing consequences before and after Domains/native edits passed.\n";
};
$cases['preview'] = static function () use (&$now, &$rows, &$tlds, &$long, &$row, &$after, &$page, &$dom, &$out, &$tr, &$cells, &$refresh, &$data, &$expected, &$modal, &$amount, &$prices): void {
    extract(commerceFixture(true,registrars:['enom']));staffSalesFixture();tldPanel();pinStaffClock($now);
    Auth::setUser(staffUser(array_keys(Staff::permissions())));
    $rows=StaffCatalogue::routed()->preview($tlds[0],Pricing::rule($tlds[0]));
    $long=array_values(array_filter($rows,static fn($row)=>$row['action']==='register'&&$row['term']===3));
    same(1,count($long),'The native edit form has an exact three-year registration row');
    expect($long[0]['current']!==null&&$long[0]['new']!==null,'Price preview uses the first registration year and renewal input');
    same($long[0]['current'],$long[0]['new'],'Unchanged rule preview agrees with the published multi-year retail');
    // Edit prices shows, per row, the amount customers pay after saving.
    $after=static function($page):array{$dom=new DOMDocument;@$dom->loadHTML($page->effects['partials']['action-modals.0']??'');$out=[];
        foreach((new DOMXPath($dom))->query('//*[contains(@class,"domains-price-preview")]//tbody/tr') as $tr){$cells=$tr->getElementsByTagName('td');$out[trim($tr->getElementsByTagName('th')->item(0)->textContent)]=trim($cells->item($cells->length-1)->textContent);}
        return $out;};
    // Fixed prices below cost (register $6, renew $8) show as entered; three years is one registration and two renewals.
    $page=\Livewire\Livewire::actingAs(Illuminate\Support\Facades\Auth::user())->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ViewTld::class,['record'=>$tlds[0]->id])->mountAction('override')
        ->setActionData(['pricing'=>'custom','mode'=>'fixed','fixed_register'=>'5.17','fixed_renew'=>'7.29','fixed_transfer'=>'9.41'])->call('$refresh');
    expect(str_contains($page->effects['partials']['action-modals.0']??'','First registration year (USD)'),'The native fixed-price modal labels the first registration year');
    same(['$5.17','$19.75','$7.29','$9.41'],array_values($after($page)),'Edit prices shows the fixed amounts staff entered: registration for 1 and 3 years, renewal, transfer');
    // Use Default pricing shows the default staff saved (cost + $2.00), not the published prices or the fixed fields.
    saveDefaultRule(['mode'=>'markup_amount','markup'=>'2.00','round_up'=>'none']);
    $page->setActionData(['pricing'=>'default'])->call('$refresh');
    same(['$8.00','$28.00','$10.00','$9.00'],array_values($after($page)),'Edit prices shows the Default pricing amounts');
    // Saving Edit prices from the TLD page publishes the amounts its preview showed.
    $data=['pricing'=>'custom','mode'=>'markup_amount','markup'=>'1.20','round_up'=>'half'];
    $expected=array_column(StaffCatalogue::routed()->preview($tlds[0],\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::validate($data)),'new');
    $page=\Livewire\Livewire::actingAs(Auth::user())->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ViewTld::class,['record'=>$tlds[0]->id])
        ->mountAction('override')->setActionData($data)->call('$refresh');
    $modal=$page->effects['partials']['action-modals.0']??'';foreach($expected as $amount){expect(str_contains($modal,'$'.$amount),'Edit prices previews $'.$amount);}
    $page->setActionData([...$data,'reason'=>'Publish reviewed prices'])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Prices published');
    same($expected[0],$prices->current($tlds[0]->server_id,$tlds[0]->account_fingerprint,'com','register',1,'USD',$now)->retail,'sale.setup: Saving from the dialog publishes the previewed price');
    echo "Native multi-year retail preview agrees with publication.\n";
};
$cases['rules'] = static function () use (&$a, &$b, &$ending, &$override, &$other, &$rules, &$server, &$custom, &$intent, &$default, &$snapshot, &$fresh): void {
    // Default-rule writes require an active catalogue generation, even in this arithmetic fixture.
    (new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
    $a = fixtureAccount(1, 'enom', 'account-a'); $b = fixtureAccount(2, 'namesilo', 'account-b');
    foreach (['com', 'net', 'org'] as $ending) { Tld::create(tldColumns([...$a, 'tld' => $ending])); }
    $override = Tld::create(tldColumns([...$a, 'tld' => 'io', 'catalogue_intent' => OfferState::json(['pricing_rule' => [...PricingRule::DEFAULT, 'mode' => 'markup_amount', 'markup' => '2.00']])]));
    $other = Tld::create(tldColumns([...$b, 'tld' => 'com']));
    $override->refresh(); $other->refresh();
    $rules = new PricingRules;
    same('30.00', $rules->rule($other)['markup'], 'Account starts with standard default');
    saveDefaultRule([...PricingRule::DEFAULT, 'markup' => '50']);
    same('50.00', $rules->rule(Tld::where('server_id', 1)->where('tld', 'com')->firstOrFail())['markup'], 'Followers read the business rule');
    same('50.00', $rules->rule($other)['markup'], 'Every account shares the rule');
    same('2.00', $rules->rule($override)['markup'], 'sale.pricing: Per-TLD override unaffected');
    // Read snapshots are supplied by a list, never retained as authority by the rule service.
    DB::beginTransaction();
    try {
        $server = Server::findOrFail(1);
        fixtureBusinessChoice(PricingRules::KEY,['mode'=>'markup_fee_percent','markup'=>'30','round_up'=>'none']);
        $custom = $override->fresh(); $intent = OfferState::decode($custom->catalogue_intent);
        $intent['pricing_rule']['mode'] = 'markup_fee_percent'; $custom->catalogue_intent = OfferState::json($intent);
        $default = Tld::where('server_id', 1)->where('tld', 'com')->firstOrFail();
        $snapshot = ['percent' => '7.00', 'fixed' => '0.70'];
        same($snapshot, $rules->rule($custom, false, $snapshot)['card_fee'], 'Custom rule uses the supplied account fee');
        same($snapshot, $rules->defaultRule(false, $snapshot)['card_fee'], 'Default rule uses the supplied account fee');
        same($snapshot, $rules->rule($default, false, $snapshot)['card_fee'], 'Default follower forwards the account fee');
        $fresh = ['percent' => '3.00', 'fixed' => '0.40'];
        \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\CardFee::saveLocked($fresh);
        same($fresh, $rules->rule($custom, true)['card_fee'], 'Locked custom rule reads the current fee after a list snapshot');
        same($fresh, $rules->rule($default, true)['card_fee'], 'Locked default follower reads the current fee after a list snapshot');
    } finally { DB::rollBack(); }
    same(0, App\Models\Invoice::count(), 'Rule publication creates no financial records');

    echo "Shared rule checks passed.\n";
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
