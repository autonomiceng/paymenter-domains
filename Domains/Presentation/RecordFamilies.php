<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use App\Helpers\ExtensionHelper;
use App\Models\Service;
use Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementNameservers,ManagementProgress,OwnerNameservers};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord,SiteDnsDefault};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Profiles,RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\NameHosting;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    ObservationProjection, ObservationRecords, ReadProjection,
};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value;
/** No inferred completeness or edit grants. Last-good evidence remains historical after a failed read. */
final class RecordFamilies
{
    /** Under our own place on the DNS records row: the hosting that would serve the domain is suspended. */
    public const SUSPENDED='Hosting suspended';
    /** Beside each place on the DNS records row: whether its records answer for the domain. */
    public const IN_USE='In use', NOT_IN_USE='Not in use';
    /** Nameservers that are neither ours nor the registrar's, on that row and in the nameserver editor. */
    public const OTHER='Another provider';
    /** The registrar keeps SRV records apart and that list is unread, so nobody knows how many DNS records there are. */
    public static function srvUnread(string $registrar,?array $srv): bool { return $srv===null&&(Profiles::of($registrar)?->separateSrv??true); }
    /** On the customer's Contacts row for an owner only the registrar has: it can be an earlier one, so no name. */
    public const ON_FILE='On file with the registrar';
    public static function owner(OwnedDomain $page,array $facts): OwnedDomain
    {
        $management=$page->management;$had=[];
        // While others answer, the registrar's list is only saved. Its line on the DNS records row keeps the page, whether that page can edit, and the count, which the nameserver editor repeats before a switch. An unread SRV list leaves no count.
        $idle=null;$dns=$management['dns']??[];
        if ($dns['saved']??false) {
            $canOpen=isset($dns['actions']['dns']);
            if (isset($dns['records']) || $canOpen && Profiles::of($facts['registrar_key'])?->readsSavedDnsOnEdit) {
                $count=!isset($dns['records']) || self::srvUnread($facts['registrar_key'],$management['srv']['records']??null)
                    ? null : count($dns['records'])+count($dns['fixed'])+count($management['srv']['records']??[]);
                $idle=['url'=>$dns['url'],'edit'=>empty($dns['blocked'])&&$canOpen,'count'=>$count];
            }
            unset($management['dns'],$management['srv']);
        }
        foreach($facts['rows'] as $family){$key=$family['kind'];
            if ($key==='contacts') {
                $family['on_file']=isset($family['owner']);unset($family['owner']);
                if (isset($family['confirmed'])) { $family['confirmed']['value']=[self::ON_FILE]; }
            }
            $section=$management[$key]??['label'=>$family['label'],'actions'=>[],'url'=>null,'family_only'=>true];
            $section['family']=$family;$had[$key]=$section['actions'];
            // Contacts that cannot change now show the owner, whatever was asked before. A running change keeps its own line.
            if ($key==='contacts'&&!$section['actions']&&!isset($section['waiting'])&&!($section['progress']['pending']??false)) { $section['family_only']=true; }
            if ($key==='dns'&&$idle) { $section['idle']=$idle; }
            if ($key==='dns'&&isset($section['records'])&&self::srvUnread($facts['registrar_key'],$management['srv']['records']??null)) { $section['partial']=true; }
            // A failed recheck can leave only the last confirmed DNS list for the owner to copy.
            if ($key === 'dns' && !empty($section['unavailable']) && !$facts['current_read'] && isset($family['confirmed'])) {
                $section['inventory'] = $family['confirmed']['value'];
            }
            // Missing inventory and reads without settings cannot revoke controls granted by management.
            if(!$facts['current_read']||($facts['settings'][$key]['expectation']??null)==='unknown'){$management[$key]=$section;continue;}
            if($family['state']!=='complete'){
                $allowed=$key!=='glue'?[]:($family['state']==='partial'&&Profiles::of($facts['registrar_key']??null)?->glueByHost
                    ? ['glue_add'=>true,'glue_update'=>true,'glue_delete'=>true]:['glue_add'=>true]);
                $section['actions']=array_intersect_key($section['actions'],$allowed);
                $section['family_only']=$section['actions']===[];
            }
            if ($key==='dns') {
                $dns=$facts['families']['dns'];$section['inventory']=$dns['records']??[];
                if (!$section['inventory'] && $family['state']==='unknown' && !empty($dns['last_good']['records'])) {
                    $section['inventory']=$dns['last_good']['records'];$section['historical_at']=$dns['last_good_at'];
                }
            }
            $management[$key]=$section;
        }
        if (!$page->redemption && isset($facts['hosting'])) {
            $management['dns']['panel']=self::panel($facts['hosting']);
        } elseif (!$page->redemption && !$page->departureSuspected && view()->exists('components.domain-actions')) {
            $management['hosting']=['actions'=>['hosting'=>true]];
        }
        // Something the customer could normally change is closed for want of a confirmed read: a granted action was taken away above, or the DNS editor has no list to open (DomainSheet::opens).
        // A registrar that doesn't keep these records closes them whatever was read, and a DS row nobody sees closes nothing.
        $blocked=collect($had)->contains(static fn(array $actions,string $key):bool=>$management[$key]['family']['state']!=='unsupported'
            &&($key!=='ds'||DomainSheet::showsDs($management,$page->redemption))
            &&(array_diff_key($actions,$management[$key]['actions'])!==[]||$key==='dns'&&$actions!==[]&&!isset($management[$key]['records'])));
        return new OwnedDomain(...[...get_object_vars($page),'management'=>$management,'recordNotice'=>$facts['notice']&&$blocked?DomainPage::READ_BLOCKS:null]);
    }
    /** Every saved DNS record as one list. SRV records are saved apart at some registrars and read here with the rest. */
    public static function dnsInventory(array $section, array $srv = []): array
    {
        $records = $section['inventory'] ?? [];
        foreach ($records as $i => $record) {
            if ($record['type'] === 'CAA' && isset($record['record_id'])) { $records[$i]['address'] = DnsPage::value(RegistrarRegistry::dnsFields($record))[0]; }
        }
        foreach ($srv as $record) {
            $records[] = ['name' => DnsRecord::owner(['type' => 'SRV'] + $record + ['name' => '']), 'type' => 'SRV', 'address' => implode(' ', [$record['priority'], $record['weight'], $record['port'], $record['target']])];
        }
        return $records;
    }

    /** A single renderer for the two panels. A missing proof never borrows the time of the failed attempt. $shown holds the read times the page says above the rows; a value at one of them gives no date of its own. */
    public static function value(array $row, Reader $reader, array $shown = []): Value
    {
        $state=$row['state']; $kind=$row['kind']??null; $day=static fn(string $at)=>Fact::date(strtotime($at),$reader); $own=static fn(?string $at)=>$at&&!in_array($day($at),array_map($day,array_filter($shown)));
        $note=($row['note']??'')?:null;
        if ($state==='unsupported') { return Value::state(State::NotSupported,$reader,$note); }
        if ($row['read_failed']??false) {
            $proof=$row['confirmed']??null;
            // The owner can still copy the confirmed ordinary records, but without the SRV list nobody can count them all.
            if (!$proof||($row['partial']??false)) { return Value::state(State::CouldntRead,$reader); }
            $at=$own($proof['at']??null)?Fact::date(strtotime($proof['at']),$reader):null; $v=$proof['value'];
            if ($kind==='glue') {
                $groups=[]; $items=[]; $dates=[];
                foreach ($v as $host=>$entry) { $groups[$entry['at']][]=$host.' '.$entry['ip']; }
                if (!$v&&$proof['removed']) { $groups[$proof['removed']]=['0 records']; }
                foreach ($groups as $when=>$lines) {
                    array_push($items,...$lines);
                    $date=Fact::date(strtotime($when),$reader,$when===$proof['at']?'Checked':'Last confirmed');
                    foreach ($own($when)?(isset($proof['at'])?[end($lines)]:$lines):[] as $line) { $dates[$line]=$date; }
                }
                $list=isset($groups[$proof['at']])?null:$at;
                return Value::fact(Fact::lines($items?:['0 records'],$dates),$list?'Checked':null,$list);
            }
            if ($kind==='ds'||is_bool($v)) { return Value::plain($v?Plain::On:Plain::Off,$at?'Last confirmed':null,$at); }
            $items=match($kind) {
                'nameservers','contacts'=>array_values($v),
                default=>[($n=count($v)+($row['srv']??0)).' '.($kind==='flags'?'setting':'record').($n===1?'':'s')],
            };
            return Value::fact(Fact::lines($items),$at?'Last confirmed':null,$at);
        }
        if ($state==='complete') { return Value::fact(isset($row['hosts'][0])&&$kind==='nameservers'?Fact::lines($row['hosts']):Fact::names([$row['counted']])); }
        if ($row['limited']??false) {
            $items=$dates=[];
            foreach ($row['known_glue'] as $host=>$ip) {
                $items[]=$line=$host.' '.$ip;
                if ($own($when=$row['confirmed']['value'][$host]['at']??null)) { $dates[$line]=Fact::date(strtotime($when),$reader,'Last confirmed'); }
            }
            return Value::fact(Fact::lines($items?:['No known records'],$dates),$note);
        }
        $word=match(true){
            ($row['read_checking']??false)||($row['initial_read_pending']??false)=>State::Checking,
            $state==='partial'&&$reader===Reader::Staff=>State::NeedsReview,default=>State::NotReadYet,
        };
        return Value::state($word,$reader,$note);
    }
    /** Whose nameservers these are when they are not the registrar's: ours with the hosting that serves the domain, ours alone, or another provider's.
     * Only active hosting with a server counts for DNSSEC. */
    public static function dnsHost(Domain $d,array $servers): string
    {
        $set=static fn(array $hosts)=>collect($hosts)->map(fn($host)=>strtolower(rtrim((string)$host,'.')))->sort()->values()->all();
        $ours=AccountPageReads::get(__METHOD__,'site',static fn()=>$set(SiteDnsDefault::profile()?->nameservers??[]));
        if(!$ours||$set($servers)!==$ours){return 'other';}
        return self::serves(self::hosting($d))?'hosting':'ours';
    }
    /** The customer's hosting for this domain, whoever answers for it: active before suspended, a plan with a server first. The editor and the records row must agree on the same service during this page read. */
    private static function hosting(Domain $d): ?Service
    {
        return AccountPageReads::get(__METHOD__,$d->user_id.':'.$d->domain,fn()=>NameHosting::services($d->user_id,$d->domain)
            ->whereIn('status',[Service::STATUS_ACTIVE,Service::STATUS_SUSPENDED])->orderBy('status')
            ->withExists(['product as has_server'=>fn($q)=>$q->whereNotNull('server_id')])->orderByDesc('has_server')->first());
    }
    private static function serves(?Service $hosting): bool { return $hosting?->status===Service::STATUS_ACTIVE&&$hosting->has_server; }
    /** The places that keep this domain's DNS records, the one in use first: another provider when it answers, our own DNS while we answer or the hosting is active, then the registrar.
     * @param ?string $host who answers (dnsHost, or registrar); null while the nameservers are unread, and then nobody can say @return list<array{key:string,name:string,in_use:bool}> */
    public static function places(?string $host,bool $hosted,string $registrar): array
    {
        if ($host===null) { return []; }
        $ours=in_array($host,['ours','hosting'],true);
        $names=array_filter(['other'=>$host==='other'?self::OTHER:'','ours'=>$ours||$hosted?CompanyLabels::company():'','registrar'=>$registrar]);
        if ($host==='registrar') { $names=['registrar'=>$registrar]+$names; }
        return array_map(static fn(string $key,string $name):array=>['key'=>$key,'name'=>$name,'in_use'=>$key===($ours?'ours':$host)],array_keys($names),$names);
    }
    /** The DNS records row by place for staff. Under our name: that the hosting is suspended. Under the registrar's: $under, or what it keeps while in use. The registrar's line takes the row's actions.
     * Empty after a failed read of the registrar's own records, which keeps its words (value). @return list<array{key:string,name:string,in_use:bool,under:?string,actions:bool}> */
    public static function lines(array $row,?string $under): array
    {
        if ($row['state']!=='unsupported'&&($row['state']!=='complete'||($row['read_failed']??false))) { return []; }
        return array_map(static fn(array $place):array=>$place+['actions'=>$place['key']==='registrar','under'=>match($place['key']){'ours'=>($row['suspended']??false)?self::SUSPENDED:null,'registrar'=>$under??($place['in_use']?$row['counted']:null),default=>null}],$row['places']??[]);
    }
    /** Where the customer manages the hosting's DNS: the server's own button, named Control panel, or the service itself while it is suspended. Function buttons must run on the service page.
     * A server that can open its panel signed in gives sign_in, a route on this site that takes the form's POST; url is then the panel's login page.
     * Staff who may open the service get the same button (ViewDomain), and their own page for the service where the customer gets it. */
    public static function panel(Service $hosting): ?array
    {
        if ($hosting->status===Service::STATUS_SUSPENDED) { return ['url'=>route('services.show',$hosting->id),'label'=>'View hosting']; }
        if (!self::serves($hosting)) { return null; }
        try {
            if (!ExtensionHelper::hasFunction($hosting->product->server,'getActions')) { return null; }
            foreach (ExtensionHelper::getActions($hosting) as $action) {
                if (($action['type']??null)==='button'
                    && is_string($action['url']??null) && trim($action['url'])!==''
                    && is_string($action['label']??null) && trim($action['label'])!=='') {
                    return ['label'=>'Control panel','external'=>true]+(filled($action['sign_in']??null)?['sign_in'=>url()->query($action['sign_in'],['page'=>'dns'])]:[])+array_intersect_key($action,['url'=>true,'target'=>true]);
                }
            }
        } catch (\Throwable $error) { UnexpectedError::log($error,'hosting actions',$hosting->id); }
        return null;
    }
    /** Whether the staff records head says when the next read is ($state: read()). A read that is scheduled as usual has no line there. */
    public static function saysNextRead(array $state): bool
    {
        return !($state['cancelled_without_records']??false)&&(($state['not_at_registrar']??null)!==null||($state['read_queued']??false)||($state['next_read']??$state['read_retry_at']??null)===null);
    }
    public static function read(Domain $d,\DateTimeImmutable $now): array
    {
        $readable=true;
        try{$status=ObservationProjection::recordStatus($d,$now);$status=ReadProjection::failure($d,$status)+$status;$hold=$status['hold_reason'];
            $currentRead=$status['at']!==null&&($d->observation['record_failure']['identity']??null)!==ObservationRecords::identity($d);}
        catch(\Illuminate\Contracts\Encryption\DecryptException){$readable=false;$empty=clone $d;$empty->observation=[];$status=ObservationProjection::recordStatus($empty,$now);$hold=null;$currentRead=false;}
        // A definite absence is the departure check's finding, said on its own rows. The records keep their last read, so DNS stays usable.
        $absence=$readable&&DepartureChecks::suspected($d)&&($d->observation['record_failure']['code']??null)==='domain_not_in_account';
        if($absence){
            $kept=clone $d;$p=$kept->observation;unset($p['record_failure']);$kept->observation=$p;$last=ObservationProjection::recordStatus($kept,$now);
            $status=[...$status,'families'=>$last['families'],'settings'=>$last['settings'],'stale'=>$last['stale']];$currentRead=$last['at']!==null;
        }
        $cancelled=false;
        if($readable&&in_array($d->status,['cancelled','registration_rejected','transfer_rejected'],true)&&empty($d->observation['records'])&&$status['at']===null&&$d->provider_domain_id===null&&$d->provider_expires_at===null){
            $ops=$d->operations;
            // An unpaid order that never went out, or a paid one whose every request provably closed unsent (OperationTerminalProof).
            $never=$ops->count()===1&&\Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof::terminal($ops->first(),$d)
                ||$ops->isNotEmpty()&&$ops->every(fn($op)=>\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof::safe($op,$d));
            $cancelled=$never?($ops->contains('action','transfer')?'transfer':'registration'):false;
        }
        // A registration or transfer that has not finished has nothing at the registrar to read yet. Staff read that once, not a Missing per family.
        // Registration failures belong to the acquisition request; active domains keep their read recovery lines.
        $notYet=$readable&&!$cancelled&&in_array($d->status,Domain::PENDING,true)&&empty($d->observation['records'])
            &&$status['at']===null&&$status['last_complete_at']===null&&($d->status==='registration_pending'||!$status['read_code']&&!$status['read_stopped'])?($d->status==='transfer_pending'?'transfer':'registration'):null;
        // Reuse the editor's identity-checked, sequence-ordered readback projection.
        if($currentRead){$sections=ObservationProjection::sections($d,$reads);$dns=$sections['dns']??null;
            if(isset($dns['facts']['records'],$dns['at'])&&$dns['at']>=($status['families']['dns']['at']??'')){
                $status['families']['dns']=[...$status['families']['dns'],'records'=>$dns['facts']['records'],'state'=>'complete','at'=>$dns['at']];
            }
        }
        $initial=$readable&&!$cancelled&&$d->status==='active'&&$status['last_complete_at']===null&&!$hold&&empty($status['primary'])&&!$status['read_code']&&!$status['read_stopped']&&!$status['records_paused']
            &&$status['next_read']!==null&&!$status['read_overdue'];
        $stopped=$status['read_stopped']||$status['resume'];
        $failed=!$absence&&!$notYet&&!$cancelled&&($stopped||$status['read_code']||$status['failed_family']||!empty($status['primary']));
        // A failed read still in its quick retries is waiting on the registrar, so it reads Checking; red stays for a stop.
        $status['notice']=$failed?(!$stopped&&$status['read_retry_at']!==null?State::Checking:State::Failed):(!$absence&&!$notYet&&!$cancelled&&$status['read_overdue']?State::OutOfDate:null);
        $confirmed=$failed&&$readable?ReadProjection::confirmed($d,$now):[];
        $status['switches']=array_intersect_key($confirmed,array_flip(['locked','privacy','auto_renew']));
        // Enom keeps a DNS list for every domain, and a domain can leave its registrar's nameservers before the next read. Nothing on the
        // internet uses that list then, so nobody reads it as the domain's records.
        $servers=$readable?ObservationProjection::nameservers($d):null;$host=$hosting=null;
        if($observed=$servers?->state==='observed'){$status['settings']['nameservers']['facts']['nameservers']=$servers->nameservers;$host=Profiles::of($d->registrar_key)?->hostsDns($servers->nameservers)?'registrar':self::dnsHost($d,$servers->nameservers);$hosting=self::hosting($d);}
        if ($hosting) { $status['hosting']=$hosting; }
        if($host!==null&&$host!=='registrar'){
            foreach(['dns','srv'] as $kind){$status['families'][$kind]=['expectation'=>'unsupported','state'=>'unknown','records'=>[],'last_good'=>null]+$status['families'][$kind];}
        }
        $outside=$status['families']['dns']['expectation']==='unsupported';
        // While a nameserver change is on its way nobody knows who answers, so neither page names a place or opens one.
        $moving=ManagementProgress::for($d)['nameservers']['pending']??false;
        $rows=[];
        foreach(['settings'=>['nameservers'=>'Nameservers','contacts'=>'Contacts','flags'=>'Domain settings'],'families'=>['dns'=>'DNS records','srv'=>'SRV records','ds'=>'DS records','glue'=>'Glue records']] as $group=>$labels){
            foreach($labels as $kind=>$label){$f=$status[$group][$kind];$state=$f['expectation']==='unsupported'?'unsupported':$f['state'];
                $limited=$kind==='glue'&&$state==='partial'&&empty($f['read_failed'])&&Profiles::of($d->registrar_key)?->glueByHost;
                if($limited){$f['records']=$sections['known_glue']??$f['records'];}
                $count=count($f['records']??($f['facts']['nameservers']??$f['facts']['contacts']??$f['facts']??[]));
                if($kind==='flags'){$count=count(array_filter($f['facts']??[],static fn($value)=>$value!==null));}
                // One count for every saved DNS record: SRV has no row of its own.
                if($kind==='dns'){$count+=count($status['families']['srv']['records']??[]);}
                $unit=match($kind){'nameservers'=>'nameservers','contacts'=>'contacts','flags'=>'settings',default=>'records'};if($count===1){$unit=rtrim($unit,'s');}
                $counted=$count.' '.$unit;
                $note=$kind==='dns'&&$outside&&in_array($host,[null,'registrar'],true)?'Ask your DNS host for these records.':'';
                $rows[]=['read_stopped'=>$stopped,...array_intersect_key($status,array_flip(['next_read','read_checking','read_cause','records_paused'])),'initial_read_pending'=>$initial,'read_failed'=>$failed,'count'=>$count,'kind'=>$kind,'label'=>$label,'state'=>$state,'value'=>ucfirst($state),'at'=>$f['at'],'last_good_at'=>$f['last_good_at'],
                    'confirmed'=>$confirmed[$kind]??null,'counted'=>$counted,
                    ...($kind==='dns'?['host'=>$host,'switch'=>$host==='registrar'&&self::serves($hosting)&&OwnerNameservers::takes($d,SiteDnsDefault::profile()?->nameservers??[]),'moving'=>$moving,'places'=>$moving?[]:self::places($host,self::serves($hosting),ManagementNameservers::registrar($d)),'hosting'=>$hosting?->id,'suspended'=>$hosting?->status===Service::STATUS_SUSPENDED,'srv'=>count($confirmed['srv']['value']??[]),'partial'=>self::srvUnread($d->registrar_key,$confirmed['srv']['value']??null)]:[]),'note'=>$note];
                $index=array_key_last($rows);
                if($cancelled){$rows[$index]['value']='Not applicable';}
                // The names we can stand behind: the nameservers that answer, or a full read's.
                if($kind==='glue'){ $rows[$index]['hosts']=$state==='complete'?array_keys($f['records']??[]):[]; }
                if($kind==='contacts'){ $rows[$index]['owner']=$state==='complete'?SavedContacts::owner($f['facts']['contacts']??[]):null; }
                if($kind==='nameservers'){ $rows[$index]['hosts']=$observed||$state==='complete'?$f['facts']['nameservers']??[]:[]; }
                if($limited){
                    $rows[$index]+=['limited'=>true,'known_glue'=>$f['records']];
                    if(!$failed){$rows[$index]['confirmed']=ReadProjection::confirmed($d,$now,$reads)['glue']??null;}
                }
            }
        }
        $missing=array_column(array_filter($rows,fn($row)=>$row['kind']===$status['failed_family']||(!in_array($row['state'],['complete','unsupported'],true)&&empty($row['limited']))),'kind');
        $status['staff_scope']=$failed?' This affects DNS'.(!$missing||in_array('flags',$missing,true)?' and Registration.':'.'):'';
        if($cancelled){$status['stale']=false;}
        return [...$status,'read_failed'=>$failed,'read_queued'=>$status['next_read']!==null&&$status['next_read']<=$now->getTimestamp(),'initial_read_pending'=>$initial,'registrar_key'=>$d->registrar_key,'cancelled_without_records'=>$cancelled,'not_at_registrar'=>$notYet,'current_read'=>$currentRead,'rows'=>$rows,'staff_hold'=>match($hold){'budget_exhausted','call_cap'=>'Account call limit reached.','caa_unsupported'=>'CAA records cannot be read from Enom here. Manage DNS at Enom.',default=>null}];
    }
}
