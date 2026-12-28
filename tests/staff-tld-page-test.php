<?php
// Native TLDs & pricing list and TLD page show costs only to staff with cost rights; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';require_once __DIR__.'/Support/accounts.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ViewTld;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Price};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
$f=commerceFixture(nameSiloLocal:false,identities:['namesilo'=>'demo-namesilo']);extract($f);staffSalesFixture();tldPanel();ObservationSchema::install();Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');Carbon\Carbon::setTestNow($now);
[$enom,$silo]=$tlds;
enomTestSite();
DB::table('extensions')->where('id',$enom->server_id)->update(['name'=>'Enom TEST identity check']);
DB::table('extensions')->where('id',$silo->server_id)->update(['name'=>'OFFLINE DEMO NameSilo (synthetic)']);
Domain::create(['server_id'=>$enom->server_id,'registrar_key'=>'enom','account_fingerprint'=>$enom->account_fingerprint,
    'user_id'=>900,'service_id'=>900,'domain'=>'holder-placeholder.com','sld'=>'holder-placeholder','tld'=>'com','status'=>'active']);
$permissions=[Staff::VIEW,Staff::COSTS,Staff::POLICY];foreach(array_keys(Review::ACTIONS) as $key){$permissions[]=Review::permission($key);}
$u=staffUser($permissions);Auth::setUser($u);
// The TLD account rows show cost only to staff whose grants allow it.
$detailRead=static function($grants)use($enom):array{
    DB::flushQueryLog();DB::enableQueryLog();$html=TldFacts::accounts($enom,$grants);$queries=DB::getQueryLog();DB::disableQueryLog();
    $counts=[];foreach(['domains_prices','domains_domains','domains_sales_policies','domains_accounts'] as $table){$counts[$table]=count(array_filter($queries,fn($q)=>($table==='domains_accounts'?preg_match('/^select [^()]+ from "domains_accounts" /',$q['query']):str_contains($q['query'],'from "'.$table.'"'))));}
    $counts['full_accounts']=count(array_filter($queries,fn($q)=>str_starts_with($q['query'],'select * from "domains_accounts" ')));
    return [$html,$counts];
};
$grants=Staff::requireView();
$viewerGrants=\Paymenter\Extensions\Servers\Domains\Staff\Access\StaffGrants::current();
Auth::setUser(staffUser([Staff::VIEW]));$withoutCosts=Staff::requireView();Auth::setUser($u);
[$hidden]=$detailRead($withoutCosts);expect($hidden[0]['register']['cost']===null,'Supplied grants hide cost even when current staff may read it');
[$shown]=$detailRead($viewerGrants);expect($shown[0]['register']['cost']!==null,'Supplied cost grant keeps cost');

// Without the costs permission no cost is shown.
Livewire::actingAs($u)->test(WhatYouSell::class)->assertSuccessful()->assertSee('$8.00');
$viewer=staffUser([Staff::VIEW]);Auth::setUser($viewer);
$list=Livewire::actingAs($viewer)->test(WhatYouSell::class)->assertSuccessful()->assertDontSee('$8.00');
$page=Livewire::actingAs($viewer)->test(ViewTld::class,['record'=>$silo->id])->assertSuccessful()->assertDontSee('$8.00')->assertDontSee('Restore fee');
Auth::setUser($u);
// The price table marks a loss, also one the card fee makes of a price above the cost, and leaves a gain alone.
saveDefaultRule(['mode'=>'fixed','markup'=>'0','round_up'=>'none','fixed'=>['register'=>'6.10','renew'=>'12.00','transfer'=>'7.10']],static fn($ending)=>activeFixtureRepublish($fixturePorts,$fixtureClock,$ending));
$prices=TldFacts::accounts($enom,$grants)[0];
same([[true,false],[false,false]],array_map(static fn(string $action)=>[$prices[$action]['loss'],$prices[$action]['below']],['register','renew']),'A price above its cost can still lose money');
$marked=static function(string $html):array{
    $dom=new DOMDocument();$dom->loadHTML($html,LIBXML_NOERROR|LIBXML_NOWARNING);$x=new DOMXPath($dom);$rows=[];
    foreach($x->query('//tr[@data-price]') as $row){$rows[$row->getAttribute('data-price')][]=$x->query('td[contains(@class,"domains-price-loss")]',$row)->length;}
    return array_map(array_unique(...),$rows);
};
$rows=$marked(Livewire::actingAs($u)->test(ViewTld::class,['record'=>$enom->id])->html());
same([[1],[0]],[$rows['register:1'],$rows['renew:1']],'The page marks the loss and not the gain');
Auth::setUser($viewer);
// A price below its cost tells staff why the TLD is not for sale.
saveDefaultRule(['mode'=>'fixed','markup'=>'0','round_up'=>'none','fixed'=>array_fill_keys(['register','renew','transfer'],'1.00')],static fn($ending)=>activeFixtureRepublish($fixturePorts,$fixtureClock,$ending));
same(['label'=>'Not for sale','tone'=>'gray','reason'=>'Below cost'],TldFacts::snapshot($enom->fresh())['sales'],'sale.below-cost: Below cost is not for sale');
echo "Native TLDs & pricing cost grants passed.\n";$nativeSuccessful=true;
