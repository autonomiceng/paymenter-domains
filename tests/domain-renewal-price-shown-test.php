<?php
// The domain page, the Domains list and Renew now show one renewal price. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/reminders.php';
require __DIR__.'/Support/owner-pages.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;

[$d]=$make(placeholderComFixtureName('shown-renewal-placeholder.com'),false);
$user=$d->service->user;
$renewNow=\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge($ownerBilling->renewalChoices($d->fresh())['lines'][1]['total']);
// The service keeps the price from when the domain was last billed; prices changed since.
DB::table('services')->where('id',$d->service_id)->update(['price'=>'10.99']);
$saved=DB::table('services')->where('id',$d->service_id)->value('price');
expect($renewNow!=='$10.99','Fixture: the current renewal price differs from the saved one');
same($renewNow,$owners->present($d->fresh())->renewalPrice,'The domain page shows the Renew now price');
same($renewNow,(new DomainSummaries)->one($user,(int)$d->id,$clock->now()->getTimestamp())->renewalPrice,'The domain summary shows the Renew now price');
same($renewNow,(new DomainSummaries)->listed($user,$clock->now()->getTimestamp())['managed:'.$d->id]->renewalPrice,'The Domains list shows the Renew now price');
storefrontViews();$listed=Illuminate\Http\Request::create('/domains');$listed->setUserResolver(fn()=>$user);$listed->setLaravelSession(app('request')->session());
expect(str_contains(preg_replace('/\s+/',' ',strip_tags((new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->index($listed)->render())),$renewNow.' / year'),'list.price: See what each domain costs to renew.');
staffPanel();Illuminate\Support\Facades\Auth::setUser($staff);
$staffPrice=\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($d->fresh())['Renewal price'];
same($renewNow.' / year',$staffPrice['value'],'Staff quote the same next renewal price as the customer');
same($saved,$d->service->fresh()->price,'Reading renewal prices leaves the purchase price unchanged');
$holder=app(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing::class);
app()->bind(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing::class,static fn()=>throw new DomainException('Synthetic missing quote'));
try{
    same('$10.99',$owners->present($d->fresh())->renewalPrice,'Missing page quote keeps the saved price');
    same('$10.99',(new DomainSummaries)->one($user,(int)$d->id,$clock->now()->getTimestamp())->renewalPrice,'Missing summary quote keeps the saved price');
    same('$10.99 / year',\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($d->fresh())['Renewal price']['value'],'Missing staff quote uses the same saved fallback');
}finally{app()->instance(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing::class,$holder);}
foreach(['custom','complimentary'] as $mode){
    DB::table('domains_domains')->where('id',$d->id)->update(['price_mode'=>$mode]);
    $expected=$mode==='complimentary'?\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::LABEL:'$10.99';
    same($expected,$owners->present($d->fresh())->renewalPrice,$mode.' page contract');
    same($expected,(new DomainSummaries)->one($user,(int)$d->id,$clock->now()->getTimestamp())->renewalPrice,$mode.' summary contract');
}
DB::table('domains_domains')->where('id',$d->id)->update(['price_mode'=>'standard']);
$bill=$ownerBilling->invoice((int)$d->id,$user);
same($renewNow,\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge(number_format((float)$bill->total,2,'.','')),'The actual next annual invoice matches both panels');
// A page of domains reads its endings' prices together, and each still shows its own.
$now=$clock->now()->getTimestamp();$summaries=new DomainSummaries;
$reads=static function(array $ids) use ($summaries,$user,$now): array { DB::flushQueryLog();DB::enableQueryLog();$rows=$summaries->batch($user,$ids,$now);$n=count(DB::getQueryLog());DB::disableQueryLog();return [$n,$rows]; };
$copy=static function(string $table, int $id, array $values): int { $row=(array)DB::table($table)->where('id',$id)->first();unset($row['id']);return DB::table($table)->insertGetId([...$row,...$values]); };
$com=DB::table('domains_tlds')->where('server_id',$d->server_id)->where('tld',$d->tld)->sole();
$more=[];$expected=['managed:'.$d->id=>$renewNow];
foreach (['net','org','info','biz','dev','app','xyz','shop'] as $i=>$tld) {
    DB::table('domains_tlds')->where('server_id',$d->server_id)->where('tld',$tld)->delete();
    $copy('domains_tlds',(int)$com->id,['tld'=>$tld,'catalogue_retained_annual_retail'=>(30+$i).'.00']);
    $service=$copy('services',(int)$d->service_id,['price'=>'10.99']);
    $more[]=$id=$copy('domains_domains',(int)$d->id,['domain'=>'price-'.$i.'.'.$tld,'sld'=>'price-'.$i,'reservation_name'=>'price-'.$i.'.'.$tld,'tld'=>$tld,'service_id'=>$service,'provider_domain_id'=>null]);
    $expected['managed:'.$id]='$'.(30+$i).'.00';
}
[$few,$first]=$reads([$d->id,$more[0]]);[$all,$rows]=$reads([$d->id,...$more]);
same($expected,array_map(static fn($row)=>$row->renewalPrice,$rows),'Each domain in the list shows its own ending\'s renewal price');
same($few,$all,'Seven more endings add no reads to the list');
// Another account's fingerprint on one ending refuses the whole read: the others are then read one by one.
DB::table('domains_tlds')->where('server_id',$d->server_id)->where('tld','net')->update(['account_fingerprint'=>str_repeat('0',64)]);
same([...$expected,'managed:'.$more[0]=>'$10.99'],array_map(static fn($row)=>$row->renewalPrice,$reads([$d->id,...$more])[1]),'One changed ending loses only its own price');
echo 'List queries for 2 and 9 endings: '.$few.', '.$all."\n";
// In redemption the customer and staff pages quote the same restore fee, tax adds to it, and a complimentary domain has none.
app('view')->share('keys',array_fill_keys(['setup','recovery','code','renew','auto-renew',...\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController::ACTIONS],str_repeat('a',64)));app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
enomTestSite();fixtureRules($d->server_id,['early_renewal'=>true]);DB::table('domains_tlds')->where('tld','com')->update(['catalogue_retained_annual_retail'=>'20.00']);
fixtureClearBusinessChoice(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRules::KEY);fixtureClearBusinessChoice(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\CardFee::KEY);
$clock->instant=new DateTimeImmutable('2027-11-25T12:00:00Z');DB::table('domains_prices')->update(['observed_at'=>'2027-11-25','fresh_until'=>$clock->instant->modify('+1 day')->format('Y-m-d H:i:s')]);
// The domain moves between the registrars' accounts; each move records the redemption again for that holding.
$hold=static function(string $registrar)use($d):void{
    $account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('registrar_key',$registrar)->firstOrFail();fixtureRules($account->server_id,['early_renewal'=>true]);
    DB::table('domains_domains')->where('id',$d->id)->update(['server_id'=>$account->server_id,'registrar_key'=>$registrar,'account_fingerprint'=>$account->account_fingerprint]);
    $seen=$d->fresh()->observation??[];$seen['redemption']=['identity'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($d->fresh()),'expiry'=>$d->fresh()->provider_expires_at->format('Y-m-d'),'at'=>'2027-11-25'];
    $d::withoutEvents(static fn()=>$d->fresh()->forceFill(['observation'=>$seen])->save());
};
$costs=staffUser([\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::COSTS,'admin.domains.manage','admin.domains.fund']);
$fees=static function()use($d,$owners,$user,$clock,$costs):array{
    $own=view('domains::show',['domain'=>$owners->present($d->fresh()),'summary'=>(new DomainSummaries)->one($user,(int)$d->id,$clock->now()->getTimestamp())])->render();
    $all=Livewire\Livewire::actingAs($costs)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id])->assertSuccessful()->html();
    return array_map(static fn(string $html)=>preg_match_all('/\$[\d,]+\.\d\d/',domainPage($html)['restore_fee']['text']??'',$found)?$found[0]:[],[$own,$all]);
};
foreach(['enom'=>'$299.99','namesilo'=>'$83.99'] as $registrar=>$fee){$hold($registrar);same([[$fee],[$fee]],$fees(),'Both pages quote the restore fee of the registrar that holds the domain: '.$registrar);}
$hold('enom');$tax=App\Models\TaxRate::create(['name'=>'Synthetic tax','country'=>'all','rate'=>10]);config(['settings.tax_enabled'=>true,'settings.tax_type'=>'exclusive']);
same([['$329.99'],['$329.99']],$fees(),'The restore fee on both pages includes tax');$tax->delete();config(['settings.tax_enabled'=>false]);
DB::table('domains_domains')->where('id',$d->id)->update(['price_mode'=>'complimentary']);same([[],[]],$fees(),'A complimentary domain has no restore fee');
DB::table('domains_domains')->where('id',$d->id)->update(['price_mode'=>'standard']);
App\Models\Currency::create(['code'=>'EUR','name'=>'Euro','prefix'=>'€','suffix'=>'','format'=>'1,234.56']);
DB::table('services')->where('id',$d->service_id)->update(['currency_code'=>'EUR']);
same(null,$owners->present($d->fresh())->renewalPrice,'Non-USD page omits the renewal display');
same(null,(new DomainSummaries)->one($user,(int)$d->id,$clock->now()->getTimestamp())->renewalPrice,'Non-USD summary omits the renewal display');
$nativeSuccessful=true;echo "Shown renewal price passed.\n";
