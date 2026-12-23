<?php
// TEST policy and unsent-evidence boundaries; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{EnomTestManagement as Policy, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestWriteReservation as Reservation, EnomTestCallLimit};
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
app()->instance(Clock::class,$clock);
[$d,$driver]=$holding(placeholderComFixtureName('management-test-policy-placeholder.com'));$b=$driver->capabilities()->binding;
$driver=new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($b,$exchange,testManagement:true);
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.management'=>true,'domains.enom_test_sends_per_day'=>1000]);
$setting=$product->server->settings()->firstOrNew(['key'=>Policy::KEY]);$setting->encrypted=true;$setting->type='string';$setting->value=json_encode(['fingerprint'=>$b->fingerprint,...Policy::protocol()]);$setting->save();
foreach([false,'true',1,null] as $off){config(['domains.enom_writes.management'=>$off]);expect(!Policy::enabled($b),'Strict boolean opt-in');}config(['domains.enom_writes.management'=>true]);
$stored=$setting->fresh()->value;
foreach([['encrypted'=>false,'value'=>$stored],['encrypted'=>true,'value'=>str_replace($b->fingerprint,str_repeat('0',64),$stored)],['encrypted'=>true,'value'=>str_replace('25','26',$stored)],['encrypted'=>true,'value'=>'null']] as $bad){$setting->fill($bad)->save();expect(!Policy::accepted($b),'Only exact encrypted fingerprint and protocol acceptance');}$setting->fill(['encrypted'=>true,'value'=>$stored])->save();
expect(Policy::accepted($b),'Exact encrypted protocol acceptance');Policy::requireAction($b,'lock');Policy::requireAction($b,'contacts');Policy::requireAction($b,'auth_code_email');commerceReject(fn()=>Policy::requireAction($b,'auto_renew_off'));
// Consent is independent of release command details, but remains encrypted and account-bound.
$consent=['fingerprint'=>$b->fingerprint,'feature'=>'management','version'=>1];
$setting->value=json_encode($consent);$setting->save();expect(Policy::accepted($b),'Account-level management consent accepted');
Policy::requireAction($b,'auto_renew_off',true);commerceReject(fn()=>Policy::requireAction($b,'auto_renew_off'));
foreach([['encrypted'=>false,'value'=>json_encode($consent)],
    ['encrypted'=>true,'value'=>json_encode([...$consent,'version'=>2])],
    ['encrypted'=>true,'value'=>json_encode([...$consent,'feature'=>'registration'])],
    ['encrypted'=>true,'value'=>json_encode([...$consent,'fingerprint'=>str_repeat('0',64)])],
    ['encrypted'=>true,'value'=>'null']] as $bad){
    $setting->fill($bad)->save();expect(!Policy::accepted($b),'Malformed, foreign, unencrypted or revoked consent grants nothing');
}
$setting->fill(['encrypted'=>true,'value'=>json_encode($consent)])->save();
$otherServer=new AccountBinding('enom',$b->serverId+1,Environment::Test,'account-enom');
expect(!Policy::stored($otherServer),'Consent cannot move to another server');
$live=new AccountBinding('enom',$b->serverId,Environment::Live,'account-enom');
expect(!Policy::stored($live),'TEST consent cannot enable Live management');
$liveSetting=$product->server->settings()->firstOrNew(['key'=>\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive::key($live,Policy::KEY)]);
$liveSetting->encrypted=true;$liveSetting->type='string';
$legacyLive=['fingerprint'=>$live->fingerprint,'route'=>'https://reseller.enom.com/interface.asp',
    'commands'=>['ModifyNS','SetRegLock','Contacts','SynchAuthInfo','SetHosts','SetDomainSRVHosts','AddDnsSec','DeleteDnsSec'],'interval'=>25];
$liveSetting->value=json_encode($legacyLive);$liveSetting->save();expect(Policy::stored($live),'Existing Live consent survives command additions');
expect(!Policy::accepted($live),'Stored Live consent cannot bypass deployment and activation');
$liveSetting->value=json_encode([...$legacyLive,'route'=>'https://resellertest.enom.com/interface.asp']);$liveSetting->save();
expect(!Policy::stored($live),'Wrong-environment legacy route refused');
$liveSetting->value=json_encode(['fingerprint'=>$live->fingerprint,'feature'=>'management','version'=>1]);$liveSetting->save();
expect(Policy::stored($live)&&!Policy::accepted($live),'New Live consent still requires activation');
$engine=new DomainManagement($bindings,$clock,new WriteFeatures(management:true),true);
foreach(['domains.enom_writes.management'=>false,'domains.enom_catalogue.enabled'=>false,'domains.enom_identity.environment'=>'live'] as $key=>$value){$old=config($key);config([$key=>$value]);commerceReject(fn()=>$engine->request($user,$d->id,'lock',['locked'=>false],hash('sha256',$key),$driver));config([$key=>$old]);}
// Glue changes are allowed at Enom under the same consent.
$op=$engine->request($user,$d->id,'glue_add',['host'=>'ns1.'.$d->domain,'ip'=>'8.8.8.8'],hash('sha256','glue'),$driver);
same('succeeded',$engine->run($op->id,$driver)->state,'A glue record is added at Enom');
Policy::requireAction($b,'glue_update');Policy::requireAction($b,'glue_delete');
$op=$engine->request($user,$d->id,'lock',['locked'=>false],hash('sha256','proof'),$driver);
// Unsent proof needs the exact live operation reservation.
$refuse=static function(Closure $f):void{try{$f();throw new LogicException('Reservation should refuse');}catch(EnomTestCallLimit){}};
Reservation::run($b,'management',(int)$op->id,function()use($b,$op,$refuse){
    expect(!Reservation::unconsumed($b,'management',(int)$op->id),'Reservation must exist before unsent proof');Reservation::reserve($b,'management');
    expect(Reservation::unconsumed($b,'management',(int)$op->id),'Exact live unconsumed reservation');expect(!Reservation::unconsumed($b,'renewal',(int)$op->id)&&!Reservation::unconsumed($b,'management',(int)$op->id+1),'Action and operation bound');$wrong=new AccountBinding('enom',$b->serverId+1,Environment::Test,'another-account');expect(!Reservation::unconsumed($wrong,'management',(int)$op->id),'Reservation fingerprint bound');
    $day=Reservation::prepare($b,'management');same('',$day,'TEST arms the scope without a day');Reservation::consume($b,'management',$day);expect(!Reservation::unconsumed($b,'management',(int)$op->id),'Consumed wire cannot become unsent');
    $refuse(fn()=>Reservation::reserve($b,'management'));expect(!Reservation::unconsumed($b,'management',(int)$op->id),'Consumed is sticky for the scope');
});
echo "TEST management current policy and unsent-proof guards passed\n";$nativeSuccessful=true;
