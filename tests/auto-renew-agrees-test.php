<?php
// The customer's list and page and the staff list and page give one answer about Auto-renew. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/reminders.php';
require __DIR__.'/Support/owner-pages.php';
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Presentation\{Plain, RenewalPayment, State};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalHold;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;

[$d]=$make(placeholderComFixtureName('auto-renew-placeholder.com'),false);
$user=$d->service->user;
app('view')->share('keys',array_fill_keys(['setup','recovery','code','renew','auto-renew',...\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController::ACTIONS],str_repeat('a',64)));
app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
staffPanel();
storefrontViews(); // The staff panel put the site's own layout back.
$row=static fn()=>DB::table('domains_domains')->where('id',$d->id);$account=Account::where('server_id',$d->server_id);
$set=static fn(array $policy)=>$d->fresh()->forceFill(['renewal_policy'=>[...$d->renewal_policy??[],...$policy]])->save();
$words=[State::Paused->label(),Plain::On->label(),Plain::Off->label()];
$word=static function(string $text)use($words):?string{foreach($words as $word){if(str_starts_with(trim($text),$word)){return $word;}}return null;};
$list=static function()use($owners,$user):DOMXPath{
    $request=Illuminate\Http\Request::create('/domains');$request->setUserResolver(static fn()=>$user);$request->setLaravelSession(app('session')->driver());
    return storefrontDom((new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->index($request)->render());
};
$cell=static fn():string=>trim($list()->evaluate('string(//tbody//td[@data-label="Auto-renew"])'));
/** The word in each place: customer's page, customer's list, staff page, staff list. */
$said=static function()use($d,$owners,$user,$clock,$cell,$word,$staff):array{
    $page=storefrontDom(view('domains::show',['domain'=>$owners->present($d->fresh()),'summary'=>(new DomainSummaries)->one($user,(int)$d->id,$clock->now()->getTimestamp())])->render());
    $own=[$word($page->evaluate('string(//*[@id="auto-renew"]//*[contains(@class,"domains-row__v")])')),$word($cell())];
    Auth::setUser($staff);
    $listed=Livewire::actingAs($staff)->test(ListDomains::class)->assertSuccessful()->instance();
    return [...$own,DomainDecisions::for($d->fresh())['Renewal']['value'],$listed->getTable()->getColumn('auto_renew')->record($listed->getTableRecords()->firstWhere('id',$d->id))->getState()];
};
$expiries=['the next invoice is months away'=>'2028-08-01 00:00:00','the next invoice should be out'=>$row()->value('provider_expires_at')];
foreach($expiries as $when=>$expiry){
    $row()->update(['provider_expires_at'=>$expiry]);same(substr($expiry,0,10),$d->fresh()->provider_expires_at->format('Y-m-d'),'Fixture: '.$when);
    foreach([[true,Plain::On->label()],[false,State::Paused->label()]] as [$requests,$expected]){
        $account->update(['processing_enabled'=>$requests]);
        same(array_fill(0,4,$expected),$said(),($requests?'Requests on, ':'Requests off, ').$when.': every place agrees');
        same(!$requests,str_contains($cell(),RenewalPayment::PAUSED),'Only a paused row says when Auto-renew resumes: '.$when);
        // The domain's own Off is the answer whatever the account does.
        $set(['owner_auto_renew'=>false]);same(array_fill(0,4,Plain::Off->label()),$said(),'Turned off by the customer, '.$when);$set(['owner_auto_renew'=>true]);
    }
}
// Only staff restarting invoices ends a pause with a promise. Everything else says what is so, on the page and in the list, and staff read the reason.
$held=static function(RenewalHold $hold,string $why)use($said,$cell,$d,$owners,$user,$clock,$staff):void{
    same(array_fill(0,4,State::Paused->label()),$said(),$why.': every place agrees');
    $page=storefrontDom(view('domains::show',['domain'=>$shown=$owners->present($d->fresh()),'summary'=>(new DomainSummaries)->one($user,(int)$d->id,$clock->now()->getTimestamp())])->render())->evaluate('string(//*[@id="auto-renew"])');
    same($hold,$shown->renewalHold,$why.': the reason');
    foreach(['page'=>$page,'list'=>$cell()] as $place=>$text){same([$hold->resumes(),!$hold->resumes()],[str_contains($text,RenewalPayment::PAUSED),str_contains($text,RenewalPayment::HELD)],$why.': the customer\'s '.$place.' promises a restart only when that is all it takes');}
    Auth::setUser($staff);same(DomainDecisions::held($hold),DomainDecisions::for($d->fresh())['Renewal']['sub'],$why.': staff read the reason');
};
$row()->update(['provider_expires_at'=>'2028-08-01 00:00:00']);$account->update(['processing_enabled'=>false]);$held(RenewalHold::Requests,'Requests off');
$restore=static function(string $table,int $id,array $values,Closure $check):void{
    $was=(array)DB::table($table)->where('id',$id)->first(array_keys($values));DB::table($table)->where('id',$id)->update($values);
    try{$check();}finally{DB::table($table)->where('id',$id)->update($was);}
};
$accountId=(int)$account->value('id');$serviceId=(int)$d->service_id;
foreach([true,false] as $requests){
    $account->update(['processing_enabled'=>$requests]);$with=$requests?', requests on':', requests off';
    $restore('domains_domains',(int)$d->id,['account_fingerprint'=>str_repeat('0',64)],static fn()=>$held(RenewalHold::Account,'Another account on the same server'.$with));
    $restore('domains_accounts',$accountId,['stable_identity'=>encrypt('someone-else',false)],static fn()=>$held(RenewalHold::Unreadable,'An account record that names another login'.$with));
    $restore('domains_accounts',$accountId,['environment'=>'unknown'],static fn()=>$held(RenewalHold::Unreadable,'An account in no known environment'.$with));
    $restore('services',$serviceId,['status'=>'suspended'],static fn()=>$held(RenewalHold::Service,'A service that is not active'.$with));
    $set(['automatic_spend_paused'=>true]);$held(RenewalHold::Spending,'Orders paused for the domain'.$with);$set(['automatic_spend_paused'=>false]);
    $restore('domains_domains',(int)$d->id,['price_mode'=>'complimentary'],static fn()=>$held(RenewalHold::Funding,'Complimentary, but the customer no longer is'.$with));
    // Nothing renews before the order is through, so an open order promises nothing about renewals.
    $restore('domains_domains',(int)$d->id,['status'=>'registration_pending','provider_expires_at'=>null],static function()use($owners,$d,$cell,$said):void{
        same([null,false,false],[$owners->present($d->fresh())->renewalHold,str_contains($cell(),RenewalPayment::PAUSED),str_contains($cell(),RenewalPayment::HELD)],'A pending order is not held');
        same(Plain::On->label(),$said()[3],'A pending order keeps its own setting in the staff list');
    });
}
// The account holds renewals for another reason than its switch.
$account->update(['processing_enabled'=>true]);$site=config('domains.enom_identity.environment');$other=config('domains.namesilo_account.environment');
config(['domains.enom_identity.environment'=>'live','domains.namesilo_account.environment'=>'live']);
$held(RenewalHold::Site,'Requests on, but the account belongs to the other environment');
config(['domains.enom_identity.environment'=>$site,'domains.namesilo_account.environment'=>$other]);
// An imported domain whose price staff still have to confirm is Off, not Paused: the switch would not renew it.
$real=$row()->first(['provenance','snapshot','server_id','registrar_key','account_fingerprint']);$import=Account::where('registrar_key','namesilo')->firstOrFail();
$row()->update(array_intersect_key($d->fresh()->forceFill(['provenance'=>'adopted','snapshot'=>['holding'=>['do_not_renew'=>false]],
    ...$import->only(['server_id','registrar_key','account_fingerprint'])])->getAttributes(),(array)$real));
expect(Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility::unproven($d->fresh()),'Fixture: the renewal price is not confirmed');
foreach([true,false] as $requests){Account::whereKey($import->id)->update(['processing_enabled'=>$requests]);same(array_fill(0,4,Plain::Off->label()),$said(),'Unconfirmed import, requests '.($requests?'on':'off').': every place agrees');}
$row()->update((array)$real);
// An open invoice stays in the row while renewals are paused.
$row()->update(['provider_expires_at'=>end($expiries)]);$bill=$ownerBilling->invoice((int)$d->id,$user);expect($bill!==null,'Fixture: a renewal invoice is open');
$account->update(['processing_enabled'=>false]);
same(array_fill(0,4,State::Paused->label()),$said(),'An open invoice, requests off: every place agrees');
// The answer costs the list nothing: the same reads On or Paused, and none for each further domain.
$reads=static function(array $ids)use($user,$clock):array{DB::flushQueryLog();DB::enableQueryLog();$rows=(new DomainSummaries)->batch($user,$ids,$clock->now()->getTimestamp());$n=count(DB::getQueryLog());DB::disableQueryLog();
    return [$n,count(array_filter($rows,static fn($s)=>$s->renewalHold!==null))];};
$copy=static function(string $table,int $id,array $values):int{$from=(array)DB::table($table)->where('id',$id)->first();unset($from['id']);return DB::table($table)->insertGetId([...$from,...$values]);};
$more=[];foreach(range(1,8) as $i){$name='auto-renew-'.$i.'.test';$more[]=$copy('domains_domains',(int)$d->id,['domain'=>$name,'sld'=>'auto-renew-'.$i,'reservation_name'=>$name,'service_id'=>$copy('services',(int)$d->service_id,[]),'provider_domain_id'=>null]);}
[$few,$fewPaused]=$reads([$d->id,$more[0]]);[$many,$manyPaused]=$reads([$d->id,...$more]);
same([2,9],[$fewPaused,$manyPaused],'Each domain on the paused account says so');same($few,$many,'Seven more paused domains add no reads');
$account->update(['processing_enabled'=>true]);same([$many,0],$reads([$d->id,...$more]),'On reads as often as Paused');
// The staff list asks the same for one domain and for nine.
Auth::setUser($staff);$fromStaff=static function(int $rows)use($d,$more,$staff):int{
    DB::table('domains_domains')->whereIn('id',$more)->update(['price_mode'=>$rows>1?'complimentary':'standard']);
    $page=Livewire::actingAs($staff)->test(ListDomains::class)->instance();$records=$page->getTableRecords();
    $domains=$rows>1?$records:$records->where('id',$d->id);$page->getTable();DB::flushQueryLog();DB::enableQueryLog();
    (fn()=>\Paymenter\Extensions\Servers\Domains\Support\AccountPageReads::during(fn()=>$this->read(collect($domains->all()))))->call($page);
    $n=count(DB::getQueryLog());DB::disableQueryLog();return $n;};
$one=$fromStaff(1);$nine=$fromStaff(9);same($one+1,$nine,'More rows add only the one read of who is complimentary');
$nativeSuccessful=true;echo "One answer about Auto-renew passed. List queries for 9 domains: $many.\n";
