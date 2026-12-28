<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic native record-reader witness.
declare(strict_types=1);
require __DIR__.'/Support/management-namesilo.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Data\{DomainSnapshot,RequestOrigin,TransferStatus};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection,ObservationRecords};
// NS15 native encrypted round-trip, owner projection and sequence planning with opaque CAA/SRV siblings.
[$d,$driver,$original]=$holding('ns15');$ms->route='apibatch';
// DNS and DS records are read for a domain on NameSilo's nameservers.
$ms->ns=['ns1.dnsowl.com','ns2.dnsowl.com'];
$dnsRows=[['record_id'=>'A1','type'=>'A','host'=>$d->domain,'value'=>'8.8.8.8','ttl'=>'300','distance'=>'0'],
 ['record_id'=>'CAA1','type'=>'CAA','host'=>$d->domain,'value'=>'0:issue:ca.example','ttl'=>'7207','distance'=>'0'],
 ['record_id'=>'SRV1','type'=>'SRV','host'=>'_sip._tcp.'.$d->domain,'value'=>'5:443:sip.example.','ttl'=>'600','distance'=>'7']];
$dnsFault=false;$nsCalls=[];
// OTE returns no collection for either empty list. The request IP is synthetic.
$dsReply='{"request":{"operation":"dnsSecListRecords","ip":"192.0.2.10"},"reply":{"code":300,"detail":"You have not created any DS records for this domain yet."}}';
$nsExchange=static function($origin,$cmd,$p,$timeout)use($managementExchange,&$dnsRows,&$dnsFault,&$nsCalls,&$dsReply):string {
 $nsCalls[]=$cmd;
 // NameSilo's batch route refuses DNS reads (OTE, 2026-12-16), so a background read must use /api.
 if($cmd!=='listRegisteredNameServers'&&str_starts_with($cmd,'dns')){same('https://ote.namesilo.com/api',$origin,'DNS reads use /api');}
 if($cmd==='dnsListRecords'){return $dnsFault?'{}':json_encode(['request'=>['operation'=>$cmd],'reply'=>['code'=>300,'detail'=>'ok','resource_record'=>$dnsRows]]);}
 if($cmd==='dnsSecListRecords'){return $dsReply;}
 if($cmd==='listRegisteredNameServers'){return '{"request":{"operation":"listRegisteredNameServers","ip":"192.0.2.10"},"reply":{"code":300,"detail":"success"}}';}
 return $managementExchange($origin,$cmd,$p,$timeout);
};
$ns15=new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ObservationReader($binding,$nsExchange,records:true);
$ctx=fn($origin=RequestOrigin::Background)=>requestContext($binding, CallConsumer::Staff, $clock, origin: $origin, stopOnReadFailure:true);
$request=new \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest($binding,'ns15-ns',$d->domain,'discovery',[],domainId:$d->id);
$ms->ids=array_fill_keys(['registrant','administrative','technical','billing'],'900001');
$ms->profiles['900001']=['first_name'=>'Synthetic','last_name'=>'Person','company'=>'','address'=>'1 Example Street','address2'=>'','city'=>'Portland','state'=>'OR','zip'=>'97201','country'=>'US','email'=>'synthetic@example.com','phone'=>'+1.5035550123'];
$ms->route='api';
$discovered=$ns15->discover($request,$ctx(RequestOrigin::Interactive));
$empty=['state'=>'complete','records'=>[]];
same([$empty,$empty],[$discovered['ds'],$discovered['glue']],'An interactive read confirms both empty lists');
same(1,count(array_filter($ms->calls,fn($r)=>$r[0]==='contactList')),'Shared contact IDs consume one read');
$dsReply='{"request":{"operation":null,"ip":"192.0.2.10"},"reply":{"code":"107","detail":"Invalid API operation"}}';
same('ds',$ns15->discover($request,$ctx(RequestOrigin::Interactive))['failed_family']??null,'An interactive refusal is still a DS failure');
$ms->route='apibatch';
$dsReply='{"request":{"operation":"dnsSecListRecords","ip":"192.0.2.10"},"reply":{"code":201,"detail":"error"}}';
same('ds',$ns15->discover($request,$ctx())['failed_family']??null,'A batch provider error is still a DS failure');
$dsReply='{"request":{"operation":"dnsSecListRecords"},"reply":{"code":300,"detail":"ok","ds_record":[]}}';
same('complete',$discovered['dns']['state'],'NameSilo canonical DNS inventory complete');
same('complete',$discovered['settings']['contacts']['state'],'Bounded contacts read resolves all exact role IDs');
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::save($d,$discovered,$clock->now(),$ns15->observationCapabilities());
$good=$d->fresh()->observation['records'];
// A blank required contact field is an answer: the read is finished and names what is missing. A field the reply left out is not.
$details=[\Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts::class,'missing'];
$ms->profiles['900001']['first_name']='   ';$clock->instant=$clock->now()->modify('+1 minute');
$blank=$ns15->discover($request,$ctx());
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::save($d->fresh(),$blank,$clock->now(),$ns15->observationCapabilities());
same(null,\Paymenter\Extensions\Servers\Domains\Management\Records\RecordInventory::firstIncomplete(\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::current($d->fresh())),'A blank NameSilo contact field finishes the read');
same(array_fill_keys(['registrant','admin','tech','auxbilling'],['first_name']),$details($d->fresh()),'The missing field is named for every role');
$ms->profiles['900001']['first_name']=null;$clock->instant=$clock->now()->modify('+1 minute');$before=$d->fresh()->observation['records']['last_complete_at'];
$left=$ns15->discover($request,$ctx());same('contacts',$left['failed_family']??null,'A field left out of the answer is an unfinished read');
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::save($d->fresh(),$left,$clock->now(),$ns15->observationCapabilities());
same([$before,null],[$d->fresh()->observation['records']['last_complete_at'],$details($d->fresh())],'An unfinished read keeps the last complete time and names nothing');
$ms->profiles['900001']['first_name']='Synthetic';$clock->instant=$clock->now()->modify('+1 minute');
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::save($d->fresh(),$ns15->discover($request,$ctx()),$clock->now(),$ns15->observationCapabilities());
$good=$d->fresh()->observation['records'];
same(null,\Paymenter\Extensions\Servers\Domains\Management\Records\RecordInventory::firstIncomplete(\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::current($d->fresh())),'DS mutation Off / supported read is not a perpetual failure');
$inventory=\Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords::nameSilo($d->fresh());
same($discovered['dns']['records'],$inventory['records'],'Encrypted CAA, TTL, provider IDs and opaque SRV survive projection');
$view=\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\DnsSequence::editor($inventory);
same([[],['A','CAA','SRV']],[array_column($view['fixed'],'type'),array_column($view['records'],'type')],'All three types can be edited');
$payload=\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\DnsSequence::replacement($inventory,[[['address'=>'1.1.1.1']+$view['records'][0],0],[null,1],[null,2]]);
$steps=\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\DnsSequence::plan($d->domain,$inventory,$payload['records']);
same(1,count($steps),'Editing A leaves CAA/SRV siblings untouched');same(300,$steps[0]['after']['ttl'],'Existing TTL retained');
$clock->instant=$clock->now()->modify('+1 minute');$dnsRows[]=['record_id'=>'bad','type'=>'A','host'=>$d->domain,'value'=>'invalid','ttl'=>'300','distance'=>'0'];
$partial=$ns15->discover($request,$ctx());
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::save($d->fresh(),$partial,$clock->now(),$ns15->observationCapabilities());
same('partial',$d->fresh()->observation['records']['families']['dns']['state'],'Malformed sibling withdraws whole-list completeness');
same(3,count($d->fresh()->observation['records']['families']['dns']['records']),'Valid partial siblings retained');
same(null,\Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords::nameSilo($d->fresh()),'Partial DNS cannot authorize whole-list editing');
$status=\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection::recordStatus($d->fresh(),$clock->now()->modify('+1 day'));
same('supported',$status['families']['ds']['expectation'],'DS read and mutation support remain separate');
same('complete',$status['families']['ds']['state'],'DS is read after partial DNS');
same(true,$status['stale'],'Daily stale state is explicit');same($good['at'],$status['families']['dns']['last_good_at'],'Last-good DNS time retained');
$before=$d->fresh()->observation;$dnsFault=true;
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::failPrimary($d->fresh(),$clock->now());
same($before['records'],$d->fresh()->observation['records'],'Failed primary preserves exact prior encrypted inventory/time');

// On other nameservers the saved list is read all the same.
$ms->ns=['ns1.provider.example.net','ns2.provider.example.net'];$dnsFault=false;array_pop($dnsRows);$away=$ns15->discover($request,$ctx());
same([null,'complete','complete'],[$away['not_applicable']??null,$away['dns']['state'],$away['ds']['state']],'DNS and DS are read on other nameservers');
// An unread nameserver list says nothing about the other lists.
$ms->ns=[];$nsCalls=[];$unread=$ns15->discover($request,$ctx());
same([null,'unknown','complete','complete'],[$unread['not_applicable']??null,$unread['settings']['nameservers']['state'],$unread['dns']['state'],$unread['ds']['state']],
 'Unread nameservers leave DNS and DS read');
// A refused key would be refused again; any other refusal is about its own list.
foreach([[110,'dnsSecListRecords','unknown'],[280,'contactList','complete']] as [$code,$end,$contacts]){
 $dsReply='{"request":{"operation":"dnsSecListRecords"},"reply":{"code":'.$code.',"detail":"refused"}}';$nsCalls=[];$refused=$ns15->discover($request,$ctx());
 same([$end,'ds','reply_code:'.$code,'complete',$contacts],[end($nsCalls),$refused['failed_family'],$refused['failure_detail'],$refused['dns']['state'],$refused['settings']['contacts']['state']],'NameSilo code '.$code);
}

$dsReply='{"request":{"operation":"dnsSecListRecords"},"reply":{"code":300,"detail":"ok","ds_record":[]}}';
foreach ([
    ['Active','Yes',false,true,null],['Active','Yes',true,false,null],['Active','No',false,false,null],['Active',null,false,null,null],
    ['Suspended (no email verification)','Yes',false,true,'email'],['Suspended (both cases)','Yes',false,true,'email'],
    ['Suspended (default contact values)','No',false,false,'contacts'],
] as [$status,$flag,$ms->privacy,$required,$suspension]) {
    $ms->info=['status'=>$status,'email_verification_required'=>$flag];
    $batch=$ns15->discover($request,$ctx());
    \Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::save($d->fresh(),$batch,$clock->now(),$ns15->observationCapabilities());
    ObservationProjection::save($d->fresh(),new DomainSnapshot($binding,$d->domain,true),TransferStatus::Unknown,$clock->now(),$batch['verification']);
    $v=ObservationRecords::verification($d->fresh());
    same([$required,$required?'synthetic@example.com':null,null,$suspension],
        [$v['required']??null,$v['email']??null,$v['due']??null,$v['suspension']??null],$status);
}
$ms->info=['status'=>'Active'];
$partial=$ns15->discover($request,$ctx());
ObservationProjection::save($d->fresh(),new DomainSnapshot($binding,$d->domain,true),TransferStatus::Unknown,$clock->now(),$partial['verification']);
same('contacts',ObservationRecords::verification($d->fresh())['suspension']??null,'Missing verification information cannot clear the last confirmed hold');
// Editing the owner at the registrar can leave every profile ID unchanged.
$retain=ObservationRecords::weekly($d->fresh(),$clock->now());
$other=new \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest($binding,'other',$d->domain,'discovery',[],domainId:$d->id+1);
$shared=fn(array $keep)=>requestContext($binding, CallConsumer::Staff, $clock, retainDiscovery:$keep, observationCredential:'fixture');
$ms->info=['status'=>'Active','email_verification_required'=>'No'];
$ns15->discover($other,$shared([]));
$ms->info=['status'=>'Suspended (no email verification)','email_verification_required'=>'Yes'];
foreach (['changed@example.com',null] as $email) {
    $ms->profiles['900001']['email']=$email;$nsCalls=[];
    $batch=$ns15->discover($request,$shared($retain));
    ObservationProjection::save($d->fresh(),new DomainSnapshot($binding,$d->domain,true),TransferStatus::Unknown,$clock->now(),$batch['verification']);
    $v=ObservationRecords::verification($d->fresh());
    same([true,1,true,'email',$email],[in_array('contacts',$batch['retained_discovery'],true),count(array_keys($nsCalls,'contactList')),$v['required'],$v['suspension'],$v['email']??null],'Only a fresh profile supplies the verification address');
}
$nativeSuccessful=true;echo "NameSilo fair pending window and durable follow-up passed\n";
