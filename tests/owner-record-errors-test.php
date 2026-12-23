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
foreach([
    'glue_add'=>['host'=>'ns1.record-errors-placeholder.com','ip'=>'8.8.8.8']]as$action=>$payload){Illuminate\Support\Facades\Cache::flush();same('succeeded',$management->run($submit($d,$driver,$action,$payload)->id,$driver)->state,'Proven editable state');}
Illuminate\Support\Facades\Cache::flush();same('succeeded',$management->run($submit($d,$driver,'glue_add',['host'=>'ns2.record-errors-placeholder.com','ip'=>'8.8.8.8'])->id,$driver)->state,'Second known host');
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
$observer=new \Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation($readBindings,$clock,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock),$ports);
$observer->run($d->id);$ours=$state->ns;$answers(['ns1.customer.example','ns2.customer.example']); // Only another DNS host can sign.
foreach([
    'ds_add'=>['ds'=>['key_tag'=>'65536','algorithm'=>'99','digest_type'=>'9','digest'=>'secret-invalid-value']],
    'ds_delete'=>['ds'=>[]], 'glue_add'=>['host'=>'foreign.example.com','ip'=>'127.0.0.1'],
    'glue_update'=>['host'=>'ns1.record-errors-placeholder.com','ip'=>'::ffff:8.8.8.8'], 'glue_delete'=>['host'=>'foreign.example.com'],
    'nameservers'=>['nameservers'=>implode("\n",array_map(fn($i)=>'ns'.$i.'.example.com',range(1,13)))]]as$action=>$payload){
    $payload+=['transfer_code'=>'private-extra-not-for-html','contact'=>['first_name'=>'private-extra-not-for-html'],'profile_id'=>'private-extra-not-for-html'];
    if($action==='nameservers'){$answers($ours);}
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
// The registrar's own nameservers don't sign, so its form refuses them while a DS record exists, for a day after it went and while nobody has read it.
$theirs=['ns1.customer.example','ns2.customer.example'];$evidence=NameserverEvidence::observed($theirs,'enom_getdns',$clock->now());$first=$d;
$last=static function()use(&$d):Operation{return $d->operations()->orderByDesc('id')->firstOrFail();};
$form=static function(array $servers=['dns1.name-services.com','dns2.name-services.com'])use($controller,$post,$session,&$d):bool{Cache::flush();$session->forget('errors');$controller->manage($post('nameservers',['nameservers'=>implode("\n",$servers)]),$d->id,'nameservers');return $session->get('errors')?->has('nameservers')??false;};
$blocked=static function(string $why)use($form,&$d):void{$before=Operation::count();same([true,$before],[$form(),Operation::count()],$why);};
$move=static function(array $to,string $why)use($form,$last,$management,&$driver,$state):void{same(false,$form($to),$why);Cache::flush();same('succeeded',$management->run($last()->id,$driver)->state,$why);same($to,$state->ns,$why);};
[$d,$driver]=$holding(placeholderComFixtureName('record-delegation-placeholder.com'),$evidence);$state->ds=[['algorithm'=>13,'digest_type'=>2,'key_tag'=>27578,'digest'=>str_repeat('A',64)]];
$blocked('DNSSEC was never read');$move(['ns3.customer.example','ns4.customer.example'],'Other nameservers need no DNSSEC check');
Cache::flush();same('refreshed',$observer->run($d->id),'The DS record is read');$blocked('A DS record is there');same(true,$form($theirs),'No other nameservers either');
Cache::flush();same('succeeded',$management->run($submit($d,$driver,'ds_delete',['ds'=>$ds])->id,$driver)->state,'The DS record is removed');
// The removal read the whole list, so it outdates the record the last sync saw, also when the next sync can't read DNSSEC.
$state->fault='GetDnsSec';$clock->instant=$clock->now()->modify('+1 minute');Cache::flush();$observer->run($d->id);$state->fault='';
expect(\Paymenter\Extensions\Servers\Domains\Presentation\DsState::nameserversWait($d->fresh()) instanceof DateTimeImmutable,'Only the day after the removal is left');Cache::flush();same('refreshed',$observer->run($d->id),'DNSSEC is read again');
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
foreach(['ds_add','ds_delete','glue_add','glue_update','glue_delete']as$action){try{$controller->manage($post($action),$d->id,$action);expect(false,'Cross-owner refused');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}}
same($before,Operation::count(),'No foreign operation');
same(32,\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::limits('namesilo')['first_name'],'Shared field limits use the engine schema');
$nativeSuccessful=true;echo "Native record field errors, security boundaries, non-flashing values and ownership checks passed.\n";
