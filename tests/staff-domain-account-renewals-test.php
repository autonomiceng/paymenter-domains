<?php
// A billed domain on an account with Registrar requests off says Renewal Off on its page and in the list: no renewal invoice goes out.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains,ViewDomain};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
staffPanel();[$held,$active]=staffData();Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
$viewer=staffUser([Staff::VIEW]);Auth::setUser($viewer);
$switch=static fn(bool $on)=>Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$active->server_id)->update(['processing_enabled'=>$on]);
$cell=function()use($viewer,$active){
    $page=Livewire::actingAs($viewer)->test(ListDomains::class)->assertSuccessful()->instance();
    $c=$page->getTable()->getColumn('auto_renew')->record($page->getTableRecords()->firstWhere('id',$active->id));
    $text=trim(preg_replace('/\s+/',' ',html_entity_decode(strip_tags((string)$c->formatState($c->getState())))));
    return [$c->getState(),$text===$c->getState()?null:trim(substr($text,strlen((string)$c->getState())))];
};
DB::table('domains_domains')->where('id',$active->id)->update(['billing_managed'=>true]);
$service=static fn(string $status)=>Illuminate\Support\Facades\Schema::withoutForeignKeyConstraints(static fn()=>DB::table('services')->updateOrInsert(['id'=>$active->service_id],
    ['user_id'=>$active->user_id,'product_id'=>1,'plan_id'=>1,'price'=>'14.99','currency_code'=>'USD','quantity'=>1,'status'=>$status]));
$service('active');
fixtureLogin((int)$active->server_id);
$switch(true);
same('On',DomainDecisions::for($active->fresh())['Renewal']['value'],'Requests on: the domain renews, with nothing else saved');
same(['On',null],$cell(),'Requests on: the list says On');
// Registrar requests off: no renewal invoice goes out, so neither page may say On.
$switch(false);
$row=DomainDecisions::for($active->fresh())['Renewal'];
same(['Paused',DomainDecisions::ACCOUNT_RENEWALS_OFF],[$row['value'],$row['sub']],'Requests off on the account: the domain page says Paused and why');
expect(!isset(DomainDecisions::for($active->fresh())['Next invoice']),'No next invoice date while the account sends none');
same(['Paused',null],$cell(),'Requests off on the account: the list says Paused on one line; why is on the domain page');
// The switch is on, but this Test account may not send renewals on a Live site: the reason does not blame the switch.
$switch(true);$sites=['domains.enom_identity.environment','domains.namesilo_account.environment'];$mode=array_map(static fn($k)=>config($k),$sites);
config(array_fill_keys($sites,'live'));$waits=DomainDecisions::for($active->fresh())['Renewal'];config(array_combine($sites,$mode));$switch(false);
same(['Paused',DomainDecisions::ACCOUNT_CANT_RENEW],[$waits['value'],$waits['sub']],'Requests on, but the account can not renew here: the domain page says Paused and why');
// No account matches the domain: the page says so once, and offers no switch of an account that isn't there.
$page=static fn():string=>html_entity_decode(strip_tags(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSuccessful()->html()),ENT_QUOTES|ENT_HTML5);
$row=DB::table('domains_domains')->where('id',$active->id);$kept=(array)$row->first(['account_fingerprint','observation']);
expect(str_contains($page(),State::OrdersPaused->label()),'Fixture: with its account the page says that requests are off');
$row->update(['account_fingerprint'=>str_repeat('0',64)]);$text=$page();
same([1,false],[substr_count($text,DomainDecisions::NO_ACCOUNT),str_contains($text,State::OrdersPaused->label())],'Without an account the page names the missing account once');
same(DomainDecisions::NO_ACCOUNT,DomainDecisions::for($active->fresh())['Renewal']['sub'],'The row keeps its cause where no notice gives it');$row->update($kept);
// The registrar said the domain is not in the account: Auto-renew points to the check, and no invoice row stands without an invoice.
$active->fresh()->forceFill(['observation'=>[...$active->fresh()->observation??[],'renewal_ownership'=>['identity'=>ObservationRecords::identity($active->fresh()),'owned'=>false,'at'=>gmdate(DATE_ATOM)]]])->saveQuietly();
expect(DepartureChecks::suspected($active->fresh()),'Fixture: the domain may have left');
$gone=domainPage(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSuccessful()->html());
same([State::Paused->value,false,false],[$gone['auto_renew']['state'],str_contains($gone['auto_renew']['text'],ObligationAlerts::LABELS['departure_review']),isset($gone['due'])],'A possible departure is told in one place');$row->update($kept);
// A domain we do not bill keeps its own state: the switch only stops billed renewals.
DB::table('domains_domains')->where('id',$active->id)->update(['billing_managed'=>false]);
same('On',DomainDecisions::for($active->fresh())['Renewal']['value'],'An unbilled domain is not held by the switch');
echo "Account renewals state passed.\n";
$nativeSuccessful=true;
