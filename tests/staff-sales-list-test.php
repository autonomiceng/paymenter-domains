<?php
// Native page regression: the TLD page head and the TLD list read one sales state.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ViewTld;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts,Context,Edit,Facts,FactsObserved,Intent,OfferState,Query};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
extract(commerceFixture(true,registrars:['enom']));staffSalesFixture();tldPanel();pinStaffClock($now);$ports=CallerPorts::routed();
app()->instance(StaffSettingsWrites::class,new StaffSettingsWrites($bindings));
$t=$tlds[0];$account=Account::where('server_id',$t->server_id)->sole();$binding=AccountBindings::binding($account);
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);
$offer=static fn(string $action)=>$ports->readOffers(new Query($binding,['com'],$action),Context::Staff)[0];
$ports->apply(new FactsObserved($binding,'com',new Facts(['register'=>[1,3],'renew'=>[1],'transfer'=>[1]],[],true,false,false,'synthetic',$now,$now->modify('+1 day'))),$offer('register')->revision);
$catalogue=Livewire::actingAs($actor)->test(\Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell::class,['account'=>$t->server_id])->assertSuccessful();
expect($catalogue->instance()->getTableRecords()->contains('tld','com'),'The default sale list keeps a purchasable TLD');
// The table's own cells say why a price is red or off: a registration below cost, and a term the registrar does not offer (it sells 1 and 3 years).
$native->product($t,'register')->plans()->where('billing_period',1)->sole()->prices()->where('currency_code','USD')->update(['price'=>'5.00']);
$cell=static fn(string $column)=>$catalogue->instance()->getTable()->getColumn($column)->record($catalogue->instance()->getTableRecords()->firstWhere('tld','com'));
$catalogue->call('$refresh');same('This price is below registrar cost.',$cell('register_profit')->getTooltip(),'A below-cost registration says so in its Profit cell');
same('-$1.45',$cell('register_profit')->getState(),'Estimated loss rounds half up to cents in the table');
$prices=$catalogue->instance()->savedPrices()['rows'][0];
same('-1.4450',$prices['prices']['register']['profit'],'The read keeps the full estimate');
same('-1.445',app(\Paymenter\Extensions\Servers\Domains\Catalogue\Staff\PriceList::class)->values($prices)[7],'The CSV keeps the fractional cent');
$catalogue->set('years',2);
same(\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSupported->label(),$cell('register_price')->getState(),'A term the registrar does not offer is Not supported, not Off');
expect(filled($cell('register_price')->getTooltip()),'The cell explains the unsupported term on hover');
$catalogue->set('years',1);
$ports->apply(Edit::override($binding,'com',new Intent(sell:false,stops:['register','transfer'])),$offer('register')->revision);
$catalogue->call('$refresh')->assertSuccessful();
expect(!$catalogue->instance()->getTableRecords()->contains('tld','com'),'TLDs for sale excludes a TLD when sales stop');
$catalogue->filterTable('for_sale',false);
expect($catalogue->instance()->getTableRecords()->contains('tld','com'),'Clearing For sale lets staff configure stopped TLDs');
$nativeSuccessful=true; echo "TLDs for sale defaults to sale offers.\n";
