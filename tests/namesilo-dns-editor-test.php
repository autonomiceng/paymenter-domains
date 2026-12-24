<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic shared DNS editor coverage.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-dns-form.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Cache};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController,OwnerActionController};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\DnsSequence;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationProjection, ObservationSchema};
use Paymenter\Extensions\Servers\Domains\Presentation\{DsState, RecordFamilies};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ObservationReader;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\OwnerSetup;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementForms, ManagementProgress, OwnerFormValidation, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
// A middle change that used its five unsent tries keeps the editor after a settings change, and a fresh save finishes the rest.
$caa['address']='1:future:ca.example.com';
$setup('dns-form',[$a,$txt,$caa,$srv]);
$seed=$submit($d,$driver,'dns',['records'=>[$a,$txt,$cname,$savedSrv]]);Cache::flush();
same('succeeded',$management->run($seed->id,$driver)->state,'Synthetic seed save completes');
$restoreSeed=nativeRegistrarCheckpoint($clock,$wire,$ms);
$rows=$form();$rows[0]['value']='192.0.2.5';$rows[1]['value']='v=spf1 a -all';$rows[]=['type'=>'A','name'=>'mail','value'=>'192.0.2.6'];$post($rows);$op=$latest();
$steps=$d->operations()->where('action','dns')->where('id','<=',$op->id)->orderByDesc('id')->limit(3)->get()->reverse()->values();
Cache::flush();$management->run($op->id,$driver);same('succeeded',$steps[0]->fresh()->state,'The first change is confirmed');$wire->fault='missing';
for($round=0;$round<8&&$steps[1]->fresh()->state!=='rejected';$round++){
    $clock->instant=$clock->now()->modify('+16 minutes');Cache::flush();$management->run($op->id,$driver);
    if ($round === 0) { expect((new OwnedDomainController($owners))->status($request(),$d->id)->getData(true)['dns']['pending'], 'A recoverable DNS step keeps the editor pending during automatic retries'); }
}
same(['rejected','management_preparation_failed','queued'],[$steps[1]->fresh()->state,$steps[1]->fresh()->safe_code,$op->fresh()->state],'The middle change stops after five unsent tries');
$wire->fault='';\App\Models\Server::findOrFail($d->server_id)->settings()->create(['key'=>'synthetic_revision','value'=>'changed']);Cache::flush();
$told=ManagementProgress::for($d->fresh())['dns'];$want=$told['words'];preg_match_all('/\d+/',$told['text'],$numbers);same([(string)$op->id,'1','3'],array_slice($numbers[0],0,3),'Staff read the request number and counts');expect(!str_contains($want,(string)$op->id),'The customer reads what happened, without the number');
$row=(new OwnedDomainController($owners))->status($request(),$d->id)->getData(true)['dns']??null;same([$want,false],[$row['text']??null,$row['pending']??null],'Owner polling says the rest was not sent and frees the row');
$dom=$page();same($want,$text($dom->query('//li[@id="dns"]//*[@role="status"]')->item(0)),'The owner page says the same and how to retry');same(0,$dom->query('//li[@id="dns"]//*[@data-management-pending]')->length,'The unsent request does not hold the row');
same(1,$dom->query('//li[@id="dns"]//a[@href="'.route('domains.domains.dns',$d->id).'"]')->length,'The owner can open the DNS records');
$wire->writes=[];$rows=$form();$at=fn($type)=>array_search($type,array_column($rows,'type'),true);
same('192.0.2.5',$rows[$at('A')]['value'],'The editor shows the confirmed change');$rows[$at('TXT')]['value']='v=spf1 a -all';$rows[]=['type'=>'A','name'=>'mail','value'=>'192.0.2.6'];$post($rows);$fresh=$latest();
expect($fresh->id!==$op->id,'A fresh save replaces the unsent request');same('management_retired',$op->fresh()->safe_code,'The old request is closed');
for($i=0;$i<3&&$fresh->fresh()->state!=='succeeded';$i++){Cache::flush();$management->run($fresh->id,$driver);}
same('succeeded',$fresh->fresh()->state,'The fresh request completes');same(['dnsUpdateRecord','dnsAddRecord'],$wire->writes,'Only the remaining changes are sent');
// A saved CAA outside the choices stays readable without a form.
$restoreSeed();$d=$d->fresh();$wire->writes=[];
same([['A','','192.0.2.1'],['TXT','','v=spf1 -all'],['SRV','','sip.example.com'],['CNAME','www','example.net']],array_map(fn($row)=>[$row['type'],$row['name'],$row['value']],$form()),'Every record we write is on the form');
$unusual=collect($dnsOpen()->getOriginalContent()->getData()['page']->list)->firstWhere('row.type','CAA');
same([null,'1','future','ca.example.com'],[$unusual['action'],$unusual['row']['flags'],$unusual['row']['tag'],$unusual['row']['value']],'Unusual flags and tags are preserved');
expect(!str_contains(json_encode($section()),'original')&&!str_contains(json_encode($section()),'opaque'),'Provider record IDs stay server-side');
same(5,array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],'count','kind')['dns'],'The row counts every record, read-only ones too');
$shown=$dnsOpen()->getOriginalContent()->getData()['page']->list;same([5,[]],[count($shown),array_filter($shown,static fn($item)=>array_key_exists('ttl',$item['row']))],'The page has every record, and no TTL');
// The form with one record's value changed, by its type.
$edited=function(string $type,string $value)use($form):array{$rows=$form();$rows[array_search($type,array_column($rows,'type'),true)]['value']=$value;return $rows;};
// One edited row changes; every other row, ID and TTL stays.
$rows=$edited('A','192.0.2.2');$post($rows);$op=$latest();
same([],$wire->writes,'The form save only reads');Cache::flush();same('succeeded',$management->run($op->id,$driver)->state,'The edit completes');
same(['dnsUpdateRecord'],$wire->writes,'Only the edited row is written');
$by=fn($type)=>array_values(array_filter($wire->records,fn($r)=>$r['type']===$type))[0]??null;
same([$caa,$srv,$txt],[$by('CAA'),$by('SRV'),$by('TXT')],'Every other record and its TTL stay exactly as they were');
same(['192.0.2.2',300],[$by('A')['address'],$by('A')['ttl']],'The edited row keeps its own TTL');same(7207,$by('CNAME')['ttl'],'An untouched row keeps its TTL');
$count=$d->operations()->count();$refused=static function(array $rows)use($post):void{try{$post($rows);}catch(DomainException){return;}throw new LogicException('Save accepted');};
$refused([...$form(),['type'=>'URL','name'=>'go','value'=>'https://example.com']]);same($count,$d->operations()->count(),'A type this registrar has no record for queues nothing');
$wire->records=array_map(fn($r)=>$r['type']==='TXT'?[...$r,'ttl'=>301]:$r,$wire->records);$rows=$edited('A','192.0.2.3');$refused($rows);
same($count,$d->operations()->count(),'Records changed at the registrar since the last read are not overwritten');same(['dnsUpdateRecord'],$wire->writes,'A stale form sends nothing');
$wire->records=array_map(fn($r)=>$r['type']==='TXT'?$txt:$r,$wire->records);
// Partial progress: the same request number and counts on both pages.
$rows=$edited('A','192.0.2.4');$post(array_filter($rows,fn($row)=>$row['type']!=='CNAME'));$op=$latest();Cache::flush();$management->run($op->id,$driver);
$progress($op,[1,2]);
Cache::flush();same('succeeded',$management->run($op->id,$driver)->state,'The second change completes');
$progress($op,[2]);same(['dnsUpdateRecord','dnsUpdateRecord','dnsDeleteRecord'],$wire->writes,'One write per change');
// Staff save through the same editor and sequence.
$rows=$edited('TXT','v=spf1 mx -all');
$staffPage()->callAction(TestAction::make('edit_dns')->schemaComponent('relationManagerTabs.sheet','content'),['records'=>$rows,'preimage_digest'=>$section()['digest']])->assertNotified(Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::REQUESTED);
$op=$latest();same((int)$staff->id,(int)$op->authorized_by,'The staff save is one request');Cache::flush();$management->run($op->id,$driver);
// Owner and staff progress parity is proven above; the staff request reports through the same polling row.
// A finished change tells the customer no request number, on the page or in the status answer. Staff keep it.
$done=(new OwnedDomainController($owners))->status($request(),$d->id)->getData(true)['dns'];
same([false,0,0,1],[$done['pending'],preg_match('/[#0-9]/',$done['text']),substr_count($text($page()->query('//li[@id="dns"]')->item(0)),'#'),substr_count(ManagementProgress::for($d->fresh())['dns']['text'],'#'.$op->id)],'Only staff read the request number of a finished change');
same($caa,$by('CAA'),'Staff edits keep read-only rows');
// A customer adds a CAA record, changes only its value and deletes the saved row.
$add=$dnsSend(['shown'=>'A','record'=>['type'=>'CAA']])->getOriginalContent()->getData()['form']['row'];
same(['0','issue'],[$add['flags'],$add['tag']],'Default CAA choices');
// Each tag takes only what it can carry, and a refused value goes back to its field with nothing queued.
$count=$d->operations()->count();$caaErrors=fn(string $tag,string $value)=>Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord::errors(['type'=>'CAA','name'=>'','flags'=>'0','tag'=>$tag,'value'=>$value],$d->domain,[]);
foreach(['issue'=>[['letsencrypt.org',';'],['not a certificate authority!','mailto:dns@example.com','','letsencrypt.org; validationmethods=dns-01']],'issuewild'=>[['ca.example.net',';'],['https://example.com/report','localhost']],'iodef'=>[['mailto:dns@example.com','https://example.com/report'],['letsencrypt.org','mailto:nobody',';']]] as $tag=>[$good,$bad]){
    foreach($good as $value){same([],$caaErrors($tag,$value),'A '.$tag.' value: '.$value);}
    foreach($bad as $value){same(['value'],array_keys($caaErrors($tag,$value)),'Not a '.$tag.' value: '.$value);}
}
$back=$dnsSend(['record'=>array_replace($add,['value'=>'not a certificate authority!'])]);
same([422,['value'],$count],[$back->getStatusCode(),array_keys($back->getOriginalContent()->getData()['form']['errors']),$d->operations()->count()],'The customer form refuses it on the field');
$dom=storefrontDom($back->getContent());$help=[];foreach($dom->query('//*[@id=//input[@id="record-value"]/@aria-describedby]/*') as $line){$help[$line->getAttribute('data-caa-hint')]=trim($line->textContent);}
same(['issue'=>$back->getOriginalContent()->getData()['form']['errors']['value'],'iodef'=>Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord::fields('CAA','iodef')['value'][1]],$help,'The refusal stands in for its own tag, and the other tag keeps its hint');
$staffPage()->callAction(TestAction::make('edit_dns')->schemaComponent('relationManagerTabs.sheet','content'),['records'=>[...$form(),['type'=>'CAA','name'=>'','flags'=>'0','tag'=>'issue','value'=>'not a certificate authority!']],'preimage_digest'=>$section()['digest']]);
same($count,$d->operations()->count(),'The staff editor refuses it too');
$record=array_replace($add,['flags'=>'128','tag'=>'iodef','value'=>'mailto:dns@example.com']);
$wire->writes=[];$dnsSend(['record'=>$record]);same('succeeded',$drive()->state,'CAA added');
$key=$dnsKey('CAA',$record['value']);$edit=$dnsOpen(['edit'=>$key])->getOriginalContent()->getData()['form']['row'];
same($record,$edit,'The editor reopens the saved flags, tag and full value');
$edit['value']='mailto:admin@example.com';$dnsSend(['key'=>$key,'record'=>$edit]);same('succeeded',$drive()->state,'CAA edited');
expect(in_array('128:iodef:mailto:admin@example.com',array_column($wire->records,'address'),true),'Changing the value preserves 128');
$rows=$edited('CAA','mailto:staff@example.com');
$staffPage()->callAction(TestAction::make('edit_dns')->schemaComponent('relationManagerTabs.sheet','content'),['records'=>$rows,'preimage_digest'=>$section()['digest']]);
same('succeeded',$drive()->state,'Staff can edit CAA');
expect(in_array('128:iodef:mailto:staff@example.com',array_column($wire->records,'address'),true),'Staff preserve flags and tag');
$dnsSend(['key'=>$dnsKey('CAA','mailto:staff@example.com'),'do'=>'delete']);same('succeeded',$drive()->state,'CAA deleted');
same([['dnsAddRecord','dnsUpdateRecord','dnsUpdateRecord','dnsDeleteRecord'],[$caa]],[$wire->writes,array_values(array_filter($wire->records,fn($r)=>$r['type']==='CAA'))],'Only the chosen CAA changed');
$told=array_slice(domainHistory($d,Reader::Customer,'dns'),0,4);
$change=static fn($e)=>array_map(static fn($r)=>$r===null?null:[$r['type'],$r['flags'],$r['tag'],$r['value']],$e['facts']['records'][0]);$caaRow=static fn($to)=>['CAA','128','iodef',$to];
same([[$caaRow('mailto:staff@example.com'),null],[$caaRow('mailto:admin@example.com'),$caaRow('mailto:staff@example.com')]],array_map(fn($e)=>array_map(fn($r)=>$r===null?null:array_map('strval',$r),$change($e)),array_slice($told,0,2)),'History has each record before and after, newest first');
same([false,true],array_map(fn($e)=>$e['facts']['records'][0][0]===null,array_slice($told,2)),'The first save added a record');
// A valid save that changes a saved row's type sends that row as new, with the registrar default TTL; other rows stay.
$rows=$form();$i=array_search('TXT',array_column($rows,'type'),true);expect($i!==false,'A saved TXT row is on the form');
$others=array_values(array_filter($wire->records,fn($r)=>$r['type']!=='TXT'));$sent=count($wire->writes);$count=$d->operations()->count();
$rows[$i]=[...$rows[$i],'type'=>'A','value'=>'192.0.2.9'];$post($rows);
expect($d->operations()->count()>$count,'The type change is queued');$op=$latest();
for($n=0;$n<5&&$op->fresh()->state!=='succeeded';$n++){Cache::flush();$management->run($op->id,$driver);}
same('succeeded',$op->fresh()->state,'The type change completes');
$writes=array_slice($wire->writes,$sent);sort($writes);same(['dnsAddRecord','dnsDeleteRecord'],$writes,'The old record is removed and the new type is added, not updated in place');
$made=array_values(array_filter($wire->records,fn($r)=>$r['address']==='192.0.2.9'));
same(1,count($made),'One record has the new value');same(['A',DnsSequence::DEFAULT_TTL],[$made[0]['type'],$made[0]['ttl']],'The changed row gets the registrar default TTL, not the saved one');
same(null,$by('TXT'),'The old TXT record is gone');
$sortById=function(array $rs){usort($rs,fn($x,$y)=>strcmp($x['record_id'],$y['record_id']));return $rs;};
same($sortById($others),$sortById(array_values(array_filter($wire->records,fn($r)=>$r['address']!=='192.0.2.9'))),'Every other row keeps its ID and TTL');
// The DNS records page while a save runs, and when only half of it went through: an alias in place of an address is a delete and then an add.
$restoreSeed();$d=$d->fresh();
$seen=function(array $query=[])use($dnsOpen,$text):array{
    $response=$dnsOpen($query);['page'=>$list,'form'=>$back]=$response->getOriginalContent()->getData();$shop=collect($list->list)->filter(fn($item)=>$item['row']['name']==='shop')->values();
    return [$shop->map(fn($item)=>$item['row']['type'])->all(),$text(storefrontDom($response->getContent())->query('//*[@data-management-pending="dns"]')->item(0)),$back?[$back['key'],$back['row'],$back['failed']]:null];
};
$rows=$form();$rows[]=['type'=>'A','name'=>'shop','value'=>'192.0.2.8'];$post($rows);Cache::flush();same('succeeded',$management->run($latest()->id,$driver)->state,'An address for shop');$wire->writes=[];
$response=$dnsSend(['key'=>$dnsKey('A','192.0.2.8'),'record'=>['type'=>'CNAME','name'=>'shop','value'=>'example.net']]);$op=$latest();
same([302,route('domains.domains.dns',[$d->id,'sent'=>$op->id])],[$response->getStatusCode(),$response->headers->get('Location')],'The save goes back to the list');
$words=fn()=>(new OwnedDomainController($owners))->status($request(),$d->id)->getData(true)['dns']['plain'];
same([['CNAME'],$words(),null],$seen(['sent'=>$op->id]),'The new record waits in place of the old one, without the steps of the save');
Cache::flush();$management->run($op->id,$driver);same([['CNAME'],$words(),null],$seen(),'The old record went and the new one still waits');
$stop=function()use(&$op,$wire,$clock,$management,&$driver):void{$wire->fault='missing';for($round=0;$round<8&&$op->fresh()->state!=='rejected';$round++){$clock->instant=$clock->now()->modify('+16 minutes');Cache::flush();$management->run($op->id,$driver);}$wire->fault='';};$stop();
same(['management_preparation_failed',['dnsDeleteRecord']],[$op->fresh()->safe_code,$wire->writes],'The second change was never sent');
same('err',domainHistory($d,Reader::Customer,'dns')[0]['tone'],'A save that stopped half way is not done');
same([[],'',[null,['type'=>'CNAME','name'=>'shop','value'=>'example.net'],'save left']],$seen(['sent'=>$op->id]),'The list is the registrar’s, and the form adds what is missing');
// Another type that can stand beside the old one goes in first. When only the delete is left, the old record is the one that comes back.
$dnsSend(['record'=>['type'=>'A','name'=>'shop','value'=>'192.0.2.8']]);Cache::flush();$management->run($latest()->id,$driver);
$dnsSend(['key'=>$dnsKey('A','192.0.2.8'),'record'=>['type'=>'TXT','name'=>'shop','value'=>'moved']]);$op=$latest();Cache::flush();$management->run($op->id,$driver);$stop();
same([['A','TXT'],'',[$dnsKey('A','192.0.2.8'),['type'=>'A','name'=>'shop','value'=>'192.0.2.8'],'delete left']],$seen(['sent'=>$op->id]),'The new record is in, and the old one waits to be deleted');
// A save of which nothing went through says so, with the same evidence.
$dnsSend(['record'=>['type'=>'A','name'=>'never','value'=>'192.0.2.9']]);$op=$latest();$stop();same('unsent',$dnsOpen(['sent'=>$op->id])->getOriginalContent()->getData()['form']['failed'],'Nothing of it was sent');
// On other nameservers the switch waits for the DS list, whose recorded replies are not the documented ones.
ObservationSchema::install();$observer=new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),observationReader:static fn($b)=>new ObservationReader($b,$dnsExchange,records:true));
$setup('dns-switch',[$a],['ns1.provider.example.net','ns2.provider.example.net']);
$read=function(array $ds)use($wire,$ms,$clock,$observer,&$d):string{$wire->ds=$ds;$clock->instant=$clock->now()->modify('+61 seconds');$ms->route='apibatch';Cache::flush();$result=$observer->run($d->id);$ms->route='api';return $result;};
$switch=function(array $ds)use($read,&$d,$dnsSend):array{
    same('refreshed',$read($ds),'The DS list is read');
    return [$dnsSend(['do'=>'switch'])->getStatusCode(),$d->operations()->where('action','nameservers')->count()];
};
$ds=[['keyTag'=>'27578','algorithm'=>'13','digestType'=>'2','digest'=>str_repeat('a',64)]];same([422,0],$switch($ds),'A DS record blocks the switch');
same(true,DsState::nameserversWait($d->fresh()),'The record itself was read');
$remove=DsState::waitText(true);$dns=domainPage($dnsOpen()->getContent())['dns'];same(['ds',true],[$dns['state'],str_contains($dns['text'],$remove)],'The DNS page names the way out');
// The customer form and the staff form refuse any other nameservers too.
$move=fn(string $host,$who)=>(new ManagementForms($management,$ports))->submit($who,$d->fresh(),'nameservers',['confirmed'=>'1','nameservers'=>"ns1.$host\nns2.$host"],bin2hex(random_bytes(32)));
foreach([$user,$staff]as$who){try{$move('other.example.net',$who);expect(false,'A signed domain moves nowhere');}
    catch(OwnerFormValidation $e){same($remove,$e->messages($d->domain,[],$d->registrar_key)['nameservers'],'The form says why');
        same(DsState::REMOVE_STAFF,(new ReflectionMethod(DomainEditActions::class,'failure'))->invoke(null,$d,'nameservers',[],$e),'Staff can ask the customer to remove the records');}}
// A DS record we have read stays known until a whole list shows it is gone, however little the next read gives.
$bad=['digest'=>'XYZ']+$ds[0];
foreach([[$bad],[$ds[0],$bad]] as $rows){
    $read($rows);same([false,true],[isset(ObservationProjection::sections($d->fresh())['ds']),DsState::nameserversWait($d->fresh())],'A partly read DS list: '.count($rows));}
same($remove,(function()use($move,$user,$d){try{$move('other.example.net',$user);}catch(OwnerFormValidation $e){return $e->messages($d->domain,[],$d->registrar_key)['nameservers'];}})(),'So a partly read list blocks the switch');
same([302,1],$switch([]),'A domain without DS records can switch');
// The nameserver editor's registrar choice, without script, shows this registrar's own nameservers to confirm: the ones the switch above sent.
$own=\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles::of('namesilo')->nameservers;
$choose=static function()use(&$d,$user,$session,$controller):array{
    $r=Request::create('/domains/'.$d->id.'/manage/nameservers','POST',['set'=>'registrar','confirmed'=>'1']);$r->setUserResolver(fn()=>$user);$r->setLaravelSession($session);$r->request->set('_request_key',FormKeys::issue($r,'owner:'.$d->id.':nameservers'));
    return [$controller->manage($r,$d->id,'nameservers')->getStatusCode(),$r->input('nameservers'),$d->operations()->where('action','nameservers')->count()];
};
same([[422,implode("\n",$own),1],['nameservers'=>$own]],[$choose(),$d->operations()->where('action','nameservers')->sole()->payload],'The registrar choice asks first for this registrar\'s own nameservers');
$read([$bad]);same(false,DsState::nameserversWait($d->fresh()),'After a whole list without records, an unread one proves nothing');
$read([$ds[0],$bad]);same(true,DsState::nameserversWait($d->fresh()),'One valid record in a partly read list proves the domain is signed');$read([]);
$op=$move('other.example.net',$staff);same('queued',$op->state,'So can it to any other nameservers');
// A record found after the form was sent ends the request unsent.
$read($ds);
$op=$management->run($op->id,$driver);same('nameservers_ds',$op->safe_code,'It was not sent');
same([true,true],[str_ends_with(ManagementProgress::for($d->fresh())['nameservers']['text'],$remove),str_ends_with(Labels::operationReason($op),DsState::REMOVE_STAFF)],'The stopped request gives each reader their own step');
// DNSSEC on our own page: a record goes in, is read back and comes out as the last one.
$setup('dns-ds',[$a],['ns1.provider.example.net','ns2.provider.example.net']);$read([]);
$dsRow=function()use(&$d,$owners,$request){return domainPage((new OwnedDomainController($owners))->show($request(),$d->id)->render())['ds']['text'];};$saved=fn()=>$owners->present($d->fresh())->management['ds']['records']??null;
$dsSend=function(string $action,array $ds,bool $confirmed=false)use(&$d,$request,$controller){$r=$request();$r->setMethod('POST');
    $r->request->replace(['_request_key'=>FormKeys::issue($r,'owner:'.$d->id.':'.$action),'ds'=>$ds]+($confirmed?['confirmed'=>'1']:[]));return $controller->manage($r,$d->id,$action);};
$dsRun=function()use(&$d,$management,&$driver){$op=$d->operations()->orderByDesc('id')->first();Cache::flush();return $management->run($op->id,$driver);};
$options=static function(string $field)use($page):array{
    $values=[];
    foreach($page()->query('//select[@name="ds['.$field.']"]/option') as $option){
        if(($value=$option->getAttribute('value'))!==''){$values[$value]=$value;}
    }
    sort($values,SORT_NUMERIC);return $values;
};
same([['3','5','7','8','10','12','13','14','15','16'],['1','2','4']],[$options('algorithm'),$options('digest_type')],'The form offers what NameSilo takes');
$key=['key_tag'=>'27578','algorithm'=>'15','digest_type'=>'4','digest'=>str_repeat('b',96)];$tuple=['algorithm'=>15,'digest'=>str_repeat('B',96),'digest_type'=>4,'key_tag'=>27578];
same([422,[]],[$dsSend('ds_add',['algorithm'=>'6']+$key)->getStatusCode(),$wire->writes],'An algorithm NameSilo does not take stays on the form');
$dsSend('ds_add',$key);same('succeeded',$dsRun()->state,'The record is added');same([$tuple],$saved(),'The page shows the record as read back');
same(true,DsState::nameserversWait($d->fresh()),'It blocks a switch of nameservers at once');
// NameSilo refuses the next one. The saved list stays, and the customer reads why and what to do.
$wire->answer=$refusing('dnsSecAddRecord',['code'=>280,'detail'=>'Synthetic registry refusal']);$dsSend('ds_add',['key_tag'=>'1']+$key);$op=$dsRun();$wire->answer=null;
same(['rejected','management_provider_refused',[$tuple]],[$op->state,$op->safe_code,$saved()],'A refused record leaves the saved list as it was');
expect(str_contains($dsRow(),DsState::event($op,$d->fresh())['text'])&&!str_contains($dsRow(),'Synthetic'),'The row says so in our words');
same([422,2],[$dsSend('ds_delete',$key)->getStatusCode(),count($wire->writes)],'Removing the record asks first');
$dsSend('ds_delete',$key,true);same('succeeded',$dsRun()->state,'The last record is removed');same([[],[]],[$saved(),$wire->ds],'The list is empty');
// A TLD whose registry takes public keys.
$wire->ds=[['keyTag'=>'27578','algorithm'=>'15']];$dsSend('ds_add',$key);
same([DsState::KEY_RECORDS,3],[$session->get('errors')?->first('owner_action'),count($wire->writes)],'Key records are left alone, and the customer reads what to do');
// Support moves the domain after the form is submitted. Only the preparation read sees the new host.
$setup('dns-ds-moved',[$a],['ns1.provider.example.net','ns2.provider.example.net']);$read([]);
$dsSend('ds_add',$key);$ms->ns=['NS1.DNSOWL.COM.','ns2.provider.example.net'];
$stopped=$dsRun();
same(['rejected',[]],[$stopped->state,$wire->writes],'No DS add reaches a host that does not sign the zone');
expect(str_contains($dsRow(),DsState::UNSIGNED),'The DNSSEC row explains why the add was stopped');
$nativeSuccessful=true;echo "namesilo-dns-editor-test.php passed\n";
