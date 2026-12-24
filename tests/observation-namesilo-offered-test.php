<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic offline NameSilo wire.
declare(strict_types=1);
// NameSilo keeps the DNS and DNSSEC lists of a domain on outside nameservers, so refresh reads every family in full.
require __DIR__.'/Support/management-namesilo.php';
use Paymenter\Extensions\Servers\Domains\Admin\Support\DomainRows;
use Paymenter\Extensions\Servers\Domains\Presentation\{Reader,RecordFamilies,State};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController;
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ObservationReader;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, HoldingObservationWork, ObservationRecords, ObservationSchema};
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
$rows=array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind');
same([null,State::NotSupported],[DomainRows::family($rows['dns'])->state,DomainRows::family($rows['srv'])->state],'External DNS has no stale record warning: its row names who answers');
// On our nameservers only the owner of the hosting service gets its action.
$step=static fn():string=>array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind')['dns']['note'];
$external=$step();
// Staff read who answers for the domain by the customer's own word. Under it stays only what is kept unused at the registrar, or that the hosting is suspended.
require_once __DIR__.'/Support/staff-panel.php';require_once __DIR__.'/Support/storefront.php';staffPanel();
$staffDns=static function(string ...$more)use($d,$user):array{
    $row=domainPage(Livewire\Livewire::actingAs(staffUser([Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,...$more]))->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id])->html())['dns'];
    Illuminate\Support\Facades\Auth::setUser($user);return $row;
};
$named=static fn(array $row,string $who):array=>[$row['value']===$who&&str_ends_with($row['text'],$who),$row['counts'],$row['actions']];
same([true,[],[]],$named($staffDns(),$external),'Another provider answers: staff read the customer\'s word, with nothing under it and no button');
$saveTemplate=static function(string $name,array $servers)use($user):void {
    $template=Illuminate\Support\Facades\DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Models\DnsTemplate::create(['name'=>$name,'enabled'=>true,'nameservers'=>$servers,'edited_by'=>$user->id,'reason'=>'Synthetic default']));
    fixtureBusinessChoice(Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::KEY,(string)$template->id);
};
$saveTemplate('Our nameservers',array_reverse($record['settings']['nameservers']['facts']['nameservers']));
$opens=static fn():?string=>\Paymenter\Extensions\Servers\Domains\Presentation\DomainSheet::of(false,['dns'=>['family'=>array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind')['dns']]])->action('dns');
same([Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company(),'support'],[$step(),$opens()],'Our nameservers with no hosting name the site and lead the customer to support');
same([true,[],[]],$named($staffDns(),Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company()),'We answer without hosting: staff read the site\'s name alone');
require __DIR__.'/Support/owner-pages.php';
$owners=new OwnedDomains($clock,new OwnerPorts(fn($b)=>$driver),$management);
$get=Illuminate\Http\Request::create('/domains/'.$d->id);$get->setUserResolver(fn()=>$user);$get->setLaravelSession(app('request')->session());
$customer=static fn()=>(new OwnedDomainController($owners))->show($get,$d->id)->render();
same(false,isset(domainPage($customer())['hosting']),'No hosting row without a theme action');
mkdir($views=storage_path('framework/testing/hosting-views/components'),0775,true);
file_put_contents($views.'/domain-actions.blade.php','@props(["domain"])<a href="/plans/{{ $domain }}">Plans</a>');
app('view')->addLocation(dirname($views));app('view')->getFinder()->flush();
class HostingFixture extends App\Classes\Extension\Server {
    public static string $mode='link';
    public function getActions($service,$settings,$properties): array {
        if (self::$mode==='throw') { throw new RuntimeException('Cannot load actions'); }
        $skip=[['type'=>'view','url'=>'/view'],['type'=>'button','function'=>'login'],
            ['type'=>'button','url'=>['/bad'],'label'=>'Link'],['type'=>'button','url'=>'/bad','label'=>['Link']]];
        return self::$mode==='link'?[...$skip,['type'=>'button','url'=>'/panel/'.$properties['domain'],'label'=>$service->product->slug,'target'=>'_blank'],['type'=>'button','url'=>'/last','label'=>'Last']]:$skip;
    }
}
class_alias(HostingFixture::class,'Paymenter\Extensions\Servers\HostingFixture\HostingFixture');
$manual=commerceHosting();$manual->update(['name'=>'Synthetic Basic','slug'=>'basic']);
$plan=commerceHosting();$plan->update(['name'=>'Synthetic Plus','server_id'=>App\Models\Server::create(['name'=>'Synthetic panel','extension'=>'HostingFixture','type'=>'server'])->id]);
$host=static function($owner,$plan)use($d){
    $service=App\Models\Service::create(['user_id'=>$owner,'product_id'=>$plan->id,'plan_id'=>$plan->plans()->sole()->id,'status'=>'active','quantity'=>1,'price'=>'5.00','currency_code'=>'USD']);
    $service->properties()->create(['name'=>'Domain','key'=>'domain','value'=>$d->domain]);
    return $service;
};
$host(commerceUser()->id,$plan);
$none=static function()use($customer,$owners,$d){
    $page=domainPage($customer());
    same(['support',['/plans/'.$d->domain],true],[$page['dns']['opens'],$page['hosting']['links']??[],Paymenter\Extensions\Servers\Domains\Holding\Customer\DnsFacts::page($owners,$d->fresh())?->saved['ours']??null],'Without hosting of our own the row leads to support, and the saved registrar list and theme offer remain');
};
$none();
// The older plan has no server. At the same status the plan with a server wins.
$basic=$host($d->user_id,$manual);
$hosting=$host($d->user_id,$plan);
$linked=static function($service,string ...$actions)use($customer,$owners,$d){
    $urls=$actions?:[route('services.show',$service->id)];
    $html=$customer();$page=domainPage($html);
    same(['hosting',$urls,false,Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company()],[$page['dns']['opens'],$page['dns']['links'],isset($page['hosting']),$page['dns']['value']],'The DNS records row names the site, leads once to where the live records are edited and offers no editor or new plan');
    same(true,Paymenter\Extensions\Servers\Domains\Holding\Customer\DnsFacts::page($owners,$d->fresh())?->saved['ours']??null,'The list saved at the registrar keeps its page beside hosting, not in use while the site answers');
    return storefrontDom($html);
};
$link=$linked($hosting,'/panel/'.$d->domain)->query('//*[@data-domains-key="dns"]//a')->item(0);
same([$plan->slug,'_blank'],[trim($link->textContent),$link->getAttribute('target')],'The first URL button keeps its label and target');
class_alias(App\Classes\Extension\Server::class,'Paymenter\Extensions\Servers\BasicHosting\BasicHosting');
$plan->server->update(['extension'=>'BasicHosting']);
$warnings=0;
Illuminate\Support\Facades\Log::listen(static function($event)use(&$warnings){if($event->level==='warning'){$warnings++;}});
$linked($hosting);
same(0,$warnings,'A server without actions needs no warning');
$plan->server->update(['extension'=>'HostingFixture']);
foreach (['function','throw'] as $mode) { HostingFixture::$mode=$mode;$linked($hosting); }
HostingFixture::$mode='link';
$dnsRow=array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind')['dns'];
expect(RecordFamilies::value($dnsRow,Reader::Customer)->state===null,'The control panel step is the row\'s value, not a note under Not supported');
$hosted=$staffDns('admin.services.view','admin.services.update');
expect(str_contains($hosted['links'][0]??'','/'.$hosting->id.'/'),'Staff open the hosting service from the DNS records row');
same([Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company(),false,false],[$hosted['value'],str_contains($hosted['text'],$plan->name),str_contains($hosted['text'],RecordFamilies::SUSPENDED)],'We answer with hosting: the row names the site, never the plan');
same([],$staffDns()['links'],'Staff who cannot edit services get no link to one');
$saved=$d->fresh()->observation;$newer=$saved;
$newer['sections']['nameservers']=['name'=>$d->domain,'generation'=>$d->authority_generation,'account_fingerprint'=>$d->account_fingerprint,'operation_key'=>'moved-ns','at'=>$clock->now()->format(DATE_ATOM),'facts'=>['nameservers'=>['ns1.moved.example.net','ns2.moved.example.net']]];
$d->fresh()->update(['observation'=>$newer]);same($external,$step(),'A confirmed move to other nameservers ends the control panel step before the next full read');
$newer['record_failure']=['identity'=>ObservationRecords::identity($d->fresh()),'at'=>$clock->now()->format(DATE_ATOM),'code'=>'read_failed'];
$d->fresh()->update(['observation'=>$newer]);same($external,$step(),'A failed read keeps the step for the nameservers in use');
$own=$saved;$own['sections']['nameservers']=['operation_key'=>'own-ns','facts'=>['nameservers'=>Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles::of($d->registrar_key)->nameservers]]+$newer['sections']['nameservers'];
$d->fresh()->update(['observation'=>$own]);$atRegistrar=$staffDns();
same([[0],true],[$atRegistrar['counts'],str_contains($atRegistrar['value'],'NameSilo')],'The registrar answers: the row counts the records in use and names the registrar');
$d->fresh()->update(['observation'=>$saved]);
$ds='//*[@data-domains-key="ds"]|//form[contains(@action,"/manage/ds_add")]|//a[contains(@href,"#edit-ds")]';
expect($linked($hosting,'/panel/'.$d->domain)->query($ds)->length>0,'Active hosting can enable DNSSEC');
$hosting->update(['status'=>'suspended']);
$before=$warnings;
same(0,$linked($basic)->query($ds)->length,'An active plan without a server wins over suspended hosting and leaves empty DNSSEC hidden');
same($before,$warnings,'A plan without a server needs no extension lookup');
$basic->update(['status'=>'suspended']);
same(0,$linked($hosting)->query($ds)->length,'Suspended hosting leaves an empty DNSSEC row and its editor hidden');
$suspended=$staffDns();
same([Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company(),true,false],[$suspended['value'],str_ends_with($suspended['text'],RecordFamilies::SUSPENDED),str_contains($suspended['text'],$plan->name)],'Hosting suspended: the site\'s name, and under it that the hosting is suspended');
$hosting->update(['status'=>'cancelled']);
same(0,$linked($basic)->query($ds)->length,'A suspended plan without a server still opens its service and leaves empty DNSSEC hidden');
$basic->update(['status'=>'cancelled']);$none();
$saveTemplate('Other nameservers',['ns1.other.example.net','ns2.other.example.net']);
same($external,$step(),'Nameservers that are not ours keep their own DNS host');
// DNSSEC the registrar would not read leaves the record list it gave.
$partial=static function($origin,$cmd,$p,$timeout)use($exchange):string {
    if($cmd==='dnsSecListRecords'){return json_encode(['request'=>['operation'=>$cmd],'reply'=>['code'=>280,'detail'=>'DNS not available']],JSON_THROW_ON_ERROR);}
    return $cmd==='dnsListRecords'?json_encode(['request'=>['operation'=>$cmd],'reply'=>['code'=>300,'detail'=>'ok','resource_record'=>[['record_id'=>'A1','type'=>'A','host'=>$p['domain'],'value'=>'8.8.8.8','ttl'=>'300','distance'=>'0']]]],JSON_THROW_ON_ERROR):$exchange($origin,$cmd,$p,$timeout);
};
$observer=new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),observationReader:static fn($b)=>new ObservationReader($b,$partial,records:true));
Illuminate\Support\Facades\Cache::flush();same('refreshed',$observer->run($d->id),'A domain with unread DNSSEC refreshes');
$sections=Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection::sections($d->fresh());
same([1,false,false],[count(Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords::forDomain($d->fresh())['dns']??[]),isset($sections['ds']['facts']['records']),Paymenter\Extensions\Servers\Domains\Presentation\DsState::nameserversWait($d->fresh())],'The list can be edited and only the switch waits');
same(['ds','reply_code:280'],[$d->fresh()->observation['record_hold']['family']??null,$d->fresh()->observation['record_hold']['detail']??null],'The refusal is not hidden');
$unused=$staffDns();$kept=Paymenter\Extensions\Servers\Domains\Presentation\DomainSheet::saved(1,Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts::displayName($d->registrar_key));
same([$external,[1],['view_dns'],true],[$unused['value'],$unused['counts'],$unused['actions'],str_ends_with($unused['text'],$kept.' View saved record')],'A record nobody uses at the registrar is counted under who answers, and its button says it opens the saved copy');
$savedCopy=static function(string $case)use($staffDns,$external):void {
    $row=$staffDns();same([$external,[],['view_dns'],true],[$row['value'],$row['counts'],$row['actions'],str_ends_with($row['text'],$external.' View saved record')],$case);
};
$work=HoldingObservationWork::current($d->fresh());$due=$work->value('due_at');$work->update(['due_at'=>$clock->now()->getTimestamp()-172800]);
$savedCopy('An overdue read shows no count of its own, and the button still opens the saved copy');$work->update(['due_at'=>$due]);
$outside=$d->fresh()->observation;$own=$outside;unset($own['record_hold']);$own['sections']['nameservers']=['operation_key'=>'own-ns-2','at'=>$clock->now()->format(DATE_ATOM),'facts'=>['nameservers'=>Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles::of($d->registrar_key)->nameservers]]+$newer['sections']['nameservers'];
$d->fresh()->update(['observation'=>$own]);$viewed=$staffDns();
same([[1],true,['view_dns']],[$viewed['counts'],str_contains($viewed['value'],'NameSilo'),$viewed['actions']],'Staff who can only view read who answers too');$d->fresh()->update(['observation'=>$outside]);
$failed=$d->fresh()->observation;$failed['record_failure']=['identity'=>ObservationRecords::identity($d->fresh()),'at'=>$clock->now()->format(DATE_ATOM),'code'=>'read_failed'];
$d->fresh()->update(['observation'=>$failed]);$savedCopy('A failed read keeps who answers, and the button still says it opens the saved copy');
$nativeSuccessful=true; echo "NameSilo refresh on outside nameservers passed.\n";
