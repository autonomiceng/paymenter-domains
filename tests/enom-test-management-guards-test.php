<?php
// TEST policy and unsent-evidence boundaries; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Services\{EnomTestManagement as Policy, EnomTestSendLimitSchema, EnomTestWriteReservation as Reservation, EnomTestCallLimit, ManagementEvidence, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
app()->instance(Clock::class,$clock);EnomTestSendLimitSchema::install();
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
$liveSetting=$product->server->settings()->firstOrNew(['key'=>\Paymenter\Extensions\Servers\Domains\Services\EnomLive::key($live,Policy::KEY)]);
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
$op=$engine->request($user,$d->id,'lock',['locked'=>false],hash('sha256','proof'),$driver);$valid=['seal'=>'sealed','send_state'=>'definitely_unsent','management_claim'=>str_repeat('a',32),'management_test_unsent'=>true];
foreach (['management_unsent', 'management_test_unsent'] as $marker) {
    $forged = $op->replicate(['operation_key']);
    $forged->forceFill(['operation_key' => 'manage:'.$d->id.':'.hash('sha256', $marker), 'state' => 'held',
        'safe_code' => 'enom_test_management_call_cap', 'attempt' => [...array_diff_key($valid, ['management_test_unsent' => true]), $marker => true]]);
    commerceReject(fn () => $forged->save());
}
// A copied marker never creates proof without the exact live operation reservation.
$op->state='held';$op->safe_code='enom_test_management_call_cap';$op->attempt=$valid;commerceReject(fn()=>ManagementEvidence::guard($op));$op->refresh();
$refuse=static function(Closure $f):void{try{$f();throw new LogicException('Reservation should refuse');}catch(EnomTestCallLimit){}};
Reservation::run($b,'management',(int)$op->id,function()use($b,$op,$valid,$refuse){
    expect(!Reservation::unconsumed($b,'management',(int)$op->id),'Reservation must exist before unsent proof');Reservation::reserve($b,'management');
    expect(Reservation::unconsumed($b,'management',(int)$op->id),'Exact live unconsumed reservation');expect(!Reservation::unconsumed($b,'renewal',(int)$op->id)&&!Reservation::unconsumed($b,'management',(int)$op->id+1),'Action and operation bound');$wrong=new AccountBinding('enom',$b->serverId+1,Environment::Test,'another-account');expect(!Reservation::unconsumed($wrong,'management',(int)$op->id),'Reservation fingerprint bound');
    $op->state='held';$op->safe_code='enom_test_management_call_cap';$op->attempt=$valid;
    commerceReject(fn()=>ManagementEvidence::guard($op)); // no original sealed transition
    $op->attempt=['seal'=>'sealed','send_state'=>'possibly_sent'];$op->syncOriginalAttribute('attempt');
    $op->attempt=$valid;commerceReject(fn()=>ManagementEvidence::guard($op)); // Only the writer may retain the proof.
    $op->syncOriginalAttribute('attempt');
    ManagementEvidence::guard($op);
    expect(ManagementEvidence::idle($op), 'Writer-retained nonfinancial proof is idle');
    $op->attempt = [...$valid, 'management_test_unsent' => false];
    commerceReject(fn () => ManagementEvidence::guard($op));
    foreach (['seal' => 'absent', 'send_state' => 'possibly_sent', 'management_reads' => [], 'management_ack' => []] as $key => $value) {
        $op->attempt = [...$valid, $key => $value];
        expect(!ManagementEvidence::idle($op), 'Invalid attempt field cannot prove idle: '.$key);
    }
    $op->attempt = $valid;
    foreach (['provider_order_id' => '900', 'state' => 'uncertain', 'funding_basis' => 'paid_invoice'] as $key => $value) {
        $original = $op->$key;
        $op->$key = $value;
        expect(!ManagementEvidence::idle($op), 'Invalid request field cannot prove idle: '.$key);
        $op->$key = $original;
    }
    $day=Reservation::prepare($b,'management');same('',$day,'TEST arms the scope without a day');Reservation::consume($b,'management',$day);expect(!Reservation::unconsumed($b,'management',(int)$op->id),'Consumed wire cannot become unsent');
    $refuse(fn()=>Reservation::reserve($b,'management'));expect(!Reservation::unconsumed($b,'management',(int)$op->id),'Consumed is sticky for the scope');
});
same(0,DB::table(EnomTestSendLimitSchema::SENDS)->count(),'Arming and consuming the scope record no send; the limiter counts at the wire');
$op->attempt=$valid;$op->syncOriginalAttribute('attempt');$op->attempt=array_diff_key($valid,['management_test_unsent'=>true]);commerceReject(fn()=>ManagementEvidence::guard($op));
echo "TEST management current policy and unsent-proof guards passed\n";$nativeSuccessful=true;
