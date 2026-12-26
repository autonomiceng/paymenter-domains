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
enomTestSite();config(['domains.enom_test_sends_per_day'=>1000]);
// Changes have nothing saved of their own. A Test account on a Test site sends them; read as Live, the same account needs its site entry and approval.
expect(Policy::accepted($b),'A Test account on a Test site sends changes with nothing saved');Policy::requireAction($b,'lock');Policy::requireAction($b,'contacts');Policy::requireAction($b,'auth_code_email');commerceReject(fn()=>Policy::requireAction($b,'auto_renew_off'));
Policy::requireAction($b,'auto_renew_off',true);
expect(!Policy::accepted(new AccountBinding('enom',$b->serverId,Environment::Live,'account-enom')),'A Live reading of the account sends nothing without its site entry and approval');
$engine=new DomainManagement($bindings,$clock,new WriteFeatures(management:true),true);
foreach(['domains.enom_identity.environment'=>'live'] as $key=>$value){$old=config($key);config([$key=>$value]);commerceReject(fn()=>$engine->request($user,$d->id,'lock',['locked'=>false],hash('sha256',$key),$driver));config([$key=>$old]);}
// Glue changes are allowed at Enom too.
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
