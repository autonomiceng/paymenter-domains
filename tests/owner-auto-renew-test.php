<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native owner renewal preference scenarios.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';
use App\Helpers\ExtensionHelper;
use App\Models\{Invoice,ServiceCancellation};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController,OwnerAutoRenewController};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Models\{Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeIneligible, RuntimeReason};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{OwnerAutoRenew, RenewalStop};
[$d,$binding]=$holder('owner-switch-placeholder.com');$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');
$audit=static fn()=>DB::table('domains_events')->where('subject_type','domain')->where('subject_id',$d->id)->where('kind','owner_auto_renew')->count();
$dto=$owners->present($d->fresh());same(['On',null,true],[$dto->renewal,$dto->renewalOff,$dto->autoRenew['enabled']??null],'Legacy absence means On');
// The Auto Pay line follows what renewal collection can do, not the saved id on the service.
$gateway=App\Models\Gateway::create(['name'=>'Saved method','extension'=>'AutoPayLine','type'=>'gateway','enabled'=>true]);
$card=App\Models\BillingAgreement::create(['user_id'=>$user->id,'gateway_id'=>$gateway->id,'name'=>'Saved card','external_reference'=>'synthetic-only']);
same(false,$owners->present($d->fresh())->autoPay,'No saved card, no Auto Pay');
$d->service->update(['billing_agreement_id'=>$card->id]);
same(false,$owners->present($d->fresh())->autoPay,'Unsupported agreement cannot collect domain debt');
require __DIR__.'/Support/money-receipt.php';
class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
$gateway->update(['extension'=>'AeStripe']);
same(true,$owners->present($d->fresh())->autoPay,'An owned card on the supported gateway can collect');
same($card->name,$owners->present($d->fresh())->autoPayMethod,'domain.card: The owner sees the method that will be charged');
App\Models\Gateway::whereKey($gateway->id)->update(['enabled'=>false]);same(false,$owners->present($d->fresh())->autoPay,'A disabled gateway cannot charge');App\Models\Gateway::whereKey($gateway->id)->update(['enabled'=>true]);
$card->update(['user_id'=>$other->id]);same(false,$owners->present($d->fresh())->autoPay,'Another user\'s card is never charged');same(null,$owners->present($d->fresh())->autoPayMethod,'Another user method is never shown');$card->update(['user_id'=>$user->id]);
$card->delete();same(false,$owners->present($d->fresh())->autoPay,'A removed card is not charged, though the service keeps its id');
$d->service->update(['billing_agreement_id'=>null]);$card->forceDelete();App\Models\Gateway::whereKey($gateway->id)->delete();
same([],$owners->present($d->fresh(),false)->autoRenew,'Read-only presentation hides switch');
$save($d,true);same(0,$audit(),'Legacy On is idempotent without a write');
// The switch: the value it posts and whether it asks first.
$switch=static function(string $html):array{$dom=storefrontDom($html);$form=$dom->query('//form[@id="form-auto-renew"]')->item(0);
    return [$dom->query('//button[@form="form-auto-renew"]')->length,$form?->getAttribute('action'),$dom->query('.//input[@name="enabled"]',$form)->item(0)?->getAttribute('value'),$dom->query('.//dialog//button[@name="confirmed"][@value="1"]',$form)->length];};
$html=$page($d);same([1,route('domains.domains.auto-renew',$d->id),'0',1],$switch($html),'On offers Off, after its confirm step');
$warns=storefrontDom($html)->query('//form[@id="form-auto-renew"]//dialog')->item(0)->textContent;expect(str_contains($warns,$d->domain)&&str_contains($warns,\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::day('2027-10-18')),'The confirm step names the domain and its last day');
// Without a known expiry date the warning still says the domain expires unless renewed.
$undated=storefrontDom(view('domains::management.owner-auto-renew-row',['keys'=>['auto-renew'=>'key'],'domain'=>new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($owners->present($d->fresh())),'expiry'=>null])])->render())->query('//dialog')->item(0)->textContent;
expect(str_contains($undated,$d->domain.' '.strtolower(\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::expiryLabel(null))),'Undated switch warns the domain expires');
$stale=$req($d,['enabled'=>'0','confirmed'=>'1']);$controller->save($stale,$d->id);
try{$controller->save($stale,$d->id);expect(false,'Replay refused');}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(419,$e->getStatusCode(),'Consumed key rejected');}
$save($d,false);same(1,$audit(),'Repeated Off adds no audit');
$dto=$owners->present($d->fresh());same(['Off','owner',false],[$dto->renewal,$dto->renewalOff,$dto->autoRenew['enabled']??null],'Owner Off is distinct and reversible');
expect(isset($dto->renewNow['url']),'Owner Off still offers manual renewal');
$html=$page($d);$shown=domainPage($html);same([['2027-10-18'],true],[$shown['expires']['dates'],isset($shown['renew'])],'Off keeps the expiry and manual renewal available');
same([1,route('domains.domains.auto-renew',$d->id),'1',0],$switch($html),'Off offers On, at once');
// The owner notice offers renewal through the day before expiry.
$clock->instant=new DateTimeImmutable('2027-10-17T12:00:00Z');
expect(isset($owners->present($d->fresh())->renewNow['url']),'Owner Off offers renewal one day before expiry');
expect(isset(domainPage($page($d))['renew']),'Late owner page offers renewal');
$clock->instant=new DateTimeImmutable('2027-10-18T00:00:00Z');$late=domainPage($page($d));
expect(!isset($owners->present($d->fresh())->renewNow['url']),'Cutoff hides manual renewal');
same([['2027-10-18'],false],[$late['expires']['dates'],isset($late['renew'])],'After the cutoff the expiry remains visible and no renewal is offered');
// On the expiry day alone the Auto-renew row says renewal is closed and opens one ticket. Billing refuses the order then too.
$closed=static function(string $at,array $with=[])use($clock,$owners,$d):bool {
    $clock->instant=new DateTimeImmutable($at);$owned=new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($owners->present($d->fresh())),...$with]);
    return Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::renewalClosed($owned,Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::sheet($owned,'/support')); };
$tickets=static fn():int=>storefrontDom($page($d))->query('//*[@id="auto-renew"]//a[contains(@href,"tickets")]')->length;
foreach(['2027-10-17T23:59:59Z'=>[false,0],'2027-10-18T00:00:00Z'=>[true,1],'2027-10-18T23:59:59Z'=>[true,1],'2027-10-19T00:00:00Z'=>[false,0]] as $at=>$expected){same($expected,[$closed($at),$tickets()],'Renewal closed, and its ticket link, at '.$at);}
same([false,false],[$closed('2027-10-18T12:00:00Z',['renewNow'=>['status'=>'paid']]),$closed('2027-10-18T12:00:00Z',['departureSuspected'=>true])],'A paid renewal or a suspected departure is not a closed renewal');
$refused=null;try{$billing->invoice($d->id,$user,1);}catch(RuntimeIneligible $e){$refused=$e->reason;}
same(RuntimeReason::OutsideCalendar,$refused,'Billing refuses a renewal ordered on the expiry day');
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');
$summary=(new DomainSummaries)->one($user,$d->id);expect($summary->renewalOff,'List summary also shows Off');
$before=Invoice::count();same(null,$billing->invoice($d->id),'Off skips scheduled invoice');same($before,Invoice::count(),'Off creates no invoice');
// Refuse another owner both at the HTTP boundary and inside the locked writer.
try{$controller->save($req($d,['enabled'=>'1'],$other),$d->id);expect(false,'Foreign HTTP owner refused');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}
commerceReject(fn()=>$preference->set($other,$d->id,true));same(false,$d->fresh()->renewal_policy['owner_auto_renew'],'Foreign actor changes nothing');
try{$controller->save($req($d,['enabled'=>'1'],null,'renew'),$d->id);expect(false,'Wrong intent refused');}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(419,$e->getStatusCode(),'Intent bound to action');}
[$second]=$holder('owner-other-key-placeholder.com');
try{$controller->save($req($second,['enabled'=>'1']),$d->id);expect(false,'Other domain key refused');}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(419,$e->getStatusCode(),'Intent bound to domain');}
foreach([[],['enabled'=>'false'],['enabled'=>['1']]] as $bad){
    $session->forget('errors');$controller->save($req($d,$bad),$d->id);expect($session->get('errors')?->has('auto-renew')===true,'Invalid preference refused');
}
foreach([['enabled'=>'0'],['enabled'=>'0','confirmed'=>'0']] as $bad){
    $session->forget(['errors','domains_confirm']);$response=$controller->save($req($d,$bad),$d->id);
    same('auto-renew',$response->getSession()->get('domains_confirm'),'Turning off without the confirm step asks for it inline');
}
$session->forget('domains_confirm');
same(1,$audit(),'Invalid requests add no audit');
$save($d,true);$save($d,true);same(2,$audit(),'Repeated On adds no audit');
$save($d,false);
// A database error saves nothing, leaves its cause for the site admin and never its message. A refusal is an answer, so it logs nothing.
$logs=[];Illuminate\Support\Facades\Log::listen(static function($entry)use(&$logs):void{if($entry->message==='Domains customer auto-renew failed.'){$logs[]=$entry->context;}});
$auditFails=true;DB::connection()->beforeExecuting(static function(string $sql)use(&$auditFails):void{if($auditFails&&str_starts_with($sql,'insert into')&&str_contains($sql,'domains_events')){throw new RuntimeException('Synthetic private failure');}});
$session->forget('errors');$controller->save($req($d,['enabled'=>'1']),$d->id);$auditFails=false;
expect($session->get('errors')?->has('auto-renew')===true,'The customer sees that the change was not saved');same(false,$d->fresh()->renewal_policy['owner_auto_renew'],'A failed save changes nothing');
same([[$d->id,RuntimeException::class,'Audit/Audit.php']],array_map(static fn(array $log):array=>[$log['record'],$log['exception_class'],$log['file']],$logs),'The cause names the domain, the error and our own code');
expect(!str_contains(json_encode($logs),'Synthetic private'),'The error message stays out of the log');
$d->service->update(['status'=>'suspended']);$session->forget('errors');$controller->save($req($d,['enabled'=>'1']),$d->id);$d->service->update(['status'=>'active']);
expect($session->get('errors')?->has('auto-renew')===true&&count($logs)===1,'A refusal is shown and logs no error');$session->forget('errors');
// A refusal that hides an error, here a saved record nobody can decrypt, still leaves that error's cause.
$saved=$d->fresh()->getRawOriginal('snapshot');DB::table('domains_domains')->where('id',$d->id)->update(['snapshot'=>'not-ciphertext']);
$controller->save($req($d,['enabled'=>'1']),$d->id);DB::table('domains_domains')->where('id',$d->id)->update(['snapshot'=>$saved]);
expect($session->get('errors')?->has('auto-renew')===true,'The customer sees the refusal');$session->forget('errors');
same([$d->id,Illuminate\Contracts\Encryption\DecryptException::class],[$logs[1]['record']??null,$logs[1]['exception_class']??null],'An unreadable saved record is logged with its cause');
$route=app('router')->getRoutes()->getByName('domains.domains.auto-renew');
foreach(['web','auth','throttle:60,1,domains.owner',App\Http\Middleware\MustVerfiyEmail::class] as $middleware){expect(in_array($middleware,$route->gatherMiddleware(),true),'Preference route retains '.$middleware);}
same(10,$route->locksFor(),'Preference POST serializes session');
echo "Owner auto-renew preference and ownership passed.\n";$nativeSuccessful=true;
