<?php
// Required renewal subread recovery; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
$fixtureReadyRegistration = true;
$reuseRenewalHolding = true;
require __DIR__.'/Support/renewal-execution.php';
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand;
foreach(['assessment','flags','renewal','extend','quote','balance'] as $phase){
    [$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-read-'.$phase.'-placeholder.com')); [$engine,$writer]=$compose($b); $writes=$state->writes;
    if($phase==='assessment'){ $state->fail=ReadCommand::Info; }
    elseif($phase==='flags'){ $state->duringCommand=ReadCommand::Check; $state->during=static fn()=>$state->fail=ReadCommand::Info; }
    else{ $state->fail=match($phase){ 'renewal'=>ReadCommand::Renewal,'extend'=>ReadCommand::RenewalInfo,'quote'=>ReadCommand::Check,'balance'=>ReadCommand::Balance }; }
    same('queued',$engine->run($op->id,$writer)->state,'Normalized '.$phase.' transport outage stays retryable');
    same('renewal_reads_unavailable',$op->fresh()->safe_code,'Typed transient read reason retained'); same($writes,$state->writes,'Outage sends nothing');
    $state->fail=null; $state->duringCommand=null; Cache::flush();
    same('pending',$engine->run($op->id,$writer)->state,'Recovered '.$phase.' reads allow the original paid obligation');
    same($writes+1,$state->writes,'Recovery sends once');
}
// A refused login answers every read with an error. The paid renewal waits, asks less often and goes by itself once the key works.
$wake=static fn($op)=>RuntimeCandidates::handler($op->fresh(),$clock->now(),true,true);
foreach([ReadCommand::Info,ReadCommand::RenewalInfo,ReadCommand::Check,ReadCommand::Renewal,ReadCommand::Balance] as $command){
    [$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-refused-'.strtolower($command->name).'-placeholder.com')); [$engine,$writer]=$compose($b); $writes=$state->writes;
    $near=$command===ReadCommand::Info;$clock->instant=new DateTimeImmutable($near?'2027-10-17T12:00:00Z':'2027-09-28T12:00:00Z');
    $state->refused=$command;$state->refusal='Bad User name or Password';
    foreach($near?[900,900]:($command===ReadCommand::Balance?[900,1800,3600,7200,14400,21600,21600]:[900]) as $wait){
        Cache::flush();$held=$engine->run($op->id,$writer);
        same(['queued','renewal_reads_unavailable'],[$held->state,$held->safe_code],'An error reply to '.$command->name.' is no answer');
        $clock->instant=$clock->now()->modify('+'.($wait-1).' seconds');same(null,$wake($op),'The next try waits '.$wait.' seconds');
        $clock->instant=$clock->now()->modify('+1 second');same('renewal',$wake($op),'The next try is due by itself');
    }
    same(null,FundsWaits::renewalDeadline($op->fresh()),'An unread registrar starts no low-funds deadline');
    $state->refused=null;Cache::flush();
    same(['pending',$writes+1],[$engine->run($op->id,$writer)->state,$state->writes],'The renewal goes once, with no staff action, after the key is fixed');
}
[$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-absent-placeholder.com')); [$engine,$writer]=$compose($b);
$state->refused=ReadCommand::Info;$state->refusal='Domain name not found';
same(['held','renewal_state_unconfirmed'],[$engine->run($op->id,$writer)->state,$op->fresh()->safe_code],'A domain proven absent from the account still stops');
// A domain already in redemption stops the renewal whatever else can't be read.
foreach([ReadCommand::Check,ReadCommand::TldInfo] as $command){
    [$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-redemption-'.strtolower($command->name).'-placeholder.com')); [$engine,$writer]=$compose($b);
    $clock->instant=new DateTimeImmutable('2027-10-18T12:30:00Z');$state->expired='RGP';$state->refused=$command;$state->refusal='Bad User name or Password';
    same(['held','renewal_restore_refused'],[$engine->run($op->id,$writer)->state,$op->fresh()->safe_code],'Redemption decides before '.$command->name);
    $state->expired='Expired';$state->refused=null;Cache::flush();
}
// Waits stop at the start of the last 3 days and at the expiry itself. After that staff decide and the payment can go back.
[$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-last-moment-placeholder.com')); [$engine,$writer]=$compose($b); $writes=$state->writes;
$d->update(['observation'=>[...($d->observation??[]),'facts'=>['expiry'=>'2027-10-18T12:00:00+00:00']]]);
$clock->instant=new DateTimeImmutable('2027-10-10T12:00:00Z');$state->refused=ReadCommand::Info;$state->refusal='Bad User name or Password';
for($try=0;$try<5;$try++){Cache::flush();$engine->run($op->id,$writer);}
foreach(['2027-10-14T06:00:00Z'=>21600,'2027-10-15T11:00:00Z'=>3600,'2027-10-15T12:00:00Z'=>900,'2027-10-18T11:50:00Z'=>600] as $at=>$wait){
    $clock->instant=new DateTimeImmutable($at);Cache::flush();same('queued',$engine->run($op->id,$writer)->state,'The renewal can still be sent at '.$at);
    $clock->instant=$clock->now()->modify('+'.($wait-1).' seconds');same(null,$wake($op),'The next try waits '.$wait.' seconds');
    $clock->instant=$clock->now()->modify('+1 second');same('renewal',$wake($op),'The next try is due by itself');
}
Cache::flush();$held=$engine->run($op->id,$writer);
same(['held','renewal_state_unconfirmed',true,$writes],[$held->state,$held->safe_code,$held->policy['renewal_execution']['refundable_later'],$state->writes],
    'An unread renewal stops for staff once it can no longer be sent');
$state->refused=null;Cache::flush();
$admissionReads = [ReadCommand::Info, ReadCommand::RenewalInfo, ReadCommand::Check, ReadCommand::Info, ReadCommand::Renewal, ReadCommand::Balance];
foreach ([ReadCommand::Lock, ReadCommand::Privacy] as $unused) {
    [$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-unused-'.strtolower($unused->name).'-placeholder.com')); [$engine,$writer,$completion]=$compose($b); $writes=$state->writes;
    $state->fail=$unused;
    same('pending',$engine->run($op->id,$writer)->state,'Unused lock/privacy failure cannot block renewal admission');
    same([...$admissionReads,...$admissionReads],$state->calls,'Both admissions omit unused flag reads even when unavailable');
    $state->calls=[];$state->expiry='2028-10-18';$state->charge='8.00';
    same('succeeded',$completion->run($op->id)->state,'Unused lock/privacy failure cannot block renewal confirmation');
    same([ReadCommand::Info,ReadCommand::Renewal,ReadCommand::Info,ReadCommand::Expiry,ReadCommand::Order],$state->calls,'Confirmation omits unused flags and preserves dedicated expiry/order');
    same($writes+1,$state->writes,'Unused reads create no retry or extra write');$state->fail=null;
}
foreach ([1,2] as $pass) {
    [$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-pause-'.$pass.'-placeholder.com')); [$engine,$writer]=$compose($b); $writes=$state->writes;
    $hook=static function () use (&$hook,$state,$pass,$renewBindings,$b) {
        if (count(array_filter($state->calls,static fn($c)=>$c===ReadCommand::Balance))===$pass) { $renewBindings->setProcessing($b->serverId,false); }
        else { $state->during=$hook; }
    };
    $state->duringCommand=ReadCommand::Balance; $state->during=$hook;
    same('queued',$engine->run($op->id,$writer)->state,'Processing pause during admission pass '.$pass.' stays retryable');
    same('renewal_acceptance_required',$op->fresh()->safe_code,'Configuration reason survives authority recheck'); same($writes,$state->writes,'Paused processing sends nothing');
    same(null,renewalAttempt($op),'Pause precedes sealing');
    $renewBindings->setProcessing($b->serverId, true, syntheticActivation()); $state->during=null; $state->duringCommand=null; Cache::flush();
    same('pending',$engine->run($op->id,$writer)->state,'Resumed processing recovers the same obligation'); same($writes+1,$state->writes,'Resumption sends exactly once');
}
echo "Every required Enom renewal subread recovers without holding or replay\n"; $nativeSuccessful=true;
