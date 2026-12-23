<?php
// Native producer gates and customer order/copy pairs. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/runtime-records-ready.php';
use Illuminate\Support\Facades\{DB,Queue};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationRecords, ObservationWork};
DB::enableQueryLog();DB::flushQueryLog();
$dto=$owners->present($d->fresh());
$stoppedReads=array_filter(DB::getQueryLog(),static fn($q)=>str_contains($q['query'],'from "domains_observation_work" where "domain_id" in ('));
same(1,count($stoppedReads),'One stopped-state read serves all record sections in this owner projection');DB::disableQueryLog();
same(array_map(fn($i)=>'record'.$i,range(1,12)),array_column($dto->management['dns']['records'],'name'),'Customer DNS numeric order');
same(array_map(fn($i)=>'sip'.$i,range(1,12)),array_column($dto->management['srv']['records'],'service'),'Customer SRV numeric order');
$html=$page();$dom=storefrontDom($html);
same('record2',$dom->query('//input[@id="dns-1-name"]')->item(0)->getAttribute('value'),'Real DNS form uses numeric order');
same('sip10',$dom->query('//input[@id="srv-9-service"]')->item(0)->getAttribute('value'),'Real SRV form uses numeric order');
$io=count($state->calls);$domainIo=count($observation->calls);$page();same($io,count($state->calls),'Customer GET has no management I/O');same($domainIo,count($observation->calls),'Customer GET has no observation I/O');
// Retain server-side source identity in exactly the displayed order, including a repeated service.
$f=ObservationRecords::current($d->fresh())['families'];foreach($f['srv']['records']as&$row){$row['name']='host'.substr($row['service'],3);}unset($row);
$f['srv']['records'][]=['service'=>'sip2','protocol'=>'udp','priority'=>1,'weight'=>5,'port'=>8443,'target'=>'sip.example.com.','name'=>'other'];
ObservationRecords::save($d->fresh(),$f,$clock->now());$rows=OwnerRecords::forDomain($d->fresh())['srv'];
foreach($rows as$i=>$row){$p=OwnerRecords::restoreSrv($d->fresh(),['records'=>[array_diff_key([...$row,'port'=>9443],['name'=>1])],'record_sources'=>[(string)$i],'preimage_digest'=>$owners->present($d->fresh())->management['srv']['digest']]);same($row['protocol']==='udp'?'other':'host'.substr($row['service'],3),$p['records'][0]['name'],'A saved SRV record keeps the name the form has no field for');}
expect(!str_contains($page(),'host_id')&&!str_contains($page(),'HostID'),'Source identity remains server-side');
same(ManagementPayload::digest($f['srv']['records'],'srv'),ManagementPayload::digest($rows,'srv'),'Presentation order preserves canonical digest');
same($finance,[$original->fresh()->getAttributes(),$d->fresh()->provider_expires_at->format(DATE_ATOM),$d->fresh()->confirmed_revision,$d->fresh()->renewal_policy],'Record presentation never changes financial authority');
// Held/stopped customer rows and the shared page notice explain recovery together.
$p=$d->fresh()->observation;unset($p['records']);$d->fresh()->update(['observation'=>$p]);
ObservationRecords::hold($d->fresh(),'records_unavailable',$clock->now());
// Each family renders on a page of its own, so one family's row cannot stand in for the other's.
$familyPage=static function(string $kind)use(&$d,$owners,$post):string {
    storefrontViews();app('view')->getFinder()->flush();
    $data=(new \Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($post('dns'),$d->id)->getData();
    $data['domain']=new \Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($data['domain']),'management'=>[$kind=>$data['domain']->management[$kind]]]);
    return view('domains::show',$data)->render();
};
foreach(['held','stopped']as$readState){
 if($readState==='stopped'){\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::current($d->fresh())->update(['safe_code'=>'read_unavailable','tries'=>5]);}
 $heldHtml=$page();same($readState==='stopped'?1:0,storefrontDom($heldHtml)->query('//*[@data-piece="notice"]//a')->length,'Recovery action only when stopped');
 foreach(['dns'=>'srv','srv'=>'dns']as$kind=>$other){
  $alone=$familyPage($kind);$dom=storefrontDom($alone);same(0,$dom->query('//li[@id="'.$other.'"]')->length,$readState.' '.$kind.' page renders that family alone');
  $row=$dom->query('//li[@id="'.$kind.'"]')->item(0);
  $word=$readState==='stopped'?\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead:\Paymenter\Extensions\Servers\Domains\Presentation\State::NotReadYet;
  expect($row&&str_contains($row->textContent,$word->label()),$readState.' '.$kind.' shows the read state');
  same($readState==='stopped'?1:0,$dom->query('//*[@data-piece="notice"]//a')->length,$readState.' '.$kind.' page recovery');
 }
}
echo "Native record producer gates, numeric DNS/SRV and source identity pairs passed.\n";$nativeSuccessful=true;
