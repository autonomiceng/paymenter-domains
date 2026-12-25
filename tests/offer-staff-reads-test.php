<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Native fixture is needed to render the real Filament table and its paginator and permission checks.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/staff-tlds.php';
use App\Models\Server;
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{PriceList, SellTable, TldFacts};
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffGrants};
use Paymenter\Extensions\Servers\Domains\Catalogue\{StaffCatalogue,StaffCommands,Writer,Projection};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Tld};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
expect(is_file(dirname(__DIR__).'/Domains/Catalogue/StaffCatalogue.php'),'Staff tables and CSV need the shared offer snapshot adapter');
require __DIR__.'/Support/offer-commerce.php';
extract(offerCommerceFixture());tldPanel();pinStaffClock($now);
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);
$source=new StaffCatalogue($ports,$clock);
$list=new class extends PriceList {public StaffCatalogue $source;protected function catalogue():?StaffCatalogue{return $this->source;}};$list->source=$source;app()->instance(PriceList::class,$list);
$commands=new StaffCommands(new Writer(new Projection($native),$clock,static fn()=>null,static fn()=>true));
$t=Tld::find($tlds[0]->id);$r=new Review($actor->id,$binding->serverId,$t->id,'override',Review::ticket($actor->id,$binding->serverId,$t->id,'override',StaffCommands::stamp($binding->serverId,$t->id)),'Synthetic read review');
$commands->run($r,['mode'=>'fixed','fixed_register'=>'12.00','fixed_renew'=>'14.00','fixed_transfer'=>'13.00']);
$matrix=$list->read();same('12.00',$matrix['rows'][0]['prices']['register']['price'],'CSV matrix reads the reviewed Staff snapshot');
expect(str_contains($list->csv(),'12.00'),'CSV exports reviewed price');
$facts=$source->page(collect([$t->fresh()]));same('For sale',$facts[$t->id]['sales']['label'],'TLD label uses shared evaluator');
// Published retail does not replace the independent observed wholesale cost.
DB::table('prices')->update(['price'=>'999.00']);
same('6.0000',$source->matrix(collect([$t->fresh()]),1)['rows'][0]['prices']['register']['cost'],'Normalized wholesale supplies cost independently of retail');
$key=Review::ticket($actor->id,$binding->serverId,$t->id,'override',StaffCommands::stamp($binding->serverId,$t->id));
$commands->run(new Review($actor->id,$binding->serverId,$t->id,'override',$key,'Synthetic below cost'),['mode'=>'fixed','fixed_register'=>'2.00','fixed_renew'=>'14.00','fixed_transfer'=>'13.00']);
$below=$source->matrix(collect([$t->fresh()]),1,'below_cost');same('2.00',$below['rows'][0]['prices']['register']['price'],'Below-cost filter keeps the exact saved staff retail');commerceReject(fn()=>$storefront->offer('com','register',1));
$key=Review::ticket($actor->id,$binding->serverId,$t->id,'override',StaffCommands::stamp($binding->serverId,$t->id));$commands->run(new Review($actor->id,$binding->serverId,$t->id,'override',$key,'Restore synthetic price'),['mode'=>'fixed','fixed_register'=>'12.00','fixed_renew'=>'14.00','fixed_transfer'=>'13.00']);
// Registrar hints follow seller rights: a cost viewer who can't change the registrar is sent to staff who can.
$policyRow=array_diff_key((array)DB::table('domains_sales_policies')->where('tld','com')->sole(),['id'=>true]);
$sellerHint=static function(array $permissions,array $policy)use($binding,$source,$actor,$policyRow):array{
    Auth::setUser(staffUser($permissions));DB::table('domains_sales_policies')->where('tld','com')->update($policy);
    $page=[];$table=new SellTable([$binding->serverId=>$binding],1,true,static function()use(&$page){return $page;},$source);
    $page=$table->rows('com')->get()->all();$status=$table->status($page[0]);
    DB::table('domains_sales_policies')->where('tld','com')->update($policyRow);Auth::setUser($actor);
    return [$status['next']??null,$status['open']??null];
};
$noSeller=['server_id'=>null,'registrar_key'=>null,'account_fingerprint'=>null];$registerOff=['register_enabled'=>false,'transfer_enabled'=>false];
$changer=[Staff::VIEW,Staff::COSTS,Staff::POLICY,Review::permission('seller')];
same(['Choose the registrar in More on .com.','tld'],$sellerHint($changer,$noSeller),'Staff who can change the registrar are sent to Change registrar');
same(['Allow registrations in More → Change registrar on .com.','tld'],$sellerHint($changer,$registerOff),'Staff who can change the registrar get the switch to turn on');
foreach([[Staff::VIEW,Staff::COSTS],[Staff::VIEW,Staff::COSTS,Staff::POLICY],[Staff::VIEW,Staff::COSTS,Review::permission('seller')]] as $rights){
    same(['Ask staff who can change the registrar.',null],$sellerHint($rights,$noSeller),'Cost viewers without both seller rights are not sent to Change registrar');
    same(['Ask staff who can change the registrar.',null],$sellerHint($rights,$registerOff),'Cost viewers without both seller rights are not sent to the registrar switch');
}
// All accounts + No cost yet: 25 displayed pairs must not expand into 5 x 25 snapshots.
$multi=[];$multiPage=[];$identity=$t->fresh()->getRawOriginal();unset($identity['id']);$rate=(array)DB::table('domains_prices')->where('server_id',$binding->serverId)->where('action','register')->where('term',1)->first();unset($rate['id']);
for($a=0;$a<5;$a++){
    $server=Server::create(['name'=>'Synthetic page account '.$a,'type'=>'server','extension'=>'Domains','enabled'=>true]);
    $b=$bindings->configure($server->id,'enom',\Paymenter\Extensions\Servers\Domains\Data\Environment::Test,['token'=>'page-account-'.$a]);$multi[$server->id]=$b;
    for($i=0;$i<25;$i++){$name='page'.chr(97+$i);$pair=['server_id'=>$b->serverId,'registrar_key'=>$b->registrarKey,'account_fingerprint'=>$b->fingerprint,'tld'=>$name];DB::table('domains_tlds')->insert([...$identity,...$pair]);if($a>0){DB::table('domains_prices')->insert([...$rate,...$pair]);}}
}
$multiTable=new SellTable($multi,1,true,static function()use(&$multiPage){return $multiPage;},$source);
$multiPager=$multiTable->rows(null)->whereNull('register_cost')->orderBy('tld')->paginate(25);$multiPage=$multiPager->items();same(25,$multiPager->total(),'No-cost filter displays only the one account without costs');
foreach($multiPage as $row){$multiTable->status($row);expect($multiTable->tldId($row)!==null,'Each displayed pair retains its own converted identity');}
same(25,count($multiTable->saved()['rows']),'Bounded saved-price snapshot contains only the displayed account/ending pairs');
$seed=$t->fresh()->getRawOriginal();unset($seed['id']);$batch=[];
for($i=0;$i<598;$i++){$batch[]=[...$seed,'tld'=>'scale'.chr(97+intdiv($i,26)).chr(97+$i%26)];}
foreach(array_chunk($batch,100) as $chunk){DB::table('domains_tlds')->insert($chunk);}
$before=\Illuminate\Support\Facades\Schema::hasTable('domains_sell_rows');same(false,$before,'Retired sales store stays absent');$writes=0;DB::listen(static function($q)use(&$writes):void {if(preg_match('/^(insert|update|delete)/i',$q->sql)){$writes++;}});
$page=[];$table=new SellTable([$binding->serverId=>$binding],1,true,static function()use(&$page){return $page;},$source);
DB::enableQueryLog();DB::flushQueryLog();
$pager=$table->rows(null)->orderBy('tld')->paginate(25);$page=$pager->items();
foreach($page as $row){$table->status($row);$table->terms($row);$table->cell($row,'register','price');}
$count=count(DB::getQueryLog());DB::disableQueryLog();
same(599,$pager->total(),'Converted identities paginate without shadow sales rows');expect($count<100,'Bounded 25-row Staff page, got '.$count.' queries');
same($before,\Illuminate\Support\Facades\Schema::hasTable('domains_sell_rows'),'Staff reads never recreate the retired store');same(0,$writes,'Staff table/price reads have no writes');
same(1,$table->rows('com')->count(),'Focused ending remains a query filter');same(598,$table->rows(null)->where('tld','like','scale%')->count(),'Search remains a query filter');
// Render the real Filament table against the converted query, including search, filters and paging.
$GLOBALS['staffSource']=$source;
class OfferStaffPage extends \Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell
{protected function catalogue():?StaffCatalogue{return $GLOBALS['staffSource'];}
// Blade calls binding() on the concrete component; expose the inherited private helper in this fixture only.
public function binding():?\Paymenter\Extensions\Servers\Domains\Data\AccountBinding{return $this->account?\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id',$this->account)->sole()):null;}}
\Livewire\Livewire::component('offer-staff-page',OfferStaffPage::class);
// Off-page warnings are counted without loading their prices.
$last=Tld::where('server_id',$binding->serverId)->where('tld','like','scale%')->orderByDesc('tld')->firstOrFail();
DB::table('domains_tlds')->where('id',$last->id)->update(['catalogue_intent'=>'{"sell":']);
$component=\Livewire\Livewire::actingAs($actor)->test(OfferStaffPage::class)->filterTable('for_sale',false)->assertSee('12.00');
same(599,$component->instance()->getTableRecords()->total(),'Real rendered table preserves paginator');
// Every row and action asks for the signed-in staff's rights; one request reads them once.
$rights=0;
DB::listen(static function($q)use(&$rights):void {if(str_starts_with($q->sql,'select * from "users"')){$rights++;}});
$component->set('tableRecordsPerPage',25);same(25,count($component->instance()->getTableRecords()->items()),'Fixture: the page draws 25 TLDs');
same(1,$rights,'One request reads its staff rights once');
$component->assertSee('Prices left out for .')->assertSee('It is on another page of this list.');
same([],array_column($component->instance()->savedPrices()['skipped'],'id'),'Saved prices remain limited to the current page');
$component->searchTable('com')->assertSee('12.00');same(1,$component->instance()->getTableRecords()->total(),'Real rendered search narrows converted identities');
$component->assertDontSee('Prices left out for .');same([],array_column($component->instance()->savedPrices()['skipped'],'id'),'Search excludes the unrelated warning');
// Apply each destination filter state in one real request; intermediate states have no assertions.
$component->set(['tableSearch'=>'','tableFilters.no_cost'=>['isActive'=>true]]);same(598,$component->instance()->getTableRecords()->total(),'No-cost filter uses normalized observation');
$component->set(['tableFilters.no_cost'=>['isActive'=>false],'tableFilters.country'=>['isActive'=>true]]);same(0,$component->instance()->getTableRecords()->total(),'Country filter stays a query filter');
// Installed TLD-page failures are covered by offer-installed-staff-test on persisted bridge state.
// Mixed valid/missing batch results must reach the existing page failure notification.
// Resolve the installed scheduler before this isolated writer replaces its container binding.
\Paymenter\Extensions\Servers\Domains\Catalogue\OfferScheduler::routed();
$staffWrites=new class($bindings) extends \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites {public StaffCommands $commands;protected function catalogue():?StaffCommands{return $this->commands;}};$staffWrites->commands=$commands;app()->instance(\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites::class,$staffWrites);
fixtureNotifications();
$m=new ReflectionMethod(\Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell::class,'write');
// Reuse the mounted page: the guarded write is independent of the table's active filters.
$editable=$component->instance();$m->invoke($editable,['choices'=>['com'=>'skip','missing'=>'skip']]);
$notices=collect(fixtureNotifications());
expect($notices->contains(fn($n)=>$n['title']==="Couldn't save"&&str_contains($n['body'],'.missing')),'Page must report the missing row as well as saving its valid sibling');
expect(!$notices->contains(fn($n)=>$n['title']==='Saved'),'A partially failed batch cannot report unqualified success');
expect($notices->contains(fn($n)=>$n['title']==='Partly saved'&&$n['body']==='.com is no longer for sale. Other TLDs were not saved. See the errors below.'),'A mixed batch identifies exactly the saved endings');
same(false,\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($t->fresh()->catalogue_intent)['sell'],'Valid sibling remains saved when reporting missing row');
// Staff stop two TLDs in one edit, then choose what the TLDs they did not set do.
$scale=Tld::where('server_id',$binding->serverId)->where('tld','like','scale%')->where('id','!=',$last->id)->orderBy('tld')->limit(3)->get();
$sold=static fn()=>$scale->map(static fn($tld)=>\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($tld->fresh()->catalogue_intent)['sell'])->all();$before=$sold();
\Livewire\Livewire::actingAs($actor)->test(OfferStaffPage::class,['account'=>$binding->serverId])->filterTable('for_sale',false)
    ->callTableBulkAction('edit',[$scale[0]->id,$scale[1]->id],['choice'=>'skip','longest'=>'keep','transfer'=>'keep'])->assertHasNoTableBulkActionErrors();
same([[true,true,$before[2]],[false,false,$before[2]]],[$before,$sold()],'Set several TLDs to be sold or not at once.');
\Livewire\Livewire::actingAs($actor)->test(OfferStaffPage::class,['account'=>$binding->serverId])->callAction('rule',['sell_new'=>'yes','max_cost'=>null,'years'=>2,'transfers'=>true])->assertHasNoActionErrors();
$defaults=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode(DB::table('domains_accounts')->where('server_id',$binding->serverId)->value('catalogue_defaults'));
same([true,2,true],[$defaults['defaultSell'],$defaults['defaultLongest'],$defaults['defaultTransfers']],'Choose if TLDs that staff did not set are sold, for how many years and with transfers.');
// Staff without Costs don't see the cost limit, so their save keeps it, and the command ignores one they send.
$defaultsNow=static fn():array=>\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode(DB::table('domains_accounts')->where('server_id',$binding->serverId)->value('catalogue_defaults'));
$editor=staffUser(array_values(array_diff(array_keys(Staff::permissions()),[Staff::COSTS])));
DB::table('domains_accounts')->where('server_id',$binding->serverId)->update(['catalogue_defaults'=>\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::json([...$defaultsNow(),'maxAnnualCost'=>'25.0000'])]);
\Livewire\Livewire::actingAs($editor)->test(OfferStaffPage::class,['account'=>$binding->serverId])->mountAction('rule')->assertSchemaComponentHidden('max_cost')
    ->setActionData(['years'=>5])->callMountedAction()->assertHasNoActionErrors();
same([5,'25.0000'],[$defaultsNow()['defaultLongest'],$defaultsNow()['maxAnnualCost']],'A save by staff without Costs keeps the cost limit');
$commands->run(new Review($editor->id,$binding->serverId,null,'acceptance',Review::ticket($editor->id,$binding->serverId,null,'acceptance',StaffCommands::stamp($binding->serverId)),''),['sell'=>['rule'=>['mode'=>'except','max_cost'=>'1','years'=>2,'transfers'=>false]]]);
same([2,'25.0000'],[$defaultsNow()['defaultLongest'],$defaultsNow()['maxAnnualCost']],'A cost limit sent by staff without Costs is ignored');
$actor->role()->first()->update(['permissions'=>[Staff::VIEW]]);nextRequest();$redacted=$source->page(collect([$t->fresh()]));
foreach($redacted[$t->id]['prices'] as $price){expect(!array_key_exists('cost',$price),'Revoked cost permission redacts snapshot');}
$plain=new SellTable([$binding->serverId=>$binding],1,false,static fn()=>[],$source);
same(null,$plain->rows('com')->first()->register_cost,'SQL presentation rows omit costs without permission');
// A table reads rights once per build: one built after the revoke shows no cost cell or saved price.
$fresh=new SellTable([$binding->serverId=>$binding],1,true,static fn()=>$page,$source);
same(null,$fresh->cell($page[0],'register','price')['text'],'A table built after revocation reads rights afresh');same([],$fresh->saved()['rows'],'Saved prices need the current costs permission');
\Livewire\Livewire::actingAs($actor)->test(OfferStaffPage::class)->filterTable('for_sale',false)->assertDontSee('$6.00')->assertActionHidden('csv');
try{$list->csv();expect(false,'CSV requires current costs permission');}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(403,$e->getStatusCode(),'CSV permission is fresh');}
echo 'Staff page queries: '.$count."\n";
$nativeSuccessful=true;echo "Offer staff reads: ok\n";
