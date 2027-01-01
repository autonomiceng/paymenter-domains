<?php
// Enom 444f31c glue-records and single-DS regression scenarios; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/owner-records.php';
use Illuminate\Support\Facades\{Auth, Cache, DB};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\DsState;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload;
foreach(['custom','unconfirmed'] as $delegation){
    $ns=['ns1.customer.example','ns2.customer.example'];
    $proof=$delegation==='custom'?\Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence::observed($ns,'enom_getdns',$clock->now()):\Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence::requested($ns,'registration_request',$clock->now());
    [$d,$driver]=$holding(placeholderComFixtureName('record-'.$delegation.'-placeholder.com'),$proof);
    $dto=$owners->present($d);same($delegation==='custom'?true:null,$dto->management['dns']['saved']??null,'The registrar list is only saved on '.$delegation.' nameservers, never the one in use');
}
[$d,$driver]=$holding(placeholderComFixtureName('record-owner-placeholder.com'));storefrontViews();
// One domain's saved registrar read can't be read. Its customer's other domains show as before, and its own page says only what is known without that read.
$damaged=\Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain',placeholderComFixtureName('record-custom-placeholder.com'))->sole();
$review=\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview->label();
$presenter=new \Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter($owners,app(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::class),new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing());
$pages=new \Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners);
$surfaces=static function()use($presenter,$pages,$post,$user,$damaged,$d):array {
    Auth::setUser($user);$rows=[];
    foreach (iterator_to_array(storefrontDom($pages->index($post('glue_add'))->render())->query('//tbody/tr')) as $row) { $rows[]=preg_replace('/\s+/',' ',trim($row->textContent)); }
    return ['list'=>$rows,'dashboard'=>$presenter->listed($user),'service'=>[$presenter->service($user,(int)$damaged->service_id),$presenter->service($user,(int)$d->service_id)]];
};
$whole=$surfaces();
DB::table('domains_domains')->where('id',$damaged->id)->update(['observation'=>'not-encrypted']);$damaged=$damaged->fresh();
$hurt=$surfaces();
$others=static fn(array $rows)=>array_values(array_filter($rows,static fn(string $row)=>!str_contains($row,$damaged->domain)));
same([count($whole['list']),$others($whole['list'])],[count($hurt['list']),$others($hurt['list'])],'The list keeps every other domain as it was');
same(array_diff_key($whole['dashboard'],[$damaged->id=>1]),array_diff_key($hurt['dashboard'],[$damaged->id=>1]),'The dashboard keeps every other domain as it was');
same($review,$hurt['dashboard'][$damaged->id]['status']['label'],'The unreadable domain is under review');
same($whole['dashboard'][$damaged->id]['expires'],$hurt['dashboard'][$damaged->id]['expires'],'Its confirmed expiry stays');
same([$review,[]],[$hurt['service'][0]->status,$hurt['service'][0]->management],'Its service opens the same state');
same(get_object_vars($whole['service'][1]),get_object_vars($hurt['service'][1]),'Another service is as it was');
$html=$pages->show($post('glue_add'),$damaged->id)->render();$dom=storefrontDom($html);
expect(str_contains($html,$review),'Its page opens under review');
same(0,$dom->query('//form[contains(@action,"/manage/")]')->length,'It offers no change it could not check');
foreach (['ns1.customer.example','No DNS records','No glue records'] as $unproved) { expect(!str_contains($html,$unproved),'It shows nothing it could not read: '.$unproved); }
foreach ([$pages->status($post('glue_add'),$damaged->id),$pages->orderStatus($post('glue_add'),$damaged->id)] as $json) { same(200,$json->getStatusCode(),'Its status reads answer'); }
$dto=$owners->present($d->fresh());same(null,$dto->management['dns']['records'],'Unknown DNS is held, never an empty authoritative list');
expect(!$dto->changesUnavailable,'Available DS/child-host additions suppress the settings-unavailable notice');
$html=$page();$dom=storefrontDom($html);$rows=domainPage($html);
same(0,$dom->query('//form[contains(@action,"/manage/nameservers")]')->length,'A no-read active domain has no nameserver form until its first read finishes');
same([null,true],[$rows['nameservers']['opens'],$rows['nameservers']['blocked']],'Its nameserver Edit shows, turned off');
same(false,$dto->management['dns']['recordCheckHeld'],'An initial unread inventory is not a stopped read');
$read=\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::read($d->fresh(),$clock->now());
same('unknown',$read['families']['dns']['state'],'Unread DNS has no confirmed inventory');
same([$read['read_checking']?'checking':'not_read_yet',[]],[$rows['dns']['state'],array_intersect(['ds','glue','srv'],array_keys($rows))],'Unknown DNS says its exact check state, and unread DS, glue and SRV have no row of their own');
same(0,$dom->query('//form[contains(@action,"/manage/dns")]')->length,'Unread DNS has no replacement form');
same(0,$dom->query('//form[contains(@action,"/manage/srv")]')->length,'Unread SRV has no replacement form');
same(0,$dom->query('//form[contains(@action,"/manage/ds_add")]')->length,'Unknown DS has no addition form before the first read');
same(0,$dom->query('//form[contains(@action,"/manage/ds_delete")]')->length,'Unknown DS cannot imply deletable records');
same(0,$dom->query('//a[contains(@href,"edit=glue-add")]')->length,'No way to add glue before the first read');foreach(['update','delete']as$change){same(0,$dom->query('//form[contains(@action,"/manage/glue_'.$change.'")]')->length,'Unknown glue has no '.$change.' form before the first read');}
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
$observer=new \Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation($readBindings,$clock,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock),$ports);
same('refreshed',$observer->run($d->id),'Initial producer proves complete empty records before editing');
$list=static function(string $action,array $rows)use($submit,&$d,&$driver,$management,$state){Cache::flush();return $management->run($submit($d,$driver,$action,['records'=>$rows,'preimage_digest'=>ManagementPayload::digest($state->$action,$action)])->id,$driver);};
same('succeeded',$list('srv',[['service'=>'sip','protocol'=>'tcp','priority'=>0,'weight'=>5,'port'=>443,'target'=>'sip.example.com.']])->state,'A saved service');
$cases=[
    'ds_add'=>['ds'=>$ds], 'ds_delete'=>['ds'=>$ds],
    'glue_add'=>['host'=>'ns1.record-owner-placeholder.com','ip'=>'2606:4700:4700::1111'],
    'glue_update'=>['host'=>'ns1.record-owner-placeholder.com','ip'=>'8.8.8.8','old_ip'=>'127.0.0.1'],
    'glue_delete'=>['host'=>'ns1.record-owner-placeholder.com'],
];
// The registrar's own DNS is not signed, so there a DS record can be removed but not added, on the page or by an open form.
$offers=static fn()=>array_keys($owners->present($d->fresh())->management['ds']['actions']??[]);$addsDs=static fn()=>storefrontDom($page())->query('//form[contains(@action,"/manage/ds_add")]|//a[contains(@href,"#edit-ds")]')->length;
$before=Operation::count();$controller->manage($post('ds_add',$cases['ds_add']),$d->id,'ds_add');same([['ds_delete'],0,$before,\Paymenter\Extensions\Servers\Domains\Presentation\DsState::UNSIGNED],[$offers(),$addsDs(),Operation::count(),$session->get('errors')?->first('owner_action')],'No DS record on DNS nobody signs');
$ours=$state->ns;$answers(['ns1.customer.example','ns2.customer.example']);same(['ds_add','ds_delete'],$offers(),'Another DNS host can sign');
$answers([$ours[0],'ns1.customer.example']);same(['ds_delete'],$offers(),'One nameserver nobody signs stops a new DS record');$answers(['ns1.customer.example','ns2.customer.example']);
// The domain can move after the last sync. The read before the send decides, and it ends the request with nothing sent.
$calls=static fn(string $command,int $from=0)=>count(array_filter(array_slice($state->calls,$from),static fn($call)=>$call[0]===$command));
$state->ns=[$ours[0],'ns1.customer.example'];Cache::flush();$op=$management->run($submit($d,$driver,'ds_add',$cases['ds_add'])->id,$driver);
same(['rejected','ds_unsigned',0],[$op->state,$op->safe_code,$calls('AddDnsSec')],'No DS record goes to a domain that moved to DNS nobody signs');
expect(str_contains(domainPage($page())['ds']['text'],DsState::UNSIGNED),'Its row says why');
$state->ns=['ns1.customer.example','ns2.customer.example'];$fresh=[];
// A DS record names the keys of the DNS host in use, so no switch to other nameservers while it is there or for the day after.
$move=static fn(string $host)=>['nameservers'=>"ns1.$host\nns2.$host"];
$refused=static function(string $words,string $when,array $inputs)use($controller,$post,&$d,$session):void{
    foreach($inputs as$input){
        $session->forget('errors');$before=Operation::count();$controller->manage($post('nameservers',$input),$d->id,'nameservers');
        same($before,Operation::count(),'No switch '.$when);expect(str_contains((string)$session->get('errors')?->first('nameservers'),$words),'The form says why '.$when);
    }
};
$writes=static fn()=>count(array_filter($state->calls,static fn($call)=>$call[0]==='ModifyNS'));
foreach($cases as$action=>$payload){
    if($action==='glue_add'){$answers($ours);}
    Cache::flush();$before=Operation::count();$io=count($state->calls);$r=$post($action,$payload);$stale=clone $r;
    $controller->manage($r,$d->id,$action);same($before+1,Operation::count(),$action.' creates one durable operation');same($io,count($state->calls),'POST never dispatches');
    $op=$d->operations()->orderByDesc('id')->firstOrFail();same('queued',$op->state,'Queued is not sent');
    try{$controller->manage($stale,$d->id,$action);expect(false,'Replay refused');}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(419,$e->getStatusCode(),'Single-use action key');}
    if(str_starts_with($action,'glue_')){
        $pending=domainPage($page())['glue'];
        expect(str_contains($pending['text'],Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::REQUESTED),'Queued glue shows its status on the owner row');
        same([null,[]],[$pending['opens'],$pending['forms']],'Pending glue has no second change control');
    }
    same('succeeded',$management->run($op->id,$driver)->state,$action.' uses existing grant and typed readback');
    // Only a new DS record costs the nameserver read. Removing one stays possible on DNS nobody signs.
    if(str_starts_with($action,'ds_')){$fresh[$action]=$calls('GetDNS',$io);$state->ns=$ours;}
    if($action==='ds_add'){same(1,count($owners->present($d->fresh())->management['ds']['records']),'Single DS tuple renders');}
    if($action==='ds_add'){
        $refused(DsState::REMOVE,'while a DS record exists',[$move('other.example'),['set'=>'registrar']]);
        // The record can also be read after the form was sent. The last check before the send ends the request.
        Cache::flush();$sent=$writes();$op=$management->run($submit($d,$driver,'nameservers',['nameservers'=>['ns1.other.example','ns2.other.example']])->id,$driver);
        same(['rejected','nameservers_ds',$sent],[$op->state,$op->safe_code,$writes()],'A queued switch is not sent');
        expect(str_contains(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($d->fresh())['nameservers']['text'],DsState::REMOVE),'Its row says what to do');
        $staffSays=static fn():string=>(string)\Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels::operationReason(Operation::findOrFail($op->id));
        expect(str_contains($staffSays(),DsState::REMOVE_STAFF),'Staff read the same step to pass on');
    }
    if($action==='glue_update'){$writes=array_values(array_filter($state->calls,fn($c)=>$c[0]==='UpdateNameServer'));same('2606:4700:4700::1111',end($writes)[1]['OldIP'],'Old IP comes from fresh preflight');}
}
same(['ds_add'=>1,'ds_delete'=>0],$fresh,'Only the add reads the nameservers again');
expect(!str_contains($staffSays(),DsState::REMOVE_STAFF),'Once the DS record is gone staff are not told to ask for its removal: '.$staffSays());
// With no host on file there is one way to add one, also right after the last one went or the first one was refused.
$addsGlue=static function(string $when)use($page):void{$dom=storefrontDom($page());
    same([1,1],[$dom->query('//a[@data-dialog-open][contains(@href,"edit=glue-add")]')->length,$dom->query('//form[contains(@action,"/manage/glue_add")]')->length],$when);};
$addsGlue('After the last host is deleted another can be added');
Cache::flush();$state->fault='refused';$controller->manage($post('glue_add',$cases['glue_add']),$d->id,'glue_add');
same('rejected',$management->run($d->operations()->orderByDesc('id')->firstOrFail()->id,$driver)->state,'The registrar refuses the host');$state->fault='';
$addsGlue('A refused first host can be tried again');
$html=$page();expect(!str_contains($html,'host_id')&&!str_contains($html,'HostID'),'Provider IDs stay out of HTML');
// Fifty rows, long label, safe escaping, unique labels and native security inputs in actual Blade.
$rows=array_map(fn($i)=>['name'=>'record'.$i,'type'=>'TXT','address'=>'<synthetic> & text','mx_pref'=>10],range(1,50));
same('succeeded',$list('dns',$rows)->state,'Maximum DNS records');
$full=storefrontDom($dnsOpen(['add'=>'1'])->getContent());same([51,0],[$full->query('//*[@role="row"][position()>1]')->length,$full->query('//form')->length],'A full list shows every record, with the service, and takes no new one');
$saved=\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($d->fresh())['dns']['text'];
$dto=$owners->present($d->fresh());$long=new \Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($dto),'name'=>placeholderComFixtureName((str_repeat('a',51).'-placeholder').'.com')]);
$html=view('domains::show',['domain'=>$long,'keys'=>array_fill_keys(['setup','recovery','code','renew','auto-renew',...\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController::ACTIONS],str_repeat('a',64))])->render();$dom=storefrontDom($html);
// DNS and SRV share one row, which shows the newest result.
expect(str_contains(domainPage($html)['dns']['text'],$saved),'The saved DNS section says how the save ended');
expect(str_contains($html,(str_repeat('a',51).'-placeholder')),'Long label preserved');expect(!str_contains($html,'value="<synthetic>'),'Record values escaped');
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
$rowText=fn()=>domainPage($page())['dns']['text'];$newest=fn()=>\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($d->fresh())['dns']['text'];
$staffRow=fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::progress(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($d->fresh()),'dns');
$save=function(string $action,array $rows,bool $refused)use($list,$state):string{$state->fault=$refused?'refused':'';$done=$list($action,$rows)->state;$state->fault='';return $done;};
$srv=static fn(int $port)=>[['service'=>'sip','protocol'=>'tcp','priority'=>0,'weight'=>5,'port'=>$port,'target'=>'sip.example.com.']];
same('rejected',$save('dns',[['name'=>'@','type'=>'TXT','address'=>'refused','mx_pref'=>10]],true),'The registrar refuses the DNS change');
$dnsFailed=$newest();expect($dnsFailed!==$saved&&str_contains($rowText(),$dnsFailed)&&($staffRow()['text']??$saved)!==$saved,'Both pages show the DNS failure');
same('succeeded',$save('srv',$srv(8444),false),'The SRV change completes at once');
expect(str_contains($rowText(),$saved)&&!str_contains($rowText(),$dnsFailed),'The newer SRV save takes its place');
same($saved,$staffRow()['text']??null,'Staff read the same');
same('rejected',$save('srv',$srv(8445),true),'The registrar refuses the SRV change');
expect(!in_array($newest(),[$saved,$dnsFailed],true)&&str_contains($rowText(),$newest()),'The SRV failure names SRV records, not DNS records');
$dto=$owners->present($d->fresh());
same('The registrar confirmed the last DS record was deleted. DNSSEC is Off.',$dto->management['ds']['progress']['text']??null,'DNSSEC keeps its confirmed final-deletion status');expect(isset($dto->management['glue']),'Glue follows its own engine authority');
// The day after the last DS record: the nameservers in use are no switch and send nothing, and any other ones wait.
$passes=static function(string $host,string $when)use($controller,$post,&$d,&$driver,$management):void{
    Cache::flush();$before=Operation::count();$controller->manage($post('nameservers',['nameservers'=>$host]),$d->id,'nameservers');same($before+1,Operation::count(),$when);
    same('succeeded',$management->run($d->operations()->orderByDesc('id')->firstOrFail()->id,$driver)->state,$when.' and is made');
};
$before=Operation::count();$controller->manage($post('nameservers',['nameservers'=>implode("\n",$ours)]),$d->id,'nameservers');same($before,Operation::count(),'The nameservers in use send nothing');
$refused('You can switch on ','for the day after the last DS record',[$move('other.example')]);
$clock->instant=$clock->now()->modify('+1 day +1 minute');Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
$passes($move('other.example')['nameservers'],'A day later the switch passes');
// In redemption the page offers the ticket and nothing else, and an old form changes nothing.
$ticket=$owners->present($d->fresh());expect(($ticket->management['glue']['actions']??[])!==[],'The domain has changes to offer until then');
$inRedemption($d);$d=$d->fresh();$clock->instant=$d->provider_expires_at->addDays(38)->toDateTimeImmutable();$dom=storefrontDom($page());
same([],array_map(static fn($n)=>trim($n->textContent),iterator_to_array($dom->query('//form[contains(@action,"/domains/")]|//a[@data-dialog-open]|//dialog'))),'Redemption offers no change');
same([\Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()],array_map(static fn($n)=>$n->getAttribute('href'),iterator_to_array($dom->query('//*[@data-piece="notice"]//a'))),'domain.restore: Its one step is the ticket');
foreach(['nameservers'=>['nameservers'=>"ns1.customer.example\nns2.customer.example"],'lock'=>['locked'=>'0'],'glue_add'=>$cases['glue_add'],'ds_add'=>$cases['ds_add']]as$action=>$payload){
    Cache::flush();$before=Operation::count();
    expect(str_contains($controller->manage($post($action,$payload),$d->id,$action)->getTargetUrl(),'/domains/'.$d->id),'An old '.$action.' form returns to the page');same($before,Operation::count(),'Redemption accepts no '.$action);
}
foreach([$dnsOpen(),$dnsSend(['record'=>['type'=>'A','name'=>'late','value'=>'192.0.2.2'],'digest'=>''])] as $response){same(route('domains.domains.show',$d->id),$response->getTargetUrl(),'The DNS records page leads back too');}same($before,Operation::count(),'Redemption accepts no record');
$nativeSuccessful=true;echo "Native owner DNS/SRV/DS/glue grants, replay, exact TXT, current preimage, safe real Blade and maximum records passed.\n";
