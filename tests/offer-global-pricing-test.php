<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Native fixture proves global review, two independent projections and retry after one projection fails.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';require __DIR__.'/Support/native-commerce.php';require __DIR__.'/Support/staff-tlds.php';
use App\Models\{Price as NativePrice,Product};
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\{Auth,DB,Event};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRules};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{
    CatalogueActivation, Edit, OfferState, Pricing, Projection, StaffCommands, Writer,
};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Tld};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
require __DIR__.'/Support/offer-commerce.php';
$fixture=offerCommerceFixture();extract($fixture);[$second]=offerCommerceSecond($fixture);tldPanel();pinStaffClock($now);
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);
$beforePublication = null;
$writer = new Writer(new Projection($native), $clock, static function ($command) use (&$beforePublication): void {
    if ($beforePublication === null || !$command instanceof Edit || $command->kind !== 'republish' || DB::transactionLevel() !== 0) { return; }
    $next = $beforePublication;
    $beforePublication = null;
    $next();
}, static fn () => true);
$commands=new StaffCommands($writer);
$writes=new class($bindings) extends StaffSettingsWrites {public StaffCommands $commands;protected function catalogue():?StaffCommands{return $this->commands;}};$writes->commands=$commands;
$review=static fn(string $action,int $server=Review::ALL_ACCOUNTS,?int $tld=null)=>new Review($actor->id,$server,$tld,$action,Review::ticket($actor->id,$server,$tld,$action,StaffCommands::stamp($server,$tld)),'Synthetic global pricing review');
$data=static fn(string $price)=>['mode'=>'markup_amount','markup'=>$price,'round_up'=>'none','fee_percent'=>'3.00','fee_fixed'=>'0.30'];
$save=static fn(string $price)=>$writes->run($review('default_pricing'),$data($price),$now);
$com=Tld::where('server_id',$binding->serverId)->where('tld','com')->sole();$net=Tld::where('server_id',$second->serverId)->where('tld','net')->sole();
// Retained account snapshots must never compete with the business default or leak back into new writes.
foreach([$binding,$second] as $b){$a=Account::where('server_id',$b->serverId)->sole();$d=OfferState::decode($a->catalogue_defaults);DB::table('domains_accounts')->where('id',$a->id)->update(['catalogue_defaults'=>OfferState::json([...$d,'pricing_rule'=>['mode'=>'fixed','fixed'=>['register'=>'99.00','renew'=>'99.00','transfer'=>'99.00']],'card_fee'=>['percent'=>'9.00','fixed'=>'9.00']])]);}
$ids=Product::orderBy('id')->pluck('id')->all();$calls=$reads->calls;
$result=$save('20.00');same([],$result['failed'],'Global save publishes current costs on every account');expect($result['published']>=2,'Both independent accounts publish');
foreach(['com'=>'$26.00','net'=>'$25.00'] as $name=>$shown){same($shown,$storefront->offer($name,'register',1)['price'],'Every account uses the global form rule');}
same('20.00',(new PricingRules)->defaultRule()['markup'],'Only shared rule store changes');same(['percent'=>'3.00','fixed'=>'0.30'],CardFee::read(),'Only shared card fee is used');
// A saved TLD override keeps its own prices when the business default changes.
$intent=OfferState::decode($com->fresh()->catalogue_intent);
$intent['pricing_rule']=['mode'=>'fixed','round_up'=>'none','fixed'=>['register'=>'12.00','renew'=>'13.00','transfer'=>'14.00']];
DB::table('domains_tlds')->where('id',$com->id)->update(['catalogue_intent'=>OfferState::json($intent)]);
$commands->publish($com->id);$own=$com->fresh()->getRawOriginal();$save('30.00');
same('$12.00',$storefront->offer('com','register',1)['price'],'Saved TLD own rule survives global save');same('$35.00',$storefront->offer('net','register',1)['price'],'Other account follows new global default');
same($own,$com->fresh()->getRawOriginal(),'Global save leaves own-rule intent, retail and revisions untouched');
$commands->run($review('remove_override',$binding->serverId,$com->id),[]);
// A later account failure does not undo either the saved global rule or the first account's publication.
$fail=true;$plans=Product::where('server_id',$second->serverId)->get()->flatMap(fn($p)=>$p->plans()->pluck('id'))->all();
NativePrice::saving(static function($price)use(&$fail,$plans):void{if($fail&&in_array($price->plan_id,$plans,true)){throw new RuntimeException('Synthetic second-account projection failure');}});
$result=$save('40.00');same(['Synthetic second account #'.$second->serverId=>['.net']],$result['failed'],'Failure uses main account/TLD result shape');
same('$46.00',$storefront->offer('com','register',1)['price'],'Healthy account stays published');commerceReject(fn()=>$storefront->offer('net','register',1));
same('40.00',Pricing::rule($net->fresh())['markup'],'Failed account still adopts saved global rule');
$text=(new ReflectionMethod(SettingsActions::class,'published'))->invoke(null,$result);expect(str_contains($text,'Check the exact missing cost or pricing rule on the TLD page. Sync prices is an optional retry.'),'Failure keeps main retry wording');
$fail=false;$result=$save('40.00');same([],$result['failed'],'Saving again retries failed account');same('$45.00',$storefront->offer('net','register',1)['price'],'Retry completes failed native publication');
// A second staff member changes only the fee after the first review commits, before its first publication.
$laterActor=staffUser(array_keys(Staff::permissions()));
$earlierReview=$review('default_pricing');
$earlierData=[...$data('0.00'),'mode'=>'markup_fee_percent','fee_percent'=>'0.00','fee_fixed'=>'1.00'];
$armed=true;$laterResult=null;$newerRevisions=null;
Event::listen(TransactionCommitted::class,static function()use(&$armed,&$laterResult,&$newerRevisions,&$fail,$laterActor,$actor,$writes,$earlierData,$now,$com,$net):void {
    if(!$armed){return;}
    $armed=false;
    same(['percent'=>'0.00','fixed'=>'1.00'],CardFee::read(),'First review committed before the second review opens');
    Auth::setUser($laterActor);
    $id=$laterActor->id;$scope=Review::ALL_ACCOUNTS;$action='default_pricing';
    $laterReview=new Review($id,$scope,null,$action,Review::ticket($id,$scope,null,$action,StaffCommands::stamp($scope)), 'Synthetic concurrent pricing review');
    $fail=true;
    try{$laterResult=$writes->run($laterReview,[...$earlierData,'fee_fixed'=>'2.00'],$now);}
    finally{$fail=false;Auth::setUser($actor);}
    $newerRevisions=[$com->fresh()->catalogue_revision,$net->fresh()->catalogue_revision];
});
$earlierResult=$writes->run($earlierReview,$earlierData,$now);
same(['Synthetic second account #'.$second->serverId=>['.net']],$laterResult['failed'],'Later review retains its independent projection failure');
expect($laterResult['published']>0,'Later staff review publishes the healthy account');
same(0,$earlierResult['published'],'Superseded staff review claimed '.$earlierResult['published'].' publications');
same([],$earlierResult['failed'],'Superseded staff review claims no failures from the later save');
same($newerRevisions,[$com->fresh()->catalogue_revision,$net->fresh()->catalogue_revision],'Earlier turn leaves both newer offer revisions intact');
same('$8.00',$storefront->offer('com','register',1)['price'],'Published retail retains the later reviewed fee');
commerceReject(fn()=>$storefront->offer('net','register',1));
foreach([$binding,$second] as $b){
    $outcomes=array_column(array_filter(Review::historyRows(App\Models\Server::findOrFail($b->serverId)),
        static fn(array $row)=>$row['phase']==='publication_completed'),'outcome','actor_id');
    same($earlierResult,$outcomes[$actor->id],'Each account audits the earlier staff result');
    same($laterResult,$outcomes[$laterActor->id],'Each account audits the later staff result');
}
// Independent staff edits can advance an offer revision without publishing the new default.
$editPending=true;
Event::listen(TransactionCommitted::class,static function()use(&$editPending,$writes,$review,$commands,$binding,$second,$com,$now):void {
    if(!$editPending){return;}
    $editPending=false;
    $writes->run($review('tld_settings',$binding->serverId,$com->id),['retained_annual_retail'=>'23.00'],$now);
    same('23.00',OfferState::money($com->fresh()->catalogue_retained_annual_retail,2),'Concurrent retained renewal edit reached the writer');
    \Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules::save(fixtureRuleReview(Auth::user(),'price_freshness'),['hours'=>72]);
    expect($commands->republishSold($second->serverId,0)['left']>0,'Freshness republish leaves a sold offer beyond its immediate budget');
});
$fail=true;$result=$save('50.00');$fail=false;
same('$56.00',$storefront->offer('com','register',1)['price'],'Concurrent retained renewal edit must not hide old registration pricing');
same(['Synthetic second account #'.$second->serverId=>['.net']],$result['failed'],'An independent freshness edit does not suppress a projection failure');
commerceReject(fn()=>$storefront->offer('net','register',1));
same([],$save('50.00')['failed'],'Retry publishes the deferred offer');same('$55.00',$storefront->offer('net','register',1)['price'],'Retry publishes the reviewed default');
// The new review can commit after the first turn's preflight but before it takes the writer locks.
$laterResult = null;
$beforePublication = static function () use (&$laterResult, $laterActor, $actor, $writes, $earlierData, $now): void {
    Auth::setUser($laterActor);
    try {
        $scope = Review::ALL_ACCOUNTS;
        $action = 'default_pricing';
        $id = $laterActor->id;
        $laterReview = new Review($id, $scope, null, $action,
            Review::ticket($id, $scope, null, $action, StaffCommands::stamp($scope)), 'Synthetic later fee review');
        $laterResult = $writes->run($laterReview, [...$earlierData, 'fee_fixed' => '4.00'], $now);
    } finally {
        Auth::setUser($actor);
    }
};
$result = $writes->run($review('default_pricing'), [...$earlierData, 'fee_fixed' => '3.00'], $now);
expect($laterResult !== null && $laterResult['published'] > 0, 'A later staff save supersedes the in-flight publication');
same('$10.00', $storefront->offer('com', 'register', 1)['price'], 'The later fee determines the published price');
same(['published' => 0, 'failed' => [], 'skipped' => []], $result,
    'A superseded writer refusal contributes no publication outcome: '.json_encode($result));
// Saved fixed defaults still read and publish, and fixed TLD overrides remain supported above.
DB::transaction(static fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Settings\BusinessSetting::saveLocked(PricingRules::KEY,
    \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::validate(['mode'=>'fixed','round_up'=>'none','fixed'=>['register'=>'55','renew'=>'56','transfer'=>'57']])));
$commands->publish($com->id);
same('$55.00',$storefront->offer('com','register',1)['price'],'An existing fixed default still publishes');
// The same explicit all-accounts command must be fenced throughout the quiet conversion window.
$staleReview=$review('default_pricing');advanceOfferGeneration();$before=StaffCommands::stamp(Review::ALL_ACCOUNTS);commerceReject(fn()=>$writes->run($staleReview,$data('50.00'),$now));same($before,StaffCommands::stamp(Review::ALL_ACCOUNTS),'Superseded review changes no rule, fee, intent, projection or audit');
commerceReject(fn()=>$writes->run($review('default_pricing',$binding->serverId),$data('50.00'),$now));
same($ids,Product::orderBy('id')->pluck('id')->all(),'All saves retain native product identities');same($calls,$reads->calls,'Global save and retry require no provider I/O');

// Publication prechecks use the site's current price age, not the feed's original deadline.
fixtureRules($binding->serverId, ['price_hours'=>72]);
foreach([$binding,$second] as $b){
    foreach(DB::table('domains_prices')->where('server_id',$b->serverId)->get() as $p){
        $cost=OfferState::decode(costEvidence($p));$cost['source']='enom_bulk_bucket_'.((int)$p->term===3?2:1);
        $cost['observed_at']=$now->modify('-60 hours')->format(DATE_ATOM);$cost['fresh_until']=$now->modify('-12 hours')->format(DATE_ATOM);
        DB::table('domains_prices')->where('id',$p->id)->update([...costColumns(OfferState::json($cost))]);
    }
}
$result=$save('41.00');same([],$result['failed'],'Global pricing honors the saved 72-hour policy');
same('$47.00',$storefront->offer('com','register',1)['price'],'Fresh-under-policy costs publish into native offers');
DB::table('domains_prices')->where(['server_id' => $binding->serverId, 'tld' => 'com', 'action' => 'register', 'term' => 3])
    ->update(['cost_enabled' => false, 'wholesale' => null, 'observed_at' => $now->modify('-4 days'), 'fresh_until' => $now->modify('-3 days')]);
same([], $save('41.50')['failed'], 'An expired withdrawal cannot block Default pricing for the remaining terms');
// A new price age publishes both accounts' offers again in the one save, and both histories keep it.
$offers=static fn()=>[$storefront->offer('com','register',1)['price'],$storefront->offer('net','register',1)['price']];$shown=$offers();
$revisions=static fn()=>Tld::orderBy('id')->pluck('catalogue_revision')->map(intval(...))->all();$older=$revisions();
same([],$writes->run(fixtureRuleReview($actor,'price_freshness'),['hours'=>96],$now)['failed'],'Every account publishes under the new price age');
expect(min(array_map(static fn(int $new,int $old)=>$new-$old,$revisions(),$older))>0,'Every offer got a new revision');same($shown,$offers(),'Both accounts keep their TLDs on sale');
foreach([$binding,$second] as $b){
    $entry=collect(Review::historyRows(App\Models\Server::findOrFail($b->serverId)))->last(fn($row)=>$row['action']===Review::ACTIONS['price_freshness']);
    same([$actor->id,72,96],[$entry['actor_id'],$entry['before']['price_freshness'],$entry['after']['price_freshness']],'Each account history keeps who changed the price age, from what to what');
}
fixtureRules($binding->serverId, ['price_hours'=>24]);
$result=$save('42.00');expect(count($result['failed'])>=2,'A shorter price age rejects the same old observations');
same($calls,$reads->calls,'Price age uses retained prices without provider I/O');
$nativeSuccessful=true;echo "Offer global pricing and account freshness: ok\n";
