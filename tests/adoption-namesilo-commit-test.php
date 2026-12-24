<?php
// Synthetic installed import, no sockets. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/native-app.php';
require __DIR__.'/Support/adoption-confirm.php';
use App\Models\{Invoice,Order,Server,Service};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\RenewalReminders;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{AdoptDomain,ViewDomain};
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility as Eligibility;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAuthority,RenewalAdmission,RenewalExecution,RenewalCompletion};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{RenewalAcceptance,RenewalCycles,OwnerAutoRenew};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalWriter;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CatalogueRate, HolderPricing};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, LiveReservations, LocalAccountEnrollment,
};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\Target;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation,Tld};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\{AdoptionCommit, AdoptionMapping, AdoptionReader};
function hrtime(bool $number=false): int {return 0;}
function curl_init(): object {return new \stdClass;}
function curl_setopt_array($h,array $options): bool {$GLOBALS['importOptions']=array_replace($GLOBALS['importOptions']??[],$options);return true;}
function curl_getinfo($h,int $option): int {return 200;}
function curl_close($h): void {}
function curl_exec($h): bool {
    same(0,DB::transactionLevel(),'Import read outside native locks');
    $o=$GLOBALS['importOptions'];$url=parse_url($o[CURLOPT_URL]);parse_str($url['query'],$params);
    if (isset($GLOBALS['renewReads'])) {
        $command=basename($url['path']);
        $reply=match($command){
            'listOrders'=>['order'=>[['order_number'=>'902','order_date'=>$GLOBALS['orderDate']]]],
            'orderDetails'=>['order_number'=>'902','order_date'=>$GLOBALS['orderDate'],'total'=>'8.00',
                'order_details'=>[['description'=>'example-import.com - renewal','years_qty'=>'1','status'=>'Processed','subtotal'=>'8.00']]],
            'getDomainInfo'=>$GLOBALS['importReply'],
            'getAccountBalance'=>['balance'=>'100.00'],
            'getPrices'=>['com'=>['registration'=>'8.00','renew'=>'8.00','transfer'=>'8.00']],
        };
        $body=json_encode(['request'=>['operation'=>$command],'reply'=>['code'=>300,'detail'=>'success']+$reply]);
        return ($o[CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
    }
    same(['https','www.namesilo.com','/api/getDomainInfo'],[$url['scheme'],$url['host'],$url['path']],'Import can only use the exact interactive read');
    same(['version'=>'1','type'=>'json','key'=>'placeholder-import-key','domain'=>$GLOBALS['importName']??'example-import.com'],$params,'Exact bound domain and current key');
    $GLOBALS['importCalls']++;
    if(isset($GLOBALS['importDuring'])){($GLOBALS['importDuring'])();}
    $body=json_encode(['request'=>['operation'=>'getDomainInfo'],'reply'=>$GLOBALS['importReply']]);
    return ($o[CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
}
extract(adoptionCommitFixture());
$clock->time=new \DateTimeImmutable('2026-11-02T12:00:00Z');
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema::install();
$server=Server::create(['name'=>'Synthetic import','type'=>'server','extension'=>'Domains','enabled'=>true]);
$identity=LocalAccountEnrollment::PREFIX.'import-account';
$account=Account::withVerifiedBindingWrite(fn()=>Account::create(['server_id'=>$server->id,'registrar_key'=>'namesilo','environment'=>'live','stable_identity'=>$identity]));
Account::withVerifiedBindingWrite(fn()=>$account->update(['live_site'=>rtrim(config('app.url'),'/'),'processing_enabled'=>true]));
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account);$credentials=['api_key'=>'placeholder-import-key'];
$facts=LocalAccountEnrollment::facts($binding,$identity,$credentials);
$store=function(array $credentials,array $facts)use($server,$binding):void {
    foreach(['domains_credentials'=>json_encode($credentials),LocalAccountEnrollment::KEY=>json_encode($facts),
        'domains_verified_credentials'=>hash_hmac('sha256',$binding->fingerprint.json_encode($credentials),(string)config('app.key'))] as $key=>$value){
        $s=$server->settings()->firstOrNew(['key'=>$key]);$s->encrypted=true;$s->type='string';$s->value=$value;$s->save();
    }
};$store($credentials,$facts);
config(['domains.namesilo_live.site'=>rtrim(config('app.url'),'/'),'domains.namesilo_live.catalogue'=>true,
    'domains.namesilo_live.accounts'=>[$identity=>['fingerprint'=>$binding->fingerprint,'currency'=>'USD','balance_funding'=>true,'daily_call_cap'=>100,'daily_spend_limit_usd'=>'20.00',
        'evidence'=>['fingerprint'=>$binding->fingerprint,'site'=>rtrim(config('app.url'),'/'),'confirmed_on'=>'2026-10-10','reference'=>'OFFLINE synthetic answer',
            'sha256'=>hash('sha256','OFFLINE synthetic answer'),'currency'=>'USD','complete_history'=>true,'history'=>['renewal'=>['timezone'=>'America/Los_Angeles','lag'=>0,'retention'=>86400]],
            'portal_controls'=>['reject_invalid_contacts'=>true,'restore_disabled'=>true,'auto_replenishment_disabled'=>true]]]]]);
config(['domains.namesilo_account.environment'=>'live','domains.namesilo_live.runtime_revision'=>'OFFLINE-v1']);
$registry=new RegistrarRegistry;$bindings=new AccountBindings($registry);$allow=true;$revision=$facts['credential_revision'];
// Mutable acceptance must revoke already-created handles as well as future factories.
$accept=static function($b,$r)use(&$allow,&$revision,$binding):bool{return $allow&&$b->matches($binding)&&$r===$revision;};
$factory=NameSiloAdoptionReader::factory($bindings->nameSiloRuntimeReaderFactory($binding,$clock,$accept));
// Retained local enrollment requires its original authenticator composition; import never invokes it.
$registry->register('namesilo',['api_key'],new AccountVerifier,static fn()=>throw new \LogicException('No general reader fallback'),
    adoptionReaderFactory:$factory,authenticator:new CredentialAuthenticator(Environment::Live));
// Normal active routing for the admitted read handle; pricing evidence is a separate module fixture.
app()->instance(AccountBindings::class,$bindings);syntheticApproval($account);
// Renewal invoices need the site's renewal switch and this account's saved choice, as on a real Live site.
config(['domains.namesilo_live.renewal'=>true]);$server->settings()->create(['key'=>'domains_namesilo_renewal','type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$binding->fingerprint,'enabled'=>true])]);
\Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::reset();app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts::class);\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::register();
$baseNative=new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue();
$offerPorts=new \Paymenter\Extensions\Servers\Domains\Catalogue\CallerPorts(new \Paymenter\Extensions\Servers\Domains\Catalogue\Projection($baseNative),$clock,$bindings,static fn()=>null,static fn()=>true);
$offerCaps=new \Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities($offerPorts,$clock,static fn()=>null);
$prices=new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PriceCatalogue($offerCaps,$offerPorts);
$native=new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue();
$query=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,['com'],'register');$offerRevision=fn()=>$offerPorts->readOffers($query,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision;
$costs=[];foreach(['register','renew','transfer'] as $action){$costs[]=new \Paymenter\Extensions\Servers\Domains\Catalogue\Cost($action,1,true,'8.0000',\Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+1 day'));}
$offerPorts->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding,'com',$costs),$offerRevision());
$offerPorts->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FactsObserved($binding,'com',new \Paymenter\Extensions\Servers\Domains\Catalogue\Facts(['register'=>[1],'renew'=>[1],'transfer'=>[1]],[],true,false,false,'synthetic',$clock->now(),$clock->now()->modify('+1 day'))),$offerRevision());
$offerPorts->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::override($binding,'com',new \Paymenter\Extensions\Servers\Domains\Catalogue\Intent(sell:true,transfers:true)),$offerRevision());
$offerPorts->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::seller($binding,'com',['register','transfer']),$offerRevision());
$tld=Tld::where('server_id',$server->id)->sole();$product=$native->product($tld,'register');$plan=$native->annualPlan($product);
$order=Order::create(['user_id'=>$owner->id,'currency_code'=>'USD']);
// Retained service predates installation; seed it without checkout events.
$service=Service::withoutEvents(function()use($owner,$order,$product,$plan){
$service=Service::create(['user_id'=>$owner->id,'order_id'=>$order->id,'product_id'=>$product->id,'plan_id'=>$plan->id,'quantity'=>1,'price'=>'10.00','currency_code'=>'USD','status'=>'pending']);
$service->properties()->create(['key'=>'domain','value'=>'example-import.com']);return $service;});
$mapping=new AdoptionMapping($native,$bindings);$reader=new AdoptionReader($bindings,$mapping,$clock);$commit=new AdoptionCommit($mapping,$bindings,$clock);
$target=new Target('example-import.com',$service->id,$owner->id,$server->id,Environment::Live);
$GLOBALS['importCalls']=0;$GLOBALS['importReply']=['code'=>300,'detail'=>'success','created'=>'2020-01-01','expires'=>'2027-11-02','status'=>'Active','locked'=>'Yes','private'=>'No','auto_renew'=>'No',
    'nameservers'=>[['nameserver'=>'ns1.example.net','position'=>1],['nameserver'=>'ns2.example.net','position'=>2]]];
$before=scenarioMoney();$ops=Operation::count();$domainCount=Domain::count();
$allow=false;$denied=$reader->preview($target,$context);same('account_unconfirmed',$denied->code,'Missing runtime acceptance refuses before send: '.$denied->code);same(0,$GLOBALS['importCalls'],'No unadmitted provider request');$allow=true;
$review=$reader->preview($target,$context);same('ready',$review->code,'Real NameSilo adapter previews through shared flow: '.$review->code);
$a=$review;
same(['privacy'=>false,'locked'=>true,'nameservers'=>['ns1.example.net','ns2.example.net']],$a->evidence['settings']??null,'Observed settings retained in encrypted preview');
expect(!str_contains($a->ticket(),'ns1.example.net'),'Normalized settings are encrypted at rest');
same(null,$a->evidence['provider_domain_id'],'Reference stays null');same('date',$a->evidence['expiry']['precision'],'Date precision retained');
same($domainCount,Domain::count(),'Preview creates no holding');
$d=$commit->confirm($a->ticket(), $staff);
same(['namesilo','adopted','active',null,'2027-11-02'],[$d->registrar_key,$d->provenance,$d->status,$d->provider_domain_id,$d->provider_expires_at->format('Y-m-d')],'Shared commit adopts NameSilo without a fabricated reference');
same(2,$GLOBALS['importCalls'],'Commit reads again');same($ops,Operation::count(),'Import fabricates no purchase operation');same($before,scenarioMoney(),'No invoice, payment, charge or credit on import');
same(null,$service->fresh()->expires_at,'Native expiry remains null');same('active',$service->fresh()->status,'Native service active');
same(['used'=>2,'spend_micros'=>0],(new LiveReservations(new NameSiloLiveReservationPolicy))->usage($binding),'Both physical import reads accounted with no spend');
same($a->evidence['settings'],$d->snapshot['holding']['settings'],'Commit retains observed flags/NS evidence');
same($d->id,$commit->confirm($a->ticket(), $staff)->id,'Replay returns same adopted holding');same(2,$GLOBALS['importCalls'],'Confirm reads again; replay is local');
// Even an enabled annual catalogue price is insufficient non-premium/domain renewal evidence.
fixtureRules($server, ['early_renewal'=>true, 'scheduled_invoices'=>true]);
$billing=new DomainBilling($bindings,new NativeDomainGuard(new HolderPricing(),$clock),$clock,catalogue:$offerCaps);
foreach([$owner,null] as $actor){
    $clock->time=new \DateTimeImmutable('2027-10-15T12:00:00Z');
    $refused=false;try{$billing->invoice($d->id,$actor);}catch(\DomainException $e){$refused=true;expect(Eligibility::unproven($d),'Missing import price evidence');}
    expect($refused,'Imported renewal cannot create manual or scheduled debt');
}
same(['eligible'=>false,'reason'=>'imported_renewal_unproven'],$review->details['renewal_eligibility']??null,'Ready import does not promise a renewal');
// Past the invoice date no renewal invoice appears, by design: the staff alert says why with the import words, not "Renewal invoice missing".
$notice=static function(int $days,\DateTimeImmutable $now)use($d,$bindings):?array {
    return DB::transaction(function()use($days,$now,$d,$bindings){
        $alerts=[];
        return RenewalReminders::plan(HoldingLocks::take($d->fresh()),['before'=>[$days],'after'=>[1]],$now,$alerts,$bindings);
    });
};
same(null,$notice(30,$clock->now()),'No reminder for a renewal we do not bill');
$codes=DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->pluck('code')->all();
same([true,false],[in_array('imported_renewal_unproven',$codes,true),in_array('missing_obligation',$codes,true)],'Unproven import alert replaces the missing invoice alert: '.implode(',',$codes));
same($before,scenarioMoney(),'Ineligible renewals create no debt');same($ops,Operation::count(),'No renewal obligations');same(2,$GLOBALS['importCalls'],'Billing eligibility needs no provider request');
app()->instance(AdoptionCommit::class,$commit);
staffPanel();app()->instance(AdoptionReader::class,$reader);
$cycles=new RenewalCycles($bindings,$clock);
same([], $cycles->complimentaryOptions($d->id,$staff)['terms'],'Staff cannot fund an unverified import');
Livewire::actingAs(staffUser(['admin.domains.view']))->test(ViewDomain::class,['record'=>$d->id])->assertActionHidden('confirm_price');
$view=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id]);
$view->mountAction('confirm_price')->unmountAction();
expect(Eligibility::unproven($d->fresh()),'Cancel leaves the import unconfirmed');
$view->callAction('confirm_price',data:['standard_price'=>true])->assertHasNoActionErrors();
$proof=$d->refresh()->renewal_policy['standard_price']??[];
same([$staff->id,$staff->name,$clock->now()->getTimestamp()],[$proof['actor_id']??null,$proof['name']??null,$proof['at']??null],'Staff confirmation survives reload');
foreach(['account_fingerprint'=>str_repeat('a',64),'domain'=>'other.com','authority_generation'=>$d->authority_generation+1] as $field=>$value){
    $moved=clone $d;$moved->$field=$value;
    expect(Eligibility::unproven($moved),'Confirmation does not follow a changed '.$field);
}
same(0,DB::table('domains_obligation_alerts')->where(['domain_id'=>$d->id,'code'=>'imported_renewal_unproven'])->whereNull('resolved_at')->count(),'Confirmation closes the import alert');
$auto=new OwnerAutoRenew($clock);$auto->set($owner,$d->id,false);$auto->set($owner,$d->id,true);
$until=$clock->now()->modify('+30 days');
$offerPorts->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FactsObserved($binding,'com',new \Paymenter\Extensions\Servers\Domains\Catalogue\Facts(['register'=>[1],'renew'=>[1,2],'transfer'=>[1]],[],true,false,false,'synthetic',$clock->now(),$until)),$offerRevision());
$rates=[];
foreach([1,2] as $years){$rates[]=new \Paymenter\Extensions\Servers\Domains\Catalogue\Cost('renew',$years,true,($years*8).'.0000',\Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$clock->now(),$until);}
$offerPorts->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding,'com',$rates),$offerRevision());
same([1],$billing->renewalChoices($d)['terms'],'Only one year on the first renewal');
same([1],array_keys($cycles->complimentaryOptions($d->id,$staff)['terms']),'Staff also see only one year');
commerceReject(fn()=>$billing->invoice($d->id,$owner,2));
$invoices=Invoice::count();$bill=$billing->invoice($d->id);
same([$bill->id,$invoices+1],[$billing->invoice($d->id,$owner)->id,Invoice::count()],'One scheduled invoice reused by the owner');
$op=$d->operations()->sole();
same(1,(int)$op->term,'Annual obligation');
same(true,$notice(7,new \DateTimeImmutable('2027-10-26T12:00:00Z'))['data']['invoice']??null,'The reminder includes the renewal invoice');
\App\Helpers\ExtensionHelper::addPayment($bill,null,$op->amount);
$clock->time=new \DateTimeImmutable('2027-10-30T12:00:00Z');
$registry->registerBoundReader($binding,$bindings->nameSiloRuntimeReaderFactory($binding,$clock,$accept));
$GLOBALS['renewReads']=true;
$authority=new RenewalAuthority($bindings,$clock,$offerCaps);$accepted=new RenewalAcceptance($binding,true,true,25);$features=new WriteFeatures(renewal:true);
$engine=new RenewalExecution($bindings,$authority,new RenewalAdmission($authority,$bindings,$accepted,$clock),$accepted,$features,$clock);
$sends=[];
$writer=new RenewalWriter($binding,$features,$accepted,fn()=>$engine,static function($origin,$command,$params)use(&$sends){
    $sends[]=[$command,$params];
    return json_encode(['request'=>['operation'=>$command],'reply'=>['code'=>300,'detail'=>'success','domain'=>$params['domain'],'order_amount'=>'8.00']]);
});
$result=$engine->run($op->id,$writer);$engine->run($op->id,$writer);
same([['renewDomain',['domain'=>$d->domain,'years'=>1,'auto_renew'=>0]]],$sends,'Exactly one send: '.$result->state.' '.$result->safe_code);
$GLOBALS['orderDate']=$clock->now()->setTimezone(new \DateTimeZone('America/Los_Angeles'))->modify('+1 second')->format('Y-m-d H:i:s');
$GLOBALS['importReply']['expires']='2028-11-02';
\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances::save(new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance($binding,'America/Los_Angeles',0,86400,'namesilo_renewal_v1'));
$clock->time=$clock->now()->modify('+301 seconds');
same('succeeded',(new RenewalCompletion($bindings,$clock))->run($op->id)->state,'The annual renewal completes');
same([1,2],$billing->renewalChoices($d->fresh())['terms'],'The next cycle offers the normal terms');
unset($GLOBALS['renewReads']);
$GLOBALS['importName']='another-import.com';
$second=Service::withoutEvents(function()use($service){
    $copy=$service->replicate();$copy->status='pending';$copy->save();
    $copy->properties()->create(['key'=>'domain','value'=>$GLOBALS['importName']]);return $copy;
});
$page=Livewire::actingAs($staff)->test(AdoptDomain::class)
    ->callAction('choose',data:['customer'=>$owner->id,'service'=>$second->id,'account'=>$server->id])
    ->callAction('readback',data:['reason'=>'Verified service ownership'])
    ->callAction('confirm',data:['verified'=>true,'standard_price'=>true])->assertHasNoActionErrors();
$import=Domain::findOrFail($page->get('adoptedId'));
expect(!Eligibility::unproven($import),'Staff can confirm during import');
same($staff->id,$import->renewal_policy['standard_price']['actor_id'],'Import records the actor');
$nativeSuccessful=true;echo "NameSilo import and annual renewal passed.\n";
