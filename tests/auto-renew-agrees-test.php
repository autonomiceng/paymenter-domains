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
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;

// The customer's list reads the wall clock.
[$d]=$make(placeholderComFixtureName('auto-renew-placeholder.com'),false);
Illuminate\Support\Carbon::setTestNow($clock->now());
$user=$d->service->user;
app('view')->share('keys',array_fill_keys(['setup','recovery','code','renew','auto-renew',...\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController::ACTIONS],str_repeat('a',64)));
app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
staffPanel();
storefrontViews(); // The staff panel put the site's own layout back.
$row=static fn()=>DB::table('domains_domains')->where('id',$d->id);$account=Account::where('server_id',$d->server_id);
$set=static fn(array $policy)=>$d->fresh()->forceFill(['renewal_policy'=>[...$d->renewal_policy??[],...$policy]])->save();
$missed=State::NoRenewalInvoice->label();$words=[$missed,State::Paused->label(),Plain::On->label(),Plain::Off->label()];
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
$saved=$row()->value('provider_expires_at');
$expiries=['the next invoice is months away'=>'2028-08-01 00:00:00','the next invoice should be out'=>'2027-10-31 00:00:00'];
foreach($expiries as $when=>$expiry){
    $row()->update(['provider_expires_at'=>$expiry]);same(substr($expiry,0,10),$d->fresh()->provider_expires_at->format('Y-m-d'),'Fixture: '.$when);
    foreach([[true,Plain::On->label()],[false,State::Paused->label()]] as [$requests,$expected]){
        $account->update(['processing_enabled'=>$requests]);
        // Once its day has passed, both lists lead with the missing invoice. A held one can still go out.
        $lists=$requests&&$expiry<'2028'?$missed:$expected;
        same([$expected,$lists,$expected,$lists],$said(),($requests?'Requests on, ':'Requests off, ').$when.': every place agrees');
        same(!$requests,str_contains($cell(),RenewalPayment::PAUSED),'Only a paused row says that no invoice is coming: '.$when);
        // The domain's own Off is the answer whatever the account does.
        $set(['owner_auto_renew'=>false]);same(array_fill(0,4,Plain::Off->label()),$said(),'Turned off by the customer, '.$when);$set(['owner_auto_renew'=>true]);
    }
}
// Whatever holds the invoice, the customer reads the same on the page and in the list, and staff read a cause of its own. The customer's switch stays theirs.
$subs=[];$staffRow=static function()use($d,$staff):array{Auth::setUser($staff);return DomainDecisions::for($d->fresh())['Renewal'];};
$page=static fn():DOMXPath=>storefrontDom(view('domains::show',['domain'=>$owners->present($d->fresh()),'summary'=>(new DomainSummaries)->one($user,(int)$d->id,$clock->now()->getTimestamp())])->render());
$switch=static fn():array=>[$page()->evaluate('count(//*[@id="auto-renew"]//button[@form="form-auto-renew" and not(@disabled) and not(@aria-disabled)])'),$page()->evaluate('string(//form[@id="form-auto-renew"]//input[@name="enabled"]/@value)')];
$held=static function(string $cause,string $why,bool $saves=true)use($said,$cell,$page,$switch,$set,$staffRow,&$subs):void{
    same(array_fill(0,4,State::Paused->label()),$said(),$why.': every place agrees');
    foreach(['page'=>[$page()->evaluate('string(//*[@id="auto-renew"])'),RenewalPayment::paused(false)],'list'=>[$cell(),RenewalPayment::PAUSED]] as $place=>[$text,$says]){expect(str_contains($text,$says),$why.': the customer\'s '.$place.' says that no invoice is coming');}
    $sub=$staffRow()['sub'];expect($sub!==null,$why.': staff read a cause');same($subs[$cause]??=$sub,$sub,$why.': staff read the cause '.$cause);
    if(!$saves){same([0.0,''],$switch(),$why.': no switch, as saving it is refused');return;}
    same([1.0,'0'],$switch(),$why.': the customer can turn it off');
    $set(['owner_auto_renew'=>false]);same([1.0,'1'],$switch(),$why.': the customer can turn it on');$set(['owner_auto_renew'=>true]);
};
$row()->update(['provider_expires_at'=>'2028-08-01 00:00:00']);$account->update(['processing_enabled'=>false]);$held('requests','Requests off');
$restore=static function(string $table,int $id,array $values,Closure $check):void{
    $was=(array)DB::table($table)->where('id',$id)->first(array_keys($values));DB::table($table)->where('id',$id)->update($values);
    try{$check();}finally{DB::table($table)->where('id',$id)->update($was);}
};
$accountId=(int)$account->value('id');$serviceId=(int)$d->service_id;
foreach([true,false] as $requests){
    $account->update(['processing_enabled'=>$requests]);$with=$requests?', requests on':', requests off';
    $restore('domains_domains',(int)$d->id,['account_fingerprint'=>str_repeat('0',64)],static fn()=>$held('account','Another account on the same server'.$with));
    $restore('domains_accounts',$accountId,['stable_identity'=>encrypt('someone-else',false)],static fn()=>$held('connection','An account record that names another login'.$with));
    $restore('domains_accounts',$accountId,['environment'=>'unknown'],static fn()=>$held('connection','An account in no known environment'.$with));
    $restore('services',$serviceId,['status'=>'suspended'],static fn()=>$held($requests?'service':'requests','A service that is not active'.$with,false));
    $set(['automatic_spend_paused'=>true]);$held($requests?'spending':'requests','Orders paused for the domain'.$with);$set(['automatic_spend_paused'=>false]);
    $restore((new App\Models\Server)->getTable(),(int)$d->server_id,['enabled'=>false],static fn()=>$held('connection','A Paymenter server that is off'.$with));
    // Nothing renews before the order is through, so an open order promises nothing about renewals.
    $restore('domains_domains',(int)$d->id,['status'=>'registration_pending','provider_expires_at'=>null],static function()use($owners,$d,$cell,$said):void{
        same([false,false],[$owners->present($d->fresh())->renewalPaused,str_contains($cell(),RenewalPayment::PAUSED)],'A pending order is not held');
        same(Plain::On->label(),$said()[3],'A pending order keeps its own setting in the staff list');
    });
}
// With no way to reach us set up, the page only says what is wrong.
$account->update(['processing_enabled'=>false]);$bare=static fn():string=>trim(preg_replace('/\s+/u',' ',storefrontDom(view('domains::show',['domain'=>$owners->present($d->fresh())])->render())->evaluate('string(//*[@id="auto-renew"])')));
$tickets=static fn():int=>substr_count(view('domains::show',['domain'=>$owners->present($d->fresh())])->render(),'href="'.e(\Paymenter\Extensions\Servers\Domains\Presentation\Missing::ticketUrl()).'"');
same(1,$tickets(),'A paused renewal offers a ticket, once on the page');config(['settings.tickets_disabled'=>true,'domains.support_url'=>null]);
same([true,false],[str_contains($bare(),RenewalPayment::paused(false)),preg_match('/Contact support|Open a ticket/',$bare())===1],'Without tickets or a support link it points at neither');config(['settings.tickets_disabled'=>false]);
// The account holds renewals for another reason than its switch.
$account->update(['processing_enabled'=>true]);$site=config('domains.enom_identity.environment');$other=config('domains.namesilo_account.environment');
config(['domains.enom_identity.environment'=>'live','domains.namesilo_account.environment'=>'live']);
$held('connection','Requests on, but the account belongs to the other environment');
config(['domains.enom_identity.environment'=>$site,'domains.namesilo_account.environment'=>$other]);
// An imported domain whose price staff still have to confirm is Off, not Paused: the switch would not renew it.
$real=$row()->first(['provenance','snapshot','server_id','registrar_key','account_fingerprint']);$import=Account::where('registrar_key','namesilo')->firstOrFail();
$row()->update(array_intersect_key($d->fresh()->forceFill(['provenance'=>'adopted','snapshot'=>['holding'=>['do_not_renew'=>false]],
    ...$import->only(['server_id','registrar_key','account_fingerprint'])])->getAttributes(),(array)$real));
expect(Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility::unproven($d->fresh()),'Fixture: the renewal price is not confirmed');
foreach([true,false] as $requests){Account::whereKey($import->id)->update(['processing_enabled'=>$requests]);same(array_fill(0,4,Plain::Off->label()),$said(),'Unconfirmed import, requests '.($requests?'on':'off').': every place agrees');}
$row()->update((array)$real);
// Too late to be issued for this term, whatever holds it: the missing invoice is said, not a pause.
$late=$clock->now()->modify('+3 days')->format('Y-m-d H:i:s');
foreach([true,false] as $requests){
    $account->update(['processing_enabled'=>$requests]);
    $restore('domains_domains',(int)$d->id,['provider_expires_at'=>$late],static function()use($said,$list,$page,$owners,$d,$staffRow,$requests,$missed,$clock,&$subs):void{
        same([Plain::On->label(),$missed,Plain::On->label(),$missed],$said(),'Too late for this term: both pages keep the setting and both lists lead with the missing invoice');
        same(true,$owners->present($d->fresh())->renewalMissing,'The missing invoice wins over the hold');
        same(route('tickets.create'),$list()->evaluate('string(//tbody//td[@data-label="Auto-renew"]//a/@href)'),'The list links the way to reach us');
        same(1.0,$page()->evaluate('count(//*[@id="auto-renew"]//span[contains(@class,"domains-sub")]//a)'),'The page links the way to reach us');
        same(!$requests,$staffRow()['sub']===$subs['requests'],'Staff still read what holds it');
        $facts=static fn():array=>DomainDecisions::for($d->fresh());$invoice=$facts()['Next invoice'];
        same([State::NotIssued->label(),$requests],[$invoice['value'],$invoice['sub']!==null],'Staff read that the invoice is missing, with a step only where Auto-renew gives none');
        // Its alert repeats a row whose cause and fix are already on the page, and nothing else.
        $alert=ObligationAlerts::record($d->fresh(),'missing_obligation',$clock->now()->getTimestamp());
        same($requests,(bool)($facts()['Next invoice']['alert']??false),'The alert adds to the row only without a known cause');DB::table('domains_obligation_alerts')->where('alert_key',$alert)->delete();
        // A complimentary domain gets no ordinary invoice, so none is missing.
        DB::table('domains_domains')->where('id',$d->id)->update(['price_mode'=>'complimentary']);
        same([false,false],[in_array($missed,$said(),true),isset($facts()['Next invoice'])],'A complimentary domain misses no invoice');
        DB::table('domains_domains')->where('id',$d->id)->update(['price_mode'=>'standard']);
    });
}
// An invoice issued for this term is the answer, though something holds the next.
$row()->update(['provider_expires_at'=>$saved]);$account->update(['processing_enabled'=>true]);$bill=$ownerBilling->invoice((int)$d->id,$user);expect($bill!==null,'Fixture: a renewal invoice is open');
$account->update(['processing_enabled'=>false]);
same(array_fill(0,4,Plain::On->label()),$said(),'An open invoice for this term, requests off: every place agrees');
same(false,$owners->present($d->fresh())->renewalMissing,'An issued invoice is not missing');
same($subs['requests'],$staffRow()['sub'],'Staff still read what holds the next one');
// The answer costs the list nothing: the same reads On or Paused, and none for each further domain.
$reads=static function(array $ids)use($user,$clock):array{DB::flushQueryLog();DB::enableQueryLog();$rows=(new DomainSummaries)->batch($user,$ids,$clock->now()->getTimestamp());$n=count(DB::getQueryLog());DB::disableQueryLog();
    return [$n,count(array_filter($rows,static fn($s)=>$s->renewalPaused))];};
$copy=static function(string $table,int $id,array $values):int{$from=(array)DB::table($table)->where('id',$id)->first();unset($from['id']);return DB::table($table)->insertGetId([...$from,...$values]);};
$more=[];foreach(range(1,8) as $i){$name='auto-renew-'.$i.'.test';$more[]=$copy('domains_domains',(int)$d->id,['domain'=>$name,'sld'=>'auto-renew-'.$i,'reservation_name'=>$name,'service_id'=>$copy('services',(int)$d->service_id,[]),'provider_domain_id'=>null,'provider_expires_at'=>'2028-08-01 00:00:00']);}
[$few,$fewPaused]=$reads([$d->id,$more[0]]);[$many,$manyPaused]=$reads([$d->id,...$more]);
same([1,8],[$fewPaused,$manyPaused],'Each domain without an invoice says so');same($few,$many,'Seven more paused domains add no reads');
$account->update(['processing_enabled'=>true]);same([$many,0],$reads([$d->id,...$more]),'On reads as often as Paused');
// The staff list asks the same for one domain and for nine.
Auth::setUser($staff);$fromStaff=static function(int $rows)use($d,$staff):int{
    $page=Livewire::actingAs($staff)->test(ListDomains::class)->instance();$records=$page->getTableRecords();
    $domains=$rows>1?$records:$records->where('id',$d->id);$page->getTable();DB::flushQueryLog();DB::enableQueryLog();
    (fn()=>\Paymenter\Extensions\Servers\Domains\Support\AccountPageReads::during(fn()=>$this->read(collect($domains->all()))))->call($page);
    $n=count(DB::getQueryLog());DB::disableQueryLog();return $n;};
$one=$fromStaff(1);$nine=$fromStaff(9);same($one,$nine,'More rows add no reads');
// A cancelled renewal can be replaced once billing's proof holds, which also asks who else names its invoice: once for the whole list.
$cancelled=Paymenter\Extensions\Servers\Domains\Models\Operation::where('invoice_id',$bill->id)->sole();MoneyFacts::retireUnpaid($cancelled,$clock);$cancelled->refresh();same('renewal_cancelled_unpaid',$cancelled->safe_code,'Fixture: the renewal closed unpaid');
$owned=static function()use($d):array{$all=Paymenter\Extensions\Servers\Domains\Models\Domain::orderBy('id')->get();return array_map(static fn(array $in):bool=>$in['owned'],Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffDomainInputs::for($all));};
$one=$fromStaff(1);
foreach($more as $id){DB::table('domains_domains')->where('id',$id)->update(['provider_expires_at'=>$saved]);
    $copy('domains_operations',(int)$cancelled->id,['domain_id'=>$id,'operation_key'=>'copy-'.$id,'invoice_id'=>$copy('invoices',(int)$bill->id,['number'=>null]),'invoice_item_id'=>null]);}
same($one,$fromStaff(9),'Eight more cancelled renewals add no reads');same(false,$owned()[$d->id],'The proven one can be replaced');
$nativeSuccessful=true;echo "One answer about Auto-renew passed. List queries for 9 domains: $many.\n";
