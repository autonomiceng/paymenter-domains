<?php
// Enom 444f31c snapshot/glue refresh; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Services\{GlueDiscoveryLimit, ManagementPayload, ObservationWork, RecordInventory};
use Paymenter\Extensions\Servers\Domains\Management\Records\GlueRecords;
/** Encrypted inventory with explicit completeness, current identity and readback-sequence binding. */
final class ObservationRecords
{
    public static function identity(Domain $d): array
    {
        return ['domain_id'=>$d->id,'name'=>$d->domain,'registrar'=>$d->registrar_key,'server_id'=>$d->server_id,
            'fingerprint'=>$d->account_fingerprint,'generation'=>$d->authority_generation,'provider_id'=>$d->provider_domain_id];
    }
    public static function save(Domain $d, array $families, \DateTimeImmutable $now, ?array $capabilities=null): void
    {
        $p=$d->observation??[]; $clean=[];
        foreach (['dns','srv','ds'] as $kind) {
            $clean[$kind]=RecordInventory::family($kind,$families[$kind]??[],$d->registrar_key,$d->domain);
        }
        if (count($families['glue']['records']??[])>GlueDiscoveryLimit::HOSTS) { throw new GlueDiscoveryLimit(); }
        $glue=[];
        foreach ($families['glue']['records']??[] as $host=>$ip) {
            try { $v=ManagementPayload::normalize('glue_add',['host'=>$host,'ip'=>$ip],$d->domain,$d->registrar_key); $glue[$v['host']]=$v['ip']; }
            catch (\Throwable) {
                if ($capabilities===null) { throw new \DomainException('Invalid child-host read.'); }
                $families['glue']=['state'=>'unknown','read_failed'=>true]+$families['glue']; $glue=[]; break;
            }
        }
        $glueState=$families['glue']['state']??null;
        $clean['glue']=['state'=>in_array($glueState,['complete','partial'],true)?$glueState:'unknown','records'=>$glue];
        $clean['glue']['candidates']=array_keys(GlueRecords::hosts($d->domain,[],$families['glue']['candidates']??[]));
        $checked=$families['glue']['checked']??[];
        if ($checked) { $clean['glue']['checked']=array_values(array_intersect($checked,$clean['glue']['candidates'])); }
        $record=['identity'=>self::identity($d),'at'=>$now->format(DATE_ATOM),'sequence'=>$p['management_sequence']??0,'families'=>$clean];
        if ($families['glue']['read_failed']??false) { $record['families']['glue']['read_failed']=true; }
        if ($capabilities!==null) {
            $record+=['format'=>1,'capability_revision'=>$capabilities['revision']??null,'expected_families'=>$capabilities['families']??null,'settings'=>$families['settings']??[]];
            $record=RecordInventory::read($record,$d->registrar_key)??throw new \DomainException('Observation capabilities unavailable.');
            $prior=self::current($d,$now);
            foreach (['families','settings'] as $group) {
                foreach ($record[$group] as $kind=>&$family) {
                    // Historical last-good evidence is diagnostic only and never restores edit authority.
                    $old=$prior[$group][$kind]??[];
                    $family['at']=$record['at'];
                    $family['last_good']=($family['state']??null)==='complete'
                        ? ['at'=>$record['at'],...array_intersect_key($family,array_flip(['records','facts']))]
                        : ($old['last_good']??(($old['state']??null)==='complete'?['at'=>$prior['at'],...array_intersect_key($old,array_flip(['records','facts']))]:null));
                } unset($family);
            }
        }
        $complete=RecordInventory::firstIncomplete($record,legacySave:$capabilities===null)===null;
        if ($capabilities!==null) { $record['last_complete_at']=$complete?$record['at']:($prior['last_complete_at']??null); }
        if ($complete&&!($families['glue']['read_failed']??false)&&!isset($families['failure_code'])) { unset($p['record_failure'],$p['record_hold'],$p['record_reads']); }
        $p['records']=$record;
        $d->update(['observation'=>$p]);
    }
    /** A confirmed DNS write includes a complete registrar list, but does not recheck other families. */
    public static function saveDnsReadback(Domain $d, array $facts, \DateTimeImmutable $now, array $capabilities): void
    {
        $family=$d->registrar_key==='namesilo'?($facts['sequence_preimage']??[]):
            (isset($facts['records'])?['state'=>'complete','records'=>$facts['records']]:[]);
        $family=RecordInventory::family('dns',$family,$d->registrar_key,$d->domain);
        if ($family['state']!=='complete' || ($capabilities['families']['dns']??null)!=='supported') { return; }
        $p=$d->observation??[];
        $meta=['format'=>1,'capability_revision'=>$capabilities['revision']??null,'expected_families'=>$capabilities['families']];
        $record=self::current($d,$now);
        if ($record===null || ($d->registrar_key==='namesilo'&&!isset($record['format']))) {
            // Upgrade legacy NameSilo evidence before saving a family the legacy format cannot prove.
            $record??=['identity'=>self::identity($d),'at'=>$now->format(DATE_ATOM),'sequence'=>0,
                'families'=>array_fill_keys(RecordInventory::FAMILIES,['state'=>'unknown','records'=>[]])];
            $record=RecordInventory::read([...$record,...$meta],$d->registrar_key);
        }
        if ($record===null) { return; }
        // A versioned row read before DNS was supported would drop this DNS on the next read; other expectations stay.
        if (isset($record['format'])) { $record['expected_families']['dns']='supported'; }
        $at=$now->format(DATE_ATOM);
        $record['families']['dns']=[...$family,'at'=>$at,'last_good'=>['at'=>$at,'records'=>$family['records']]];
        // Keep the whole-observation sequence: this single-family read cannot supersede other management evidence.
        $p['records']=$record;
        $d->update(['observation'=>$p]);
    }
    /** Failure is separate from saved inventory and survives staff resume until new record evidence. */
    public static function failPrimary(Domain $d, \DateTimeImmutable $now, string $code='read_failed', ?string $detail=null): void
    {
        $p=$d->observation??[];
        $p['record_failure']=['identity'=>self::identity($d),'at'=>$now->format(DATE_ATOM),'code'=>$code]+($detail!==null?['detail'=>$detail]:[]);
        if (!self::held($d)) { $p['record_hold']=[...$p['record_failure'],'reason'=>$code]; }
        $d->update(['observation'=>$p]);
    }
    /** A lookup of this identity proved ownership and read no records, so a primary failure and the hold it made are over, on
     * every read status. A family hold saved by a records read stays until that family reads (HoldingReadRetry::result). */
    public static function confirmed(Domain $d): void
    {
        $p=$d->observation??[];$identity=self::identity($d);$failed=($p['record_failure']['identity']??null)===$identity;
        $primary=self::held($d)&&self::primaryHold($p['record_hold']);
        if (!$failed&&!$primary) { return; }
        if ($failed) { unset($p['record_failure']); }
        if ($primary) { unset($p['record_hold']); }
        $d->update(['observation'=>$p]);
    }
    /** failPrimary() copies its failure into the hold with the code as the reason; a family hold names a reason of its own. */
    public static function primaryHold(array $hold): bool
    { return isset($hold['code'])&&($hold['reason']??null)===$hold['code']&&!isset($hold['family']); }
    /** Staff recovery is needed for either a record hold or stopped current scheduled reads. */
    public static function stopped(Domain $d): bool
    { return ObservationWork::stopped($d)||self::heldStopped($d); }
    /** Batched stopped() for a page of domains: the ids, as keys. Held domains add at most two queries per page, never one per domain. */
    public static function stoppedIds(\Illuminate\Support\Collection $domains): array
    {
        $ids=ObservationWork::stoppedIds($domains);
        // Saved data that can't be read proves no hold: only stopped work counts. The domain page shows the unreadable notice.
        $held=$domains->filter(function (Domain $d) use ($ids): bool {
            try { return !isset($ids[$d->id])&&self::held($d); } catch (\Illuminate\Contracts\Encryption\DecryptException) { return false; }
        });
        return $ids+self::unscheduled($held);
    }
    /** A current-identity record hold with no next scheduled read, including a hold with no work row: only Sync now clears it. */
    private static function heldStopped(Domain $d): bool
    { return self::held($d)&&self::unscheduled(collect([$d]))!==[]; }
    /** Of these held domains, the ids, as keys, the scheduler won't read again: a status it skips, no current work row, current work stopped, or not in the account.
     * A held registration or transfer still in progress counts as stopped: its records wait for the acquisition, and the page says so (ObservationWork::resumeBlocked). */
    private static function unscheduled(\Illuminate\Support\Collection $held): array
    {
        if ($held->isEmpty()) { return []; }
        $readable=$held->filter(fn(Domain $d)=>in_array($d->status,array_diff(HoldingObservationWork::READ_STATUSES,['registration_pending','transfer_pending']),true)
            &&!$d->adoptionPending());
        $rows=collect();$stopped=collect();
        if ($readable->isNotEmpty()&&\Illuminate\Support\Facades\Schema::hasTable('domains_observation_work')) {
            $work=fn()=>\Illuminate\Support\Facades\DB::table('domains_observation_work')->whereIn('domain_id',$readable->pluck('id'));
            $rows=$work()->get(['id','domain_id','server_id','account_fingerprint','generation','phase','safe_code'])->groupBy('domain_id');
            $stopped=HoldingReadRetry::stoppedQuery($work())->pluck('id')->flip();
        }
        $ids=[];
        foreach ($held as $d) {
            if (!$readable->contains('id',$d->id)) { $ids[$d->id]=true; continue; }
            try { $phase=HoldingObservationWork::phase($d); } catch (\Illuminate\Contracts\Encryption\DecryptException) { $phase=null; }
            // HoldingReadRetry::status: the current job is this holding's work row; any stopped current row stops reads.
            $current=$rows->get($d->id,collect())->filter(fn($r)=>(int)$r->server_id===(int)$d->server_id&&$r->account_fingerprint===$d->account_fingerprint
                &&(int)$r->generation===(int)$d->authority_generation&&$r->phase===$phase);
            // HoldingReadRetry::status keeps next_read for active holdings even when record reads are disabled.
            if ($current->isEmpty()||$current->contains(fn($r)=>$stopped->has($r->id)||($r->safe_code==='records_disabled'&&$d->status!=='active'))||HoldingReadRetry::absent($d)) { $ids[$d->id]=true; }
        }
        return $ids;
    }
    public static function held(Domain $d): bool
    { return ($d->observation['record_hold']['identity']??null)===self::identity($d); }
    /** Shared by the staff inbox, sync notice and Missing DNS row. */
    public static function limitNotice(Domain $d): ?string
    {
        if (!self::held($d)) { return null; }
        return match($d->observation['record_hold']['reason']??null) {
            'child_host_limit'=>"Missing: more than ".GlueDiscoveryLimit::HOSTS." child hosts to check. Ask your site admin to remove unused entries from this domain's saved discovery data, registrar nameservers and DNS templates so at most ".GlueDiscoveryLimit::HOSTS." child hosts remain, then use Sync now.",
            'history_limit'=>'Missing: saved record history needs a fresh read. Use Sync now to refresh DNS records.',
            default=>null,
        };
    }
    /** $detail is ReadFailure::detail: an unexpected error's class and place, saved only to diagnose it. */
    public static function hold(Domain $d, string $reason, \DateTimeImmutable $now, ?string $code=null, ?string $family=null, ?string $detail=null): void
    {
        $p=$d->observation??[];
        $p['record_hold']=['identity'=>self::identity($d),'reason'=>$reason,'at'=>$now->format(DATE_ATOM)];
        if ($code!==null) { $p['record_hold']['code']=$code; }
        if ($detail!==null) { $p['record_hold']['detail']=$detail; }
        if (in_array($family,['dns','srv','ds','glue','contacts','nameservers','flags'],true)) { $p['record_hold']['family']=$family; }
        $d->update(['observation'=>$p]);
    }
    public static function current(Domain $d, ?\DateTimeImmutable $now=null): ?array
    {
        $now??=app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now();
        $r=$d->observation['records']??null;
        if (!is_array($r)||($r['identity']??null)!==self::identity($d)||!is_string($r['at']??null)
            || !is_int($r['sequence']??null)||$r['sequence']<0||$r['sequence']>($d->observation['management_sequence']??0)) { return null; }
        try { $at=new \DateTimeImmutable($r['at']);if ($at->format(DATE_ATOM)!==$r['at']||($now&&$at>$now)) { return null; } }
        catch (\Throwable) { return null; }
        return RecordInventory::read($r,$d->registrar_key,$d->domain);
    }
}
