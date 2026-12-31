<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The DNS records page: one record at a time into the lists the registrar takes.
declare(strict_types=1);
$fixtureRegistrars=['enom'];
require __DIR__.'/Support/owner-records.php';
require_once __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Data\{DomainSnapshot, NameserverEvidence, TransferStatus};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationProjection, ObservationRecords, ObservationSchema};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms;
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord, OwnerRecords};
[$d,$driver]=$holding(placeholderComFixtureName('record-confirmation-placeholder.com'));storefrontViews();$name=$d->domain;
$state->dns=[['name'=>'@','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10],['name'=>'@','type'=>'TXT','address'=>'  <spaces> & more  ','mx_pref'=>10],['name'=>'@','type'=>'MX','address'=>'mail.example.com.','mx_pref'=>10]];
$state->srv=[['service'=>'sip','protocol'=>'tcp','priority'=>10,'weight'=>5,'port'=>5060,'target'=>'sip.example.com.']];
ObservationSchema::install();$observer=new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports);
same('refreshed',$observer->run($d->id),'Complete initial record inventory');
$last=static function()use(&$d){return $d->operations()->orderByDesc('id')->firstOrFail();};
$finish=static function()use($last,$management,&$driver):void{Cache::flush();$op=$management->run($last()->id,$driver);same('succeeded',$op->state,'The save completes: '.$op->safe_code);Cache::flush();};
$sent=static fn($op)=>$op->payload['records'];
$rows=static fn(array $query=[])=>array_map(fn($node)=>trim(preg_replace('/\s+/u',' ',$node->textContent)),iterator_to_array(storefrontDom($dnsOpen($query)->getContent())->query('//*[@role="row"][position()>1]')));
$refused=static function($response,string $why):DOMXPath{
    same(422,$response->getStatusCode(),$why);$cache=$response->headers->get('Cache-Control');expect(str_contains($cache,'no-store')&&str_contains($cache,'private'),'A refused form is private');
    return storefrontDom($response->getContent());
};
// Every type is in one list, by whole name. A page load sends nothing.
same(false,isset($dnsOpen(['add'=>1])->getOriginalContent()->getData()['page']->types(null)['CAA']),'Enom offers no CAA record');
$io=count($state->calls);$html=$dnsOpen()->getContent();same(4,count($rows()),'SRV is in the list with the others');same($io,count($state->calls),'Opening the page asks the registrar nothing');
expect(str_contains(implode("\n",$rows()),'_sip._tcp.'.$name)&&!str_contains(implode("\n",$rows()),'@'),'Names are whole');expect(str_contains($html,'&lt;spaces&gt;'),'A text is escaped');
// One changed record leaves the others as the registrar has them.
$was=$sent(tap($d,fn()=>$dnsSend(['key'=>$dnsKey('A'),'record'=>['type'=>'A','name'=>'','value'=>' 198.51.100.8 ']]))->operations()->orderByDesc('id')->first());
same(['198.51.100.8'],array_column(array_filter($was,fn($r)=>$r['type']==='A'),'address'),'dns.change: The changed record has its new value');
same(['  <spaces> & more  '],array_values(array_column(array_filter($was,fn($r)=>$r['type']==='TXT'),'address')),'An untouched text keeps its spaces');same(3,count($was),'No record is lost');same('dns',$last()->action,'SRV is not part of this save');
// While it is being sent nothing else can be changed.
expect(str_contains(implode("\n",$rows()),'198.51.100.8'),'The new value shows while it is being sent');same(0,storefrontDom($dnsOpen(['edit'=>$dnsKey('TXT')])->getContent())->query('//form')->length,'No second form while sending');
$sending=storefrontDom($dnsOpen()->getContent());$why=$sending->evaluate('string(//header//a[@aria-disabled="true"]/@aria-describedby)');expect($why!==''&&trim($sending->evaluate('string(//*[@id="'.$why.'"])'))!=='','Add record is off while sending and points at its reason');
$finish();same(4,count($rows()),'The list is whole after the save');
// Saving a record as it was sends nothing.
$before=Operation::count();same(302,$dnsSend(['key'=>$dnsKey('MX'),'record'=>['type'=>'MX','name'=>'','value'=>'mail.example.com','priority'=>'10']])->getStatusCode(),'An unchanged record goes back to the list');same($before,Operation::count(),'An unchanged record sends nothing');
// What people type is fixed quietly; what cannot be fixed stays in the form with its reason beside the field.
$dom=$refused($dnsSend(['record'=>['type'=>'A','name'=>'shop','value'=>'shops.example.com']]),'A name is no address');
same('shops.example.com',$dom->query('//input[@name="record[value]"][@aria-invalid="true"]')->item(0)?->getAttribute('value'),'dns.refused: What was typed stays');
$described=$dom->query('//input[@name="record[value]"]')->item(0)->getAttribute('aria-describedby');expect($dom->query('//*[@id="'.$described.'"]')->length===1,'The reason is tied to its field');
$refused($dnsSend(['record'=>['type'=>'CNAME','name'=>'','value'=>'shop.example.com']]),'A CNAME beside other records is refused');same($before,Operation::count(),'A refused record sends nothing');
// The same record again is refused before anything is queued, also as one pasted line. The form shows the record as it was read.
$dom=$refused($dnsSend(['record'=>['type'=>'MX','name'=>'@','value'=>'10 https://Mail.Example.com/','priority'=>'20']]),'A record the list already has');
same(['mail.example.com','10',$before],[$dom->query('//input[@name="record[value]"][@aria-invalid="true"]')->item(0)?->getAttribute('value'),$dom->query('//input[@name="record[priority]"]')->item(0)?->getAttribute('value'),Operation::count()],'A duplicate stops at its value and sends nothing');
// A refused text comes back as it was typed. Its quotes keep the spaces inside, so correcting only the name saves the same text.
$form=storefrontDom($dnsSend(['record'=>['type'=>'TXT','name'=>'a b','value'=>'"  kept  "']])->getContent());$value=$form->query('//*[@name="record[value]"]')->item(0);
$dnsSend(['record'=>['type'=>'TXT','name'=>'kept','value'=>$value->getAttribute('value')?:$value->textContent]]);same('  kept  ',collect($sent($last()))->firstWhere('name','kept')['address'],'dns.add: The corrected record keeps its spaces');$finish();
$dnsSend(['key'=>$dnsKey('TXT','  kept  '),'do'=>'delete']);$finish();
// SRV saves in its own list at this registrar, and the page hides that.
$dnsSend(['record'=>['type'=>'SRV','service'=>'_xmpp._udp.chat','protocol'=>'tcp','name'=>'','value'=>'Chat','port'=>'5222','priority'=>'10','weight'=>'5']]);
// The domain page's poll reloads for a change its status read doesn't name, so an SRV change waits under the DNS row's name.
$marks=array_map(static fn($n)=>[$n->getAttribute('data-management-pending'),(int)$n->getAttribute('data-operation')],iterator_to_array(storefrontDom($page())->query('//*[@data-management-pending]')));
$known=(new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->status($post('dns'),$d->id)->getData(true);
same([[['dns',(int)$last()->id]],'srv'],[$marks,$last()->action],'The domain page waits on one row');same([true,$marks[0][1]],[$known['dns']['pending'],$known['dns']['id']],'The status read names the same change');
same(['srv',2],[$last()->action,count($sent($last()))],'dns.srv: The new service joins the saved one');$new=collect($sent($last()))->firstWhere('service','xmpp');
same(['udp','chat','chat.'.$name.'.'],[$new['protocol'],$new['name'],$new['target']],'A whole service name and a short target are filled in');$finish();same(5,count($rows()),'Both services show');
// Without script a new type first shows its own fields. Name and value stay, whatever the kind.
$dom=storefrontDom($dnsSend(['shown'=>'A','record'=>['type'=>'MX','name'=>'shop','value'=>'192.0.2.1']])->getContent());
same(['shop','192.0.2.1','10'],array_map(fn($f)=>$dom->query('//input[@name="record['.$f.']"]')->item(0)?->getAttribute('value'),['name','value','priority']),'The form for the new type');
// Delete asks first, also without script, and takes only its record.
$key=$dnsKey('MX');$dom=storefrontDom($dnsOpen(['edit'=>$key,'delete'=>'1'])->getContent());same(1,$dom->query('//dialog[@open]//input[@name="do"][@value="delete"]')->length,'The question is open');
$dnsSend(['key'=>$key,'do'=>'delete']);same(['A','TXT'],collect($sent($last()))->pluck('type')->sort()->values()->all(),'dns.delete: Only the record asked for goes');$finish();
$before=Operation::count();same(302,$dnsSend(['key'=>$key,'do'=>'delete'])->getStatusCode(),'A record already gone needs no save');same($before,Operation::count(),'Nothing is sent for it');
// A list that changed since the page opened is not written over; the form comes back on the list as it is now.
$digest=$dnsOpen()->getOriginalContent()->getData()['page']->digest;$key=$dnsKey('A');
$dnsSend(['record'=>['type'=>'TXT','name'=>'new','value'=>'later']]);$finish();$before=Operation::count();
$answer=$dnsSend(['key'=>$key,'digest'=>$digest,'record'=>['type'=>'A','name'=>'','value'=>'198.51.100.9']]);$dom=$refused($answer,'A list that changed meanwhile refuses the save');same([true,false],[isset($answer->getOriginalContent()->getData()['form']['said']),isset($answer->getOriginalContent()->getData()['form']['failed'])],'The refusal is ours, not the registrar\'s');same($before,Operation::count(),'dns.stale: Nothing is sent over a newer list');
same(['198.51.100.9',1],[$dom->query('//input[@name="record[value]"]')->item(0)?->getAttribute('value'),$dom->query('//form//*[@role="alert"]')->length],'The form keeps what was typed and says so');
// Also when the record to delete has another value by now: the page says that nothing was deleted, without a form for a record that is gone.
$answer=$dnsSend(['key'=>str_repeat('0',16),'digest'=>$digest,'do'=>'delete']);$dom=$refused($answer,'A delete from an older list is refused');
same([1,0,$before],[$dom->query('//*[@role="alert"]')->length,$dom->query('//form')->length,Operation::count()],'It says so on the list');
// The list can become unreadable while a form is open. The domain page then says that nothing was saved.
$known=$d->fresh()->observation;$without=static function(string $kind)use(&$d,&$known):void{$unread=$known;unset($unread['records']['families'][$kind]);$d->fresh()->update(['observation'=>$unread]);};
$digest=$dnsOpen()->getOriginalContent()->getData()['page']->digest;$without('dns');$answer=$dnsSend(['digest'=>$digest,'record'=>['type'=>'TXT','name'=>'gone','value'=>'typed']]);
same([302,route('domains.domains.show',$d->id),true,$before],[$answer->getStatusCode(),$answer->headers->get('Location'),$session->get('errors')?->has('owner_action'),Operation::count()],'A save without a list is refused on the domain page');$session->forget('errors');
$d->fresh()->update(['observation'=>$known]);
// Another customer's domain does not exist for this one.
$other=commerceUser();$before=Operation::count();
foreach([fn()=>$dnsSend(['record'=>['type'=>'A','name'=>'x','value'=>'198.51.100.9']],$other),function()use($dns,$other,$session,$d){$r=Illuminate\Http\Request::create('/');$r->setUserResolver(fn()=>$other);$r->setLaravelSession($session);$dns->show($r,$d->id);}] as $try){
    try{$try();expect(false,'Another customer is refused');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}
}
same($before,Operation::count(),'Nothing is sent for another customer');
// A form opened before a staff edit whose reply was lost waits for it: nothing is written, sent or closed, and no record is lost.
$manager=staffUser(['admin.domains.view','admin.domains.manage']);$lists=static fn()=>[collect($state->dns)->pluck('type')->sort()->values()->all(),count($state->srv)];
$staffSave=static function(string $value)use(&$d,$owners,$management,$ports,$manager):Operation {
    $section=$owners->present($d->fresh())->management['dns'];$records=array_map(static fn($row,$i)=>DnsRecord::row($row)+['_source'=>(string)$i],$section['records'],array_keys($section['records']));
    foreach($records as &$record){if($record['type']==='A'){$record['value']=$value;}}unset($record);
    return (new ManagementForms($management,$ports))->submit($manager,$d->fresh(),'dns',['records'=>$records,'preimage_digest'=>$section['digest'],'confirmed'=>'1'],bin2hex(random_bytes(32)));
};
Cache::flush();$digest=$dnsOpen()->getOriginalContent()->getData()['page']->digest;$key=$dnsKey('A');$had=$lists();$waiting=$staffSave('198.51.100.1');
$state->afterWrite=static function()use($state){$state->fault='GetHosts';};same('uncertain',$management->run($waiting->id,$driver)->state,'The staff edit is sent and not confirmed');Cache::flush();
$now=[Operation::count(),$waiting->fresh()->state,$waiting->fresh()->safe_code];$calls=count($state->calls);
$answer=$dnsSend(['key'=>$key,'digest'=>$digest,'record'=>['type'=>'A','name'=>'','value'=>'198.51.100.9']]);$refused($answer,'An open form waits for the staff edit');
same(OwnerRecords::WAITS,$answer->getOriginalContent()->getData()['form']['said'],'The form says it waits for the staff edit');
same([$now,$calls],[[Operation::count(),$waiting->fresh()->state,$waiting->fresh()->safe_code],count($state->calls)],'No request is made or closed, and nothing goes to the registrar');
$state->fault='';Cache::flush();same('succeeded',$management->reconcile($waiting->id,$driver)->state,'The staff edit finishes');Cache::flush();
same([$had,'198.51.100.1'],[$lists(),collect($state->dns)->firstWhere('type','A')['address']],'Every record is still there, with the staff value');
$theirs=['ns1.customer.example','ns2.customer.example'];
app()->instance(DomainObservation::class,$observer);
// The saved lists on other nameservers: one cold open, a form at each link, then the save and its two page loads.
[$d,$driver]=$holding(placeholderComFixtureName('saved-editor-placeholder.com'),NameserverEvidence::observed($theirs,'enom_getdns',$clock->now()));
$state->dns=[['name'=>'@','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10]];$state->srv=[];
$trace=[];$measure=static function(string $step,Closure $run)use(&$trace,$state){
    $state->calls=[];$start=hrtime(true);$result=$run();
    $trace[$step]=array_column($state->calls,0);
    echo 'Saved DNS '.$step.' '.round((hrtime(true)-$start)/1e6,1).' ms '.json_encode($trace[$step]).PHP_EOL;
    return $result;
};
$check=static fn(array $query=[])=>$dnsOpen(['check'=>1]+$query);
$cold=$measure('open',$dnsOpen);
same([], $trace['open'],'The first page opens before any registrar request');
same([200,false,[]],[$cold->getStatusCode(),$cold->getOriginalContent()->getData()['page']->editable,$cold->getOriginalContent()->getData()['page']->list],'No blank list can be edited before the first read');
$list=$measure('check',fn()=>$check()->getOriginalContent()->getData()['page']);
$add=$measure('add',fn()=>$dnsOpen(['add'=>1])->getOriginalContent()->getData()['form']);
$edit=$measure('edit',fn()=>$dnsOpen(['edit'=>$list->list[0]['key']])->getOriginalContent()->getData()['form']);
same([null,'192.0.2.1'],[$add['key'],$edit['row']['value']],'Add and Edit open on the saved records');
$measure('post',fn()=>$dnsSend(['live'=>'0','digest'=>$list->digest,'record'=>['type'=>'A','name'=>'shop','value'=>'198.51.100.20']]));
$after=['sent'=>$last()->id];
$measure('pending',fn()=>$dnsOpen($after)->getContent());
$poll=$measure('poll',fn()=>(new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->status($post('dns'),$d->id)->getData(true));
same(true,$poll['dns']['pending'],'The local status check finds the pending save');
$measure('save',$finish);
$confirmed=$measure('reload',fn()=>$dnsOpen($after)->getOriginalContent()->getData()['page']);
same(['','shop'],array_column(array_column($confirmed->list,'row'),'name'),'The reload includes the confirmed addition');
same(['open'=>[],'check'=>['GetDomainInfo','GetHosts','GetDomainSRVHosts'],'add'=>[],'edit'=>[],'post'=>[],'pending'=>[],'poll'=>[],
    'save'=>['GetDomainInfo','GetHosts','SetHosts','GetDomainInfo','GetHosts'],'reload'=>[]],$trace,'One inventory read per edit session. Only the save checks and replaces the list');
// Neither a bookmark for the latest save nor the time of that save can extend the sibling's life.
$srvRecord=['service'=>'sip','protocol'=>'tcp','priority'=>10,'weight'=>5,'port'=>5060,'target'=>'sip.example.com.'];
$state->srv=[$srvRecord];$clock->instant=$clock->now()->modify('+5 minutes');
$long=$check()->getOriginalContent()->getData()['page'];
$clock->instant=$clock->now()->modify('+6 minutes');$state->srv[0]['port']=5070;
$dnsSend(['live'=>'0','digest'=>$long->digest,'record'=>['type'=>'A','name'=>'later','value'=>'198.51.100.21']]);$finish();
$after=['sent'=>$last()->id];$state->calls=[];$stale=$dnsOpen($after)->getOriginalContent()->getData()['page'];
same([[],'5060'],[array_column($state->calls,0),collect($stale->list)->firstWhere('row.type','SRV')['row']['port']],'An expired list opens immediately with the last read');
$long=$check($after)->getOriginalContent()->getData()['page'];
same([['GetDomainInfo','GetHosts','GetDomainSRVHosts'],'5070'],[array_column($state->calls,0),collect($long->list)->firstWhere('row.type','SRV')['row']['port']],'A DNS save cannot bring back an expired SRV list');
$state->fault='GetDomainInfo';Cache::flush();
same(302,$dnsOpen(['switch'=>1])->getStatusCode(),'A total failure never falls back to the previous lists');
$state->fault='';$state->calls=[];Cache::flush();$check($after);
same(['GetDomainInfo','GetHosts','GetDomainSRVHosts'],array_column($state->calls,0),'A previous save link cannot bypass a later failed read');
ObservationRecords::failPrimary($d->fresh(),$clock->now());
$state->fault='GetDomainInfo';$state->calls=[];Cache::flush();
$failed=$check($after)->getOriginalContent()->getData();
same([false,[],['GetDomainInfo']],[$failed['page']->editable,$failed['page']->list,array_column($state->calls,0)],'A later ownership failure bars reuse even with a recent save id');
// A form opened while the records were only saved, on other nameservers, is not applied once they answer: not by the customer, not by staff.
[$d,$driver]=$holding(placeholderComFixtureName('record-switch-placeholder.com'),NameserverEvidence::observed($theirs,'enom_getdns',$clock->now()));
$state->dns=[['name'=>'@','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10]];$state->srv=[];$state->ds=[];
same('refreshed',$observer->run($d->id),'Records are read on other nameservers too');Cache::flush();
$check();$state->calls=[];
$clock->instant=$clock->now()->modify('+299 seconds');
same([1,[]],[count($dnsOpen()->getOriginalContent()->getData()['page']->list),array_column($state->calls,0)],'A recent complete observation opens without another read');
$clock->instant=$clock->now()->modify('+1 second');
$state->dns[]=['name'=>'old','type'=>'MX','address'=>'mail','mx_pref'=>20];
$editing=$dnsOpen(['edit'=>$dnsKey('A')])->getOriginalContent()->getData();
same([[],'192.0.2.1'],[array_column($state->calls,0),$editing['form']['row']['value']],'An edit opens from the last read while a check is due');
$opened=$check()->getOriginalContent()->getData()['page'];
same([['GetDomainInfo','GetHosts','GetDomainSRVHosts'],2],[array_column($state->calls,0),count($opened->list)],'Opening the saved records reads the whole list, including an old mail target');
$before=Operation::count();
$refused($dnsSend(['live'=>'0','key'=>$editing['form']['key'],'digest'=>$editing['page']->digest,'record'=>['type'=>'A','name'=>'','value'=>'198.51.100.9']]),'A draft opened before the check still carries the old list');
same($before,Operation::count(),'A change found by the background read prevents the stale save');
$clock->instant=$clock->now()->modify('+5 minutes');
$state->dns[]=['name'=>'legacy','type'=>'OLD','address'=>'saved & private','mx_pref'=>10];
Cache::flush();$response=$check();$opened=$response->getOriginalContent()->getData()['page'];
$removals=storefrontDom($response->getContent())->query('//details[.//input[@value="remove_unsupported"]]//li');
same(['OLD legacy.'.$d->domain,'MX old.'.$d->domain],array_map(fn($item)=>trim($item->textContent),iterator_to_array($removals)),'The removal form names exactly the affected records');
same(['MX','OLD'],collect($opened->list)->pluck('row')->where('unsupported',true)->pluck('type')->sort()->values()->all(),'Unknown types and invalid targets are individually identified');
$before=Operation::count();
$refused($dnsSend(['digest'=>$opened->digest,'record'=>['type'=>'A','name'=>'www','value'=>'198.51.100.20']]),'Other edits cannot discard unsupported records');
same($before,Operation::count(),'No implicit removal');
$hostsBefore=$state->dns;
$service=['type'=>'SRV','service'=>'chat','protocol'=>'tcp','name'=>'','priority'=>'1','weight'=>'2','port'=>'5222','value'=>'chat.example.com'];
$add=$dnsOpen(['add'=>1])->getOriginalContent()->getData();
same(['SRV'],array_keys($add['page']->types(null)),'Only the separate SRV list accepts new records');
same('SRV',$add['form']['row']['type'],'Add opens the SRV form');
$dnsSend(['digest'=>$add['page']->digest,'record'=>$service]);$finish();
$edit=$dnsOpen(['edit'=>$dnsKey('SRV')])->getOriginalContent()->getData();
$dnsSend(['digest'=>$edit['page']->digest,'key'=>$edit['form']['key'],'record'=>['port'=>'5223']+$service]);$finish();
same([$hostsBefore,[5223]],[$state->dns,array_column($state->srv,'port')],'Adding and editing SRV leaves unsupported hosts intact');
$dnsSend(['do'=>'remove_unsupported']);$finish();
same(['A'],array_column($state->dns,'type'),'Explicit removal preserves every supported record');
$clock->instant=$clock->now()->modify('+5 minutes');
$state->fault='GetDomainSRVHosts';Cache::flush();
$hosts=$check();
same(200,$hosts->getStatusCode(),'The saved hosts list still opens when SRV is unread');
$hosts=$hosts->getOriginalContent()->getData()['page'];
expect($hosts->editable && !isset($hosts->types(null)['SRV']),'Only hosts can be edited without a complete SRV list');
$state->fault='GetHosts';Cache::flush();
$services=$check();
same(200,$services->getStatusCode(),'The saved SRV list still opens when hosts are unread');
$services=$services->getOriginalContent()->getData()['page'];
same(['SRV'],array_keys($services->types(null)),'A failed hosts read offers only SRV');
$dnsSend(['live'=>'0','digest'=>$services->digest,'record'=>['type'=>'SRV','service'=>'sip','protocol'=>'tcp','name'=>'','priority'=>'1','weight'=>'2','port'=>'5060','value'=>'sip.example.com']]);$finish();
same([1,2],[count($state->dns),count($state->srv)],'Saving SRV preserves unread hosts');
$state->calls=[];$savedSrv=$check(['sent'=>$last()->id])->getOriginalContent()->getData()['page'];
same([['GetDomainInfo','GetHosts','GetDomainSRVHosts'],true,3],[array_column($state->calls,0),$savedSrv->hostsUnread(),count($savedSrv->list)],'The saved SRV list still shows unread hosts when the next read is partial');
$state->fault='GetDomainInfo';Cache::flush();
$failed=$check()->getOriginalContent()->getData();
same([true,false,false,3],[$failed['readFailed'],$failed['page']->editable,$failed['page']->saved['ready'],count($failed['page']->list)],'A failed check keeps the last rows without authorizing edits or a switch');
same([],array_filter(array_column($failed['page']->list,'action')),'Historical rows cannot be edited');
same(3,count($dnsOpen()->getOriginalContent()->getData()['page']->list),'The next open still shows the last records');
$state->fault='';Cache::flush();$observation->nameservers=$theirs;$observer->run($d->id);
$history=$dnsOpen()->getOriginalContent()->getData()['page'];
same([3,false],[count($history->list),$history->editable],'A routine read that skips dormant lists retains their history without enabling edits');
$state->fault='GetDomainSRVHosts';Cache::flush();$check();
$dnsSend(['live'=>'0','record'=>['type'=>'A','name'=>'shop','value'=>'198.51.100.20']]);$finish();
same([$theirs,['@','shop']],[$state->ns,array_column($state->dns,'name')],'dns.prepare: Customer adds a record before switching nameservers');
$state->fault='';Cache::flush();
$later=$check()->getOriginalContent()->getData()['page'];$typed=['digest'=>$later->digest,'live'=>'0','record'=>['type'=>'A','name'=>'later','value'=>'198.51.100.7']];
$ours=['dns1.name-services.com','dns2.name-services.com'];$state->ns=$ours;
ObservationProjection::save($d->fresh(),new DomainSnapshot(AccountBindings::binding(Account::where('server_id',$d->server_id)->sole()),$d->domain,true,nameservers:NameserverEvidence::observed($ours,'enom_getdns',$clock->now())),TransferStatus::Unknown,$clock->now());
$before=Operation::count();$answer=$dnsSend($typed);$refused($answer,'A form for the saved list');
same(OwnerRecords::NOW_LIVE,$answer->getOriginalContent()->getData()['form']['said'],'The form hears that the records came into use');
try{[$action,$input]=$later->change(null,$typed['record']);(new ManagementForms($management,$ports))->submit($manager,$d->fresh(),$action,$input+['confirmed'=>'1'],bin2hex(random_bytes(32)));expect(false,'Staff are refused too');}
catch(DomainException $error){same(ManagementForms::RECORDS_REQUIRED,$error->getMessage(),'Staff are refused too');}
same($before,Operation::count(),'Nothing prepared for the saved list is sent');
// The switch is a deliberate review. Read the lists on the way in and compare again before queueing it.
[$d,$driver]=$holding(placeholderComFixtureName('saved-review-placeholder.com'),NameserverEvidence::observed($theirs,'enom_getdns',$clock->now()));
$observation->nameservers=$state->ns=$theirs;
$state->dns=[['name'=>'@','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10]];
Cache::flush();$observer->run($d->id);Cache::flush();$open=$check();
$inventory=['GetDomainInfo','GetHosts','GetDomainSRVHosts'];
$controller->manage($post('nameservers',['nameservers'=>"ns1.third.example\nns2.third.example"]),$d->id,'nameservers');$finish();
$state->calls=[];$open=$check();
same($inventory,array_column($state->calls,0),'Different outside nameservers invalidate the last read, even in the same second');
same(1,storefrontDom($open->getContent())->query('//a[contains(@href,"?switch=1") and not(@data-dialog-open)]')->length,'The switch link requests the current list even with script');
$question=static fn()=>$dnsOpen(['switch'=>1]);
$state->calls=[];$review=$question()->getOriginalContent()->getData();
same([$inventory,'ask'],[array_column($state->calls,0),$review['switch']],'Opening the switch asks for both lists even when just read');
$state->srv=[$srvRecord];$state->calls=[];$before=Operation::count();
$change=static fn($review)=>$dnsSend(['do'=>'switch','digest'=>$review['page']->digest,'confirmed'=>'1']);
$answer=$change($review);$new=$answer->getOriginalContent()->getData();
same([422,$before,$inventory,2],[$answer->getStatusCode(),Operation::count(),array_column($state->calls,0),count($new['page']->list)],'An outside SRV edit stops the switch and shows the changed list');
$notice=storefrontDom($answer->getContent())->query('//*[@data-piece="notice"]');
same([1,true],[$notice->length,str_contains($notice->item(0)->textContent,OwnerRecords::SWITCH_CHANGED)],'The customer must review the new records before another switch');
$review=$question()->getOriginalContent()->getData();$state->fault='GetDomainSRVHosts';Cache::flush();
$answer=$change($review);
same([422,true,$before],[$answer->getStatusCode(),$answer->getOriginalContent()->getData()['page']->partial,Operation::count()],'A partial confirmation cannot activate unchecked records');
$state->fault='';Cache::flush();$review=$question()->getOriginalContent()->getData();$state->calls=[];
same([302,'nameservers',$inventory],[$change($review)->getStatusCode(),$last()->action,array_column($state->calls,0)],'Only matching lists queue the nameserver change');
// A separate domain keeps the stale preimage hold independent from the switch above.
[$d,$driver]=$holding(placeholderComFixtureName('saved-stale-placeholder.com'),NameserverEvidence::observed($theirs,'enom_getdns',$clock->now()));
$check();$state->calls=[];$dnsSend(['live'=>'0','record'=>['type'=>'A','name'=>'blog','value'=>'192.0.2.31']]);
$state->dns[]=['name'=>'new','type'=>'TXT','address'=>'other changes','mx_pref'=>10];
Cache::flush();$state->calls=[];$management->run($last()->id,$driver);
expect(in_array('GetHosts',array_column($state->calls,0),true)&&!in_array('SetHosts',array_column($state->calls,0),true),'A fresh pre-send read protects a change to the saved list');
Cache::flush();
// An open editor keeps its target even when the next read loses or changes that row.
[$d,$driver]=$holding(placeholderComFixtureName('saved-draft-placeholder.com'),NameserverEvidence::observed($theirs,'enom_getdns',$clock->now()));
$observation->nameservers=$state->ns=$theirs;
$state->dns=[['name'=>'@','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10]];$state->srv=[];
Cache::flush();$observer->run($d->id);$check();
$key=$dnsKey('A');$before=Operation::count();
$draft=static function($response) {
    $dom=storefrontDom($response->getContent());$fields=[];
    foreach ($dom->query('//*[@data-dns-record]/form/input[@type="hidden"]') as $field) { $fields[$field->getAttribute('name')]=$field->getAttribute('value'); }
    return $fields;
};
$typed=$draft($dnsOpen(['edit'=>$key]))+['record'=>['type'=>'A','name'=>'new-name','value'=>'203.0.113.10']];
$clock->instant=$clock->now()->modify('+6 minutes');$state->fault='GetDomainInfo';Cache::flush();$check();
$answer=$dnsSend($typed);
$dom=$refused($answer,'An unread list keeps the editor on this page');
same([$key,'203.0.113.10',$before],[$draft($answer)['key'],$dom->evaluate('string(//*[@id="record-value"]/@value)'),Operation::count()],'A failed check keeps the target and the typed address');
$state->fault='';Cache::flush();
$recovered=$dnsSend(['do'=>'check']+$typed);
same([200,$key,'new-name',$before],[$recovered->getStatusCode(),$draft($recovered)['key'],$recovered->getOriginalContent()->getData()['form']['row']['name'],Operation::count()],'Checking again on request preserves the draft without saving it');
// The routine observation does not read saved lists. A link from an older tab must survive that gap.
$observer->run($d->id);
foreach ([['add'=>'1'],['edit'=>$key]] as $query) {
    $url=storefrontDom($dnsOpen($query)->getContent())->evaluate('string(//*[@data-dns-check]/@data-dns-check)');
    parse_str((string)parse_url($url,PHP_URL_QUERY),$params);
    same(['check'=>'1']+$query,$params,'The first background read remembers the requested editor');
    $state->fault='GetDomainInfo';Cache::flush();
    $failure=storefrontDom($dnsOpen($params)->getContent());
    $retry=$failure->evaluate('string(//*[@data-dns-failure]/a/@href)');
    parse_str((string)parse_url($retry,PHP_URL_QUERY),$again);
    same($query,$again,'A failed first check keeps the requested editor on the retry link');
    $state->fault='';Cache::flush();$state->calls=[];
    $url=storefrontDom($dnsOpen($again)->getContent())->evaluate('string(//*[@data-dns-check]/@data-dns-check)');
    same([],array_column($state->calls,0),'Trying again opens the frame without a blocking read');
    parse_str((string)parse_url($url,PHP_URL_QUERY),$params);
    $opened=$dnsOpen($params)->getOriginalContent()->getData();
    same([true,$query['edit']??null,$inventory],[isset($opened['form']),$opened['form']['key']??null,array_column($state->calls,0)],'One check recovers the requested editor from an older tab');
    if (isset($query['add'])) { $observer->run($d->id); }
}
$clock->instant=$clock->now()->modify('+6 minutes');$state->dns[0]['address']='198.51.100.42';Cache::flush();$check();
$answer=$dnsSend($typed);$dom=$refused($answer,'A changed record refuses a stale edit');
same([$key,'203.0.113.10',true],[$draft($answer)['key'],$dom->evaluate('string(//*[@id="record-value"]/@value)'),str_contains($dom->evaluate('string(//*[@data-dns-record])'),'198.51.100.42')],'The editor shows the current address beside the draft even after a rename');
$again=$draft($answer)+['record'=>$typed['record']];
$refused($dnsSend($again),'A repeated Save cannot add a changed record');
$changedType=$dnsSend(['record'=>['type'=>'TXT','name'=>'new-name','value'=>'draft']]+$again);
same($key,$draft($changedType)['key'],'Changing type keeps the original edit target');
$legacy=$typed;unset($legacy['set']);
$older=$dnsSend($legacy);$dom=$refused($older,'An older editor without the original set must reload');
same([$key,0],[$draft($older)['key'],$dom->query('//*[@data-dns-record]/form//button[@type="submit"]')->length],'An unresolved old key cannot turn into an addition');
$clock->instant=$clock->now()->modify('+6 minutes');$state->dns=[];Cache::flush();$check();
$gone=$dnsSend($typed);$dom=$refused($gone,'The original has been removed');
same([$key,0,$before],[$draft($gone)['key'],$dom->query('//*[@data-dns-record]/form//button[@type="submit"]')->length,Operation::count()],'A removed record stays an edit and cannot be submitted as new');
// Review applies to exactly the displayed list. Even the explicit button must not replace a second, newer value.
$clock->instant=$clock->now()->modify('+6 minutes');$state->dns=[['name'=>'@','type'=>'A','address'=>'198.51.100.66','mx_pref'=>10]];Cache::flush();$check();
$domKey=$answer->getOriginalContent()->getData()['page']->list[0]['key'];
$review=$dnsSend(['replace'=>$domKey]+$again);
$dom=$refused($review,'A second change requires a new review');
$replace=$dom->evaluate('string(//*[@data-dns-record]//button[@name="replace"]/@value)');
same([$before,true],[Operation::count(),$replace!=='' && $replace!==$domKey],'Only the current row is offered for replacement');
$dnsSend(['replace'=>$replace,'record'=>$typed['record']]+$draft($review));$finish();
same([['new-name'],['203.0.113.10']],[array_column($state->dns,'name'),array_column($state->dns,'address')],'An explicit replacement changes one row without adding a second answer');
$nativeSuccessful=true;echo "DNS records page: edit, add, delete, a changed list and another customer passed.\n";
