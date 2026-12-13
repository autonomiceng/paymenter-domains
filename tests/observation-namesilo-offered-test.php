<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic offline NameSilo wire.
declare(strict_types=1);
// A domain on outside nameservers has no NameSilo DNS records or DNSSEC to read. Refresh reads its contacts and glue in
// full and never holds it for the record families, which NameSilo refuses for such a domain.
require __DIR__.'/Support/management-namesilo.php';
use Paymenter\Extensions\Servers\Domains\Admin\Support\DomainRows;
use Paymenter\Extensions\Servers\Domains\Presentation\{RecordFamilies,State};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ObservationReader;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Services\{AccountReadBudget,DomainObservation,ObservationSchema};
ObservationSchema::install();
[$d,$driver,$original]=$holding('offered');$ms->route='apibatch';
$asked=[];
$exchange=static function($origin,$cmd,$p,$timeout)use($managementExchange,&$asked):string {
    $asked[]=$cmd;
    // NameSilo refuses a DNS list for a domain that does not use its nameservers.
    if(in_array($cmd,['dnsListRecords','dnsSecListRecords'],true)){return json_encode(['request'=>['operation'=>$cmd],'reply'=>['code'=>280,'detail'=>'DNS not available']],JSON_THROW_ON_ERROR);}
    return $managementExchange($origin,$cmd,$p,$timeout);
};
// The refresh reuses the domain read, which names the contacts.
$observe->contactIds=array_fill_keys(['registrant','administrative','technical','billing'],'900001');
$ms->profiles['900001']=['first_name'=>'Synthetic','last_name'=>'Person','company'=>'','address'=>'1 Example Street','address2'=>'','city'=>'Portland','state'=>'OR','zip'=>'97201','country'=>'US','email'=>'synthetic@example.com','phone'=>'+1.5035550123'];
// The runtimes' reader, which reads DNS and DS records for a domain on NameSilo's nameservers.
$observer=new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),observationReader:static fn($b)=>new ObservationReader($b,$exchange,records:true));
same('refreshed',$observer->run($d->id),'A domain on outside nameservers refreshes');
same([],array_values(array_intersect($asked,['dnsListRecords','dnsSecListRecords'])),'Refresh never asks for DNS or DS lists that do not apply');
expect(!ObservationRecords::held($d->fresh()),'Record families that do not apply never hold the domain');
$record=ObservationRecords::current($d->fresh());
same(['complete','complete'],[$record['settings']['contacts']['state'],$record['families']['glue']['state']],'Contacts and glue are read in full');
same(['listRegisteredNameServers','contactList'],array_values(array_unique(array_diff($asked,['getDomainInfo']))),'Refresh reads glue and contacts');
same(['unsupported','unsupported'],[$record['expected_families']['dns'],$record['expected_families']['ds']],'DNS and DS records are not expected on outside nameservers');
$rows=array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind');
foreach (['dns','srv','ds'] as $kind) {
    same(State::NotSupported,DomainRows::family($rows[$kind])->state,'External DNS has no stale record warning for '.$kind);
}
expect(str_contains($rows['dns']['staff'].$rows['dns']['customer'],'DNS host')&&!str_contains($rows['srv']['staff'].$rows['ds']['staff'].$rows['srv']['customer'].$rows['ds']['customer'],'DNS host'),'The DNS host line sits once, on the DNS records row');
$nativeSuccessful=true; echo "NameSilo refresh on outside nameservers passed.\n";
