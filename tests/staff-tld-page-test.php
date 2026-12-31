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
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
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
// A loss counts the card fee too, so a price above its cost can lose money.
saveDefaultRule(['mode'=>'fixed','markup'=>'0','round_up'=>'none','fixed'=>['register'=>'6.10','renew'=>'12.00','transfer'=>'7.10']],static fn($ending)=>activeFixtureRepublish($fixturePorts,$fixtureClock,$ending));
$prices=TldFacts::accounts($enom,$grants)[0];
same([[true,false],[false,false]],array_map(static fn(string $action)=>[$prices[$action]['loss'],$prices[$action]['below']],['register','renew']),'A price above its cost can still lose money');
Auth::setUser($viewer);
// A price below its cost tells staff why the TLD is not for sale.
saveDefaultRule(['mode'=>'fixed','markup'=>'0','round_up'=>'none','fixed'=>array_fill_keys(['register','renew','transfer'],'1.00')],static fn($ending)=>activeFixtureRepublish($fixturePorts,$fixtureClock,$ending));
same(['label'=>'Not for sale','tone'=>'gray','reason'=>'Below cost'],TldFacts::snapshot($enom->fresh())['sales'],'sale.below-cost: Below cost is not for sale');
// The price read succeeded, but this seller's rows have not been applied.
DB::table('domains_prices')->where('server_id', $enom->server_id)->delete();
$account = DB::table('domains_accounts')->where('server_id', $enom->server_id);
$account->update(['offer_feed_succeeded_at'=>$now->modify('+1 minute')->getTimestamp(),
    'offer_work'=>json_encode(['pending'=>[json_encode(['tld'=>$enom->tld,'costs'=>[]])]])]);
$snapshot = static fn () => TldFacts::snapshot($enom->fresh());
expect($snapshot()['refresh']['publishing'] && !TldFacts::feedConfirmed($snapshot()['refresh']), 'Pending publication cannot prove absence');
$account->update(['offer_work'=>json_encode(['pending'=>[],'failed'=>[$enom->tld=>'{}'],
    'local_failure'=>'storage_unavailable','local_failed_at'=>$now->getTimestamp()])]);
$failed = $snapshot();
expect(!TldFacts::feedConfirmed($failed['refresh']), 'A local failure cannot prove absence for the affected ending');
$remedy = TldFacts::fixText($failed['sales']['reason']);
expect(!empty($remedy) && $remedy !== TldFacts::fixText('Prices not published'),
    'A failed publication has its own remedy');
$retryAt = $failed['refresh']['publication_retry_at'];
$shownRetry = StaffTime::at($retryAt);
pinStaffClock($now);
expect(str_contains(TldFacts::refreshText($failed['refresh']), $shownRetry), 'Staff see a scheduled future publication retry');
pinStaffClock(new DateTimeImmutable('@'.($retryAt + 1)));
expect(!str_contains(TldFacts::refreshText($snapshot()['refresh']), $shownRetry), 'An overdue retry is no longer shown as a future appointment');
pinStaffClock($now);
$saved = json_decode($account->value('offer_work'), true);
$saved['failed'] = ['net'=>'{}'];
$account->update(['offer_work'=>json_encode($saved)]);
expect(TldFacts::feedConfirmed($snapshot()['refresh']), 'Another ending’s failed publication cannot hide this ending’s feed result');
$saved['local_account'] = true;
$account->update(['offer_work'=>json_encode($saved)]);
expect(!TldFacts::feedConfirmed($snapshot()['refresh']), 'An account-wide publication failure prevents confirming absence');
echo "Native TLDs & pricing cost grants passed.\n";$nativeSuccessful=true;
