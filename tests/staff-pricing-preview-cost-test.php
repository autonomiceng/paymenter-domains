<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real encrypted models and native Filament rendering are the affected boundaries.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-tlds.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
require_once __DIR__.'/Support/notification-fixture.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ViewTld;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting,Context,Edit,Intent,OfferState,Projection,Query,StaffCatalogue,StaffCommands,Writer};
use Paymenter\Extensions\Servers\Domains\Models\Price;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
extract(offerCommerceFixture());staffSalesFixture();tldPanel();pinStaffClock($now);
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);
$source=new StaffCatalogue($ports,$clock,readable:static fn()=>true);$t=$tlds[0]->fresh();

$rule=\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::validate(['mode'=>'markup_percent','markup'=>'25','round_up'=>'ending_99']);
$query=new Query($binding,['com'],'register');
$revision=$ports->readOffers($query,Context::Staff)[0]->revision;
$ports->apply(Edit::override($binding,'com',new Intent(sell:true,longest:3,transfers:false)),$revision);
// Exact costs for non-bucket terms are retained but stale; supported bucket terms remain fresh.
$p=Price::where('server_id',$binding->serverId)->where('tld','com')->where('action','register')->where('term',3)->sole();
// Encode through the real Cost type rather than relying on persistence field names.
$cost=new Paymenter\Extensions\Servers\Domains\Catalogue\Cost('register',3,true,'18.0000',Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$now->modify('-2 days'),$now->modify('-1 minute'));
DB::table('domains_prices')->where('id',$p->id)->update([...costColumns(OfferState::json(OfferState::encodeCost($cost)))]);
// Route the existing preview renderer to this same real snapshot fixture.
$probe=new ReflectionProperty(CallerRouting::class,'probe');$probe->setValue(null,[StaffCatalogue::class=>$source]);
try{$html=(new ReflectionMethod(SettingsActions::class,'preview'))->invoke(null,$t->id,$rule)->toHtml();}finally{$probe->setValue(null,null);}
$dom=new DOMDocument();$dom->loadHTML($html,LIBXML_NOERROR);
$xpath=new DOMXPath($dom);
$amount=static fn(string $action,int $term):string=>trim($xpath->evaluate('string(//tr[@data-price="'.$action.':'.$term.'"]/td[@data-retail])'));
same('$8.99',$amount('transfer',1),'Show the calculated price with transfers turned off');
same('$29.97',$amount('register',3),'Show the calculated price when the exact term cost is stale');
same('$7.99',$amount('register',1),'Show the price that saving will publish for the fresh term');

$fixed=\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::validate([
    'mode'=>'fixed','round_up'=>'none','fixed'=>['register'=>'5','renew'=>'10','transfer'=>'5'],
]);
$held=collect($source->preview($t->fresh(),$fixed))->firstWhere('action','transfer');
same(['5.00','staff_term_stopped'],[$held['new'],$held['hold']],'Transfers remain off even if the calculated price is below cost');

// Price editing and publishing do not grant the account-wide price refresh.
$pricingOnly=staffUser([Staff::VIEW,Staff::POLICY,Review::permission('override'),Review::permission('publish')]);
$preview=new ReflectionMethod(SettingsActions::class,'preview');
$probe->setValue(null,[StaffCatalogue::class=>$source]);
try {
    expect(SettingsActions::syncAll($binding->serverId)->isVisible(),'Import grants expose Sync prices');
    Auth::setUser($pricingOnly);
    expect(!SettingsActions::syncAll($binding->serverId)->isVisible(),'Price editing and publishing do not expose Sync prices');
    $limited=$preview->invoke(null,$t->id,$rule)->toHtml();
    expect(str_contains($limited,'$29.97')&&!str_contains($limited,'Sync prices'),'With no Import grant the stale price stays visible without directing staff to Sync prices');
} finally {
    Auth::setUser($actor);
    $probe->setValue(null,null);
}
$commands=new StaffCommands(new Writer(new Projection($native),$clock,static fn()=>null,static fn()=>true));
$r=new Review($actor->id,$binding->serverId,$t->id,'override',Review::ticket($actor->id,$binding->serverId,$t->id,'override',StaffCommands::stamp($binding->serverId,$t->id)),'Save supported terms');
$commands->run($r,['mode'=>$rule['mode'],'markup'=>$rule['markup'],'round_up'=>$rule['round_up']]);
same('7.99',Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::retail([$t->fresh()])[$t->id]['register:1']??null,'Save changes the fresh term just as the preview says');

expect(str_contains(TldFacts::history($binding->serverId)[0]['change'], '.'.$t->tld),'A price edit names its ending in searchable account history');

// Sync prices makes the account's next read due now, as asked by staff.
$sync=Livewire::actingAs($actor)->test(WhatYouSell::class)->callAction('sync_prices_'.$binding->serverId)->assertHasNoActionErrors();
$work=OfferState::decode(DB::table('domains_accounts')->where('server_id',$binding->serverId)->value('offer_work'));
same(['interactive',$clock->now()->getTimestamp()],[$work['origin']??null,$work['feed_due']??null],'sale.sync: Sync prices asks for the registrar costs now');

expect(str_contains($sync->html(),'wire:poll.'),'The open list follows the price read it queued');

$sync->call('pollPrices')->assertSuccessful();
expect(str_contains($sync->html(),'wire:poll.'),'A queued feed stays under observation');
fixtureNotifications();
pinStaffClock($now->modify('+121 seconds'));
$sync->call('pollPrices')->assertSuccessful();
same(['warning'],array_column(fixtureNotifications(),'status'),'A slow read warns once');
$sync->call('pollPrices')->assertSuccessful();
same([],fixtureNotifications(),'No repeated warning while waiting');
pinStaffClock($now);
$work['catalogue_generation']=\Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation::generation();
$work['origin']='background';$work['feed_due']=$clock->now()->getTimestamp()+86400;
DB::table('domains_accounts')->where('server_id',$binding->serverId)->update(['offer_work'=>OfferState::json($work),'offer_feed_succeeded_at'=>$clock->now()->getTimestamp()]);
$sync->call('pollPrices')->assertSuccessful();
same(['success'],array_column(fixtureNotifications(),'status'),'The initiating list reports a successful feed');
expect(!str_contains($sync->html(),'wire:poll.'),'After the read finishes the list is idle');

// Asked within a minute of a failed read, the next one is booked for the end of that minute. The page follows it to its answer.
$offerWork=static fn(array $work,array $row)=>DB::table('domains_accounts')->where('server_id',$binding->serverId)->update(['offer_work'=>OfferState::json($work)]+$row);
$at=$clock->now()->getTimestamp();$failed=['offer_feed_tried_at'=>$at-10,'offer_feed_failed_at'=>$at-10,'offer_feed_failure'=>'read_unavailable'];
$offerWork(['tries'=>1,'feed_due'=>$at+110]+$work,$failed);
$sync=Livewire::actingAs($actor)->test(WhatYouSell::class)->callAction('sync_prices_'.$binding->serverId)->assertHasNoActionErrors();
$booked=OfferState::decode(DB::table('domains_accounts')->where('server_id',$binding->serverId)->value('offer_work'));
same($at+50,$booked['feed_due'],'The next read starts a minute after the last one');fixtureNotifications();
$sync->call('pollPrices')->assertSuccessful();
same([true,[]],[str_contains($sync->html(),'wire:poll.'),fixtureNotifications()],'A booked read stays under observation');
pinStaffClock($clock->instant=$now->modify('+51 seconds'));
$sync->call('pollPrices')->assertSuccessful();
same([true,[]],[str_contains($sync->html(),'wire:poll.'),fixtureNotifications()],'Its turn has come');
$offerWork(['tries'=>2,'feed_due'=>$at+651]+$booked,['offer_feed_tried_at'=>$at+51,'offer_feed_failed_at'=>$at+51]);
$sync->call('pollPrices')->assertSuccessful();
same([false,['warning']],[str_contains($sync->html(),'wire:poll.'),array_column(fixtureNotifications(),'status')],'When it fails too, the page says so and stops');
// A read that is due at once can fail in the second it was asked for.
pinStaffClock($clock->instant=$now);
$offerWork(['tries'=>1,'feed_due'=>$at+480]+$work,['offer_feed_tried_at'=>$at-120,'offer_feed_failed_at'=>$at-120]);
$sync=Livewire::actingAs($actor)->test(WhatYouSell::class)->callAction('sync_prices_'.$binding->serverId)->assertHasNoActionErrors();fixtureNotifications();
$offerWork(['tries'=>2,'feed_due'=>$at+600]+$booked,['offer_feed_tried_at'=>$at,'offer_feed_failed_at'=>$at]);
$sync->call('pollPrices')->assertSuccessful();
same([false,['warning']],[str_contains($sync->html(),'wire:poll.'),array_column(fixtureNotifications(),'status')],'A read that fails at once is told at once');
// It can even fail before the page has looked at it.
$offerWork(['tries'=>1,'feed_due'=>$at+480]+$work,['offer_feed_tried_at'=>$at-120,'offer_feed_failed_at'=>$at-120]);
$armed=true;Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitted::class,static function()use(&$armed,$offerWork,$booked,$at,$binding):void {
    if(!$armed||DB::transactionLevel()!==0||OfferState::decode(DB::table('domains_accounts')->where('server_id',$binding->serverId)->value('offer_work'))['feed_due']!==$at){return;}
    $armed=false;$offerWork(['tries'=>2,'feed_due'=>$at+600]+$booked,['offer_feed_tried_at'=>$at,'offer_feed_failed_at'=>$at]);
});
$sync=Livewire::actingAs($actor)->test(WhatYouSell::class)->callAction('sync_prices_'.$binding->serverId)->assertHasNoActionErrors();fixtureNotifications();
$sync->call('pollPrices')->assertSuccessful();
same([false,false,['warning']],[$armed,str_contains($sync->html(),'wire:poll.'),array_column(fixtureNotifications(),'status')],'A read that failed before the page looked is told, not waited for');
$offerWork($work,['offer_feed_tried_at'=>$at,'offer_feed_failed_at'=>null,'offer_feed_failure'=>null]);

// Changing the markup unit clears the old markup, and a blank one cannot be saved.
$probe->setValue(null,[StaffCatalogue::class=>$source]);
try {
    $page=Livewire::actingAs($actor)->test(ViewTld::class,['record'=>$t->id])->mountAction('override')->assertActionMounted('override');
    $draft='mountedActions.0.data.';
    $page->assertActionDataSet(['pricing'=>'custom','mode'=>'markup_percent','markup'=>'25.00']);
    $page->set($draft.'mode','markup_amount');
    same(null,$page->get($draft.'markup'),'Changing from percent to dollars clears the old markup');
    $page->set($draft.'reason','Change markup units')->callMountedAction()->assertHasActionErrors(['markup'=>'required']);
} finally { $probe->setValue(null,null); }
$nativeSuccessful=true;echo "Pricing preview distinguishes stale cost and saving.\n";
