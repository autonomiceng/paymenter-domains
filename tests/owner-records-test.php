<?php
// Enom 444f31c glue-records and single-DS regression scenarios; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/owner-records.php';
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload;
foreach(['custom','unconfirmed'] as $delegation){
    $ns=['ns1.customer.example','ns2.customer.example'];
    $proof=$delegation==='custom'?\Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence::observed($ns,'enom_getdns',$clock->now()):\Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence::requested($ns,'registration_request',$clock->now());
    [$d,$driver]=$holding(placeholderComFixtureName('record-'.$delegation.'-placeholder.com'),$proof);
    App\Models\Server::findOrFail($d->server_id)->settings()->updateOrCreate(['key'=>'domains_dns_tools'],['value'=>'1']);
    $dto=$owners->present($d);expect(!isset($dto->management['dns'])&&!isset($dto->management['srv']),'Registrar record editors stay hidden on '.$delegation.' delegation');
}
[$d,$driver]=$holding(placeholderComFixtureName('record-owner-placeholder.com'));storefrontViews();
$server=App\Models\Server::findOrFail($d->server_id);$server->settings()->updateOrCreate(['key'=>'domains_dns_tools'],['value'=>'1']);
$dto=$owners->present($d->fresh());same(null,$dto->management['dns']['records'],'Unknown DNS is held, never an empty authoritative list');
expect(!$dto->changesUnavailable,'Available DS/child-host additions suppress the settings-unavailable notice');
$html=$page();$dom=storefrontDom($html);
same(0,$dom->query('//form[contains(@action,"/manage/nameservers")]')->length,'A no-read active domain has no nameserver form until its first read finishes');
same(1,$dom->query('//li[@id="nameservers"]/span[@class="domains-row__a"]/button[@disabled][normalize-space()="Edit"]')->length,'Its nameserver Edit shows, turned off');
same(false,$dto->management['dns']['recordCheckHeld'],'An initial unread inventory is not a stopped read');
$read=\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::read($d->fresh(),$clock->now());
same('unknown',$read['families']['dns']['state'],'Unread DNS has no confirmed inventory');
$checkState=$read['read_checking']?'Checking':'Missing';
same([$checkState,''],[trim($dom->query('//li[@id="dns"]//span[@data-record-family="dns"]')->item(0)?->textContent??''),
    trim($dom->query('//li[@id="dns"]/span[@class="domains-row__v"]')->item(0)->textContent)],'Unknown DNS says its exact check state once, beside the label');
same(0,$dom->query('//li[@id="ds" or @id="glue" or @id="srv"]')->length,'Unread DS, glue and SRV have no row of their own');
same(0,$dom->query('//form[contains(@action,"/manage/dns")]')->length,'Unread DNS has no replacement form');
same(0,$dom->query('//form[contains(@action,"/manage/srv")]')->length,'Unread SRV has no replacement form');
same(0,$dom->query('//form[contains(@action,"/manage/ds_add")]')->length,'Unknown DS has no addition form before the first read');
same(0,$dom->query('//form[contains(@action,"/manage/ds_delete")]')->length,'Unknown DS cannot imply deletable records');
same(0,$dom->query('//a[contains(@href,"edit=glue-add")]')->length,'No way to add glue before the first read');foreach(['update','delete']as$change){same(0,$dom->query('//form[contains(@action,"/manage/glue_'.$change.'")]')->length,'Unknown glue has no '.$change.' form before the first read');}
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
$observer=new \Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation($readBindings,$clock,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock),$ports);
same('refreshed',$observer->run($d->id),'Initial producer proves complete empty records before editing');
$cases=[
    'dns'=>['records'=>[['name'=>'@','type'=>'TXT','address'=>' exact + % é雪  text ','mx_pref'=>''],[]],'preimage_digest'=>ManagementPayload::digest([])],
    'srv'=>['records'=>[['service'=>'sip','protocol'=>'tcp','priority'=>'0','weight'=>'5','port'=>'443','target'=>'sip.example.com.']],'preimage_digest'=>ManagementPayload::digest([],'srv')],
    'ds_add'=>['ds'=>$ds], 'ds_delete'=>['ds'=>$ds],
    'glue_add'=>['host'=>'ns1.record-owner-placeholder.com','ip'=>'2606:4700:4700::1111'],
    'glue_update'=>['host'=>'ns1.record-owner-placeholder.com','ip'=>'8.8.8.8','old_ip'=>'127.0.0.1'],
    'glue_delete'=>['host'=>'ns1.record-owner-placeholder.com'],
];
foreach($cases as$action=>$payload){
    Cache::flush();$before=Operation::count();$io=count($state->calls);$r=$post($action,$payload);$stale=clone $r;
    $controller->manage($r,$d->id,$action);same($before+1,Operation::count(),$action.' creates one durable operation');same($io,count($state->calls),'POST never dispatches');
    $op=$d->operations()->orderByDesc('id')->firstOrFail();same('queued',$op->state,'Queued is not sent');
    try{$controller->manage($stale,$d->id,$action);expect(false,'Replay refused');}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(419,$e->getStatusCode(),'Single-use action key');}
    if(str_starts_with($action,'glue_')){
        $pending=storefrontDom($page());$status=$pending->query('//li[@id="glue"]//*[@data-management-pending="glue"]')->item(0);
        same(Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::REQUESTED,trim((string)$status?->textContent),'Queued glue shows its status on the owner row');
        same(0,$pending->query('//li[@id="glue"]//form')->length,'Pending glue has no second change control');
    }
    same('succeeded',$management->run($op->id,$driver)->state,$action.' uses existing grant and typed readback');
    if($action==='dns'){same(' exact + % é雪  text ',$op->payload['records'][0]['address'],'TXT bytes preserved');expect(str_contains($page(),' exact + % é雪  text '),'Confirmed records reach real Blade');
    }
    if($action==='ds_add'){same(1,count($owners->present($d->fresh())->management['ds']['records']),'Single DS tuple renders');}
    if($action==='glue_update'){$writes=array_values(array_filter($state->calls,fn($c)=>$c[0]==='UpdateNameServer'));same('2606:4700:4700::1111',end($writes)[1]['OldIP'],'Old IP comes from fresh preflight');}
}
// With no host on file there is one way to add one, also right after the last one went or the first one was refused.
$addsGlue=static function(string $when)use($page):void{$dom=storefrontDom($page());
    same([1,1],[$dom->query('//a[@data-dialog-open][contains(@href,"edit=glue-add")]')->length,$dom->query('//form[contains(@action,"/manage/glue_add")]')->length],$when);};
$addsGlue('After the last host is deleted another can be added');
Cache::flush();$state->fault='refused';$controller->manage($post('glue_add',$cases['glue_add']),$d->id,'glue_add');
same('rejected',$management->run($d->operations()->orderByDesc('id')->firstOrFail()->id,$driver)->state,'The registrar refuses the host');$state->fault='';
$addsGlue('A refused first host can be tried again');
// Preserve proven SRV HostIDs server-side through an edited browser row, never in HTML.
$known=$d->operations()->where('action','srv')->sole();$readback=$known->managementAttempt()->reads[0];$readback['facts']['records'][0]['host_id']=31;
// Fixture-only encrypted evidence augmentation through SQL, avoiding any production evidence mutation path.
fixtureManagementReadback($known, $readback);
$html=$page();expect(!str_contains($html,'host_id')&&!str_contains($html,'HostID'),'Provider IDs stay out of HTML');
$form=storefrontDom($html);$formPath='//form[contains(@action,"/manage/srv")]';
$renderDigest=$form->query($formPath.'//input[@name="preimage_digest"]')->item(0)->getAttribute('value');
$record=$owners->present($d->fresh())->management['srv']['records'][0];$record['port']=8443;
$record['_source']=$form->query($formPath.'//input[@name="records[0][_source]"]')->item(0)->getAttribute('value');$record['host_id']=999;
// A confirmed readback arriving after render inserts a different identity before source 0.
$earlier=[...$readback['facts']['records'][0],'service'=>'aaa','host_id'=>19];
$readback['facts']['records'][]=$earlier;
fixtureManagementReadback($known, $readback);
$state->srv[]=$earlier;$current=$owners->present($d->fresh())->management['srv'];
same(['aaa','sip'],array_column($current['records'],'service'),'New confirmed record shifts displayed source indexes');
same(ManagementPayload::digest($readback['facts']['records'],'srv'),$current['digest'],'Form and identity lookup digest the same canonical row set');
$before=Operation::count();$payloads=Operation::orderBy('id')->get()->map(fn($op)=>$op->payload)->all();$io=count($state->calls);
Cache::flush();$response=$controller->manage($post('srv',['records'=>[$record],'preimage_digest'=>$renderDigest]),$d->id,'srv');
same(422,$response->getStatusCode(),'Stale SRV source indexes require a reload before queueing');
expect(str_contains($response->getContent(),'We couldn’t save this change. Reload the page and try again.'),'Stale source error is visible');
same($before,Operation::count(),'Stale source creates no operation');same($payloads,Operation::orderBy('id')->get()->map(fn($op)=>$op->payload)->all(),'Stale source creates or changes no frozen payload');
same($io,count($state->calls),'Stale source validation performs no provider I/O');
// Reloaded indexes/digest still select the original HostID, even though raw readback order differs.
$record['_source']='1';Cache::flush();$r=$post('srv',['records'=>[$record],'preimage_digest'=>$current['digest']]);$controller->manage($r,$d->id,'srv');
$op=$d->operations()->orderByDesc('id')->firstOrFail();expect(!isset($op->payload['records'][0]['host_id']),'A browser ID is dropped');$saved=array_column($state->srv,'host_id','service');same('succeeded',$management->run($op->id,$driver)->state,'SRV edit confirmed');
$writes=array_values(array_filter($state->calls,fn($c)=>$c[0]==='SetDomainSRVHosts'));same(true,in_array(end($writes)[1]['HostID1'],$saved,true),'The send reuses an ID read from the registrar');same(1,count($state->srv),'The edited list replaces the old one');
// Fifty rows, long label, safe escaping, unique labels and native security inputs in actual Blade.
$rows=array_map(fn($i)=>['name'=>'record'.$i,'type'=>'TXT','address'=>'<synthetic> & text','mx_pref'=>10],range(1,50));
Cache::flush();$r=$post('dns',['records'=>$rows,'preimage_digest'=>ManagementPayload::digest($state->dns)]);$controller->manage($r,$d->id,'dns');
$op=$d->operations()->orderByDesc('id')->firstOrFail();same('succeeded',$management->run($op->id,$driver)->state,'Maximum DNS records through native controller');
$dto=$owners->present($d->fresh());$long=new \Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($dto),'name'=>placeholderComFixtureName((str_repeat('a',51).'-placeholder').'.com')]);
$html=view('domains::show',['domain'=>$long,'keys'=>array_fill_keys(['setup','recovery','code','renew','auto-renew',...\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController::ACTIONS],str_repeat('a',64))])->render();$dom=storefrontDom($html);
// DNS and SRV share one row, which shows the newest result.
expect(str_contains($dom->query('//li[@id="dns"]')->item(0)->textContent,'Saved.'),'The saved DNS section says Saved.');
same(50,$dom->query('//dialog[@id="edit-dns"]//tbody/tr')->length,'Maximum is bounded to 50 visible rows');expect(str_contains($html,(str_repeat('a',51).'-placeholder')),'Long label preserved');expect(!str_contains($html,'value="<synthetic>'),'Record values escaped');
$ids=[];foreach($dom->query('//*[@id]')as$node){expect(!isset($ids[$node->getAttribute('id')]),'Unique field IDs: '.$node->getAttribute('id'));$ids[$node->getAttribute('id')]=true;}
foreach($dom->query('//*[@aria-describedby]')as$node){foreach(explode(' ',$node->getAttribute('aria-describedby'))as$id){expect(isset($ids[$id]),'Every description exists');}}
$forms=$dom->query('//form[@method="POST"]')->length;
foreach(['_token','_request_key']as$key){same($forms,$dom->query('//form//input[@name="'.$key.'"]')->length,'Every form has '.$key);}
same(0,$dom->query('//form//input[@type="checkbox"]')->length,'Record forms have no checkboxes');
same($dom->query('//form[@data-confirm]')->length,$dom->query('//form[@data-confirm]//dialog//button[@type="submit"][@name="confirmed"][@value="1"]')->length,'Only the confirm step sends the confirmation field');
same(0,$dom->query('//input[@name="confirmed"]')->length,'No form carries a hidden or ticked confirmation');
foreach(['account_fingerprint','provider_domain_id','old_ip','profile_id','cost']as$private){expect(!str_contains($html,'name="'.$private.'"'),'No private authority serialized');}
expect(!preg_match('/As of \d{4}-\d{2}-\d{2}T/',strip_tags($html))&&str_contains($html,'data-domains-time'),'Read times follow the date rule');
// DNS and SRV records share one row, which shows the newest change to either, on the owner page and for staff.
$rowText=fn()=>preg_replace('/\s+/u',' ',storefrontDom($page())->query('//li[@id="dns"]')->item(0)->textContent);$failed='change failed.';
$staffRow=fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::progress(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($d->fresh()),'dns');
$srvForm=function()use($owners,$d){$m=$owners->present($d->fresh())->management['srv'];return [array_map(fn($r,$i)=>[...array_map('strval',array_diff_key($r,['host_id'=>true])),'_source'=>(string)$i],$m['records'],array_keys($m['records'])),$m['digest']];};
$save=function(string $action,array $payload,bool $refused)use($controller,$post,$d,$management,$driver,$state):string{
    Cache::flush();$state->fault=$refused?'refused':'';$controller->manage($post($action,$payload),$d->id,$action);
    $op=$d->operations()->orderByDesc('id')->firstOrFail();same($action,$op->action,'One '.$action.' change is queued');$done=$management->run($op->id,$driver)->state;$state->fault='';return $done;
};
same('rejected',$save('dns',['records'=>[['name'=>'@','type'=>'TXT','address'=>'refused','mx_pref'=>'']],'preimage_digest'=>ManagementPayload::digest($state->dns)],true),'The registrar refuses the DNS change');
expect(str_contains($rowText(),'The DNS records change failed.')&&($staffRow()['text']??'Saved.')!=='Saved.','Both pages show the DNS failure');
[$srvRows,$srvDigest]=$srvForm();$srvRows[0]['port']='8444';
same('succeeded',$save('srv',['records'=>$srvRows,'preimage_digest'=>$srvDigest],false),'The SRV change completes at once');
expect(str_contains($rowText(),'Saved.')&&!str_contains($rowText(),$failed),'The newer SRV save takes its place');
same('Saved.',$staffRow()['text']??null,'Staff read Saved. too');
[$srvRows,$srvDigest]=$srvForm();$srvRows[0]['port']='8445';
same('rejected',$save('srv',['records'=>$srvRows,'preimage_digest'=>$srvDigest],true),'The registrar refuses the SRV change');
expect(str_contains($rowText(),'The SRV records change failed.'),'The SRV failure names SRV records, not DNS records');
// SRV whitespace must reach strict validation instead of being silently repaired by middleware.
$before=Operation::count();$r=$post('srv',['records'=>[['service'=>'sip','protocol'=>'tcp','priority'=>'0','weight'=>'5','port'=>'443','target'=>' sip.example.com. ']],'preimage_digest'=>ManagementPayload::digest($state->srv,'srv')]);
$response=$controller->manage($r,$d->id,'srv');same(422,$response->getStatusCode(),'Original SRV target whitespace is invalid');same($before,Operation::count(),'Trimming cannot turn invalid SRV input into a queued change');
$before=Operation::count();$r=$post('dns',['records'=>[...$rows,$rows[0]],'preimage_digest'=>ManagementPayload::digest($state->dns)]);$controller->manage($r,$d->id,'dns');same($before,Operation::count(),'Fifty-one rows rejected before any operation');
// Pure adds retain the existing queued-then-preflight behavior for a stale digest.
$before=Operation::count();Cache::flush();$r=$post('srv',['records'=>[array_diff_key($record,['_source'=>true,'host_id'=>true])],'preimage_digest'=>str_repeat('a',64)]);
same(302,$controller->manage($r,$d->id,'srv')->getStatusCode(),'Pure-add stale preimage remains a queued request');same($before+1,Operation::count(),'Pure add still creates an operation');
$op=$d->operations()->orderByDesc('id')->firstOrFail();expect(!isset($op->payload['records'][0]['host_id']),'Pure add acquires no provider identity');
$io=count(array_filter($state->calls,fn($c)=>$c[0]==='SetDomainSRVHosts'));same('held',$management->run($op->id,$driver)->state,'Existing dispatch preflight holds a stale pure add');
same($io,count(array_filter($state->calls,fn($c)=>$c[0]==='SetDomainSRVHosts')),'Stale pure add never writes');
$server->settings()->where('key','domains_dns_tools')->update(['value'=>'0']);$dto=$owners->present($d->fresh());
foreach(['dns','srv','ds']as$kind){same([],$dto->management[$kind]['actions']??[],'Tools off removes each action');}
same('The registrar confirmed the last DS record was deleted. DNSSEC is Off.',$dto->management['ds']['progress']['text']??null,'DNSSEC keeps its confirmed final-deletion status when tools are off');expect(isset($dto->management['glue']),'Glue follows its own engine authority');
// In redemption the page offers the ticket and nothing else, and an old form changes nothing.
$ticket=$owners->present($d->fresh());expect(($ticket->management['glue']['actions']??[])!==[],'The domain has changes to offer until then');
$inRedemption($d);$d=$d->fresh();$clock->instant=$d->provider_expires_at->addDays(38)->toDateTimeImmutable();$dom=storefrontDom($page());
same([],array_map(static fn($n)=>trim($n->textContent),iterator_to_array($dom->query('//form[contains(@action,"/domains/")]|//a[@data-dialog-open]|//dialog'))),'Redemption offers no change');
same([\Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()],array_map(static fn($n)=>$n->getAttribute('href'),iterator_to_array($dom->query('//*[@data-piece="notice"]//a'))),'Its one step is the ticket');
foreach(['nameservers'=>['nameservers'=>"ns1.customer.example\nns2.customer.example"],'lock'=>['locked'=>'0'],'glue_add'=>$cases['glue_add'],'ds_add'=>$cases['ds_add']]as$action=>$payload){
    Cache::flush();$before=Operation::count();
    expect(str_contains($controller->manage($post($action,$payload),$d->id,$action)->getTargetUrl(),'/domains/'.$d->id),'An old '.$action.' form returns to the page');same($before,Operation::count(),'Redemption accepts no '.$action);
}
$nativeSuccessful=true;echo "Native owner DNS/SRV/DS/glue grants, replay, exact TXT, current preimage, safe real Blade and maximum records passed.\n";
