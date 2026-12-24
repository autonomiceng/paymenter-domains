<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use App\Helpers\ExtensionHelper;
use App\Models\Service;
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord,SiteDnsDefault};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    ObservationProjection, ObservationRecords, ReadProjection,
};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value;
/** No inferred completeness or edit grants. Last-good evidence remains historical after a failed read. */
final class RecordFamilies
{
    /** The registrar keeps SRV records apart and that list is unread, so nobody knows how many DNS records there are. */
    public static function srvUnread(string $registrar,?array $srv): bool { return $srv===null&&!RegistrarRegistry::dnsDelta($registrar); }
    public static function owner(OwnedDomain $page,array $facts): OwnedDomain
    {
        $management=$page->management;
        foreach($facts['rows'] as $family){$key=$family['kind'];
            $section=$management[$key]??['label'=>$family['label'],'actions'=>[],'url'=>null,'family_only'=>true];
            $section['family']=$family;
            if ($key==='dns'&&isset($section['records'])&&self::srvUnread($facts['registrar_key'],$management['srv']['records']??null)) { $section['partial']=true; }
            // While the registrar's nameservers don't answer, the row says what is saved there for later.
            if ($key==='dns'&&($section['saved']??false)&&isset($section['records'])) {
                $management[$key]=[...$section,'prepared'=>count($section['records'])+count($section['fixed'])+count($management['srv']['records']??[])];continue;
            }
            // A failed recheck can leave only the last confirmed DNS list for the owner to copy.
            if ($key === 'dns' && !empty($section['unavailable']) && !$facts['current_read'] && isset($family['confirmed'])) {
                $section['inventory'] = $family['confirmed']['value'];
                $section['caa'] = $facts['caa'];
                $section['caa_at'] = $facts['caa_at'];
            }
            // Missing inventory and legacy reads without settings cannot revoke controls granted by management.
            if(!$facts['current_read']||($facts['settings'][$key]['expectation']??null)==='unknown'){$management[$key]=$section;continue;}
            if($family['state']!=='complete'){
                $allowed=$key!=='glue'?[]:($family['state']==='partial'&&RegistrarRegistry::namedGlue($facts['registrar_key']??'')
                    ? ['glue_add'=>true,'glue_update'=>true,'glue_delete'=>true]:['glue_add'=>true]);
                $section['actions']=array_intersect_key($section['actions'],$allowed);
                $section['family_only']=$section['actions']===[];
            }
            if($key==='dns'){$section['inventory']=$facts['families']['dns']['records']??[];$section['caa']=$facts['caa'];$section['caa_at']=$facts['caa_at'];
                $section['fixed']=[...array_values(array_filter($section['fixed']??[],fn($r)=>($r['type']??null)!=='CAA')),...array_map(fn($r)=>['name'=>$r['name'],'type'=>'CAA','address'=>$r['value'],'ttl'=>$r['ttl']],$facts['caa'])];}
            $management[$key]=$section;
        }
        if (!$page->redemption && isset($facts['hosting'])) {
            $management['dns']['panel']=self::panel($facts['hosting']);
        } elseif (!$page->redemption && !$page->departureSuspected && view()->exists('components.domain-actions')) {
            $management['hosting']=['actions'=>['hosting'=>true]];
        }
        return new OwnedDomain(...[...get_object_vars($page),'management'=>$management,'recordNotice'=>$facts['notice']?DomainPage::READ_HELD.($facts['last_complete_at']?' Last updated '.Fact::date(strtotime($facts['last_complete_at']),Reader::Customer)->text.'.':''):null]);
    }
    /** Every saved DNS record as one list. SRV records are saved apart at some registrars and read here with the rest. */
    public static function dnsInventory(array $section, array $srv = []): array
    {
        $records = array_values(array_filter($section['inventory'] ?? [], fn ($record) => ($record['type'] ?? null) !== 'CAA'));
        foreach ($srv as $record) {
            $records[] = ['name' => DnsRecord::owner(['type' => 'SRV'] + $record + ['name' => '']), 'type' => 'SRV', 'address' => implode(' ', [$record['priority'], $record['weight'], $record['port'], $record['target']])];
        }
        foreach ($section['caa'] ?? [] as $caa) {
            $records[] = ['name' => $caa['name'], 'type' => 'CAA', 'address' => $caa['value'], 'ttl' => $caa['ttl']];
        }
        return $records;
    }

    /** A single renderer for the two panels. A missing proof never borrows the time of the failed attempt. $shown holds the read times the page says above the rows; a value at one of them gives no date of its own. */
    public static function value(array $row, Reader $reader, array $shown = []): Value
    {
        $state=$row['state']; $kind=$row['kind']??null; $day=static fn(string $at)=>Fact::date(strtotime($at),$reader); $own=static fn(?string $at)=>$at&&!in_array($day($at),array_map($day,array_filter($shown)));
        $note=($row[$reader===Reader::Staff?'staff':'customer']??'')?:null;
        if ($state==='unsupported'&&isset($row['hosting'])) { return Value::fact(Fact::lines([$note])); }
        // Our own nameservers without hosting: the row opens a ticket and has no value (DomainSheet). This one is for a row that opens nothing now.
        if ($state==='unsupported'&&$reader===Reader::Customer&&($row['host']??null)==='ours') { return Value::state(State::NotReadYet,$reader); }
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
                    $date=Fact::date(strtotime($when),$reader,$when===$proof['at']?'Last full list':'Last confirmed');
                    foreach ($own($when)?(isset($proof['at'])?[end($lines)]:$lines):[] as $line) { $dates[$line]=$date; }
                }
                $list=isset($groups[$proof['at']])?null:$at;
                return Value::fact(Fact::lines($items?:['0 records'],$dates),$list?'Last full list':null,$list);
            }
            if ($kind==='ds'||is_bool($v)) { return Value::plain($v?Plain::On:Plain::Off,$at?'Last confirmed':null,$at); }
            $items=match($kind) {
                'nameservers','contacts'=>array_values($v),
                default=>[($n=count($v)+($row['srv']??0)).' '.($kind==='flags'?'setting':'record').($n===1?'':'s')],
            };
            return Value::fact(Fact::lines($items),$at?'Last confirmed':null,$at);
        }
        if ($state==='complete') { return Value::fact(Fact::names([$row['counted']])); }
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
    /** Only active hosting with a server counts for DNSSEC. Other matching services still name the row.
     * @return array{string,?Service} */
    public static function dnsHost(Domain $d,array $servers): array
    {
        $set=static fn(array $hosts)=>collect($hosts)->map(fn($host)=>strtolower(rtrim((string)$host,'.')))->sort()->values()->all();
        $ours=AccountPageReads::get(__METHOD__,'site',static fn()=>$set(SiteDnsDefault::profile()?->nameservers??[]));
        if(!$ours||$set($servers)!==$ours){return ['other',null];}
        // The editor and the records row must agree on the same service during this page read.
        $hosting=AccountPageReads::get(__METHOD__,$d->user_id.':'.$d->domain,fn()=>Service::where('user_id',$d->user_id)
            ->whereIn('status',[Service::STATUS_ACTIVE,Service::STATUS_SUSPENDED])->orderBy('status')
            ->whereHas('product',fn($q)=>$q->whereNull('server_id')->orWhereNotIn('server_id',Account::select('server_id')))
            ->withExists(['product as has_server'=>fn($q)=>$q->whereNotNull('server_id')])->orderByDesc('has_server')
            ->whereHas('properties',fn($q)=>$q->where('key','domain')->whereRaw('lower(trim(value)) = ?',[$d->domain]))->first());
        return [$hosting?->status===Service::STATUS_ACTIVE&&$hosting->has_server?'hosting':'ours',$hosting];
    }
    /** Only the customer needs the server's own button. Function buttons must run on the service page. */
    private static function panel(Service $hosting): ?array
    {
        if ($hosting->status!==Service::STATUS_ACTIVE||!$hosting->has_server) { return null; }
        try {
            if (!ExtensionHelper::hasFunction($hosting->product->server,'getActions')) { return null; }
            foreach (ExtensionHelper::getActions($hosting) as $action) {
                if (($action['type']??null)==='button'
                    && is_string($action['url']??null) && trim($action['url'])!==''
                    && is_string($action['label']??null) && trim($action['label'])!=='') {
                    return ['product'=>$hosting->product->name]+array_intersect_key($action,['url'=>true,'label'=>true,'target'=>true]);
                }
            }
        } catch (\Throwable $error) { UnexpectedError::log($error,'hosting actions',$hosting->id); }
        return null;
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
        $notYet=$readable&&!$cancelled&&in_array($d->status,['registration_pending','transfer_pending'],true)&&empty($d->observation['records'])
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
        if($servers?->state==='observed'){[$host,$hosting]=RegistrarRegistry::registrarDns($d->registrar_key,$servers->nameservers)?['registrar',null]:self::dnsHost($d,$servers->nameservers);}
        if ($hosting) { $status['hosting']=$hosting; }
        if($host!==null&&$host!=='registrar'){
            foreach(['dns','srv'] as $kind){$status['families'][$kind]=['expectation'=>'unsupported','state'=>'unknown','records'=>[],'last_good'=>null]+$status['families'][$kind];}
        }
        $outside=$status['families']['dns']['expectation']==='unsupported';
        $rows=[];$caa=[];$caaAt=null;
        foreach(['settings'=>['nameservers'=>'Nameservers','contacts'=>'Contacts','flags'=>'Domain settings'],'families'=>['dns'=>'DNS records','srv'=>'SRV records','ds'=>'DS records','glue'=>'Glue records']] as $group=>$labels){
            foreach($labels as $kind=>$label){$f=$status[$group][$kind];$state=$f['expectation']==='unsupported'?'unsupported':$f['state'];
                $limited=$kind==='glue'&&$state==='partial'&&empty($f['read_failed'])&&RegistrarRegistry::namedGlue($d->registrar_key);
                if($limited){$f['records']=$sections['known_glue']??$f['records'];}
                $count=count($f['records']??($f['facts']['nameservers']??$f['facts']['contacts']??$f['facts']??[]));
                if($kind==='flags'){$count=count(array_filter($f['facts']??[],static fn($value)=>$value!==null));}
                // One count for every saved DNS record: SRV has no row of its own.
                if($kind==='dns'){$count+=count($status['families']['srv']['records']??[]);}
                $unit=match($kind){'nameservers'=>'nameservers','contacts'=>'contacts','flags'=>'settings',default=>'records'};if($count===1){$unit=rtrim($unit,'s');}
                $counted=$count.' '.$unit;
                $limit=match(true){
                    $kind!=='dns'||!$outside=>'',
                    $hosting?->status===Service::STATUS_ACTIVE=>'With '.$hosting->product->name,
                    $hosting!==null=>$hosting->product->name.' (Suspended)',
                    $host==='ours'=>'',
                    default=>'Ask your DNS host for these records.',
                };
                $rows[]=['read_stopped'=>$stopped,...array_intersect_key($status,array_flip(['next_read','read_checking','read_cause','records_paused'])),'initial_read_pending'=>$initial,'read_failed'=>$failed,'count'=>$count,'kind'=>$kind,'label'=>$label,'state'=>$state,'value'=>ucfirst($state),'at'=>$f['at'],'last_good_at'=>$f['last_good_at'],
                    'confirmed'=>$confirmed[$kind]??null,'counted'=>$counted,
                    ...($kind==='dns'?['host'=>$host,'hosting'=>$hosting?->id,'srv'=>count($confirmed['srv']['value']??[]),'partial'=>self::srvUnread($d->registrar_key,$confirmed['srv']['value']??null)]:[]),
                    'customer'=>$limit,
                    'staff'=>$kind==='dns'&&$host==='ours'&&!$hosting?'Change these on our nameservers.':$limit];
                $index=array_key_last($rows);
                if($cancelled){$rows[$index]['value']='Not applicable';}
                if($kind==='glue'){ $rows[$index]['hosts']=array_keys($f['records']??[]); }
                if($limited){
                    $rows[$index]+=['limited'=>true,'known_glue'=>$f['records']];
                    if(!$failed){$rows[$index]['confirmed']=ReadProjection::confirmed($d,$now,$reads)['glue']??null;}
                }
                if($kind==='dns'){
                    $records=$f['records']??[];
                    if($records&&$state==='unknown'){$caaAt=$f['at'];}
                    if(!$records&&$state!=='complete'){$records=$f['last_good']['records']??[];$caaAt=$f['last_good_at'];}
                    if(!$currentRead&&isset($confirmed['dns'])){$records=$confirmed['dns']['value'];$caaAt=$confirmed['dns']['at'];}
                    $status['caa_shared']=$state!=='unsupported'&&$caaAt&&$caaAt===($confirmed['dns']['at']??null)&&$records===$confirmed['dns']['value'];
                    foreach($records as $record){
                        if(($record['type']??null)!=='CAA'){continue;}
                        $caa[]=['name'=>$record['name']??'@','type'=>'CAA','value'=>$record['address']??'','ttl'=>$record['ttl']??null];
                    }
                }
            }
        }
        $missing=array_column(array_filter($rows,fn($row)=>$row['kind']===$status['failed_family']||(!in_array($row['state'],['complete','unsupported'],true)&&empty($row['limited']))),'kind');
        $status['staff_scope']=$failed?' This affects DNS'.(!$missing||in_array('flags',$missing,true)?' and Registration.':'.'):'';
        if($cancelled){$status['stale']=false;}
        return [...$status,'read_failed'=>$failed,'read_queued'=>$status['next_read']!==null&&$status['next_read']<=$now->getTimestamp(),'initial_read_pending'=>$initial,'registrar_key'=>$d->registrar_key,'cancelled_without_records'=>$cancelled,'not_at_registrar'=>$notYet,'current_read'=>$currentRead,'rows'=>$rows,'caa'=>$caa,'caa_at'=>$caa ? $caaAt : null,'staff_hold'=>match($hold){'budget_exhausted','call_cap'=>'Account call limit reached.','caa_unsupported'=>'CAA records cannot be read from Enom here. Manage DNS at Enom.',default=>null}];
    }
}
