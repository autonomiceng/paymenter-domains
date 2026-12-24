<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
$fixtureRegistrars=['enom'];
require __DIR__.'/Support/renewal-execution.php';
require_once __DIR__.'/Support/native-financial-snapshot.php';
require_once __DIR__.'/Support/attempt-phase.php';
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{CorrectionWork, DomainManagement, ManagementEvidence};
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffDomainInputs;
use Paymenter\Extensions\Servers\Domains\Models\{DnsTemplate,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\StepKey;

// Each name has hosting, so its registration asks for the site default. The registrar answers with others, so every holding owes a correction.
$profile=DB::transaction(fn()=>DnsTemplate::create(['name'=>'Correction DNS','nameservers'=>['ns1.example.com','ns2.example.com'],
    'enabled'=>true,'edited_by'=>$user->id,'reason'=>'Synthetic registration default']));
fixtureBusinessChoice(SiteDnsDefault::KEY,(string)$profile->id);
$management=new DomainManagement($bindings,$clock,new WriteFeatures(management:true),true);
$calls=[];
$manage=static function($binding)use(&$calls):Management{
    return new Management($binding,static function(string $origin,string $command)use(&$calls):string{$calls[]=$command;throw new LogicException('No management call');});
};
$snapshot=static fn(Domain $d)=>DB::table('domains_operations')->where('domain_id',$d->id)->orderBy('id')->get()->toJson();

// Control: a billed, funded renewal with nothing on its attempt rows lets the correction through.
[$op,$d,$b,$invoice]=$makeRenewal(commerceHostedName($user,placeholderComFixtureName('correction-untouched-renewal-placeholder.com')));
// Payment leaves the renewal awaiting its worker; its attempt rows hold nothing yet.
StoredWait::paidUnclaimed($op)->check('The control renewal is paid and no worker has claimed it');
// A refused local acceptance check defers the scheduled correction instead of failing its job.
$count=DB::table('domains_operations')->where('domain_id',$d->id)->count();
$checks=0;
$refusing=new DomainManagement($bindings,$clock,new WriteFeatures(management:true),true,localCheck:static function()use(&$checks):bool{$checks++;return false;});
for($round=1;$round<=2;$round++){
    Cache::flush();same(null,CorrectionWork::produce($d,$refusing,$manage($b)),'A correction waits while local management acceptance is refused');
    same($round,$checks,'Each attempt reaches the local acceptance check');
}
same($count,DB::table('domains_operations')->where('domain_id',$d->id)->count(),'Refused acceptance creates no correction request');
Cache::flush();$correction=CorrectionWork::produce($d,$management,$manage($b));
same('nameservers',$correction?->action,'An untouched paid renewal lets the registration correction through');
same([],$calls,'Neither the refusal nor the request makes a provider read or write');
// The correction then runs for real: claimed, sealed, sent and confirmed by reading the nameservers back.
// Each stage reads the alerts staff see as live (code and request) at the fixture's time, so outdated() reads that clock too.
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
$registration=$d->operations()->where('action','register')->sole();$ns=[];$stages=[];$sentOn=[];$commands=[];
$stage=static fn(string $at)=>[$at,$correction->fresh()->state,ObligationAlerts::review($registration->fresh(),$d->operations()->get(),$d->fresh(),$clock->now()->getTimestamp()),
    array_map(static fn(array $a):array=>[$a['code'],$a['request']],StaffDomainInputs::for([$d->fresh()])[$d->id]['alerts']),
    DB::table('domains_obligation_alerts')->where('operation_id',$correction->id)->whereNull('resolved_at')->exists()];
$fixing=new Management($b,static function(string $origin,string $command,array $p)use($d,$stage,$correction,&$ns,&$stages,&$sentOn,&$commands):string{
    $commands[]=$command;
    if($command==='ModifyNS'){$stages[]=$stage('sent');$sentOn[]=get_object_vars($correction->fresh()->managementAttempt()->facts->token);$ns=array_values(array_filter($p,fn($k)=>preg_match('/^NS[0-9]+$/D',$k),ARRAY_FILTER_USE_KEY));}
    $body=match($command){'GetDomainInfo'=>'<GetDomainInfo><DomainName DomainNameID="456">'.$d->domain.'</DomainName><Status><Belongs-To>account-enom</Belongs-To></Status></GetDomainInfo>',
        'GetDNS'=>implode('',array_map(fn($n)=>'<dns>'.$n.'</dns>',$ns)),'ModifyNS'=>'<InfoSynched>true</InfoSynched><ModifyNS><NsSuccess>1</NsSuccess></ModifyNS><OrderID>7001</OrderID>',default=>''};
    return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$body.'</interface-response>';
});
ObligationAlerts::record($d->fresh(),'operation_review',$clock->now()->getTimestamp(),(int)$correction->id);$stages[]=$stage('queued');
// While the worker's claim is live and not yet sealed, the change is neither idle nor resolved: a save, a peer or the
// renewal must not retire or step past it.
$claimed=null;$atClaim=AttemptPhase::arm((int)$correction->id,StepKey::management(),'claim',static function()use($correction,$d,&$claimed):void{
    $op=$correction->fresh();$claimed=[$op->managementAttempt()?->sealed(),ManagementEvidence::idle($op),ManagementEvidence::resolved($op,$d->fresh())];});
Cache::flush();checkedAttempt([1,1],fn()=>$management->run($correction->id,$fixing),function()use(&$commands):array{return [count(array_keys($commands,'ModifyNS')),count(array_keys($commands,'GetDNS'))];},
    'The correction is sent once and confirmed by one read back');$stages[]=$stage('confirmed');
$atClaim->fired('The correction claim before its seal');
same([false,false,false],$claimed,'A live unsealed management claim is neither idle nor resolved');
same([get_object_vars($correction->fresh()->managementAttempt()->facts->token)],$sentOn,'The one send went out on the attempt the correction keeps');
// The correction's own alert row stays open while it moves. Staff see it live while the correction waits; once it is on
// the wire it is In progress, so the row is not live. It closes the moment the correction is confirmed, with no
// inspection. The registration's saved review is its below-cost charge, and it stays active throughout.
$review=ObligationAlerts::ACTIVE;$live=[['operation_review',(int)$correction->id]];
same(['below_cost',[['queued','queued',$review,$live,true],['sent','pending',$review,[],true],['confirmed','succeeded',$review,[],false]]],
    [$registration->fresh()->policy['reconciliation']['reason'],$stages],'A correction closes its own alert on success and never clears a money review');

// The same renewal class with a sealed attempt is an unresolved send, so the correction waits for it.
[$op,$d,$b]=$makeRenewal(commerceHostedName($user,placeholderComFixtureName('correction-prior-renewal-placeholder.com')));
$original=$d->operations()->where('action','register')->sole();
[$engine,$writer]=$compose($b);$failure=null;$checked=false;$sentOn=[];
$state->afterWrite=static function()use($op,$d,$b,$original,$management,$manage,$snapshot,$user,&$calls,&$failure,&$checked,&$sentOn):void{
    try{
        $sentOn[]=get_object_vars(RenewalAttempt::of($op->fresh())->attempt()->token);
        expect(RenewalAttempt::of($op->fresh())->sealed(),'The renewal attempt is sealed before its send');
        $rows=$snapshot($d);$money=nativeFinancialSnapshot($original);
        for($round=0;$round<3;$round++){
            Cache::flush();
            same(null,CorrectionWork::produce($d,$management,$manage($b)),'A correction waits for the sealed renewal without failing its job');
        }
        same($rows,$snapshot($d),'Deferral preserves all original and renewal request evidence');
        same($money,nativeFinancialSnapshot($original),'Deferral preserves invoices, transactions, credits and authority');
        same([],$calls,'Deferral makes no provider read or write');
        commerceReject(fn()=>$management->request($user,$d->id,'nameservers',['nameservers'=>$original->payload['nameservers']],
            hash('sha256','direct-correction-blocked'),$manage($b),correction:$original->operation_key));
        $checked=true;
    }catch(Throwable $e){$failure=$e;}
};
$writes=$state->writes;
$sent=checkedAttempt([1],fn()=>$engine->run($op->id,$writer),fn()=>[$state->writes-$writes],'The renewal is sent once');
if($failure){throw $failure;}
same([get_object_vars(RenewalAttempt::of($op->fresh())->attempt()->token)],$sentOn,'The deferral checks ran inside the send of the attempt the renewal keeps');
same(true,$checked,'The deferral checks ran during the sealed send');
same('pending',$sent->state,'The sealed renewal goes on to its own reply');

// A renewal sent with its reply lost stays unresolved, so the correction keeps waiting and a direct request is refused.
[$op,$d,$b]=$makeRenewal(commerceHostedName($user,placeholderComFixtureName('correction-lost-renewal-placeholder.com')));
$original=$d->operations()->where('action','register')->sole();
[$engine,$writer]=$compose($b);$writes=$state->writes;$state->lost=true;
try{checkedAttempt([1,'uncertain'],fn()=>$engine->run($op->id,$writer),fn(Operation $done)=>[$state->writes-$writes,$done->state],'The renewal is sent once and its reply is lost');}
finally{$state->lost=false;}
$rows=$snapshot($d);$money=nativeFinancialSnapshot($original);$wires=$calls;
for($round=0;$round<3;$round++){
    Cache::flush();
    same(null,CorrectionWork::produce($d,$management,$manage($b)),'A correction waits for the unresolved renewal without failing its job');
}
commerceReject(fn()=>$management->request($user,$d->id,'nameservers',['nameservers'=>$original->payload['nameservers']],
    hash('sha256','direct-correction-after-lost-reply'),$manage($b),correction:$original->operation_key));
same([$rows,$money,$wires,'uncertain'],[$snapshot($d),nativeFinancialSnapshot($original),$calls,$op->fresh()->state],
    'Deferral and the refused request keep every request row, the money, the unresolved renewal and make no management call');
$nativeSuccessful=true;echo "Registration correction defers behind a sealed or lost-reply renewal; an untouched paid renewal lets it through.\n";
