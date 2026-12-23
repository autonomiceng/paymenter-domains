<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Fixed field errors, no retained private input.
declare(strict_types=1);
require __DIR__.'/Support/owner-records.php';
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
[$d,$driver]=$holding(placeholderComFixtureName('record-errors-placeholder.com'));storefrontViews();
App\Models\Server::findOrFail($d->server_id)->settings()->updateOrCreate(['key'=>'domains_dns_tools'],['value'=>'1']);
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
$observer=new \Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation($readBindings,$clock,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock),$ports);
$observer->run($d->id);
$gone=['records'=>[['name'=>'@','type'=>'A','address'=>'8.8.8.8','_delete'=>'1']],'preimage_digest'=>str_repeat('a',64)];
same([],\Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecordInput::payload('dns',$gone,$d->domain)['records'],'The form can delete every record');
same(422,$controller->manage($post('dns',$gone),$d->id,'dns')->getStatusCode(),'With nothing saved, asking for nothing is refused');
foreach(['dns'=>['records'=>[['name'=>'@','type'=>'A','address'=>'8.8.8.8']],'preimage_digest'=>\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload::digest([])],
    'srv'=>['records'=>[['service'=>'sip','protocol'=>'tcp','priority'=>0,'weight'=>0,'port'=>443,'target'=>'sip.example.com.']],'preimage_digest'=>\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload::digest([],'srv')],
    'glue_add'=>['host'=>'ns1.record-errors-placeholder.com','ip'=>'8.8.8.8']]as$action=>$payload){Illuminate\Support\Facades\Cache::flush();same('succeeded',$management->run($submit($d,$driver,$action,$payload)->id,$driver)->state,'Proven editable state');}
Illuminate\Support\Facades\Cache::flush();same('succeeded',$management->run($submit($d,$driver,'glue_add',['host'=>'ns2.record-errors-placeholder.com','ip'=>'8.8.8.8'])->id,$driver)->state,'Second known host');
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
$observer=new \Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation($readBindings,$clock,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock),$ports);
$observer->run($d->id);
foreach(['dns'=>['records'=>[['name'=>'bad host','type'=>'A','address'=>'secret-invalid-value']],'preimage_digest'=>str_repeat('a',64)],
    'srv'=>['records'=>[['service'=>'_sip','protocol'=>'wrong','priority'=>'999999','weight'=>'-1','port'=>'bad','target'=>'no-dot']],'preimage_digest'=>str_repeat('a',64)],
    'ds_add'=>['ds'=>['key_tag'=>'65536','algorithm'=>'99','digest_type'=>'9','digest'=>'secret-invalid-value']],
    'ds_delete'=>['ds'=>[]], 'glue_add'=>['host'=>'foreign.example.com','ip'=>'127.0.0.1'],
    'glue_update'=>['host'=>'ns1.record-errors-placeholder.com','ip'=>'::ffff:8.8.8.8'], 'glue_delete'=>['host'=>'foreign.example.com'],
    'nameservers'=>['nameservers'=>implode("\n",array_map(fn($i)=>'ns'.$i.'.example.com',range(1,13)))]]as$action=>$payload){
    $payload+=['transfer_code'=>'private-extra-not-for-html','contact'=>['first_name'=>'private-extra-not-for-html'],'profile_id'=>'private-extra-not-for-html'];
    $before=Operation::count();$r=$post($action,$payload);$nonce=$r->request->get('_request_key');$response=$controller->manage($r,$d->id,$action);same($before,Operation::count(),'Invalid '.$action.' queues nothing');
    expect(!str_contains(serialize($session->all()),'secret-invalid-value'),'Submitted values never flashed');
    if($action==='nameservers'){
        // The editor opens once the first registrar read finished, so the page can show the field errors.
        $o=$d->fresh()->observation;$o['records']['last_complete_at']=$clock->now()->format(DATE_ATOM);
        \Paymenter\Extensions\Servers\Domains\Models\Domain::withoutEvents(static fn()=>$d->fresh()->update(['observation'=>$o]));
        $errors=$session->get('errors');app('view')->share('errors',$errors);
        $html=(new \Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($r,$d->id)->render();
    }else{same(422,$response->getStatusCode(),'Direct record retry has 422 status');$html=$response->getContent();}
    $dom=storefrontDom($html);$invalid=$dom->query('//*[@aria-invalid="true"]');
    if(!in_array($action,['ds_delete','glue_delete'],true)){expect($invalid->length>0,'Actual response attaches field errors for '.$action);}
    expect(str_contains($html,in_array($action,['ds_delete','glue_delete'],true)?'Reload the page and try again.':'Check the highlighted fields below.'),'Approved error summary is present');
    expect(!str_contains($html,'private-extra-not-for-html')&&!str_contains(serialize($session->all()),'private-extra-not-for-html'),'Private request extras are never retained');
    if($action!=='nameservers'){expect(!str_contains($html,'value="'.$nonce.'"'),'Direct retry issues fresh intent keys');}
    foreach($invalid as$field){expect($field->hasAttribute('aria-describedby'),'Field error is described');}
    if($action==='dns'){expect(str_contains($html,'value="secret-invalid-value"'),'Public DNS draft is retained only in direct escaped response');}
    $fieldMessages=match($action) {
        'dns'=>['name'=>'Enter @, *, or a hostname such as www.','address'=>'Enter an IPv4 address, such as 192.0.2.1.'],
        'srv'=>['protocol'=>'Choose TCP or UDP.','priority'=>'Enter a number from 0 to 65535.','weight'=>'Enter a number from 0 to 65535.','port'=>'Enter a number from 0 to 65535.','target'=>'Enter a hostname ending in a dot, such as sip.example.com.'],
        default=>[],
    };
    foreach($fieldMessages as$field=>$message){
        $input=$dom->query('//*[@id="'.$action.'-0-'.$field.'"][@aria-invalid="true"]');same(1,$input->length,'Expected invalid '.$action.' '.$field);
        $descriptions=[];foreach(explode(' ',$input->item(0)->getAttribute('aria-describedby'))as$id){foreach($dom->query('//*[@id="'.$id.'"]')as$node){$descriptions[]=trim($node->textContent);}}
        expect(in_array($message,$descriptions,true),'Exact error describes '.$action.' '.$field);
    }
    if($action==='glue_update'){same(1,$invalid->length,'Only the submitted host IP is invalid');same('glue-0-ip',$invalid->item(0)->getAttribute('id'),'Error targets matching host');same(['edit-glue'],array_map(fn($n)=>$n->getAttribute('id'),iterator_to_array($dom->query('//dialog[contains(@class,"domains-edit")][@open]'))),'Only submitted editor opens');}
    if($action==='ds_add'){expect(str_contains($html,'value="secret-invalid-value"'),'Public DS draft retained');}

}
// Control: a current settings read still sets the nameserver editor. Only a legacy snapshot, which never read settings, leaves it to the native projection.
app('view')->share('errors',new Illuminate\Support\ViewErrorBag());
$nameserverForms=static fn()=>storefrontDom($page())->query('//form[contains(@action,"/manage/nameservers")]')->length;
$legacyForms=$nameserverForms();expect($legacyForms>0,'A legacy snapshot keeps the native nameserver editor');
$p=$d->fresh()->observation;$legacyRecords=$p['records'];expect(!isset($legacyRecords['settings']),'The fixture snapshot is the legacy format');
foreach(['unknown'=>0,'complete'=>$legacyForms] as $settingsState=>$expected){
    $p['records']=[...$legacyRecords,'format'=>1,'capability_revision'=>'enom-records-1','expected_families'=>array_fill_keys(['dns','srv','ds','glue'],'supported'),
        'settings'=>array_fill_keys(['nameservers','contacts','flags'],['state'=>$settingsState,'facts'=>[]])];
    $d->fresh()->update(['observation'=>$p]);
    same($expected,$nameserverForms(),'A current '.$settingsState.' nameserver read sets the editor');
}
$p['records']=$legacyRecords;$d->fresh()->update(['observation'=>$p]);
foreach ([['records'=>null],['records'=>[null]],['records'=>[['name'=>'@','type'=>'A','address'=>'8.8.8.8']],'preimage_digest'=>'bad']] as $index=>$payload) {
    // JSON represents null rows and empty arrays that form encoding cannot express.
    $r=$post('dns',$payload+['preimage_digest'=>str_repeat('a',64)],true);$response=$controller->manage($r,$d->id,'dns');same(422,$response->getStatusCode(),'List error is a direct retry');
    expect(str_contains($response->getContent(),['Keep between 1 and 50 records.','Check record 1. These values don’t work together.','We couldn’t save this change. Reload the page and try again.'][$index]),'Cause-specific list error is visible');
}
foreach (['dns'=>['name'=>'@','type'=>'A','address'=>'8.8.8.8'],'srv'=>['service'=>'sip','protocol'=>'tcp','priority'=>0,'weight'=>0,'port'=>443,'target'=>'sip.example.com.']] as $action=>$row) {
    foreach (['foo',2] as $key) {
        $before=Operation::count();$response=$controller->manage($post($action,['records'=>[$key=>$row],'preimage_digest'=>str_repeat('a',64)]),$d->id,$action);
        same(422,$response->getStatusCode(),'Non-list '.$action.' rows produce a rendered retry');same($before,Operation::count(),'Malformed list queues nothing');
        $cache=$response->headers->get('Cache-Control');expect(str_contains($cache,'no-store')&&str_contains($cache,'private'),'Malformed-list retry is private and not stored');
        expect(str_contains($response->getContent(),'Keep between 1 and 50 records.'),'Malformed-list error is visible');
    }
}
// The registrar's own nameservers don't sign, so its form refuses them while a DS record exists, for a day after it went and while nobody has read it.
$theirs=['ns1.customer.example','ns2.customer.example'];$evidence=NameserverEvidence::observed($theirs,'enom_getdns',$clock->now());$first=$d;
$last=static function()use(&$d):Operation{return $d->operations()->orderByDesc('id')->firstOrFail();};
$form=static function(array $servers=['dns1.name-services.com','dns2.name-services.com'])use($controller,$post,$session,&$d):bool{Cache::flush();$session->forget('errors');$controller->manage($post('nameservers',['nameservers'=>implode("\n",$servers)]),$d->id,'nameservers');return $session->get('errors')?->has('nameservers')??false;};
$blocked=static function(string $why)use($form,&$d):void{$before=Operation::count();same([true,$before],[$form(),Operation::count()],$why);};
$move=static function(array $to,string $why)use($form,$last,$management,&$driver,$state):void{same(false,$form($to),$why);Cache::flush();same('succeeded',$management->run($last()->id,$driver)->state,$why);same($to,$state->ns,$why);};
[$d,$driver]=$holding(placeholderComFixtureName('record-delegation-placeholder.com'),$evidence);$state->ds=[['algorithm'=>13,'digest_type'=>2,'key_tag'=>27578,'digest'=>str_repeat('A',64)]];
$blocked('DNSSEC was never read');$move(['ns3.customer.example','ns4.customer.example'],'Other nameservers need no DNSSEC check');
Cache::flush();same('refreshed',$observer->run($d->id),'The DS record is read');$blocked('A DS record is there');$move($theirs,'Other nameservers are accepted beside a DS record');
Cache::flush();same('succeeded',$management->run($submit($d,$driver,'ds_delete',['ds'=>$ds])->id,$driver)->state,'The DS record is removed');
$clock->instant=$clock->now()->modify('+23 hours');$blocked('Less than a day after the DS record went');
$clock->instant=$clock->now()->modify('+61 minutes');$move(['dns1.name-services.com','dns2.name-services.com'],'A day later the form switches');
// One list the registrar can't give leaves the others read, so DNSSEC is known and the form can switch.
foreach([['caa',[['name'=>'@','type'=>'CAA','address'=>'0 issue "ca.example"','mx_pref'=>10]],'true',null],['untouched',[],'',[]]] as [$why,$records,$flag,$read]){
    [$d,$driver]=$holding(placeholderComFixtureName('record-'.$why.'-placeholder.com'),$evidence);$state->dns=$records;$state->hostRecords=$flag;Cache::flush();
    same('refreshed',$observer->run($d->id),'The read goes on: '.$why);same([$read,[],[]],array_map(fn($kind)=>\Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords::forDomain($d->fresh())[$kind]??null,['dns','srv','ds']),'Only its own list is unread: '.$why);
    same($read===null?'dns':null,$d->fresh()->observation['record_hold']['family']??null,'The failure is not hidden: '.$why);
    same(false,$form(),'The nameserver form switches: '.$why);same('nameservers',$last()->action,$why);
}
$state->hostRecords='true';$d=$first;
// Native ownership drift is refused before every advanced request; a submitted ID never authorizes.
$before=Operation::count();Illuminate\Support\Facades\DB::table('services')->where('id',$d->service_id)->update(['user_id'=>commerceUser()->id]);
foreach(['dns','srv','ds_add','ds_delete','glue_add','glue_update','glue_delete']as$action){try{$controller->manage($post($action),$d->id,$action);expect(false,'Cross-owner refused');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}}
same($before,Operation::count(),'No foreign operation');
same(32,\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::limits('namesilo')['first_name'],'Shared field limits use the engine schema');
$nativeSuccessful=true;echo "Native record field errors, security boundaries, non-flashing values and ownership checks passed.\n";
