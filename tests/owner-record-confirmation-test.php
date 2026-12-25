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
$d->fresh()->update(['observation'=>$known]);
// Another customer's domain does not exist for this one.
$other=commerceUser();$before=Operation::count();
foreach([fn()=>$dnsSend(['record'=>['type'=>'A','name'=>'x','value'=>'198.51.100.9']],$other),function()use($dns,$other,$session,$d){$r=Illuminate\Http\Request::create('/');$r->setUserResolver(fn()=>$other);$r->setLaravelSession($session);$dns->show($r,$d->id);}] as $try){
    try{$try();expect(false,'Another customer is refused');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}
}
same($before,Operation::count(),'Nothing is sent for another customer');
$nativeSuccessful=true;echo "DNS records page: edit, add, delete, a changed list and another customer passed.\n";
