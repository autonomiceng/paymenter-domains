<?php
// Native family display over encrypted domain casts. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require __DIR__.'/native-app.php';require __DIR__.'/Support/storefront.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationWriter, Transition};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Presentation\{DsState,Reader,RecordFamilies};
$failures=[];
$check=static function(bool $ok,string $message)use(&$failures):void{if(!$ok){$failures[]=$message;}};
$same=static function($expected,$actual,string $message)use($check):void{$check($expected===$actual,$message);};
(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
storefrontViews();require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';app('router')->getRoutes()->refreshNameLookups();
$now=new DateTimeImmutable('2026-11-05T12:00:00+00:00');
$d=new Domain(['id'=>1,'domain'=>'orbit-placeholder.com','registrar_key'=>'namesilo','server_id'=>1,'authority_generation'=>1,'account_fingerprint'=>str_repeat('a',64),'observation'=>[]]);
$record=['identity'=>ObservationRecords::identity($d),'at'=>'2026-11-04T09:00:00+00:00','sequence'=>0,'format'=>1,'capability_revision'=>'namesilo-records-1',
    'expected_families'=>['dns'=>'supported','srv'=>'unsupported','ds'=>'supported','glue'=>'supported'],
    'families'=>['dns'=>['state'=>'complete','records'=>[['name'=>'@','type'=>'CAA','address'=>'0:issue:ca.example','mx_pref'=>10,'record_id'=>'123','ttl'=>3600]]],
        'srv'=>['state'=>'unknown','records'=>[]],'ds'=>['state'=>'unknown','records'=>[]],'glue'=>['state'=>'partial','records'=>[]]],
    'settings'=>['nameservers'=>['state'=>'complete','facts'=>['nameservers'=>['ns1.example.net','ns2.example.net']]],'contacts'=>['state'=>'unknown','facts'=>[]],'flags'=>['state'=>'complete','facts'=>[]]]];
$d->observation=['records'=>$record];$before=$d->getRawOriginal();$state=RecordFamilies::read($d,$now);
$families=array_column($state['rows'],'state','kind');
foreach([[null,false,true,2],[null,null,null,0],[false,false,false,3]]as[$privacy,$locked,$auto,$expected]){
 $flagsRecord=$record;$flagsRecord['settings']['flags']=['state'=>'partial','facts'=>['privacy'=>$privacy,'locked'=>$locked,'provider_auto_renew'=>$auto]];
 $probe=clone $d;$probe->observation=['records'=>$flagsRecord];$rows=RecordFamilies::read($probe,$now)['rows'];
 $same($expected,collect($rows)->firstWhere('kind','flags')['count'],'Null flags are absent; false is an observed setting');
}
$nsHtml=view('domains::management.nameserver-list',['servers'=>['ns10.example.net','ns2.example.net','ns1.example.net']])->render();
$nsDom=storefrontDom($nsHtml);$same(['ns1.example.net','ns2.example.net','ns10.example.net'],array_map(fn($n)=>$n->textContent,iterator_to_array($nsDom->query('//span[contains(@class,"domains-mono")]'))),'Nameservers have stable natural presentation order');

$same(['complete','unsupported','unknown','partial'],[$families['dns'],$families['srv'],$families['ds'],$families['glue']],'Each record family keeps its own state');
$check($state['stale'],'Older than one day is stale');
$owned=new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(name:$d->domain,status:'Active',tone:'ok',expiry:'2027-11-20',renewal:'On',renewalPrice:'$14.00',actions:['show'=>'/domains/1'],progress:[],setup:[],transfer:[],management:[],testEnvironment:false);
$page=RecordFamilies::owner($owned,$state);
$html=view('domains::management.owner-management',['domain'=>$page,'caps'=>array_keys($page->management)])->render();
$check(str_contains($html,'aria-label="DNS records"')&&str_contains($html,'TTL'),'CAA is in the DNS records table');
$caaDom=storefrontDom($html);
$same(1,$caaDom->query('//tr[td[normalize-space(.)="CAA"]]')->length,'The real DNS table contains the CAA row');
$same(0,$caaDom->query('//tr[td[normalize-space(.)="CAA"]]//input | //tr[td[normalize-space(.)="CAA"]]//button')->length,'CAA row has no edit or delete controls');
$section=['label'=>'DNS records','records'=>[['name'=>'@','type'=>'A','address'=>'192.0.2.10','mx_pref'=>10]],'fixed'=>[['name'=>'@','type'=>'CAA','address'=>'0:issue:ca.example','ttl'=>3600]],'actions'=>['dns'=>'/domains/1/dns'],'digest'=>str_repeat('a',64)];
$editHtml=view('domains::management.owner-dns',['domain'=>$page,'section'=>$section,'cap'=>'dns','keys'=>['dns'=>str_repeat('a',64)]])->render();$editDom=storefrontDom($editHtml);
$same(1,$editDom->query('//table[contains(@class,"domains-records")]')->length,'Editable and fixed DNS rows share one table');
$same(1,$editDom->query('//tr[td[normalize-space(.)="CAA"] and td[normalize-space(.)="3600"]]')->length,'The shared DNS table keeps the CAA TTL');
$same(0,$editDom->query('//tr[td[normalize-space(.)="CAA"]]//input | //tr[td[normalize-space(.)="CAA"]]//button')->length,'The CAA sibling has no mutation controls');
$check(!str_contains($html,'call limit')&&!str_contains($html,'Resume refresh')&&!str_contains($html,'Resume sync'),'Customer has no staff recovery chore');
$s=$d->observation;$s['records']['settings']['contacts']=['state'=>'partial','facts'=>['registrant'=>['first_name'=>'Test']]];$s['records']['last_complete_at']='2026-11-03T09:00:00+00:00';$s['record_hold']=['identity'=>ObservationRecords::identity($d),'reason'=>'budget_exhausted','family'=>'dns'];$d->observation=$s;
$state=RecordFamilies::read($d,$now);$html=view('domains::management.record-families',['recordFamilies'=>$state,'staff'=>true])->render();
$same('partial',$state['settings']['contacts']['state'],'One returned role cannot complete contacts');
$check(str_contains($html,'Last complete read:'),'Staff sees the last complete timestamp');
$check(str_contains($html,'Last read failed for DNS records')&&str_contains($html,'No read queued.'),'Staff sees failed family and the absence of queued read work');
$s=$d->observation;$s['records']['families']['dns']=['state'=>'unknown','records'=>[],'last_good'=>['at'=>'2026-11-03T09:00:00+00:00','records'=>$record['families']['dns']['records']]];$d->observation=$s;
$state=RecordFamilies::read($d,$now);$html=view('domains::management.record-families',['recordFamilies'=>$state])->render();
$same('unknown',array_column($state['rows'],'state','kind')['dns'],'Historical CAA does not restore completeness');
$check(str_contains($html,'ca.example')&&str_contains($html,'historical records'),'A failed read retains explicitly historical CAA');
$s['records']['families']['dns']['state']='complete';$d->observation=$s;
$same([],RecordFamilies::read($d,$now)['caa'],'A confirmed empty read does not resurrect historical CAA');
// An incomplete family must not hide an already pending operation's reviewed status.
$pendingPage=new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(name:'example.com',status:'Active',tone:'ok',expiry:null,renewal:'On',renewalPrice:null,actions:['show'=>'/domains/1'],progress:[],setup:[],transfer:[],management:['ds'=>['label'=>'DNSSEC','family_only'=>true,'family'=>['value'=>'Unknown','state'=>'unknown','customer'=>'Checking records','at'=>null,'last_good_at'=>null],'actions'=>[],'progress'=>['pending'=>true,'id'=>42,'state'=>'Unknown','text'=>'Nothing was sent.','tone'=>'info']]],testEnvironment:false);
$pendingHtml=view('domains::management.owner-management',['domain'=>$pendingPage,'caps'=>array_keys($pendingPage->management)])->render();$check(str_contains($pendingHtml,'data-ds-state')&&str_contains($pendingHtml,'Nothing was sent.'),'Partial family metadata preserves pending DS status');
// The family presentation can restrict a current read, but cannot revoke existing controls without one.
$existing=[];foreach(['nameservers','contacts','dns','srv','glue','ds'] as $kind){$existing[$kind]=['label'=>$kind,'actions'=>[$kind=>'/domains/1/manage/'.$kind],'url'=>'/domains/1/manage/'.$kind,'records'=>[],'fixed'=>[]];}
$existing['nameservers']+=['current'=>['ns1.example.net','ns2.example.net'],'max'=>13,'defaults'=>false,'registrar'=>'NameSilo'];
$existing['dns']=[...$section,'url'=>'/domains/1/dns'];$existing['srv']['digest']??=str_repeat('d',64);
$editable=new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($owned),'management'=>$existing]);
foreach(['never_read','wrong_identity','failed_read'] as $case){
    $probe=clone $d;$observation=$probe->observation;
    if($case==='never_read'){unset($observation['records']);}
    elseif($case==='wrong_identity'){$observation['records']['identity']['generation']++;}
    else{$observation['record_failure']=['identity'=>ObservationRecords::identity($probe),'at'=>$now->format(DATE_ATOM),'code'=>'read_failed'];}
    $probe->observation=$observation;$facts=RecordFamilies::read($probe,$now);$projected=RecordFamilies::owner($editable,$facts);
    foreach($existing as $kind=>$section){$actual=$projected->management[$kind];unset($actual['family']);$same($section,$actual,$case.' preserves the existing '.$kind.' section and its authority');}
    $same('Unknown',$projected->management['dns']['family']['value'],$case.' still shows the unknown family state');
    $ownerHtml=view('domains::management.owner-management',['domain'=>$projected,'caps'=>['nameservers','dns'],'keys'=>['nameservers'=>str_repeat('a',64),'dns'=>str_repeat('b',64),'srv'=>str_repeat('c',64)]])->render();$ownerDom=storefrontDom($ownerHtml);
    $same(1,$ownerDom->query('//form[contains(@action,"/manage/nameservers")]')->length,$case.' keeps the supplied nameserver editor on the owner page');
    $same(1,$ownerDom->query('//form[@action="/domains/1/dns"]')->length,$case.' keeps the supplied DNS editor on the owner page');
}
$partial=RecordFamilies::owner($editable,RecordFamilies::read($d,$now));$same([],$partial->management['contacts']['actions'],'A current partial contact read still holds whole-list editing');
// A complete family shows its count once and retains the independent check time.
// A later DNS readback has its own time, different from the whole read and from every other family.
$dnsAt='2026-11-05T11:15:00+00:00';$glueAt='2026-11-03T10:20:00+00:00';
$timed=clone $d;$t=$timed->observation;$t['records']['families']['dns']['at']=$dnsAt;$t['records']['families']['glue']['at']=$glueAt;$timed->observation=$t;
$timedFacts=RecordFamilies::read($timed,$now);$same([$dnsAt,$record['at'],$glueAt],[$timedFacts['families']['dns']['at'],$timedFacts['at'],$timedFacts['families']['glue']['at']],'The fixture DNS time differs from the read and its siblings');
$countDom=storefrontDom(view('domains::management.owner-management',['domain'=>RecordFamilies::owner($editable,$timedFacts),'caps'=>['dns'],'keys'=>['dns'=>str_repeat('b',64),'srv'=>str_repeat('c',64)]])->render());
$check(preg_match('/^0\b/',trim($countDom->query('//li[@id="dns"]/span[@class="domains-row__v"]')->item(0)?->textContent??''))===1,'Empty DNS keeps its confirmed count');
$dnsTimes=$countDom->query('//*[@id="dns"]//time[@datetime]');
$same([[substr($dnsAt,0,10),true]],array_map(fn($n)=>[(new DateTimeImmutable($n->getAttribute('datetime'),new DateTimeZone('UTC')))->format('Y-m-d'),trim($n->textContent)!==''],iterator_to_array($dnsTimes)),'The DNS row shows its own saved check time');
// After a failed read, a family from the last complete read leaves its date to the section; an older one keeps its own.
$older='2026-11-02T08:00:00+00:00';$dated=clone $d;$o=['records'=>[...$record,'last_complete_at'=>$record['at']]];$o['records']['settings']['contacts']=['state'=>'unknown','facts'=>[],'last_good'=>['at'=>$older,'facts'=>['contacts'=>['registrant'=>['first_name'=>'Test','last_name'=>'Owner','email_address'=>'owner@example.com']]]]];
$o['record_failure']=['identity'=>ObservationRecords::identity($dated),'at'=>$now->format(DATE_ATOM),'code'=>'read_failed'];$dated->observation=$o;
$datedDom=storefrontDom(view('domains::management.record-families',['recordFamilies'=>RecordFamilies::read($dated,$now),'staff'=>true])->render());$familyTimes=fn(string $kind)=>array_map(fn($n)=>strtotime($n->getAttribute('datetime')),iterator_to_array($datedDom->query('//*[@data-record-family="'.$kind.'"]//time')));
$same([[],[strtotime($older)]],[$familyTimes('nameservers'),$familyTimes('contacts')],'Only the family older than the last complete read shows its own date');
// The customer page says the last complete read only in the read notice. When a Changes Off notice takes its place, the section says a later
// partial read as Checked, so a row from the last complete read keeps its date.
$o['records']=[...$o['records'],'at'=>'2026-11-05T08:00:00+00:00'];$o['records']['settings']['nameservers']=['state'=>'unknown','facts'=>[],'last_good'=>['at'=>$record['at'],'facts'=>$record['settings']['nameservers']['facts']]];
$dated->observation=$o;$datedFacts=RecordFamilies::read($dated,$now);$customerTimes=fn(array $extra)=>storefrontDom(view('domains::show',['domain'=>RecordFamilies::owner(new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($owned),...$extra]),$datedFacts),'recordFamilies'=>$datedFacts,'summary'=>null])->render())->query('//*[@id="nameservers"]//time')->length;
$same([0,1],[$customerTimes([]),$customerTimes(['changesUnavailable'=>true,'changesRefused'=>Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement::SWITCH_OFF])],'Rows leave out only a date the page shows');
// r16: a domain that ended without a registration has no expiry to show, so Renewal says nothing rather than Expires None.
$ended=new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(name:'example.com',status:'Cancelled',tone:'off',expiry:null,renewal:'',renewalPrice:null,actions:['show'=>'/domains/1'],progress:[],setup:[],transfer:[],management:[],testEnvironment:false,order:['state'=>'cancelled','credit'=>'10.99']);
$endedHtml=view('domains::management.owner-slots',['domain'=>$ended,'summary'=>null,'support'=>null])->render();
$same([false,false],[str_contains($endedHtml,'Expires'),str_contains($endedHtml,'None')],'An ended domain shows no Expires None');
$unknown=new Domain(['domain'=>'example.com','registrar_key'=>'enom','server_id'=>1,'authority_generation'=>1,'account_fingerprint'=>str_repeat('a',64),'observation'=>[]]);
$unreadManagement=$existing;foreach(['dns','srv','ds'] as $key){$unreadManagement[$key]['records']=null;$unreadManagement[$key]['actions']=[];}
$unread=RecordFamilies::owner(new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($owned),'management'=>$unreadManagement]),RecordFamilies::read($unknown,$now));
$unreadHtml=view('domains::management.owner-management',['domain'=>$unread,'caps'=>['dns','srv','ds'],'keys'=>array_fill_keys(['dns','srv','ds','ds_delete'],str_repeat('b',64))])->render();
$check(!str_contains($unreadHtml,'Contact support to sync')&&str_contains($unreadHtml,\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::NOT_READ)&&!str_contains($unreadHtml,'domains-missing'),'Unqueued unknown registrar families say Not read, calm, without a support chore');
// The rows say Not read; why is said once above them, in plain words.
$unreadNote=view('domains::management.record-read-note',['recordFamilies'=>RecordFamilies::read($unknown,$now)])->render();
$check(str_contains($unreadNote,\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::NOT_READ_NOTE)&&!str_contains($unreadHtml,\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::NOT_READ_NOTE),'Unknown families explain the missing read once');
// Partial glue discovery must keep a separately authorized per-host addition.
$glueFacts=RecordFamilies::read($d,$now);
$glueFacts['current_read']=true;
$gluePage=new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($owned),'management'=>['glue'=>['label'=>'Glue records','records'=>[],'actions'=>['glue_add'=>'/domains/1/glue/add'],'url'=>'/domains/1/glue/add']]]);
$glueProjected=RecordFamilies::owner($gluePage,$glueFacts);
$same(['/domains/1/glue/add'],array_values($glueProjected->management['glue']['actions']),'Partial glue keeps the authorized per-host Add action');
$check(!($glueProjected->management['glue']['family_only']??false),'Authorized glue Add remains in the interactive section');
// A primary read failure retains nonempty CAA with its historical read time.
$failed=clone $d;$saved=$failed->observation;$saved['records']=$record;$saved['record_failure']=['identity'=>ObservationRecords::identity($failed),'at'=>$now->format(DATE_ATOM),'code'=>'read_failed'];$failed->observation=$saved;
$failedFacts=RecordFamilies::read($failed,$now);
$same($record['at'],$failedFacts['caa_at'],'Retained nonempty CAA is marked historical after a failed primary read');
// The same confirmed readback drives both the editor and its visible inventory.
$newer=clone $d;$saved=$newer->observation;$saved['records']=$record;
$saved['record_reads']=[['identity'=>ObservationRecords::identity($newer),'action'=>'dns','operation_key'=>'newer-dns','sequence'=>1,'at'=>'2026-11-05T10:00:00+00:00','facts'=>['records'=>[['name'=>'@','type'=>'A','address'=>'192.0.2.99','mx_pref'=>10,'ttl'=>300],['name'=>'www','type'=>'A','address'=>'192.0.2.100','mx_pref'=>10,'ttl'=>300]]]]];$newer->observation=$saved;
$latest=RecordFamilies::owner($editable,RecordFamilies::read($newer,$now));
$same('192.0.2.99',$latest->management['dns']['inventory'][0]['address']??null,'Visible inventory uses the newer confirmed DNS readback');
app('view')->share('keys',array_fill_keys(Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController::ACTIONS,str_repeat('a',64)));
$latestDom=storefrontDom(view('domains::management.owner-management',['domain'=>$latest,'caps'=>array_keys($latest->management)])->render());
expect(preg_match('/^2\b/',trim($latestDom->query('//li[@id="dns"]/span[starts-with(normalize-space(.),"2")]')->item(0)?->textContent??''))===1,'Current two-record editor count remains visible beside older one-record family evidence');
$stoppedAt='2026-11-05T10:47:00+00:00';
$stoppedFacts=$failedFacts;$stoppedFacts['read_stopped']=true;$stoppedFacts['read_attempts']=5;$stoppedFacts['read_failed_at']=$stoppedAt;$stoppedFacts['read_code']='read_failed';$stoppedFacts['read_cause']=\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::STOPPED_CAUSE;
$stoppedHtml=view('domains::management.record-families',['recordFamilies'=>$stoppedFacts,'staff'=>true])->render();
$stoppedText=preg_replace('/\s+/',' ',strip_tags($stoppedHtml));
expect(str_contains($stoppedText,'Stopped after 5 attempts. Last failure:'),'Stopped attempt and retained failure time have a visible separator');
$stoppedTimes=storefrontDom($stoppedHtml)->query('//p[starts-with(normalize-space(.),"Next read: Stopped")]//time');
same([[$stoppedAt,true]],array_map(fn($n)=>[$n->getAttribute('datetime'),trim($n->textContent)!==''],iterator_to_array($stoppedTimes)),'The stopped read shows its retained failure time');
expect($failures===[],implode("; ",$failures));
// Enom partial glue is a bounded known-host check, not a promise of enumeration.
$enom=clone $d;$enom->registrar_key='enom';$r=$record;$r['capability_revision']='enom-records-1';$r['identity']=ObservationRecords::identity($enom);$r['families']['glue']['candidates']=['ns1.orbit-placeholder.com','ns2.orbit-placeholder.com'];$enom->observation=['records'=>$r];
$g=array_column(RecordFamilies::read($enom,$now)['rows'],null,'kind')['glue'];
same(['2026-11-04T09:00:00+00:00',true],[$g['at'],$g['limited']],'Checked time shown; a finished known-host check needs no review');
foreach([Reader::Staff,Reader::Customer] as $reader){
    $value=RecordFamilies::value($g,$reader);
    expect($value->fact!==null&&$value->fact->text!==$g['counted'],'An empty partial check must differ from a complete count');
}
$known=clone $enom;$r['families']['glue']['records']=['ns1.orbit-placeholder.com'=>'8.8.8.8'];$known->observation=['records'=>$r];
$knownPage=RecordFamilies::owner($owned,RecordFamilies::read($known,$now));
$glueRow=storefrontDom(view('domains::management.owner-management',['domain'=>$knownPage,'caps'=>['glue']])->render())->query('//li[@id="glue"]')->item(0)->textContent;
same([1,0],[substr_count($glueRow,'ns1.orbit-placeholder.com'),substr_count($glueRow,'ns2.orbit-placeholder.com')],'Show each confirmed host once and omit unchecked candidates');
$checked=clone $enom;$c=$r;$c['families']['glue']=[...$c['families']['glue'],'records'=>['ns1.orbit-placeholder.com'=>'8.8.8.8','ns2.orbit-placeholder.com'=>'8.8.4.4'],'checked'=>['ns1.orbit-placeholder.com'],'last_good'=>['at'=>$older,'records'=>['ns2.orbit-placeholder.com'=>'8.8.4.4']]];$checked->observation=['records'=>$c];
$hostTimes=storefrontDom(view('domains::management.record-family-status',['family'=>array_column(RecordFamilies::read($checked,$now)['rows'],null,'kind')['glue'],'staff'=>true,'shownReads'=>[$r['at']]])->render())->query('//time');
$same([strtotime($older)],array_map(fn($n)=>strtotime($n->getAttribute('datetime')),iterator_to_array($hostTimes)),'A known host checked at the shown read time leaves its date to the head; an older host keeps its own');
$safe=$existing;$safe['glue']['actions']=['glue_add'=>'/add','glue_update'=>'/update','glue_delete'=>'/delete','glue'=>'/replace'];
$projected=RecordFamilies::owner(new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($owned),'management'=>$safe]),RecordFamilies::read($enom,$now));
same(['glue_add','glue_update','glue_delete'],array_keys($projected->management['glue']['actions']),'Partial glue preserves individual controls and blocks whole-list replacement');
// Enom answers with its own DNS list whatever the nameservers are. It counts only on Enom's nameservers.
$listed=[['name'=>'*','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10]];
foreach([[['ns1.example.net','ns2.example.net'],'unsupported',[]],[['dns1.name-services.com','dns2.name-services.com'],'complete',['A']]] as [$servers,$state,$types]){
    $o=$enom->observation;$o['records']['families']['dns']=['state'=>'complete','records'=>$listed];
    $o['sections']['nameservers']=['name'=>$enom->domain,'generation'=>1,'account_fingerprint'=>$enom->account_fingerprint,'operation_key'=>'ns','at'=>$record['at'],'facts'=>['nameservers'=>$servers]];
    $at=clone $enom;$at->observation=$o;$facts=RecordFamilies::read($at,$now);
    same([$state,$types],[array_column($facts['rows'],'state','kind')['dns'],array_column(RecordFamilies::owner($owned,$facts)->management['dns']['inventory'],'type')],'Enom DNS records count only while the domain uses Enom nameservers');
}
// NameSilo partial glue still blocks update/delete; a separately authorized Add is covered above.
$namesiloFacts=RecordFamilies::read($d,$now);$namesiloSafe=$safe;unset($namesiloSafe['glue']['actions']['glue_add']);
$namesilo=RecordFamilies::owner(new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($owned),'management'=>$namesiloSafe]),$namesiloFacts);
$reviewFailures=[];if($namesilo->management['glue']['actions']!==[]){$reviewFailures[]='NameSilo partial glue gained individual controls';}
$customer=view('domains::management.record-families',['recordFamilies'=>RecordFamilies::read($enom,$now)])->render();
$dom=storefrontDom($customer);
// slop-sweep: a family checked at the page's read time no longer repeats it; the head says it once.
if($dom->query('//time[@data-domains-time and @datetime="2026-11-04T09:00:00+00:00"]')->length!==1||$dom->query('//dd[span[@data-record-family="glue"]]//time[@datetime="2026-11-04T09:00:00+00:00"]')->length!==0){$reviewFailures[]='Customer glue read time is not said once, in the head';}
if(str_contains($customer,'Replacing the whole list')||str_contains($customer,'preflight')){$reviewFailures[]='Customer glue contains staff-only words';}
// Customers never see the registrar's name.
if(preg_match('/\b(enom|namesilo)\b/i',$dom->document->textContent)){$reviewFailures[]='Customer glue names the registrar';}
expect($reviewFailures===[],implode('; ',$reviewFailures));
// Cancellation alone never proves no send. Reuse the engine's terminal no-send proof.
$cancelled=clone $enom;$cancelled->status='cancelled';$cancelled->observation=[];$cancelled->service_id=1;
// This reader fixture has an in-memory holding, so only its operation and audit need storage.
$op=Operation::withoutEvents(fn () => Operation::create(['domain_id'=>$cancelled->id,'service_id'=>1,'server_id'=>$cancelled->server_id,'registrar_key'=>'enom',
    'account_fingerprint'=>$cancelled->account_fingerprint,'authority_generation'=>1,'action'=>'register','operation_key'=>'records-unpaid-closure',
    'term'=>1,'funding_basis'=>'paid_invoice','state'=>'rejected','safe_code'=>UnpaidAcquisitionProof::CODE,
    'completed_at'=>$now,...MoneyFacts::blank(),'cost'=>[],'policy'=>[]]));
DB::transaction(fn () => same(Transition::Applied, OperationWriter::at($now)->recordTerminal((int) $op->id, 'unpaid_closed',
    UnpaidAcquisitionProof::terminalEvidence($op)), 'Unpaid closure audit recorded'));
$cancelled->setRelation('operations',collect([$op->fresh()]));
$facts=RecordFamilies::read($cancelled,$now);$cancelHtml=view('domains::management.record-families',['recordFamilies'=>$facts,'staff'=>true])->render();
expect(str_contains($cancelHtml,'Registration cancelled; no registrar records to check')&&!str_contains($cancelHtml,'Sync this domain'),'No-send cancellation has no fictional inventory');
same('Not applicable', DsState::staff($cancelled)['value'], 'A proved closure has no DNSSEC inventory');
restoreAcquisitionFixture($op->getRawOriginal());
fixturePurchaseAttempt($op, $now);
$op->refresh();
same(SendState::PossiblySent, $op->acquisitionAttemptFacts()?->sendState, 'The grant was spent before the reply was lost');
$cancelled->setRelation('operations', collect([$op]));
same('Unknown', DsState::staff($cancelled)['value'], 'A possible send keeps DNSSEC inventory unknown');
expect(!RecordFamilies::read($cancelled,$now)['cancelled_without_records'],'A possible send cannot use the no-send disposition');
$cancelled->observation=['records'=>$r];
expect(RecordFamilies::read($cancelled,$now)['at']!==null,'Cancellation preserves real historical inventory');
require_once __DIR__.'/Support/staff-panel.php';require_once __DIR__.'/Support/accounts.php';
staffPanel();storefrontViews();$binding=fixtureAccount(1,'namesilo','synthetic-stopped-records');
$staffDomain=Domain::create([...$binding,'domain'=>'orbit-placeholder.com','sld'=>'orbit-placeholder','tld'=>'com','user_id'=>302,'service_id'=>402,'status'=>'active','authority_generation'=>1]);
$record['identity']=ObservationRecords::identity($staffDomain);
$record['settings']['nameservers']['last_good']=['at'=>$record['at'],'facts'=>$record['settings']['nameservers']['facts']];
$record['settings']['contacts']['last_good']=['at'=>$glueAt,'facts'=>['contacts'=>['registrant'=>['first_name'=>'Confirmed','last_name'=>'Registrant','email_address'=>'confirmed@example.net']]]];
$record['families']['glue']=['state'=>'complete','at'=>$glueAt,'records'=>['ns.orbit-placeholder.com'=>'192.0.2.20','ns2.orbit-placeholder.com'=>'192.0.2.21']];
$hostEdit=['identity'=>$record['identity'],'action'=>'glue_update','operation_key'=>'change-glue','sequence'=>2,'confirmed'=>true,
    'at'=>'2026-11-05T11:35:00+00:00','facts'=>['host'=>'ns2.orbit-placeholder.com','ip'=>'192.0.2.99']];
$servers=['ns3.example.net','ns4.example.net'];
$edit=\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection::section($staffDomain,['operation_key'=>'change-delegation','at'=>$dnsAt,'facts'=>['nameservers'=>$servers]]);
$staffDomain->update(['observation'=>['records'=>$record,'management_sequence'=>2,'sections'=>['nameservers'=>$edit],'record_reads'=>[$hostEdit]]]);
$actor=staffUser([\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,'admin.domains.manage']);
$staffPage=static fn($user)=>Livewire\Livewire::actingAs($user)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$staffDomain->id]);
$work=DB::table('domains_observation_work')->where('domain_id',$staffDomain->id);
$work->insert(['server_id'=>1,'account_fingerprint'=>$staffDomain->account_fingerprint,'domain_id'=>$staffDomain->id,'generation'=>1,'due_at'=>0,'safe_code'=>'read_failed','tries'=>5]);
$management=['nameservers'=>['label'=>'Nameservers','current'=>$servers,'actions'=>[],'recordCheckHeld'=>true],
    'contacts'=>['label'=>'Contacts','actions'=>[]],'glue'=>['label'=>'Glue records','records'=>[],'actions'=>['glue_add'=>'/add'],'url'=>'/add']];
$requested=new \Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($owned),'management'=>$management,'owner'=>['name'=>'Requested Owner','email'=>'requested@example.net']]);
$checkHost=static function(DOMXPath $dom,DOMNode $row,string $reader,string $host,string $ip,?string $when)use($check,$same):void{
    $entry=$dom->query('.//li[contains(., "'.$host.'")]|.//span[contains(@class,"domains-ns-list")]/span[contains(., "'.$host.'")]',$row)->item(0);
    $staff=$reader==='staff';
    $check($entry&&str_contains($entry->textContent,$ip),$reader.' address for '.$host);
    $date=$entry?$dom->query('.//time',$entry)->item(0)?->getAttribute('datetime'):null;
    $same($when===null?null:($staff?strtotime($when):substr($when,0,10)),$staff&&$date?strtotime($date):$date,$reader.' confirmation for '.$host);
};
foreach(['edit'=>'read_failed','held'=>'read_deadline'] as $case=>$code){
    if($case==='held'){
        $saved=$staffDomain->observation;
        $saved['records']['families']['ds']['last_good']=['at'=>$glueAt,'records'=>[]];
        $staffDomain->update(['observation'=>$saved]);
        ObservationRecords::hold($staffDomain,'records_unavailable',$now->modify('-1 minute'),'read_failed','ds');
        $partial=RecordFamilies::read($staffDomain->fresh(),$now);
        $same(['ds',false],[$partial['failed_family'],$partial['current_read']],'A later DS hold names DS while the earlier primary failure still blocks editing');
        $work->update(['safe_code'=>$code]);
    }
    ObservationRecords::failPrimary($staffDomain,$case==='edit'?$now->modify('-5 minutes'):$now,$code);
    $status=RecordFamilies::read($staffDomain->fresh(),$now);
    $same([null,$code],[$status['failed_family'],$status['read_code']],$case.' primary failure has no failed family');
    $causeExpected=\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::status($staffDomain,$now)['read_cause'];
    $owner=RecordFamilies::owner($requested,$status);
    $same($management['glue']['actions'],$owner->management['glue']['actions'],'Keep the authorized glue action');
    $same([],$owner->management['dns']['actions'],'Historical DNS grants no edits');
    $customer=storefrontDom(view('domains::show',['domain'=>$owner,'recordFamilies'=>$status,'summary'=>null,'keys'=>['glue_add'=>str_repeat('a',64)]])->render());
    $staff=storefrontDom($staffPage($actor)->assertActionEnabled('sync_now')->html());
    $ds=$staff->query('//*[@data-piece="row"][starts-with(normalize-space(.),"DS records")]')->item(0);
    $refusal=DsState::refusal($staffDomain);
    $check($ds&&$refusal&&substr_count($ds->textContent,$refusal)===1,$case.' failed read keeps the staff DS policy refusal');
    $same($case==='held'?1:0,$staff->query('.//time',$ds)->length,'Only the previously confirmed DS inventory has a date');
    foreach(['staff'=>$staff,'customer'=>$customer] as $reader=>$dom){
        $notices=$dom->query('//*[@data-piece="notice"]');
        $same(1,$notices->length,$case.' one '.$reader.' notice');
        $cause=$notices->item(0)?->textContent??'';
        $check(str_contains($cause,$reader==='staff'?$causeExpected:\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::READ_HELD)&&!str_contains($cause,'DNSSEC'),$case.' '.$reader.' sees the current primary failure');
        foreach(['nameservers'=>['Nameservers',$servers[0],$dnsAt],'contacts'=>['Contacts','Confirmed Registrant',$glueAt],'glue'=>['Glue records','ns.orbit-placeholder.com',$glueAt]] as $kind=>[$label,$value,$at]){
            $row=$dom->query($dom===$staff?'//*[@data-piece="row"][starts-with(normalize-space(.),"'.$label.'")]':'//li[@id="'.$kind.'"]')->item(0);
            $check($row&&str_contains($row->textContent,$value)&&!str_contains($row->textContent,'Requested Owner')&&!str_contains($row->textContent,'ns1.example.net'),$case.' '.$reader.' confirmed '.$kind);
            if($kind==='glue'){
                foreach(['ns.orbit-placeholder.com'=>['192.0.2.20',$at],$hostEdit['facts']['host']=>[$hostEdit['facts']['ip'],$hostEdit['at']]] as $host=>[$ip,$when]){
                    $checkHost($dom,$row,$reader,$host,$ip,$when);
                }
                $check(!str_contains($row->textContent,'192.0.2.21'),$case.' old IP was replaced');
                continue;
            }
            $times=$row?iterator_to_array($dom->query('.//time',$row)):[];
            $same([$dom===$staff?strtotime($at):substr($at,0,10)],array_map(fn($t)=>$dom===$staff?strtotime($t->getAttribute('datetime')):$t->getAttribute('datetime'),$times),$case.' '.$reader.' confirmation time for '.$kind);
        }
    }
    $same(1,$customer->query('//*[@data-piece="notice"]//a')->length,'One customer recovery link');
    $same(1,$staff->query('//button[contains(@*[name()="wire:click"],"sync_now")]')->length,'One staff recovery action');
    $same(1,$staff->query('//*[@data-piece="notice"]//button[contains(@*[name()="wire:click"],"sync_now")]')->length,'Sync acts on the stopped notice');
}
// Enom had budget for two checks. It rotated the unchecked host to the front and retained its old IP.
$saved=$known->observation;
$saved['record_failure']=['identity'=>ObservationRecords::identity($known),'at'=>$now->format(DATE_ATOM),'code'=>'read_failed'];
$hosts=['ns1.orbit-placeholder.com'=>'192.0.2.20','ns2.orbit-placeholder.com'=>'192.0.2.21'];
$unchecked='ns3.orbit-placeholder.com';
$saved['records']['families']['glue']=['state'=>'partial','at'=>$glueAt,'records'=>[$unchecked=>'192.0.2.22']+$hosts,
    'candidates'=>[$unchecked,...array_keys($hosts)],'checked'=>array_keys($hosts)];
$known->observation=$saved;
$owner=RecordFamilies::owner($requested,RecordFamilies::read($known,$now));
$family=$owner->management['glue']['family'];
$same(array_keys($hosts),array_keys($family['confirmed']['value']??[]),'A limited read confirms only the hosts within its budget');
$same(null,$family['confirmed']['at']??null,'Named checks cannot confirm a full list');
$staff=storefrontDom(\Paymenter\Extensions\Servers\Domains\Admin\Support\DomainRows::family($family)->toHtml());
$customer=storefrontDom(view('domains::management.owner-management',['domain'=>$owner,'caps'=>['glue']])->render());
foreach($hosts as $host=>$ip){
    $checkHost($staff,$staff->document,'staff',$host,$ip,$glueAt);
    $checkHost($customer,$customer->query('//li[@id="glue"]')->item(0),'customer',$host,$ip,$glueAt);
}
$saved['records']['families']['glue']['read_failed']=true;
unset($saved['records']['families']['glue']['checked']);
$known->observation=$saved;
$same(null,collect(RecordFamilies::read($known,$now)['rows'])->firstWhere('kind','glue')['confirmed'],'A failed host check cannot confirm retained addresses');
// A later check of one Enom host cannot advance the date of its sibling.
$limited=Domain::create([...fixtureAccount(2,'enom','synthetic-limited-glue'),'domain'=>'limited-placeholder.com','sld'=>'limited-placeholder','tld'=>'com',
    'user_id'=>302,'service_id'=>403,'status'=>'active','authority_generation'=>1]);
$first='ns1.'.$limited->domain;$second='ns2.'.$limited->domain;
ObservationRecords::save($limited,['glue'=>['state'=>'partial','records'=>[$first=>'8.8.8.8',$second=>'1.1.1.1'],
    'candidates'=>[$first,$second],'checked'=>[$first,$second]]],new DateTimeImmutable($glueAt));
\Paymenter\Extensions\Servers\Domains\Management\Records\GlueRecords::prepared($limited,['glue'=>['host'=>$second,'ip'=>'8.8.4.4']],new DateTimeImmutable($hostEdit['at']));
$status=RecordFamilies::read($limited->fresh(),$now);
$owner=RecordFamilies::owner($requested,$status);
$staff=storefrontDom(Livewire\Livewire::actingAs($actor)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$limited->id])->html());
$customer=storefrontDom(view('domains::show',['domain'=>$owner,'recordFamilies'=>$status,'summary'=>null,'keys'=>['glue_add'=>str_repeat('a',64)]])->render());
foreach(['staff'=>$staff,'customer'=>$customer] as $reader=>$dom){
    $row=$dom->query($dom===$staff?'//*[@data-piece="row"][starts-with(normalize-space(.),"Glue records")]':'//li[@id="glue"]')->item(0);
    // Staff read the first host's check time in the records head, so only the later edit has its own date. The customer's row is hosts and addresses.
    $checkHost($dom,$row,$reader,$first,'8.8.8.8',null);
    $checkHost($dom,$row,$reader,$second,'8.8.4.4',$dom===$staff?$hostEdit['at']:null);
    $same($dom===$staff?1:0,$dom->query('.//time',$row)->length,$reader.' shows only host dates the page does not already say');
}
$staffPage(staffUser([\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW]))->assertActionHidden('sync_now');
expect($failures===[],implode("; ",$failures));
$nativeSuccessful=true;echo "Demo C record-family UI passed.\n";
