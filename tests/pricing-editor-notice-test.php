<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Support\PricingEditorNotice;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ViewTld;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
extract(commerceFixture(true)); staffSalesFixture();tldPanel(); Carbon\Carbon::setTestNow($now);
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new Paymenter\Extensions\Servers\Domains\Tests\FakeClock($now));
$permissions=[Staff::VIEW,Staff::POLICY,Staff::COSTS,'admin.products.viewAny','admin.products.view','admin.products.update'];
foreach(array_keys(Review::ACTIONS) as $key){$permissions[]=Review::permission($key);}
$u=staffUser($permissions); Auth::setUser($u);
app()->instance(StaffSettingsWrites::class,new StaffSettingsWrites($bindings,true));
app()->instance(Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::class,$native);
// The page reads and saves through the installed composition: enable its synthetic Enom TEST sale gates
// and the reviewed renewal and transfer protocols, then rebuild that composition with this fixture's account bindings.
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.registration'=>true,
    'domains.enom_writes.renewal'=>true,'domains.enom_writes.transfer'=>true]);
$enom=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$tlds[0]->server_id)->sole());
App\Models\Server::findOrFail($enom->serverId)->settings()->updateOrCreate(['key'=>Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal::KEY],
    ['type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$enom->fingerprint,...Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal::protocol($enom)])]);
App\Models\Server::findOrFail($enom->serverId)->settings()->updateOrCreate(['key'=>Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive::key($enom,Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer::KEY)],
    ['type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$enom->fingerprint,...Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer::protocol($enom)])]);
Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::reset();
app('view')->addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
same(null,PricingEditorNotice::missing(),'Pinned pricing notice hooks are available');
PricingEditorNotice::boot();app(Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard::class)->boot();
$page=Livewire::actingAs($u)->test(ViewTld::class,['record'=>$tlds[0]->id]);
$shown=static function(string $html):string{preg_match_all("/content: '([^']*)'/",$html,$m);return html_entity_decode($html,ENT_QUOTES).' '.implode(' ',array_map(fn($t)=>json_decode('"'.$t.'"'),$m[1]));};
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
// Product editors may lack Domains rights; the fix line must match fresh action permissions.
$ask='Ask staff who can open this TLD';
$direct='href="'.e(Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource::getUrl('view',['record'=>$tlds[0]->id])).'"';
foreach([
    [[],true],
    [[Staff::POLICY],false],
    [[Staff::VIEW],false],
    [[Review::permission('override')],true],
    [[Review::permission('override'),Review::permission('remove_override')],false],
    [[Review::permission('remove_override')],true],
    [[Review::permission('publish')],false],
    [[Review::permission('import')],true],
]as[$revoked,$canEdit]){
    // Keep the acting user's loaded role stale while revoking its persisted grants.
    Auth::setUser($u);$u->load('role');
    Illuminate\Support\Facades\DB::table('roles')->where('id',$u->role_id)->update(['permissions'=>json_encode(array_values(array_diff($permissions,$revoked)))]);nextRequest();
    $nativeNotice=$shown(PricingEditorNotice::render($product->fresh()));
    same(!in_array(Staff::VIEW,$revoked,true),str_contains($nativeNotice,$direct),'Staff who can view the TLD get its link');
    same($canEdit?0:1,substr_count($nativeNotice,$ask),'Staff who cannot change its prices are told whom to ask, once');
    Illuminate\Support\Facades\DB::table('roles')->where('id',$u->role_id)->update(['permissions'=>json_encode($permissions)]);
}
$hosting=App\Models\Product::create(['name'=>'Ordinary','slug'=>'ordinary','category_id'=>$product->category_id,'allow_quantity'=>'combined']);
same('',PricingEditorNotice::render($hosting),'No pricing warning on unrelated products');
$nativeSuccessful=true; echo "Pricing consequences before and after Domains/native edits passed.\n";
