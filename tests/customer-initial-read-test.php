<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/storefront.php';
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\{RecordFamilies,OwnedDomain,DomainPage};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
\Paymenter\Extensions\Servers\Domains\Installation\FoundationSchema::install();
storefrontViews();
$now=new DateTimeImmutable('2026-11-07T12:00:00+00:00');
$d=new Domain(['id'=>73,'domain'=>'new-placeholder.com','status'=>'active','registrar_key'=>'enom','server_id'=>1,'authority_generation'=>1,'account_fingerprint'=>str_repeat('a',64),'observation'=>[]]);
$page=new OwnedDomain(name:$d->domain,status:'Active',tone:'ok',expiry:'2027-11-07',renewal:'On',renewalPrice:'$10.99',actions:['show'=>'/domains/73'],setup:[],transfer:[],management:['lock'=>['label'=>'Transfer lock','state'=>null,'actions'=>[]]],testEnvironment:true);
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';app('router')->getRoutes()->refreshNameLookups();
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
// The first registrar read is real queued work for this holding.
$work=static function(?array $row)use($d,$now):void {
    Illuminate\Support\Facades\DB::table('domains_observation_work')->delete();
    if($row!==null){Illuminate\Support\Facades\DB::table('domains_observation_work')->insert([...['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint,
        'domain_id'=>$d->id,'generation'=>$d->authority_generation,'phase'=>'holding','due_at'=>$now->getTimestamp()],...$row]);}
};
// Each family renders alone, so a Checking or Missing mark is its own and not the page notice.
$families=static function(array $facts,string $case,bool $checking):void {
    foreach($facts['rows'] as $family){
        $html=view('domains::management.record-family-status',compact('family'))->render();
        same($checking,str_contains($html,'Checking'),$case.': '.$family['kind'].' Checking');
        $word=($family['read_failed']??false)?\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->label():DomainPage::NOT_READ;
        if (!$checking&&!isset($family['confirmed'])) { expect(str_contains(html_entity_decode($html,ENT_QUOTES),$word),$case.': '.$family['kind'].' unread state'); }
    }
};
$work([]);
$facts=RecordFamilies::read($d,$now);$initial=RecordFamilies::owner($page,$facts);
$note=DomainPage::notice($initial);
same(DomainPage::INITIAL_READ,$note['text']??null,'A new active domain has a calm pending notice');
$families($facts,'Queued first read',true);
$html=view('domains::show',['domain'=>$initial,'summary'=>null])->render();
expect(storefrontDom($html)->query('//*[contains(concat(" ",normalize-space(@class)," ")," domains-missing ")]')->length===0,'Initial domain page has no Missing marks, including transfer lock');
expect(!str_contains(strip_tags($html),'No registrar read is queued.'),'Customers do not see staff queue instructions');
// A row that says Checking has nothing current to change: its action is shown turned off until the read finishes.
$lockPage=new OwnedDomain(name:$d->domain,status:'Active',tone:'ok',expiry:'2027-11-07',renewal:'On',renewalPrice:'$10.99',actions:['show'=>'/domains/73'],setup:[],transfer:[],
    management:['lock'=>['label'=>'Transfer lock','state'=>null,'url'=>'/domains/73/lock','actions'=>['lock'=>'/domains/73/lock']],
        'nameservers'=>['label'=>'Nameservers','current'=>['ns1.example.net','ns2.example.net'],'url'=>'/domains/73/nameservers','actions'=>['nameservers'=>'/domains/73/nameservers']]],testEnvironment:true);
$checkingPage=domainPage(view('domains::show',['domain'=>RecordFamilies::owner($lockPage,$facts),'summary'=>null,'keys'=>['lock'=>'fixture-key','nameservers'=>'fixture-key']])->render());
// Nameservers we sent at registration still show, but the row says Checking, so Edit waits too.
foreach(['lock','nameservers'] as $key){same(['checking',null,true,[]],[$checkingPage[$key]['state'],$checkingPage[$key]['opens'],$checkingPage[$key]['blocked'],$checkingPage[$key]['links']],'A Checking row shows its button turned off, with no live link: '.$key);}
// Only queued work that is on time can promise the first read. Otherwise each family is Missing.
foreach(['no queued read'=>[null,false],'running read'=>[['due_at'=>$now->getTimestamp()-7200,'lease_until'=>$now->getTimestamp()+300,'claim'=>str_repeat('c',32)],true],
    'overdue read'=>[['due_at'=>$now->getTimestamp()-7200],false],'paused records'=>[['safe_code'=>'records_disabled'],false],
    'stopped read'=>[['safe_code'=>'read_unavailable','tries'=>5],false]] as $case=>[$row,$checking]){
    $work($row);$facts=RecordFamilies::read($d,$now);
    same($checking,$facts['initial_read_pending'],$case.' sets the first-read promise');
    same($checking,(DomainPage::notice(RecordFamilies::owner($page,$facts))['text']??null)===DomainPage::INITIAL_READ,$case.' sets the first-read notice');
    if($case==='overdue read'){
        $off=new OwnedDomain(...[...get_object_vars($page),'changesUnavailable'=>true,'changesRefused'=>RuntimeIneligible::PROCESSING_DISABLED]);
        $customer=storefrontDom(view('domains::show',['domain'=>RecordFamilies::owner($off,$facts),'recordFamilies'=>$facts,'summary'=>null])->render());
        $notice=$customer->query('//*[@data-piece="notice"]')->item(0)?->textContent??'';
        expect(!str_contains($notice,DomainPage::READ_BLOCKS)&&substr_count($notice,DomainPage::PAUSED)===1,'With an overdue read, the notice is the reason Orders have paused changes');
    }
    if($case==='stopped read'){
        // Registration left nameservers but the first read never gave a DNS list, so the editor stays closed and the page says why.
        $dns=new OwnedDomain(...[...get_object_vars($page),'management'=>['dns'=>['label'=>'DNS records','url'=>'/domains/73/dns','actions'=>['dns'=>'/domains/73/dns']]]]);
        // The page hides DNSSEC at the registrar's own nameservers, so its closed editor needs no line.
        $ds=new OwnedDomain(...[...get_object_vars($page),'management'=>['ds'=>['label'=>'DNSSEC','url'=>'/domains/73/dnssec','actions'=>['ds_delete'=>'/domains/73/dnssec']]]]);
        same([DomainPage::READ_BLOCKS,null,null],array_map(static fn($shown)=>RecordFamilies::owner($shown,$facts)->recordNotice,[$dns,$ds,$page]),'A stopped first read explains the DNS editor it keeps closed, and says nothing when no editor waits');
    }
    $families($facts,ucfirst($case),$checking);
}
// Paused records may mean Orders off or record checks not set up: customers get the plain not-read note, staff the account reason.
$work(['safe_code'=>'records_disabled']);$paused=RecordFamilies::read($d,$now);$pausedNote=static fn(bool $staff)=>strip_tags(view('domains::management.record-read-note',['recordFamilies'=>$paused,'staff'=>$staff])->render());
expect($paused['records_paused']&&str_contains($pausedNote(false),DomainPage::NOT_READ_NOTE),'Customers read the plain note for paused records, with no notice on the page');
expect(!str_contains($pausedNote(true),DomainPage::NOT_READ_NOTE)&&trim($pausedNote(true))!=='','Staff keep the account reason for paused records');
// Staff: a read that is due but not started waits in the account's read queue; the line does not show a past time as the next read.
$work(['due_at'=>$now->getTimestamp()-600]);$queued=RecordFamilies::read($d,$now);
same(true,$queued['read_queued'],'A due read that has not started is queued');
$staffLine=storefrontDom(view('domains::management.record-families',['recordFamilies'=>$queued,'staff'=>true])->render())->query('//p[starts-with(normalize-space(.),"Next read:")]');
expect($staffLine->length===1&&str_contains($staffLine->item(0)->textContent,'Waiting its turn in the account’s read queue, due since'),'Staff read that a due read waits its turn');
// After a complete read a due follow-up is quiet until a worker claims it. Staff have their own sync notice.
foreach ([false,true] as $running) {
    $work($running ? ['claim'=>str_repeat('r',32),'lease_until'=>$now->getTimestamp()+60] : []);
    $follow=RecordFamilies::read($d,$now);
    $follow['initial_read_pending']=false;
    $follow['rows']=[['state'=>'complete']];
    foreach ([false,true] as $staff) {
        $followNote=view('domains::management.record-read-note',['recordFamilies'=>$follow,'staff'=>$staff])->render();
        same($running&&!$staff,trim(strip_tags($followNote))!=='','Only a running follow-up needs a customer progress note');
    }
}
$work([]);
$op=new Operation(['id'=>1,'action'=>'register','state'=>'succeeded','authority_generation'=>1,'account_fingerprint'=>$d->account_fingerprint,'payload'=>['nameservers'=>['ns1.example.net','ns2.example.net']],'policy'=>['reconciliation'=>['observed_corrections'=>['nameservers']]]]);
same(false,RegistrationDns::pending($op,$d),'An unconfirmed registration warning does not ask for DNS repairs');
$d->observation=ObservationProjection::recordNameservers($d,NameserverEvidence::requested(['ns3.example.net','ns4.example.net'],'registration_request',$now));
same(false,RegistrationDns::pending($op,$d),'Requested nameservers cannot prove a mismatch');
$d->observation=ObservationProjection::recordNameservers($d,NameserverEvidence::observed(['ns3.example.net','ns4.example.net'],'enom_getdns',$now));
same(true,RegistrationDns::pending($op,$d),'A confirmed mismatch retains the repair path');
$d->observation=ObservationProjection::recordNameservers($d,NameserverEvidence::observed(['ns2.example.net','ns1.example.net'],'enom_getdns',$now));
same(false,RegistrationDns::pending($op,$d),'An equivalent confirmed list clears the warning');
$d->observation=['record_failure'=>['identity'=>ObservationRecords::identity($d),'code'=>'domain_not_in_account']];
$facts=RecordFamilies::read($d,$now);$failed=RecordFamilies::owner($page,$facts);
expect((DomainPage::notice($failed)['text']??null)!==($note['text']??null),'A real registrar failure cannot promise the initial pending state');
$families($facts,'Failed read with queued work',false);
// Customers read State words for a partial or unsupported family, never the raw read status.
$State=Paymenter\Extensions\Servers\Domains\Presentation\State::class;
$base=[...$facts['rows'][0],'read_checking'=>false,'initial_read_pending'=>false,'read_failed'=>false];
foreach([[['state'=>'unsupported','value'=>'Unsupported'],$State::NotSupported],[['state'=>'partial','value'=>'Partial'],$State::NotReadYet],
    [['state'=>'partial','value'=>'Partial','read_failed'=>true],$State::CouldntRead],[['state'=>'partial','value'=>'Partial','read_checking'=>true],$State::Checking]] as [$over,$want]){
    $family=[...$base,...$over];
    same($want->label(),trim(storefrontDom(view('domains::management.record-family-status',compact('family'))->render())->query('//*[@data-record-family]//*[@data-domains-tone]')->item(0)?->textContent??''),'A customer '.$over['state'].' family reads '.$want->label());
}
$nativeSuccessful=true;echo "Initial registrar read and confirmed nameserver mismatch passed.\n";
