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
// On our nameservers a hosting control panel action goes only to the owner of that hosting service, and only to staff who may edit services.
require_once __DIR__.'/Support/staff-panel.php';require_once __DIR__.'/Support/storefront.php';staffPanel();
$staffDns=static function(string ...$more)use($d,$user):array{
    $html=Livewire\Livewire::actingAs(staffUser([Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,...$more]))->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id])->html();
    Illuminate\Support\Facades\Auth::setUser($user);return domainPage($html)['dns'];
};
$template=Illuminate\Support\Facades\DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Models\DnsTemplate::create(['name'=>'Our nameservers','enabled'=>true,
    'nameservers'=>array_reverse($record['settings']['nameservers']['facts']['nameservers']),'edited_by'=>$user->id,'reason'=>'Synthetic default']));
fixtureBusinessChoice(Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::KEY,(string)$template->id);
require __DIR__.'/Support/owner-pages.php';
$owners=new Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts(fn($b)=>$driver),$management);
$get=Illuminate\Http\Request::create('/domains/'.$d->id);$get->setUserResolver(fn()=>$user);$get->setLaravelSession(app('request')->session());
$customer=static fn()=>domainPage((new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($get,$d->id)->render())['dns'];
class HostingFixture extends App\Classes\Extension\Server {
    public function getActions($service,$settings,$properties): array { return [['type'=>'button','url'=>'/panel/'.$properties['domain'],'label'=>'Panel','target'=>'_blank']]; }
}
class_alias(HostingFixture::class,'Paymenter\Extensions\Servers\HostingFixture\HostingFixture');
$plan=commerceHosting();$plan->update(['server_id'=>App\Models\Server::create(['name'=>'Synthetic panel','extension'=>'HostingFixture','type'=>'server'])->id]);
$host=static function(int $owner)use($d,$plan):void{
    $service=App\Models\Service::create(['user_id'=>$owner,'product_id'=>$plan->id,'plan_id'=>$plan->plans()->sole()->id,'status'=>'active','quantity'=>1,'price'=>'5.00','currency_code'=>'USD']);
    $service->properties()->create(['name'=>'Domain','key'=>'domain','value'=>$d->domain]);
};
$host((int)commerceUser()->id);
same(['ours',true,[Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()]],$customer()['places'][0],'Another customer\'s hosting for the same name gives the owner no control panel action');
$host((int)$d->user_id);
same(['ours',true,['/panel/'.$d->domain]],$customer()['places'][0],'The owner\'s own hosting leads to its control panel');
same([],$staffDns()['links'],'Staff who cannot edit services get no link to one');
same(['ours',true,['/panel/'.$d->domain]],$staffDns('admin.services.view','admin.services.update')['places'][0],'Staff who may edit services get its control panel');
$nativeSuccessful=true; echo "NameSilo refresh on outside nameservers passed.\n";
