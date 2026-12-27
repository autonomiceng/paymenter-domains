<?php
// Native operation sealing and projection require the installed fixture; all provider transport is fake.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management-namesilo.php';
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Data\{RequestOrigin, Support};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementRequest, OwnerFormValidation};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Management;
use Paymenter\Extensions\Servers\Domains\Management\Records\{OwnerRecordInput, OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
[$d,$driver]=$holding('glue'); $host='ns1.'.$d->domain;
same(Support::Supported,$driver->capabilities()->get('glue')->support,'NameSilo glue supported');
$context=fn()=>requestContext($binding, CallConsumer::Staff, $clock, origin: RequestOrigin::Interactive);
// Recorded 2026-12-22: NameSilo leaves out the name of a host with several addresses, alone or beside another host. Staff read that cause.
foreach ([[],['ns2'=>['9.9.9.9']]] as $others) {
    $ms->glue=$others+['ns1'=>['8.8.8.8','1.1.1.1']];
    $list=$driver->discover(new ManagementRequest($binding,'list-glue-'.count($others),$d->domain,'discovery',[]),$context());
    same(['partial','glue_host_unnamed'],[$list['glue']['state'],$list['failure_detail']??null],'A list without a host name is not a complete read');
    expect(HoldingReadRetry::reason($list['failure_detail'],'namesilo')!==HoldingReadRetry::reason('response_unavailable','namesilo'),'Staff read its own cause');
}
foreach (['namesilo','enom'] as $registrar) {
    try { OwnerRecordInput::payload('glue_add',['host'=>$host,'ip'=>'8.8.8.8, 1.1.1.1'],$d->domain,$registrar);expect(false,'Two addresses must refuse'); }
    catch (OwnerFormValidation $refused) { same(['glue.ip'],array_keys($refused->messages($d->domain,[],$registrar)),'A host takes one address at '.$registrar); }
}
$ms->glue=['ns1'=>['8.8.8.8']];
$list=$driver->discover(new ManagementRequest($binding,'list-glue',$d->domain,'discovery',[]),$context());
same(['complete',[$host=>'8.8.8.8']],[$list['glue']['state'],$list['glue']['records']],'A host with one address is read');
// Published JSON has duplicate ip keys; the adapter preserves the whole set.
$documented='{"hosts":[{"host":"ns1","ip":"8.8.8.8","ip":"1.1.1.1"}]}';
$glueClass=\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Glue::class;
same([$host=>'1.1.1.1, 8.8.8.8'],$glueClass::records(json_decode($glueClass::preserveAddresses($documented),true),$d->domain),'Documented repeated keys keep every address');
ObservationRecords::save($d,$list,$clock->now());
same('8.8.8.8',OwnerRecords::forDomain($d->fresh())['glue'][0]['ip'],'Customer receives the read address');
foreach ([['glue_update','9.9.9.9','modifyRegisteredNameServer'],['glue_delete',null,'deleteRegisteredNameServer'],['glue_add','8.8.8.8','addRegisteredNameServer']] as [$action,$ip,$command]) {
    $clock->instant=$clock->now()->modify('+1 second');Cache::flush();$ms->calls=[];$payload=['host'=>$host]+($ip===null?[]:['ip'=>$ip]);
    $input=OwnerRecordInput::payload($action,$payload,$d->domain,'namesilo');$op=$submit($d,$driver,$action,$input);
    same('succeeded',$management->run($op->id,$driver)->state,'Readback confirms '.$action);
    same([$command],array_column($writes(),0),'One registered nameserver mutation');
    $commands=array_column($ms->calls,0);$readIndex=array_search('listRegisteredNameServers',$commands,true);$writeIndex=array_search($command,$commands,true);
    expect(is_int($readIndex)&&is_int($writeIndex)&&$readIndex<$writeIndex,'Each mutation has a preceding list read');
    same($clock->now()->format(DATE_ATOM),$d->fresh()->observation['record_reads'][$host]['at']??null,'Each mutation stores its own pre-change timestamp');
    $rows=OwnerRecords::forDomain($d->fresh())['glue'];
    same($ip===null?[]:[$driver->validate($action,$payload,$d->domain)],$rows,'Confirmed glue projects to owner');
}
// The registrar's own address decides when the host exists or is gone, seen before the send or only in the refusal.
foreach ([['Added already','glue_add','8.8.8.8','8.8.8.8',null,'succeeded','readback_confirmed',1],['Another address','glue_add','8.8.8.8','9.9.9.9',null,'rejected','glue_host_exists',0],
    ['Another address, found on sending','glue_add','8.8.8.8',null,'9.9.9.9','rejected','glue_host_exists',1],
    ['Deleted already','glue_delete',null,null,null,'succeeded','readback_confirmed',1],['Edited but gone','glue_update','8.8.8.8',null,null,'rejected','glue_host_gone',0]] as [$case,$action,$ip,$has,$appears,$end,$code,$sent]) {
    Cache::flush();$ms->glue=$has===null?[]:['ns1'=>[$has]];$op=$submit($d,$driver,$action,['host'=>$host]+($ip===null?[]:['ip'=>$ip]));$ms->calls=[];
    $ms->during=$appears===null?null:$hook=static function($command)use($ms,$appears,&$hook){if($command==='addRegisteredNameServer'){$ms->glue=['ns1'=>[$appears]];}else{$ms->during=$hook;}};
    $done=$management->run($op->id,$driver);same([$end,$code,true],[$done->state,$done->safe_code,$done->completed_at!==null],$case);
    same($sent,count($writes()),$case.': writes');
    $now=$appears??$has;same([$now===null?[]:['ns1'=>[$now]],$now],[$ms->glue,$d->fresh()->observation['record_reads'][$host]['facts']['ip']],$case.': the domain has the registrar\'s address');
}
$ms->glue=['ns1'=>['8.8.8.8']];$calls=$ms->calls;
try { $submit($d,$driver,'glue_update',['host'=>$host,'ip'=>'2001:db8::1']);expect(false,'IPv6 must refuse'); }
catch (DomainException $error) { expect(str_contains($error->getMessage(),'IPv4'),'IPv6 refusal explains IPv4'); }
same($calls,$ms->calls,'IPv6 refused before transport');
$ms->fault='listRegisteredNameServers';Cache::flush();$op=$submit($d,$driver,'glue_update',['host'=>$host,'ip'=>'9.9.9.9']);$ms->calls=[];
same('held',$management->run($op->id,$driver)->state,'Unreadable glue refuses change');same([],$writes(),'Failed preread sends no mutation');
// Each holding starts from its own registrar fixture, including registered child hosts.
[$cleanDomain,$cleanDriver]=$holding('clean_glue');
same([],$ms->glue,'A new holding cannot inherit the previous glue inventory');
$list = $cleanDriver->discover(new ManagementRequest($binding, 'before-glue-write', $cleanDomain->domain, 'discovery', []), $context());
ObservationRecords::save($cleanDomain, $list, $clock->now(), $cleanDriver->observationCapabilities());
$driver = new Management($binding, static function ($origin, $command, $parameters, $timeout) use ($managementExchange, $ms): string {
    $reply = $managementExchange($origin, $command, $parameters, $timeout);
    if ($command === 'addRegisteredNameServer') { $ms->fault = 'listRegisteredNameServers'; }
    return $reply;
});
$op = $submit($cleanDomain, $driver, 'glue_add', ['host'=>'ns1.'.$cleanDomain->domain, 'ip'=>'8.8.8.8']);
$result = $management->run($op->id, $driver);
same(['uncertain', ['8.8.8.8'], true], [$result->state, $ms->glue['ns1'] ?? null, $cleanDomain->fresh()->observation['discovery_due']['glue'] ?? false],
    'A glue write with a failed readback forces discovery on the next refresh');
$nativeSuccessful=true;echo "NameSilo glue list, IPv4 sets, add/change/delete and preflight passed.\n";
