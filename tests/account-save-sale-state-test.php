<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Account-wide staff saves keep what the account sells on sale without waiting for the background turn, and an
// account with Orders on that sells nothing says so with its cause and fix.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';require __DIR__.'/Support/native-commerce.php';require __DIR__.'/Support/staff-tlds.php';
require __DIR__.'/Support/offer-commerce.php';
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{RuntimeComposition, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting,Pricing,Projection,StaffCatalogue,StaffCommands,Writer};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Tld};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{
    AccountChecklist, RegistrarFacts, SiteRules, StaffSettingsReview as Review,
};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
$fixture=offerCommerceFixture();extract($fixture);tldPanel();pinStaffClock($now);
// Orders needs shared workers and an accepted runtime; this one is offline and makes no provider calls.
$offline=static fn()=>throw new RuntimeException('No provider calls');$runtime=new RuntimePorts;
$runtime->register($binding->fingerprint,static fn()=>RuntimeComposition::make($binding,$bindings,$clock,new WriteFeatures,new WriteAcceptance($binding),
    new RenewalAcceptance($binding),new TransferPrecheck(new Rdap($offline)),new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Registration($binding,$offline),
    new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Transfer($binding,$offline),$offline,new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($binding,$offline)));
$runtime->registerInitialManagedRecordObservations(Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::initialManagedRecordObservations(...));
app()->instance(RuntimePorts::class,$runtime);
config(['cache.default'=>'database','session.driver'=>'database','queue.default'=>'database',
    'queue.connections.database.driver'=>'database','queue.connections.database.retry_after'=>900]);
if(!Illuminate\Support\Facades\Schema::hasTable('cache_locks')){Illuminate\Support\Facades\Schema::create('cache_locks',static function($t):void {
    $t->string('key')->primary();$t->string('owner');$t->integer('expiration');});}
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);
$writer=new Writer(new Projection($native),$clock,static fn()=>null,static fn()=>true);
$commands=new StaffCommands($writer);
$writes=new class($bindings) extends StaffSettingsWrites {public StaffCommands $commands;protected function catalogue():?StaffCommands{return $this->commands;}};$writes->commands=$commands;
$review=static fn(string $action)=>new Review($actor->id,$binding->serverId,null,$action,Review::ticket($actor->id,$binding->serverId,null,$action,Review::stamp($binding->serverId,null)),'Synthetic account save');
$server=App\Models\Server::findOrFail($binding->serverId);$account=static fn()=>Account::where('server_id',$binding->serverId)->sole();
$com=Tld::where('server_id',$binding->serverId)->where('tld','com')->sole();
$price=static fn()=>$storefront->offer('com','register',1)['price'];$before=$price();
$probe=new ReflectionProperty(CallerRouting::class,'probe');
$staff=static function(Closure $read)use($probe,$ports,$clock){$probe->setValue(null,[StaffCatalogue::class=>new StaffCatalogue($ports,$clock)]);try{return $read();}finally{$probe->setValue(null,null);}};
same('Active',$staff(fn()=>RegistrarFacts::status($server,$account()))['label'],'An account that sells .com reads Active');
// The Registrars list reads this status too: search that waits for the daily limit is never Active.
app()->instance(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class,$storefront);
$calls=DB::table('domains_enom_live_calls');$had=$calls->clone()->get()->map(static fn($row):array=>(array)$row)->all();
\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy::admit(\Paymenter\Extensions\Servers\Domains\Data\Environment::Test,$account()->stable_identity,'Check',\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer::Staff);
$limit=RegistrarFacts::usage($account())['limit'];$calls->clone()->update(['used'=>intdiv($limit,2)]);
same(\Paymenter\Extensions\Servers\Domains\Presentation\State::SearchPaused,RegistrarFacts::state($staff(fn()=>RegistrarFacts::status($server,$account()))),'A paused search shows in the list');
$calls->clone()->delete();$calls->clone()->insert($had);app()->forgetInstance(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class);

// Saving the same freshness changes nothing customers see.
$revision=$com->fresh()->catalogue_revision;
tldRefusal(fn()=>$writes->run(fixtureRuleReview($actor,'price_freshness'),['hours'=>48],$now),SiteRules::UNCHANGED);
same($revision,$com->fresh()->catalogue_revision,'An unchanged freshness save leaves the offer revision alone');
same($before,$price(),'An unchanged freshness save keeps .com for sale');

// A real freshness change republishes what the account sells at once, with no background turn.
$result=$writes->run(fixtureRuleReview($actor,'price_freshness'),['hours'=>72],$now);
same([],$result['failed']??null,'A freshness change publishes every TLD the account sells');
same($before,$price(),'A freshness change keeps .com for sale without a background turn');

// With every sold offer waiting for publication, the account names the cause and the fix.
DB::table('domains_tlds')->where('id',$com->id)->increment('catalogue_revision');
commerceReject(fn()=>$price());
$status=$staff(fn()=>RegistrarFacts::status($server,$account()));
same(['Not for sale','warning'],[$status['label'],$status['tone']],'An account with Orders on that sells nothing does not read Active');
expect(str_contains($status['reason'],'.com')&&str_ends_with($status['reason'],TldFacts::FIXES['Prices not published']),'The head names the TLD and the fix: '.$status['reason']);
$row=AccountChecklist::notSelling($account(),$status['reason']);
same(['Sales','Not for sale','warning'],[$row['label'],$row['value'],$row['tone']],'System checks lists the account that sells nothing');
$note=(new ReflectionMethod(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup::class,'note'))->invoke(null,$status['reason'],null,$account(),null,$status['act']??false);
same(true,$note['act'],'The registrar list marks the reason as something staff must act on');

// The Edit prices preview shows the price saving publishes, not Not sold.
$rows=$staff(fn()=>(new StaffCatalogue($ports,$clock))->preview($com->fresh(),Pricing::rule($com->fresh())));
foreach($rows as $r){if(in_array($r['action'].':'.$r['term'],['register:1','transfer:1'],true)){same(null,$r['hold'],'Saving puts '.$r['action'].' '.$r['term'].' on sale, so the preview does not hold it');}}
$html=(string)$staff(fn()=>(new ReflectionMethod(SettingsActions::class,'preview'))->invoke(null,$com->id,Pricing::rule($com->fresh())));
expect(!str_contains($html,'<td>Not sold'),'The preview does not say Not sold for a row saving puts on sale');

// Saving and publishing puts it back on sale, and the account reads Active again.
$commands->publish($com->id);
same($before,$price(),'Save and publish restores .com');
same('Active',$staff(fn()=>RegistrarFacts::status($server,$account()))['label'],'The account reads Active once it sells again');
// Orders off and back on changes only whether orders are taken. Every TLD the account sold stays published, so one
// more than a single save republishes, behind more unsold price-list rows than one background turn takes, is on sale
// as soon as Orders resume.
$clone=static function(string $tld,bool $sold)use($com,$binding,$commands):void {
    $t=$com->fresh()->replicate();$t->tld=$tld;$t->save();
    foreach(Paymenter\Extensions\Servers\Domains\Models\Price::where('server_id',$binding->serverId)->where('tld','com')->get() as $cost){$copy=$cost->replicate();$copy->tld=$tld;$copy->save();}
    if(!$sold){return;}
    $policy=Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->sole()->replicate();$policy->tld=$tld;
    $policy->saveQuietly();
    $commands->publish($t->id);
};
for($i=0;$i<=Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork::BATCH;$i++){$clone('unsold'.chr(97+intdiv($i,26)).chr(97+$i%26),false);}
for($i=0;$i<StaffCommands::REPUBLISH_NOW;$i++){$clone($last='sold'.chr(97+intdiv($i,26)).chr(97+$i%26),true);}
$lastPrice=static fn()=>$storefront->offer($last,'register',1)['price'];
same($before,$lastPrice(),'The last sold TLD is on sale before the pause');
$writes->run($review('processing'),['enabled'=>false,'confirmed'=>true],$now);
expect(!$account()->processing_enabled,'Orders paused');
commerceReject(fn()=>$price());
$result=$writes->run($review('processing'),['enabled'=>true,'confirmed'=>true],$now);
expect($account()->processing_enabled,'Orders resumed');
same($before,$lastPrice(),'Resuming Orders keeps every sold TLD for sale without a background turn');
same($before,$price(),'Resuming Orders keeps .com for sale');
same(null,$result,'Resuming Orders leaves nothing to republish');
same('Active',$staff(fn()=>RegistrarFacts::status($server,$account()))['label'],'After resuming, the account reads Active again');

// Turning requests off or on changes the account alone. A default saved after the dialog opened, and the prices published
// after it, never refuse it. A changed login still does.
$worker=new Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork($ports->writer(),$clock,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock,25),
    static fn()=>throw new LogicException('Republication must not resolve a provider.'),static fn()=>throw new LogicException('Republication must not request provider allowance.'));
$off=$review('processing');$sales=$review('sales');
$commands->run($review('acceptance'),['sell'=>['rule'=>['mode'=>'except','max_cost'=>null,'years'=>2,'transfers'=>true]]]);
$worker->accountTurn($binding->serverId);
same($before,$price(),'.com stays on sale after the default is published');
tldRefusal(fn()=>$writes->run($sales,['enabled'=>false,'confirmed'=>true],$now),Review::CHANGED);
$writes->run($off,['enabled'=>false,'confirmed'=>true],$now);
expect(!$account()->processing_enabled,'A default saved since the dialog opened does not refuse the switch');
$on=$review('processing');DB::table('settings')->insert(['key'=>'domains_other','value'=>'x','type'=>'string','settingable_type'=>$server->getMorphClass(),'settingable_id'=>$server->id]);
tldRefusal(fn()=>$writes->run($on,['enabled'=>true,'confirmed'=>true],$now),Review::CHANGED);
DB::table('settings')->where('key','domains_other')->delete();
$writes->run($on,['enabled'=>true,'confirmed'=>true],$now);
// Every copy publishes the new default before the next save counts what is left.
for($i=0;$i<4;$i++){$worker->accountTurn($binding->serverId);}

// A freshness change publishes what one save can. The background turn takes the sold TLD left over before any
// unsold row, so it is published after one turn.
$result=$writes->run(fixtureRuleReview($actor,'price_freshness'),['hours'=>96],$now);
same(['failed'=>[],'pending'=>false,'left'=>1],$result,'A freshness change leaves the sold TLD past the limit for the background turn');
commerceReject(fn()=>$lastPrice());
$worker->accountTurn($binding->serverId);
same($before,$lastPrice(),'One background turn publishes the sold TLD before the unsold rows ahead of it');
$nativeSuccessful=true;
echo "Account save sale state: ok\n";
