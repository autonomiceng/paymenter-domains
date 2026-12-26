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
// With the whole glue list read, a nameserver under the domain that has no glue record is refused by name. No note is needed in the warning.
try { Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerNameservers::change($d->fresh(),['nameservers'=>'ns1.'.$d->domain."\nns2.example.net"]); throw new LogicException('Expected the glue refusal'); }
catch (Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerFormValidation $refused) { same(['kind'=>'glue','hosts'=>['ns1.'.$d->domain]],(new ReflectionProperty($refused,'nameservers'))->getValue($refused),'A nameserver under the domain without a glue record is refused'); }
same(['nameservers'=>['ns1.'.$d->domain,'ns2.example.net']],Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerNameservers::change($d->fresh(),['nameservers'=>'ns1.'.$d->domain."\nns2.example.net"],glue:false),'Staff, who have no place to add a glue record, get the registrar\'s answer');
same([true,false],array_map(static fn(string $host)=>Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerNameservers::under($d->domain,$host."\nns2.example.net"),['NS1.'.$d->domain.'.','ns1.example.net']),'Both nameserver forms warn about glue for a host under the domain only');
$rows=array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind');
same(['name'=>'Synthetic Person','email'=>'synthetic@example.com'],$rows['contacts']['owner']??null,'The contacts row names the registrant the registrar returned');
same([['other','registrar'],State::NotSupported],[array_column(RecordFamilies::lines($rows['dns'],null),'key'),DomainRows::family($rows['srv'])->state],'External DNS has no stale record warning: its row has a line for who answers and one for the registrar');
// The places that keep the domain's records, the one in use first. On our nameservers only the owner of the hosting service gets its action.
$step=static fn():array=>array_map(static fn(array $place)=>[$place['key'],$place['in_use']],array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind')['dns']['places']);
same($external=[['other',true],['registrar',false]],$step(),'dns.places: Another provider answers, and the registrar keeps a list nobody uses');
// Staff read the same places on the same lines, each with whether it is in use and its own control. Under a name stays only what the registrar keeps, or that the hosting is suspended.
require_once __DIR__.'/Support/staff-panel.php';require_once __DIR__.'/Support/storefront.php';staffPanel();
$staffPage=static function(string ...$more)use($d,$user):string{
    $html=Livewire\Livewire::actingAs(staffUser([Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,...$more]))->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id])->html();
    Illuminate\Support\Facades\Auth::setUser($user);return $html;
};
$staffDns=static fn(string ...$more):array=>domainPage($staffPage(...$more))['dns'];
$named=static fn(array $row):array=>[$row['places'],$row['counts']];
same([[['other',true,[]],['registrar',false,[]]],[0]],$named($staffDns()),'Another provider answers: staff read it in use and the registrar\'s place not, with the nothing it keeps and no button');
$saveTemplate=static function(string $name,array $servers)use($user):void {
    $template=Illuminate\Support\Facades\DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Models\DnsTemplate::create(['name'=>$name,'enabled'=>true,'nameservers'=>$servers,'edited_by'=>$user->id,'reason'=>'Synthetic default']));
    fixtureBusinessChoice(Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::KEY,(string)$template->id);
};
$saveTemplate('Our nameservers',array_reverse($record['settings']['nameservers']['facts']['nameservers']));
$opens=static fn():?string=>\Paymenter\Extensions\Servers\Domains\Presentation\DomainSheet::of(false,['dns'=>['family'=>array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind')['dns']]])->action('dns');
same([[['ours',true],['registrar',false]],'support'],[$step(),$opens()],'Our nameservers with no hosting put the site first and lead the customer to support');
same([[['ours',true,[]],['registrar',false,[]]],[0]],$named($staffDns()),'We answer without hosting: staff read the site in use and the registrar not, with the nothing it keeps');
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
        return self::$mode!=='function'?[...$skip,['type'=>'button',...(self::$mode==='signed'?['sign_in'=>url('/sign-in/'.$service->id)]:[]),'url'=>'/panel/'.$properties['domain'],'label'=>$service->product->slug,'target'=>'_blank'],['type'=>'button','url'=>'/last','label'=>'Last']]:$skip;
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
    same([['ours',true,[Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()]],['registrar',false,1]],[$page['dns']['places'][0],[...array_slice($page['dns']['places'][1],0,2),count($page['dns']['places'][1][2])]],'Without hosting our place leads to support and the registrar\'s to its saved list');
    same(['support',['/plans/'.$d->domain],true],[$page['dns']['opens'],$page['hosting']['links']??[],Paymenter\Extensions\Servers\Domains\Holding\Customer\DnsFacts::page($owners,$d->fresh())?->saved['ours']??null],'Without hosting of our own the row leads to support, and the saved registrar list and theme offer remain');
};
$none();
// The older plan has no server. At the same status the plan with a server wins.
$basic=$host($d->user_id,$manual);
$hosting=$host($d->user_id,$plan);
$support=Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl();
$linked=static function(string $opens,string $url)use($customer,$owners,$d){
    $html=$customer();$page=domainPage($html);
    same([$opens,['ours',true,[$url]],false],[$page['dns']['opens'],$page['dns']['places'][0],isset($page['hosting'])],'Our place is in use and leads once to where the live records are edited, the control panel, the suspended service or support, with no new plan offered');
    same(true,Paymenter\Extensions\Servers\Domains\Holding\Customer\DnsFacts::page($owners,$d->fresh())?->saved['ours']??null,'The list saved at the registrar keeps its page beside hosting, not in use while the site answers');
    return storefrontDom($html);
};
$link=$linked('hosting','/panel/'.$d->domain)->query('//*[@data-domains-place="ours"]//a')->item(0);
same([false,'_blank'],[str_contains($link->textContent,$plan->slug),$link->getAttribute('target')],'The first URL button keeps its target and never the server\'s own label');
class_alias(App\Classes\Extension\Server::class,'Paymenter\Extensions\Servers\BasicHosting\BasicHosting');
$plan->server->update(['extension'=>'BasicHosting']);
$warnings=0;
Illuminate\Support\Facades\Log::listen(static function($event)use(&$warnings){if($event->level==='warning'){$warnings++;}});
$linked('support',$support);
same(0,$warnings,'A server without actions needs no warning');
$plan->server->update(['extension'=>'HostingFixture']);
foreach (['function','throw'] as $mode) { HostingFixture::$mode=$mode;$linked('support',$support); }
HostingFixture::$mode='link';
$dnsRow=array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind')['dns'];
same(['ours','registrar'],array_column(RecordFamilies::lines($dnsRow,null),'key'),'With hosting the row is its places, not a note under Not supported');
$hosted=$staffDns('admin.services.view','admin.services.update');
same([[['ours',true,['/panel/'.$d->domain]],['registrar',false,[]]],false],[$hosted['places'],str_contains($hosted['text'],$plan->name)],'We answer with hosting: staff who may open the service get its control panel on our line, and the row never names the plan');
same([],$staffDns()['links'],'Staff who cannot edit services get no link to one');
// Hosting that can sign its owner in gets a form to post, for the DNS page, on both panels.
HostingFixture::$mode='signed';
foreach([$customer(),$staffPage('admin.services.view','admin.services.update')] as $html){
    $form=storefrontDom($html)->query('//*[@data-domains-place="ours"]//form')->item(0);
    same(['post',url('/sign-in/'.$hosting->id).'?page=dns','_blank',1],[strtolower((string)$form?->getAttribute('method')),$form?->getAttribute('action'),$form?->getAttribute('target')?:$form?->getElementsByTagName('button')->item(0)?->getAttribute('formtarget'),$form?->getElementsByTagName('button')->length],'dns.control-panel: Our place signs in to the control panel\'s DNS page');
}
HostingFixture::$mode='link';
$saved=$d->fresh()->observation;$newer=$saved;
$newer['sections']['nameservers']=['name'=>$d->domain,'generation'=>$d->authority_generation,'account_fingerprint'=>$d->account_fingerprint,'operation_key'=>'moved-ns','at'=>$clock->now()->format(DATE_ATOM),'facts'=>['nameservers'=>['ns1.moved.example.net','ns2.moved.example.net']]];
$d->fresh()->update(['observation'=>$newer]);same($beside=[['other',true],['ours',false],['registrar',false]],$step(),'A confirmed move to other nameservers puts the other provider first before the next full read, and active hosting keeps our place');
same([null,['ours',false,['/panel/'.$d->domain]]],[($moved=domainPage($customer())['dns'])['opens'],$moved['places'][1]],'While another provider answers, active hosting still offers its control panel, not in use');
$read=array_column(\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind')['nameservers'];
same([$there=$newer['sections']['nameservers']['facts']['nameservers'],count($there)],[$read['hosts'],$read['count']],'The nameservers row names the ones that answer, not those of the last full read');
$newer['record_failure']=['identity'=>ObservationRecords::identity($d->fresh()),'at'=>$clock->now()->format(DATE_ATOM),'code'=>'read_failed'];
$d->fresh()->update(['observation'=>$newer]);same($beside,$step(),'A failed read keeps the places for the nameservers in use');
$own=$saved;$own['sections']['nameservers']=['operation_key'=>'own-ns','facts'=>['nameservers'=>Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles::of($d->registrar_key)->nameservers]]+$newer['sections']['nameservers'];
$d->fresh()->update(['observation'=>$own]);$atRegistrar=$staffDns();
same([[['registrar',true,[]],['ours',false,[]]],[0]],$named($atRegistrar),'The registrar answers beside active hosting: its place is first with the records in use, ours follows');
same([['registrar',true],['ours',false,[route('domains.domains.show',$d->id).'?edit=nameservers&set=site#edit-nameservers','/panel/'.$d->domain]]],[array_slice(($atHome=domainPage($customer())['dns']['places'])[0],0,2),$atHome[1]],'The customer reads the same two places, with the switch and the control panel on ours');
$own['records']['families']['ds']['records']=[['key_tag'=>'1','algorithm'=>'13','digest_type'=>'2','digest'=>str_repeat('A',64)]];$d->fresh()->update(['observation'=>$own]);
same([['/panel/'.$d->domain],'nameservers'],[($signed=domainPage($customer()))['dns']['places'][1][2],$signed['nameservers']['opens']],'While a DS record would refuse the switch it is not offered, and the editor stays');
$d->fresh()->update(['observation'=>$saved]);
$ds='//*[@data-domains-key="ds"]|//form[contains(@action,"/manage/ds_add")]|//a[contains(@href,"#edit-ds")]';
expect($linked('hosting','/panel/'.$d->domain)->query($ds)->length>0,'Active hosting can enable DNSSEC');
$hosting->update(['status'=>'suspended']);
$before=$warnings;
same(0,$linked('support',$support)->query($ds)->length,'An active plan without a server wins over suspended hosting, leads to support and leaves empty DNSSEC hidden');
same($before,$warnings,'A plan without a server needs no extension lookup');
$basic->update(['status'=>'suspended']);
same(0,$linked('hosting',route('services.show',$hosting->id))->query($ds)->length,'Suspended hosting opens its service and leaves an empty DNSSEC row and its editor hidden');
$suspended=$staffDns();
same([[['ours',true,[]],['registrar',false,[]]],true,false],[$suspended['places'],str_contains($suspended['text'],RecordFamilies::SUSPENDED),str_contains($suspended['text'],$plan->name)],'Hosting suspended: the site in use, and under it that the hosting is suspended');
expect(str_contains($staffDns('admin.services.view','admin.services.update')['places'][0][2][0]??'','/'.$hosting->id.'/'),'Suspended hosting has no control panel, so staff open its service from our line');
$hosting->update(['status'=>'cancelled']);
same(0,$linked('hosting',route('services.show',$basic->id))->query($ds)->length,'A suspended plan without a server still opens its service and leaves empty DNSSEC hidden');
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
$unused=$staffDns();
same([[['other',true,[]],['registrar',false,['view_dns']]],[1]],$named($unused),'A record nobody uses at the registrar is counted under the registrar\'s place, and that line opens the saved copy');
$copy=Livewire\Livewire::actingAs(staffUser([Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW]))->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id])
    ->mountAction(\Filament\Actions\Testing\TestAction::make('view_dns')->schemaComponent('sheet','content'));
same([1,null],[storefrontDom($copy->instance()->getMountedAction()->getModalContent()->render())->query('//tr[@data-read-only]')->length,$copy->instance()->getMountedAction()->getModalSubmitAction()],'The saved copy lists its record and saves nothing');Illuminate\Support\Facades\Auth::setUser($user);
$savedCopy=static function(string $case)use($staffDns,$named):void {
    same([[['other',true,[]],['registrar',false,['view_dns']]],[]],$named($staffDns()),$case);
};
$work=HoldingObservationWork::current($d->fresh());$due=$work->value('due_at');$work->update(['due_at'=>$clock->now()->getTimestamp()-172800]);
$savedCopy('An overdue read shows no count of its own, and the button still opens the saved copy');$work->update(['due_at'=>$due]);
$outside=$d->fresh()->observation;$own=$outside;unset($own['record_hold']);$own['sections']['nameservers']=['operation_key'=>'own-ns-2','at'=>$clock->now()->format(DATE_ATOM),'facts'=>['nameservers'=>Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles::of($d->registrar_key)->nameservers]]+$newer['sections']['nameservers'];
$d->fresh()->update(['observation'=>$own]);$viewed=$staffDns();
same([[['registrar',true,['view_dns']]],[1]],$named($viewed),'Staff who can only view read who answers too');$d->fresh()->update(['observation'=>$outside]);
$failed=$d->fresh()->observation;$failed['record_failure']=['identity'=>ObservationRecords::identity($d->fresh()),'at'=>$clock->now()->format(DATE_ATOM),'code'=>'read_failed'];
$d->fresh()->update(['observation'=>$failed]);$savedCopy('A failed read keeps who answers, and the button still says it opens the saved copy');
$nativeSuccessful=true; echo "NameSilo refresh on outside nameservers passed.\n";
