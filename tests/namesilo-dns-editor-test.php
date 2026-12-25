<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic shared DNS editor coverage.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-dns-form.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\DnsSequence;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationProjection, ObservationSchema};
use Paymenter\Extensions\Servers\Domains\Presentation\{DsState, RecordFamilies};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ObservationReader;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementForms, ManagementProgress, OwnerFormValidation};
// A saved DNS list with CAA, SRV and CNAME rows.
$caa['address']='1:future:ca.example.com';
$setup('dns-form',[$a,$txt,$caa,$srv]);storefrontViews();
$seed=$submit($d,$driver,'dns',['records'=>[$a,$txt,$cname,$savedSrv]]);Cache::flush();
same('succeeded',$management->run($seed->id,$driver)->state,'Synthetic seed save completes');
// A saved CAA outside the choices stays readable without a form.
$d=$d->fresh();$wire->writes=[];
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
$wire->records=array_map(fn($r)=>$r['type']==='TXT'?[...$r,'ttl'=>301]:$r,$wire->records);$rows=$edited('A','192.0.2.3');$refused($rows);
same($count,$d->operations()->count(),'Records changed at the registrar since the last read are not overwritten');same(['dnsUpdateRecord'],$wire->writes,'A stale form sends nothing');
$wire->records=array_map(fn($r)=>$r['type']==='TXT'?$txt:$r,$wire->records);
// Staff save through the same editor and sequence.
$rows=$edited('TXT','v=spf1 mx -all');
$staffPage()->callAction(TestAction::make('edit_dns')->schemaComponent('sheet','content'),['records'=>$rows,'preimage_digest'=>$section()['digest']])->assertNotified(Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::REQUESTED);
$op=$latest();same((int)$staff->id,(int)$op->authorized_by,'The staff save is one request');Cache::flush();$management->run($op->id,$driver);
// Owner and staff progress parity is proven above; the staff request reports through the same polling row.
same($caa,$by('CAA'),'Staff edits keep read-only rows');
// A customer adds a CAA record, changes only its value and deletes the saved row.
$add=$dnsSend(['shown'=>'A','record'=>['type'=>'CAA']])->getOriginalContent()->getData()['form']['row'];
same(['0','issue'],[$add['flags'],$add['tag']],'Default CAA choices');
$record=array_replace($add,['flags'=>'128','tag'=>'iodef','value'=>'mailto:dns@example.com']);
$wire->writes=[];$dnsSend(['record'=>$record]);same('succeeded',$drive()->state,'CAA added');
$key=$dnsKey('CAA',$record['value']);$edit=$dnsOpen(['edit'=>$key])->getOriginalContent()->getData()['form']['row'];
same($record,$edit,'The editor reopens the saved flags, tag and full value');
$edit['value']='mailto:admin@example.com';$dnsSend(['key'=>$key,'record'=>$edit]);same('succeeded',$drive()->state,'CAA edited');
expect(in_array('128:iodef:mailto:admin@example.com',array_column($wire->records,'address'),true),'Changing the value preserves 128');
$dnsSend(['key'=>$dnsKey('CAA','mailto:admin@example.com'),'do'=>'delete']);same('succeeded',$drive()->state,'CAA deleted');
same([['dnsAddRecord','dnsUpdateRecord','dnsDeleteRecord'],[$caa]],[$wire->writes,array_values(array_filter($wire->records,fn($r)=>$r['type']==='CAA'))],'Only the chosen CAA changed');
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
$key=['key_tag'=>'27578','algorithm'=>'15','digest_type'=>'4','digest'=>str_repeat('b',96)];$tuple=['algorithm'=>15,'digest'=>str_repeat('B',96),'digest_type'=>4,'key_tag'=>27578];
$dsSend('ds_add',$key);same('succeeded',$dsRun()->state,'The record is added');same([$tuple],$saved(),'The page shows the record as read back');
same(true,DsState::nameserversWait($d->fresh()),'It blocks a switch of nameservers at once');
// NameSilo refuses the next one. The saved list stays, and the customer reads why and what to do.
$wire->answer=$refusing('dnsSecAddRecord',['code'=>280,'detail'=>'Synthetic registry refusal']);$dsSend('ds_add',['key_tag'=>'1']+$key);$op=$dsRun();$wire->answer=null;
same(['rejected','management_provider_refused',[$tuple]],[$op->state,$op->safe_code,$saved()],'A refused record leaves the saved list as it was');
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
