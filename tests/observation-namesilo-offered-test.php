<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic offline NameSilo wire.
declare(strict_types=1);
// NameSilo keeps the DNS and DNSSEC lists of a domain on outside nameservers, so refresh reads every family in full.
require __DIR__.'/Support/management-namesilo.php';
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ObservationReader;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationRecords, ObservationSchema};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
ObservationSchema::install();
[$d,$driver,$original]=$holding('offered');$ms->route='apibatch';
$asked=[];
$exchange=static function($origin,$cmd,$p,$timeout)use($managementExchange,&$asked):string {
    $asked[]=$cmd;
    // Recorded 2026-12-22: the whole reply for each empty list.
    if($empty=['dnsListRecords'=>'No DNS records associated with this domain','dnsSecListRecords'=>'You have not created any DS records for this domain yet.'][$cmd]??null){return json_encode(['request'=>['operation'=>$cmd],'reply'=>['code'=>300,'detail'=>$empty]],JSON_THROW_ON_ERROR);}
    return $managementExchange($origin,$cmd,$p,$timeout);
};
// The refresh reuses the domain read, which names the contacts.
$observe->contactIds=array_fill_keys(['registrant','administrative','technical','billing'],'900001');
$ms->profiles['900001']=['first_name'=>'Synthetic','last_name'=>'Person','company'=>'','address'=>'1 Example Street','address2'=>'','city'=>'Portland','state'=>'OR','zip'=>'97201','country'=>'US','email'=>'synthetic@example.com','phone'=>'+1.5035550123'];
// The runtimes' reader, which reads DNS and DS records for a domain on NameSilo's nameservers.
$observer=new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),observationReader:static fn($b)=>new ObservationReader($b,$exchange,records:true));
same('refreshed',$observer->run($d->id),'A domain on outside nameservers refreshes');
expect(!ObservationRecords::held($d->fresh()),'Empty lists never hold the domain');
$record=ObservationRecords::current($d->fresh());
same(['complete','complete'],[$record['settings']['contacts']['state'],$record['families']['glue']['state']],'Contacts and glue are read in full');
same(['listRegisteredNameServers','contactList'],array_values(array_unique(array_diff($asked,['getDomainInfo','dnsListRecords','dnsSecListRecords']))),'Refresh reads glue and contacts');
same(['complete','complete'],[$record['families']['dns']['state'],$record['families']['ds']['state']],'DNS and DS records are read on outside nameservers');
// With the whole glue list read, a nameserver under the domain that has no glue record is refused by name. No note is needed in the warning.
try { Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerNameservers::change($d->fresh(),['nameservers'=>'ns1.'.$d->domain."\nns2.example.net"]); throw new LogicException('Expected the glue refusal'); }
catch (Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerFormValidation $refused) { same(['kind'=>'glue','hosts'=>['ns1.'.$d->domain]],(new ReflectionProperty($refused,'nameservers'))->getValue($refused),'A nameserver under the domain without a glue record is refused'); }
same(['nameservers'=>['ns1.'.$d->domain,'ns2.example.net']],Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerNameservers::change($d->fresh(),['nameservers'=>'ns1.'.$d->domain."\nns2.example.net"],glue:false),'Staff, who have no place to add a glue record, get the registrar\'s answer');
same([true,false],array_map(static fn(string $host)=>Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerNameservers::under($d->domain,$host."\nns2.example.net"),['NS1.'.$d->domain.'.','ns1.example.net']),'Both nameserver forms warn about glue for a host under the domain only');
$nativeSuccessful=true; echo "NameSilo refresh on outside nameservers passed.\n";
