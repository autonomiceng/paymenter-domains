<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The DNS records page: one record at a time into the lists the registrar takes.
declare(strict_types=1);
$fixtureRegistrars=['enom'];
require __DIR__.'/Support/owner-records.php';
require_once __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth, Cache};
use Paymenter\Extensions\Servers\Domains\Data\{DomainSnapshot, NameserverEvidence, TransferStatus};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationProjection, ObservationSchema};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementForms};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord, OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview, StaffOperations};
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
same(['198.51.100.8'],array_column(array_filter($was,fn($r)=>$r['type']==='A'),'address'),'The changed record has its new value');
same(['  <spaces> & more  '],array_values(array_column(array_filter($was,fn($r)=>$r['type']==='TXT'),'address')),'An untouched text keeps its spaces');same(3,count($was),'No record is lost');same('dns',$last()->action,'SRV is not part of this save');
// While it is being sent nothing else can be changed.
expect(str_contains(implode("\n",$rows()),'198.51.100.8'),'The new value shows while it is being sent');same(0,storefrontDom($dnsOpen(['edit'=>$dnsKey('TXT')])->getContent())->query('//form')->length,'No second form while sending');
$finish();same(4,count($rows()),'The list is whole after the save');
// Saving a record as it was sends nothing.
$before=Operation::count();same(302,$dnsSend(['key'=>$dnsKey('MX'),'record'=>['type'=>'MX','name'=>'','value'=>'mail.example.com','priority'=>'10']])->getStatusCode(),'An unchanged record goes back to the list');same($before,Operation::count(),'An unchanged record sends nothing');
// What people type is fixed quietly; what cannot be fixed stays in the form with its reason beside the field.
$dom=$refused($dnsSend(['record'=>['type'=>'A','name'=>'shop','value'=>'shops.example.com']]),'A name is no address');
same('shops.example.com',$dom->query('//input[@name="record[value]"][@aria-invalid="true"]')->item(0)?->getAttribute('value'),'What was typed stays');
$described=$dom->query('//input[@name="record[value]"]')->item(0)->getAttribute('aria-describedby');expect($dom->query('//*[@id="'.$described.'"]')->length===1,'The reason is tied to its field');
$refused($dnsSend(['record'=>['type'=>'CNAME','name'=>'','value'=>'shop.example.com']]),'A CNAME beside other records is refused');same($before,Operation::count(),'A refused record sends nothing');
// The same record again is refused before anything is queued, also as one pasted line. The form shows the record as it was read.
$dom=$refused($dnsSend(['record'=>['type'=>'MX','name'=>'@','value'=>'10 https://Mail.Example.com/','priority'=>'20']]),'A record the list already has');
same(['mail.example.com','10',$before],[$dom->query('//input[@name="record[value]"][@aria-invalid="true"]')->item(0)?->getAttribute('value'),$dom->query('//input[@name="record[priority]"]')->item(0)?->getAttribute('value'),Operation::count()],'A duplicate stops at its value and sends nothing');
// A refused text comes back as it was typed. Its quotes keep the spaces inside, so correcting only the name saves the same text.
$form=storefrontDom($dnsSend(['record'=>['type'=>'TXT','name'=>'a b','value'=>'"  kept  "']])->getContent());$value=$form->query('//*[@name="record[value]"]')->item(0);
$dnsSend(['record'=>['type'=>'TXT','name'=>'kept','value'=>$value->getAttribute('value')?:$value->textContent]]);same('  kept  ',collect($sent($last()))->firstWhere('name','kept')['address'],'The corrected record keeps its spaces');$finish();
$dnsSend(['key'=>$dnsKey('TXT','  kept  '),'do'=>'delete']);$finish();
// SRV saves in its own list at this registrar, and the page hides that.
$dnsSend(['record'=>['type'=>'SRV','service'=>'_xmpp._udp.chat','protocol'=>'tcp','name'=>'','value'=>'Chat','port'=>'5222','priority'=>'10','weight'=>'5']]);
// The domain page's poll reloads for a change its status read doesn't name, so an SRV change waits under the DNS row's name.
$marks=array_map(static fn($n)=>[$n->getAttribute('data-management-pending'),(int)$n->getAttribute('data-operation')],iterator_to_array(storefrontDom($page())->query('//*[@data-management-pending]')));
$known=(new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->status($post('dns'),$d->id)->getData(true);
same([[['dns',(int)$last()->id]],'srv'],[$marks,$last()->action],'The domain page waits on one row');same([true,$marks[0][1]],[$known['dns']['pending'],$known['dns']['id']],'The status read names the same change');
same(['srv',2],[$last()->action,count($sent($last()))],'The new service joins the saved one');$new=collect($sent($last()))->firstWhere('service','xmpp');
same(['udp','chat','chat.'.$name.'.'],[$new['protocol'],$new['name'],$new['target']],'A whole service name and a short target are filled in');$finish();same(5,count($rows()),'Both services show');
// Without script a new type first shows its own fields. Name and value stay, whatever the kind.
$dom=storefrontDom($dnsSend(['shown'=>'A','record'=>['type'=>'MX','name'=>'shop','value'=>'192.0.2.1']])->getContent());
same(['shop','192.0.2.1','10'],array_map(fn($f)=>$dom->query('//input[@name="record['.$f.']"]')->item(0)?->getAttribute('value'),['name','value','priority']),'The form for the new type');
// Delete asks first, also without script, and takes only its record.
$key=$dnsKey('MX');$dom=storefrontDom($dnsOpen(['edit'=>$key,'delete'=>'1'])->getContent());same(1,$dom->query('//dialog[@open]//input[@name="do"][@value="delete"]')->length,'The question is open');
$dnsSend(['key'=>$key,'do'=>'delete']);same(['A','TXT'],collect($sent($last()))->pluck('type')->sort()->values()->all(),'Only the record asked for goes');$finish();
$before=Operation::count();same(302,$dnsSend(['key'=>$key,'do'=>'delete'])->getStatusCode(),'A record already gone needs no save');same($before,Operation::count(),'Nothing is sent for it');
// A list that changed since the page opened is not written over; the form comes back on the list as it is now.
$digest=$dnsOpen()->getOriginalContent()->getData()['page']->digest;$key=$dnsKey('A');
$dnsSend(['record'=>['type'=>'TXT','name'=>'new','value'=>'later']]);$finish();$before=Operation::count();
$answer=$dnsSend(['key'=>$key,'digest'=>$digest,'record'=>['type'=>'A','name'=>'','value'=>'198.51.100.9']]);$dom=$refused($answer,'A list that changed meanwhile refuses the save');same([true,false],[isset($answer->getOriginalContent()->getData()['form']['said']),isset($answer->getOriginalContent()->getData()['form']['failed'])],'The refusal is ours, not the registrar\'s');same($before,Operation::count(),'Nothing is sent over a newer list');
same(['198.51.100.9',1],[$dom->query('//input[@name="record[value]"]')->item(0)?->getAttribute('value'),$dom->query('//form//*[@role="alert"]')->length],'The form keeps what was typed and says so');
// Also when the record to delete has another value by now: the page says that nothing was deleted, without a form for a record that is gone.
$answer=$dnsSend(['key'=>str_repeat('0',16),'digest'=>$digest,'do'=>'delete']);$dom=$refused($answer,'A delete from an older list is refused');
same([1,0,$before],[$dom->query('//*[@role="alert"]')->length,$dom->query('//form')->length,Operation::count()],'It says so on the list');
// The list can become unreadable while a form is open. The domain page then says that nothing was saved.
$known=$d->fresh()->observation;$without=static function(string $kind)use(&$d,&$known):void{$unread=$known;unset($unread['records']['families'][$kind]);$d->fresh()->update(['observation'=>$unread]);};
$digest=$dnsOpen()->getOriginalContent()->getData()['page']->digest;$without('dns');$answer=$dnsSend(['digest'=>$digest,'record'=>['type'=>'TXT','name'=>'gone','value'=>'typed']]);
same([302,route('domains.domains.show',$d->id),true,$before],[$answer->getStatusCode(),$answer->headers->get('Location'),$session->get('errors')?->has('owner_action'),Operation::count()],'A save without a list is refused on the domain page');$session->forget('errors');
// A list of services this registrar did not give is not an empty one.
$way=static function()use($page,&$d){return storefrontDom($page())->query('//li[@id="dns"][.//a[contains(@href,"/domains/'.$d->id.'/dns")]]');};
// How many records the DNS row of the domain page names.
$names=static fn(string $text)=>preg_match('/\d+/',$text,$n)?(int)$n[0]:null;
$without('srv');$list=$dnsOpen()->getOriginalContent()->getData()['page'];same([true,false],[$list->partial,isset($list->types(null)['SRV'])],'The page knows the list is not whole');
$short=$names($way()->item(0)->textContent);$d->fresh()->update(['observation'=>$known]);same([null,true],[$short,$names($way()->item(0)->textContent)>0],'The domain page gives a total only of a whole list');
same(false,$dnsOpen()->getOriginalContent()->getData()['page']->partial,'A list that was read is whole, also without services');
// A form opened before a staff edit waits until that edit is finished. Nothing is written, no request goes away and no record is lost.
$manager=staffUser(['admin.domains.view','admin.domains.manage']);$lists=static fn()=>[collect($state->dns)->pluck('type')->sort()->values()->all(),count($state->srv)];
$staffSave=static function(string $value)use(&$d,$owners,$management,$ports,$manager):Operation {
    $section=$owners->present($d->fresh())->management['dns'];$records=array_map(static fn($row,$i)=>DnsRecord::row($row)+['_source'=>(string)$i],$section['records'],array_keys($section['records']));
    foreach($records as &$record){if($record['type']==='A'){$record['value']=$value;}}unset($record);
    return (new ManagementForms($management,$ports))->submit($manager,$d->fresh(),'dns',['records'=>$records,'preimage_digest'=>$section['digest'],'confirmed'=>'1'],bin2hex(random_bytes(32)));
};
foreach([false,true] as $sentAlready){
    $digest=$dnsOpen()->getOriginalContent()->getData()['page']->digest;$key=$dnsKey('A');$had=$lists();$value=$sentAlready?'198.51.100.1':'198.51.100.2';$waiting=$staffSave($value);
    if($sentAlready){$state->afterWrite=static function()use($state){$state->fault='GetHosts';};same('uncertain',$management->run($waiting->id,$driver)->state,'The staff edit is sent and not confirmed');Cache::flush();}
    $now=[Operation::count(),$waiting->fresh()->state,$waiting->fresh()->safe_code];$calls=count($state->calls);
    foreach([['record'=>['type'=>'TXT','name'=>'open','value'=>'typed']],['key'=>$key,'record'=>['type'=>'A','name'=>'','value'=>'198.51.100.9']],['key'=>$key,'do'=>'delete']] as $in){
        $answer=$dnsSend($in+['digest'=>$digest]);$dom=$refused($answer,'An open form waits for the staff edit');$form=$answer->getOriginalContent()->getData()['form'];
        same([$in['key']??null,$in['record']['value']??'198.51.100.8',OwnerRecords::WAITS],[$form['key'],$form['row']['value'],$form['said']],'It keeps its record and says why');
        same(1,$dom->query('//form//*[@name="record[value]"]')->length,'The form is on the page');
    }
    try{$staffSave('198.51.100.9');expect(false,'A second staff save waits too');}catch(DomainException $error){same(DomainManagement::PRIOR_UNRESOLVED,$error->getMessage(),'A second staff save waits too');}
    same($now,[Operation::count(),$waiting->fresh()->state,$waiting->fresh()->safe_code],'No request is made or closed');same($calls,count($state->calls),'Nothing goes to the registrar');
    $state->fault='';Cache::flush();same('succeeded',($sentAlready?$management->reconcile($waiting->id,$driver):$management->run($waiting->id,$driver))->state,'The staff edit finishes');Cache::flush();
    same([$had,$value],[$lists(),collect($state->dns)->firstWhere('type','A')['address']],'Every record is still there');
    if(!$sentAlready){$staffSave('198.51.100.8');$finish();}
}
$key=$dnsKey('A');
// A save the registrar refuses brings its record back in the form.
$dnsSend(['key'=>$key,'record'=>['type'=>'A','name'=>'','value'=>'198.51.100.9']]);$op=$last();
$state->fault='refused';Cache::flush();$management->run($op->id,$driver);$op->refresh();$state->fault='';
same('rejected',$op->state,'The registrar refuses the save');
$dom=storefrontDom($dnsOpen(['sent'=>$op->id])->getContent());same('198.51.100.9',$dom->query('//input[@name="record[value]"]')->item(0)?->getAttribute('value'),'The record comes back in the form');
same(0,storefrontDom($dnsOpen()->getContent())->query('//form')->length,'Cancel leaves the list');
$form=static fn(array $query)=>$dnsOpen($query)->getOriginalContent()->getData()['form'];
$dnsSend(['key'=>$dnsKey('TXT'),'do'=>'delete']);$op=$last();$state->fault='refused';Cache::flush();$management->run($op->id,$driver);$state->fault='';
same(['delete',$form(['sent'=>$op->id])['key']],[$form(['sent'=>$op->id])['failed'],$dnsKey('TXT')],'A record the registrar kept is not called unsaved');
// Only a refusal is the registrar's. A save that was never sent, and one staff closed without an answer, say so.
$at=$clock->now();$dnsSend(['record'=>['type'=>'TXT','name'=>'never','value'=>'sent']]);$op=$last();$state->fault='GetHosts';
for($round=0;$round<8&&$op->fresh()->state!=='rejected';$round++){$clock->instant=$clock->now()->modify('+16 minutes');Cache::flush();$management->run($op->id,$driver);}$state->fault='';
same(['management_preparation_failed','unsent','sent'],[$op->fresh()->safe_code,$form(['sent'=>$op->id])['failed'],$form(['sent'=>$op->id])['row']['value']],'A save that was never sent is not called refused');
$clock->instant=$at;Cache::flush();$dnsSend(['record'=>['type'=>'TXT','name'=>'no','value'=>'answer']]);$op=$last();$state->afterWrite=static function()use($state){$state->fault='GetHosts';};
same('uncertain',$management->run($op->id,$driver)->state,'The save was sent and has no answer');$state->fault='';$state->dns=array_values(array_filter($state->dns,static fn($r)=>$r['name']!=='no'));
$closer=staffUser(['admin.domains.view','admin.domains.manage',StaffOperationReview::permission('mark_failed')]);
$close=static function(Operation $op)use($closer,$clock,$user):void{
    Auth::setUser($closer);(new StaffOperations($clock))->run($closer,$op->domain_id,$op->id,'mark_failed',StaffOperationReview::ticket($closer->id,$op->domain_id,$op->id,'mark_failed',StaffOperationReview::stamp($op->fresh(),$op->domain->fresh()),$clock),'Registrar support found no change');Auth::setUser($user);
};
$close($op);
same('unconfirmed',$form(['sent'=>$op->id])['failed']??null,'A save staff closed is not called refused');
// Another customer's domain does not exist for this one.
$other=commerceUser();$before=Operation::count();
foreach([fn()=>$dnsSend(['record'=>['type'=>'A','name'=>'x','value'=>'198.51.100.9']],$other),function()use($dns,$other,$session,$d){$r=Illuminate\Http\Request::create('/');$r->setUserResolver(fn()=>$other);$r->setLaravelSession($session);$dns->show($r,$d->id);}] as $try){
    try{$try();expect(false,'Another customer is refused');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}
}
same($before,Operation::count(),'Nothing is sent for another customer');
// On other nameservers the registrar still keeps a list. It is edited the same way, and used only after the switch.
$theirs=['ns1.customer.example','ns2.customer.example'];$evidence=NameserverEvidence::observed($theirs,'enom_getdns',$clock->now());
[$d,$driver]=$holding(placeholderComFixtureName('record-switch-placeholder.com'),$evidence);
$state->dns=[['name'=>'@','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10]];$state->srv=[];$state->ds=[['algorithm'=>13,'digest_type'=>2,'key_tag'=>27578,'digest'=>str_repeat('A',64)]];
same('refreshed',$observer->run($d->id),'Records are read on other nameservers too');Cache::flush();$saved=static fn()=>$dnsOpen()->getOriginalContent()->getData()['page']->saved;
$dnsSend(['record'=>['type'=>'A','name'=>'www','value'=>'198.51.100.4']]);$finish();same(2,count($rows()),'A record is saved for later');same($theirs,$state->ns,'Saving a record leaves the nameservers');
// The domain page leads here, and both panels count what is saved apart from what answers.
$viewer=staffUser(['admin.domains.view']);$staff=static function()use(&$d,$viewer,$user):array{Auth::setUser($viewer);try{return DomainDecisions::for($d->fresh())['DNS records'];}finally{Auth::setUser($user);}};
$kept=static fn()=>\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::owner($owners->present($d->fresh()),\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::read($d->fresh(),$clock->now()))->management['dns']['idle'];
$row=domainPage($page())['dns'];same([null,[['other',true,[]],['registrar',false,[route('domains.domains.dns',$d->id)]]],[2]],[$row['opens'],$row['places'],$row['counts']],'The DNS records row names the other provider as in use, then the registrar with its saved records and their page');
same([2,2,route('domains.domains.dns',$d->id)],[$staff()['saved'],$kept()['count'],$kept()['url']],'Both panels count the same records');
$notice=domainPage($dnsOpen()->getContent())['notice'];same([false,true,[]],[$saved()['ours'],$notice['blocked'],$notice['links']],'The page says another provider answers, and its one step waits for the DS record');
$known=$d->fresh()->observation;$without('srv');same([null,null],[$kept()['count'],$names($staff()['value'])],'Neither panel counts them while the SRV list is unread');$d->fresh()->update(['observation'=>$known]);
// owner-record-errors-test.php has the same rule in the ordinary nameserver form, staff-domain-record-edits-test.php in the staff form.
$switch=static function(string $why)use($dnsSend,$refused,$rows,$saved):void{
    $before=Operation::count();$count=count($rows());$refused($dnsSend(['do'=>'switch']),$why);
    same([$before,$count,false],[Operation::count(),count($rows()),$saved()['ready']],'Nothing is offered or sent: '.$why);
};
$known=$d->fresh()->observation;$unread=$known;unset($unread['records']['families']['ds']);$d->fresh()->update(['observation'=>$unread]);same('unread',$saved()['state'],'Nobody read DNSSEC yet');$switch('DNSSEC was never read');$d->fresh()->update(['observation'=>$known]);

same('ds',$saved()['state'],'The page says what to remove first');same(0,storefrontDom($dnsOpen(['switch'=>'1'])->getContent())->query('//dialog')->length,'No question while a DS record is there');$switch('A DS record blocks the switch');
Cache::flush();same('succeeded',$management->run($submit($d,$driver,'ds_delete',['ds'=>$ds])->id,$driver)->state,'The DS record is removed');Cache::flush();
$opens=$clock->now()->modify('+1 day')->getTimestamp();$clock->instant=$clock->now()->modify('+23 hours');same(['wait',$opens],[$saved()['state'],$saved()['wait']->getTimestamp()],'The page says from when');$switch('Less than a day after the DS record went');
$clock->instant=$clock->now()->modify('+61 minutes');same(1,storefrontDom($dnsOpen(['switch'=>'1'])->getContent())->query('//form[input[@name="do"][@value="switch"]]//dialog[@open]//button[@name="confirmed"]')->length,'After a day the question opens');
same([route('domains.domains.dns',$d->id).'?switch=1#confirm-nameservers'],domainPage($dnsOpen()->getContent())['notice']['links'],'The notice opens the question');
$refused($dnsSend(['do'=>'switch','digest'=>str_repeat('a',64)]),'Another list than the one asked about');
// Another change holds the registrar: the page has no Add record, and says once what it waits for.
$lock=$submit($d,$driver,'lock',['locked'=>false]);$state->apply=false;Cache::flush();same('uncertain',$management->run($lock->id,$driver)->state,'The lock change has no answer yet');$dom=storefrontDom($dnsOpen()->getContent());
same([false,1],[$dnsOpen()->getOriginalContent()->getData()['page']->editable,$dom->query('//*[@data-management-waiting]')->length],'The saved list says why it is closed');
$state->apply=true;$state->locked=false;Cache::flush();same('succeeded',$management->reconcile($lock->id,$driver)->state,'The lock change finishes');Cache::flush();same(0,storefrontDom($dnsOpen()->getContent())->query('//*[@data-management-waiting]')->length,'Then nothing waits');
$later=$dnsOpen()->getOriginalContent()->getData()['page'];
$response=$dnsSend(['do'=>'switch']);$op=$last();same(['nameservers',302],[$op->action,$response->getStatusCode()],'The switch is sent');
// Once it may have been sent, nobody knows which nameservers answer: the page has only the words of the domain page.
$moved=static fn()=>($to=$dnsOpen()->getOriginalContent()->getData()['page']->moving)&&isset($to['new'])?[$to['now'],$to['new'],$to['free']]:null;
$waits=static function()use($dnsOpen,$dns,$owners,$post,$d):bool{
    $words=(new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->status($post('nameservers'),$d->id)->getData(true)['nameservers']['text'];
    $said=storefrontDom($dnsOpen()->getContent())->query('//*[@data-management-pending="nameservers"]/..')->item(0);return trim((string)$said?->textContent)===$words;
};
same([true,null],[$waits(),$moved()],'The page waits, and the nameservers in use are still known');
// Until the change ends nobody knows whether a saved record would go live, so the page offers no add, edit or delete and a record sent anyway is refused before it is queued.
$key=$dnsKey('A');
$held=static function(string $why)use($dnsOpen,$dnsSend,$key,$refused,$management,$ports,$user,&$d):void{
    $before=Operation::count();$shown=$dnsOpen(['edit'=>$key,'delete'=>'1']);$page=$shown->getOriginalContent()->getData()['page'];$record=['type'=>'A','name'=>'late','value'=>'198.51.100.5'];
    $offered=storefrontDom($shown->getContent())->query('//a[contains(@href,"add=1") or contains(@href,"edit=")] | //input[@name="record[value]"] | //dialog[@open]')->length;
    same([false,0],[$page->editable,$offered],'No add, edit or delete: '.$why);
    $answer=$dnsSend(['digest'=>$page->digest,'record'=>$record]);$dom=$refused($answer,'A new record: '.$why);$refused($dnsSend(['digest'=>$page->digest,'key'=>$key,'do'=>'delete']),'A delete: '.$why);
    // The refused form names the nameserver change, keeps what was typed and has no Save to try again with. A form already open that changes its type says the same, and offers no Delete either.
    $typed=$dnsSend(['digest'=>$page->digest,'key'=>$key,'shown'=>'A','record'=>['type'=>'MX']+$record]);
    foreach(['A refused save'=>[$answer,$dom],'A new type'=>[$typed,storefrontDom($typed->getContent())]] as $what=>[$form,$dom]){
        same([OwnerRecords::MOVING,'late','198.51.100.5',0],[$form->getOriginalContent()->getData()['form']['said']??null,...array_map(fn($f)=>$dom->query('//input[@name="record['.$f.']"]')->item(0)?->getAttribute('value'),['name','value']),
            $dom->query('//*[@data-dns-record]//button[@type="submit"] | //*[@data-dns-record]//a[contains(@href,"delete=1")] | //*[@data-dns-record]//dialog')->length],$what.' waits for the nameserver change: '.$why);
    }
    foreach([$record,['type'=>'SRV','service'=>'_xmpp','protocol'=>'tcp','name'=>'','value'=>'chat.example.com','port'=>'5222','priority'=>'10','weight'=>'5']] as $row){
        [$action,$input]=$page->change(null,$row);
        try{(new ManagementForms($management,$ports))->submit($user,$d->fresh(),$action,$input+['confirmed'=>'1'],bin2hex(random_bytes(32)));$said=null;}catch(Throwable $error){$said=$error->getMessage();}
        same(DomainManagement::PRIOR_UNRESOLVED,$said,'The '.$action.' list is refused: '.$why);
    }
    same($before,Operation::count(),'Nothing is queued: '.$why);
};
$held('a switch waits');
$state->fault='refused';Cache::flush();$management->run($op->id,$driver);$state->fault='';Cache::flush();same('failed',$dnsOpen(['sent'=>$op->id])->getOriginalContent()->getData()['page']->saved['state'],'A refused switch says so');
// One staff closed without the registrar's answer may have been made, so the page doesn't say it wasn't.
$dnsSend(['do'=>'switch']);$op=$last();$state->apply=false;Cache::flush();same('uncertain',$management->run($op->id,$driver)->state,'This switch has no answer');$close($op);$state->apply=true;Cache::flush();
same('unconfirmed',$dnsOpen(['sent'=>$op->id])->getOriginalContent()->getData()['page']->saved['state'],'A switch staff closed is not called unmade');
// The nameserver editor's registrar choice, without script: the first post shows this registrar's own nameservers, and confirming them sends the same switch.
$ours=array_map(static fn($i)=>'dns'.$i.'.name-services.com',range(1,5));$before=Operation::count();$ask=$post('nameservers',['set'=>'registrar']);$asked=$controller->manage($ask,$d->id,'nameservers');
$controller->manage($post('nameservers',['set'=>'registrar','nameservers'=>implode("\n",$ours)]),$d->id,'nameservers');
same([422,implode("\n",$ours),$before+1,['nameservers'=>[],'use_default'=>true]],[$asked->getStatusCode(),$ask->input('nameservers'),Operation::count(),$last()->payload],'The registrar choice asks first, then sends this registrar\'s own nameservers');
$state->apply=false;Cache::flush();same('uncertain',$management->run($last()->id,$driver)->state,'The switch was sent and has no answer yet');
same([[$theirs,$ours,true],0],[$moved(),storefrontDom($dnsOpen(['switch'=>'1'])->getContent())->query('//dialog[@open]')->length],'The old nameservers are only the previous ones, and no second switch is offered');$held('a switch is on its way');
// A sync that already reads the new ones leaves no previous nameservers to name, in both directions.
$synced=static function(array $to,string $why)use($clock,&$d,$moved):void{
    ObservationProjection::save($d->fresh(),new DomainSnapshot(AccountBindings::binding(Account::where('server_id',$d->server_id)->sole()),$d->domain,true,nameservers:NameserverEvidence::observed($to,'enom_getdns',$clock->now())),TransferStatus::Unknown,$clock->now());
    same([],$moved()[0],$why);
};
$synced(['dns1.name-services.com','dns2.name-services.com'],'The registrar’s own nameservers are already there');
$state->apply=true;$state->ns=['dns1.name-services.com','dns2.name-services.com'];Cache::flush();same('succeeded',$management->reconcile($last()->id,$driver)->state,'The switch is confirmed');same(null,$saved(),'The records are in use');expect($state->ns!==$theirs,'The registrar answers now');same(2,count($rows()),'With the same records');same(null,$staff()['saved'],'Staff see them in use');
// A form opened while the records were only saved doesn't write them now that they answer, for the customer or for staff, also after a new type.
$before=Operation::count();$key=$dnsKey('A');$typed=['digest'=>$later->digest,'record'=>['type'=>'A','name'=>'later','value'=>'198.51.100.7']];
$says=static function(array $in,string $why)use($dnsSend,$refused){$answer=$dnsSend($in);$refused($answer,$why);return $answer->getOriginalContent()->getData()['form']['said'];};
same([OwnerRecords::NOW_LIVE,OwnerRecords::NOW_LIVE,OwnerRecords::KEPT],array_map(static fn($in)=>$says($in+['live'=>'0'],'A form for the saved list'),[$typed,['key'=>$key]+$typed,['key'=>$key,'digest'=>$later->digest,'do'=>'delete']]),'A save hears that the records came into use');
$live=$dnsOpen()->getOriginalContent()->getData()['page']->digest;
$form=storefrontDom($dnsSend(['shown'=>'TXT','live'=>'0']+$typed)->getContent());same([$later->digest,'0'],array_map(static fn($name)=>$form->query('//input[@name="'.$name.'"]')->item(0)?->getAttribute('value'),['digest','live']),'A new type keeps the list the form was opened on');
try{[$action,$input]=$later->change(null,$typed['record']);(new ManagementForms($management,$ports))->submit($manager,$d->fresh(),$action,$input+['confirmed'=>'1'],bin2hex(random_bytes(32)));expect(false,'Staff are refused too');}
catch(DomainException $error){same(ManagementForms::RECORDS_REQUIRED,$error->getMessage(),'Staff are refused too');}
same($before,Operation::count(),'Nothing prepared for later is sent');
$submit($d,$driver,'nameservers',['nameservers'=>$theirs]);$state->apply=false;Cache::flush();same('uncertain',$management->run($last()->id,$driver)->state,'A change away has no answer yet');same([true,[$state->ns,$theirs,false]],[$waits(),$moved()],'Nor does the page say the records are in use');
$synced(array_reverse($theirs),'The new nameservers are already there');
$state->apply=true;$state->ns=$theirs;Cache::flush();same('succeeded',$management->reconcile($last()->id,$driver)->state,'The change away is confirmed');
same(OwnerRecords::NOT_LIVE,$says(['digest'=>$live,'live'=>'1','record'=>$typed['record']],'A form for the live list'),'A save hears that the records went out of use');
$before=Operation::count();$open=$dnsOpen()->getOriginalContent()->getData()['page']->editable;$dnsSend(['record'=>['type'=>'A','name'=>'late','value'=>'198.51.100.5']]);
same([true,$before+1],[$open,Operation::count()],'Once the change ended, records can be added again');$finish();
// The registrar takes 50 records over all types. A full list can still be changed.
$state->dns=array_map(fn($i)=>['name'=>'h'.$i,'type'=>'A','address'=>'192.0.2.1','mx_pref'=>10],range(1,49));$state->srv=[['service'=>'sip','protocol'=>'tcp','priority'=>10,'weight'=>5,'port'=>5060,'target'=>'sip.example.com.','host_id'=>1]];
Cache::flush();same('refreshed',$observer->run($d->id),'A full list is read');$before=Operation::count();
$refused($dnsSend(['record'=>['type'=>'A','name'=>'more','value'=>'198.51.100.4']]),'Record 51 is refused');same($before,Operation::count(),'Nothing is sent for it');
$dnsSend(['key'=>$dnsKey('A'),'record'=>['type'=>'A','name'=>'h1','value'=>'198.51.100.4']]);same($before+1,Operation::count(),'A record in a full list can change');
$nativeSuccessful=true;echo "DNS records page: edit, add, delete, a changed list, a refused save, another customer and the switch passed.\n";
