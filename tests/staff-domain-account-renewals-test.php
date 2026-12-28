<?php
// A billed domain on an account with Registrar requests off says Renewal Off on its page and in the list: no renewal invoice goes out.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains;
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
// A domain we do not bill keeps its own state: the switch only stops billed renewals.
DB::table('domains_domains')->where('id',$active->id)->update(['billing_managed'=>false]);
same('On',DomainDecisions::for($active->fresh())['Renewal']['value'],'An unbilled domain is not held by the switch');
echo "Account renewals state passed.\n";
$nativeSuccessful=true;
