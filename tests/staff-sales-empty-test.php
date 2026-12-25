<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
extract(commerceFixture(true,registrars:['enom']));staffSalesFixture();tldPanel();pinStaffClock($now);
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);$t=$tlds[0];
DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_intent'=>'{"sell":false}']);
$page=Livewire::actingAs($actor)->test(WhatYouSell::class,['account'=>$t->server_id]);
$page->assertCountTableRecords(0)->assertSee('No TLDs are for sale')->assertActionVisible(Filament\Actions\Testing\TestAction::make('clear')->table());
// One clear button: the empty state's own, not the filter bar's as well.
same(true,$page->instance()->getTable()->getFiltersRemoveAllAction()->isHidden(),'An empty table hides the filter bar clear button');
$page->searchTable('missing')->assertSee('No TLDs match');
// A search that only For sale hides says so, and Turn off For sale shows the match with the search kept.
$page->searchTable($t->tld)->assertCountTableRecords(0)->assertSee('No TLDs for sale match')->assertSee('Matching TLDs are not for sale. Turn off For sale to see them.')
    ->callAction(Filament\Actions\Testing\TestAction::make('show_not_for_sale')->table())->assertCountTableRecords(1)->assertSet('tableSearch',$t->tld);
$page->filterTable('for_sale');
$page->searchTable('')->filterTable('for_sale',false)->assertCountTableRecords(1);
DB::table('domains_prices')->where('server_id',$t->server_id)->delete();
DB::table('domains_tlds')->where('id',$t->id)->delete();
$empty=Livewire::actingAs($actor)->test(WhatYouSell::class,['account'=>$t->server_id]);
$empty->assertCountTableRecords(0)->assertSee('No prices yet')->assertSee('Sync prices');
config(['domains.enom_identity.environment'=>null]);
$empty->refresh()->assertDontSee('Add TLD')->assertDontSee('Sync prices');
same(0,$reads->calls,'Empty-state rendering performs no provider reads');
$nativeSuccessful=true;echo "Native sale empty states passed.\n";
