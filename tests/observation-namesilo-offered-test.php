<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic offline NameSilo wire.
declare(strict_types=1);
// A domain on outside nameservers has no NameSilo DNS records or DNSSEC to read. Refresh reads its contacts and glue in
// full and never holds it for the record families, which NameSilo refuses for such a domain.
require __DIR__.'/Support/management-namesilo.php';
use Paymenter\Extensions\Servers\Domains\Admin\Support\DomainRows;
use Paymenter\Extensions\Servers\Domains\Presentation\{Reader,RecordFamilies,State};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ObservationReader;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationRecords, ObservationSchema};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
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
// On our own nameservers the customer is told where to change records: the control panel only while hosting for this domain runs.
$step=static fn(string $reader='customer'):string=>array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind')['dns'][$reader];
$external=$step();$staffExternal=$step('staff');
$saveTemplate=static function(string $name,array $servers)use($user):void {
    $template=Illuminate\Support\Facades\DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Models\DnsTemplate::create(['name'=>$name,'enabled'=>true,'nameservers'=>$servers,'edited_by'=>$user->id,'reason'=>'Synthetic default']));
    fixtureBusinessChoice(Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::KEY,(string)$template->id);
};
$saveTemplate('Our nameservers',array_reverse($record['settings']['nameservers']['facts']['nameservers']));
$ticket=$step();
expect(str_contains($ticket,'ticket')&&$ticket!==$external,'Our nameservers with no hosting send the customer to a ticket');
expect($step('staff')!==$staffExternal,'Staff are not sent to an outside DNS host for records on our own nameservers');
$plan=commerceHosting();$plan->update(['server_id'=>App\Models\Server::create(['name'=>'Synthetic panel','extension'=>'Plesk','type'=>'server'])->id]);
$hosting=App\Models\Service::create(['user_id'=>$d->user_id,'product_id'=>$plan->id,'plan_id'=>$plan->plans()->sole()->id,'status'=>'active','quantity'=>1,'price'=>'5.00','currency_code'=>'USD']);
$hosting->properties()->create(['name'=>'Domain','key'=>'domain','value'=>$d->domain]);
expect(str_contains($step(),'control panel'),'Running hosting for this domain has the control panel');
$dnsRow=array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind')['dns'];
expect(RecordFamilies::value($dnsRow,Reader::Customer)->state===null,'The control panel step is the row\'s value, not a note under Not supported');
require_once __DIR__.'/Support/staff-panel.php';require_once __DIR__.'/Support/storefront.php';staffPanel();$staffPage=static fn(string ...$more)=>storefrontDom(Livewire\Livewire::actingAs(staffUser([Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,...$more]))->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id])->html());
same(1,$staffPage('admin.services.view','admin.services.update')->query('//a[normalize-space()="Open hosting"][contains(@href,"/'.$hosting->id.'/")]')->length,'Staff open the hosting service from the DNS records row');
same(0,$staffPage()->query('//a[normalize-space()="Open hosting"]')->length,'Staff who cannot edit services get no link to one');
$saved=$d->fresh()->observation;$newer=$saved;
$newer['sections']['nameservers']=['name'=>$d->domain,'generation'=>$d->authority_generation,'account_fingerprint'=>$d->account_fingerprint,'operation_key'=>'moved-ns','at'=>$clock->now()->format(DATE_ATOM),'facts'=>['nameservers'=>['ns1.moved.example.net','ns2.moved.example.net']]];
$d->fresh()->update(['observation'=>$newer]);same($external,$step(),'A confirmed move to other nameservers ends the control panel step before the next full read');
$newer['record_failure']=['identity'=>ObservationRecords::identity($d->fresh()),'at'=>$clock->now()->format(DATE_ATOM),'code'=>'read_failed'];
$d->fresh()->update(['observation'=>$newer]);same($external,$step(),'A failed read keeps the step for the nameservers in use');
$d->fresh()->update(['observation'=>$saved]);
$hosting->update(['status'=>'suspended']);same($ticket,$step(),'Hosting that is not running offers no control panel');
$saveTemplate('Other nameservers',['ns1.other.example.net','ns2.other.example.net']);
same($external,$step(),'Nameservers that are not ours keep their own DNS host');
$nativeSuccessful=true; echo "NameSilo refresh on outside nameservers passed.\n";
