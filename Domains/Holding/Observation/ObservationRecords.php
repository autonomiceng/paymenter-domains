<?php
// Enom 444f31c snapshot/glue refresh; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload;
use Paymenter\Extensions\Servers\Domains\Management\Records\{GlueDiscoveryLimit, GlueRecords, RecordInventory};
/** Encrypted inventory with explicit completeness, current identity and readback-sequence binding. */
final class ObservationRecords
{
    public static function identity(Domain $d): array
    {
        return ['domain_id'=>$d->id,'name'=>$d->domain,'registrar'=>$d->registrar_key,'server_id'=>$d->server_id,
            'fingerprint'=>$d->account_fingerprint,'generation'=>$d->authority_generation,'provider_id'=>$d->provider_domain_id];
    }
    /** Only a complete, still current family can carry forward into a scheduled read. */
    public static function weekly(Domain $d, \DateTimeImmutable $now): array
    {
        $prior = self::current($d, $now);
        $fresh = [];
        foreach (['glue'=>'families', 'contacts'=>'settings'] as $kind=>$group) {
            $family = $prior[$group][$kind] ?? [];
            if (($family['state'] ?? null) === 'complete' && empty($family['read_failed']) && empty($d->observation['discovery_due'][$kind])
                && strtotime($family['at'] ?? '') > $now->getTimestamp() - 604800) {
                $fresh[$kind] = $family['profile_stamp'] ?? true;
            }
        }
        return $fresh;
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
        if ($capabilities===null && isset($families['not_applicable'])) {
            $record['not_applicable']=$families['not_applicable'];
            $prior=self::withDnsHistory($d,$now);
            foreach (array_intersect(['dns','srv'],$record['not_applicable']) as $kind) {
                $record['families'][$kind]['last_good']=$prior['families'][$kind]['last_good']??null;
            }
        }
        if ($capabilities!==null) {
            $record+=['format'=>1,'capability_revision'=>$capabilities['revision']??null,'expected_families'=>$capabilities['families']??null,'settings'=>$families['settings']??[]];
            $record=RecordInventory::read($record,$d->registrar_key)??throw new \DomainException('Observation capabilities unavailable.');
            $prior=self::withDnsHistory($d,$now);
            foreach (['families','settings'] as $group) {
                foreach ($record[$group] as $kind=>&$family) {
                    // Historical last-good evidence is diagnostic only and never restores edit authority.
                    $old=$prior[$group][$kind]??[];
                    if (in_array($kind, $families['retained_discovery'] ?? [], true) && $old) { $family = $old; continue; }
                    if (($family['state'] ?? null) === 'complete') { unset($p['discovery_due'][$kind]); }
                    $family['at']=$record['at'];
                    $family['last_good']=($family['state']??null)==='complete'
                        ? ['at'=>$record['at'],...array_intersect_key($family,array_flip(['records','facts']))]
                        : ($old['last_good']??(($old['state']??null)==='complete'?['at'=>$prior['at'],...array_intersect_key($old,array_flip(['records','facts']))]:null));
                } unset($family);
            }
        }
        $complete=RecordInventory::firstIncomplete($record)===null;
        if ($capabilities!==null) { $record['last_complete_at']=$complete?$record['at']:($prior['last_complete_at']??null); }
        if ($complete&&!($families['glue']['read_failed']??false)&&!isset($families['failure_code'])) { unset($p['record_failure'],$p['record_hold'],$p['record_reads']); ReadNotices::clear($d,ReadNotices::RECORDS); }
        $p['records']=$record;
        $d->update(['observation'=>$p]);
    }
    /** A confirmed or refused DNS write includes a complete registrar list, but does not recheck other families. */
    public static function saveDnsReadback(Domain $d, array $facts, \DateTimeImmutable $now, array $capabilities): void
    {
        $family=RegistrarRegistry::dnsDelta($d->registrar_key)?($facts['sequence_preimage']??[]):
            (isset($facts['records'])?['state'=>'complete','records'=>$facts['records']]:[]);
        $family=RecordInventory::family('dns',$family,$d->registrar_key,$d->domain);
        if ($family['state']!=='complete' || ($capabilities['families']['dns']??null)!=='supported') { return; }
        self::saveLists($d,['dns'=>$family],$now,$capabilities);
    }
    /** The last joint read on these nameservers. The operation key distinguishes changes in the same second. */
    private static function delegation(Domain $d): array
    {
        return [$d->observation['sections']['nameservers']['operation_key']??null,ObservationProjection::nameservers($d)?->toArray()];
    }
    public static function savedDnsTime(Domain $d): ?int
    {
        $stamp=self::current($d)['saved_dns']??null;
        return is_int($stamp['at']??null) && ($stamp['delegation']??null)===self::delegation($d) ? $stamp['at'] : null;
    }
    /** Routine observation skips dormant lists. Keep their history across those reads without making either list current. */
    public static function withDnsHistory(Domain $d, ?\DateTimeImmutable $now=null): ?array
    {
        $record=self::current($d,$now);
        if (!$record) { return null; }
        foreach (['dns','srv'] as $kind) {
            if (($record['expected_families'][$kind]??null)==='unsupported') {
                $record['families'][$kind]['last_good']=$d->observation['records']['families'][$kind]['last_good']??null;
            }
        }
        return $record;
    }
    public static function saveLists(Domain $d, array $lists, \DateTimeImmutable $now, array $capabilities): void
    {
        $p=$d->observation??[];
        $record=self::withDnsHistory($d,$now)??RecordInventory::read(['identity'=>self::identity($d),'at'=>$now->format(DATE_ATOM),'sequence'=>0,
            'families'=>array_fill_keys(RecordInventory::FAMILIES,['state'=>'unknown','records'=>[]]),
            'format'=>1,'capability_revision'=>$capabilities['revision']??null,'expected_families'=>$capabilities['families']],$d->registrar_key);
        if ($record===null) { return; }
        // A read made while the domain used other nameservers expects no DNS and would drop this list on the next read.
        $at=$now->format(DATE_ATOM);
        foreach ($lists as $kind=>$family) {
            $family=RecordInventory::family($kind,$family,$d->registrar_key,$d->domain);
            if ($family['state']!=='complete') {
                // Keep the last read for display only. An unread list never authorizes an edit.
                $old=$record['families'][$kind]??[];
                $record['families'][$kind]=['state'=>'unknown','records'=>[],'at'=>$at,'sequence'=>$p['management_sequence']??0,
                    'last_good'=>$old['last_good']??(($old['state']??null)==='complete'?['at'=>$old['at']??$record['at'],'records'=>$old['records']]:null)];
                continue;
            }
            if (isset($record['format'])) { $record['expected_families'][$kind]='supported'; }
            $record['families'][$kind]=[...$family,'at'=>$at,'sequence'=>$p['management_sequence']??0,'last_good'=>['at'=>$at,'records'=>$family['records']]];
        }
        if (isset($lists['dns'],$lists['srv'])) {
            unset($record['saved_dns']);
            if ($record['families']['dns']['state']==='complete' && $record['families']['srv']['state']==='complete') {
                $record['saved_dns']=['at'=>$now->getTimestamp(),'delegation'=>self::delegation($d)];
            }
        }
        // Keep the whole-observation sequence: this single-family read cannot supersede other management evidence.
        $p['records']=$record;
        $d->update(['observation'=>$p]);
    }
    /** Failure is separate from saved inventory and survives staff resume until new record evidence. */
    public static function failPrimary(Domain $d, \DateTimeImmutable $now, string $code='read_failed', ?string $detail=null): void
    {
        $p=$d->observation??[];
        if (isset($p['facts']['verification'])) {
            $p['facts']['verification']=ContactCheck::stale($p['facts']['verification']);
        }
        unset($p['records']['saved_dns']);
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
        if ($primary) { unset($p['record_hold']); ReadNotices::clear($d,ReadNotices::RECORDS); }
        $d->update(['observation'=>$p]);
    }
    /** failPrimary() copies its failure into the hold with the code as the reason; a family hold names a reason of its own. */
    public static function primaryHold(array $hold): bool
    { return isset($hold['code'])&&($hold['reason']??null)===$hold['code']&&!isset($hold['family']); }
    /** Whether the saved registrar read opens. A customer page of one that doesn't says the domain is under review and leaves out everything that read would prove. */
    public static function readable(Domain $d): bool
    { try { $d->getAttribute('observation'); return true; } catch (\Illuminate\Contracts\Encryption\DecryptException) { return false; } }
    /** Staff recovery is needed for either a record hold or stopped current scheduled reads. Saved data that can't be read proves neither. */
    public static function stopped(Domain $d): bool
    { $read=ReadStates::read($d); return $read->readable?$read->stopped:throw new \Illuminate\Contracts\Encryption\DecryptException('Saved registrar data could not be read.'); }
    public static function held(Domain $d, ?array $saved=null): bool
    { return (($saved??$d->observation?:[])['record_hold']['identity']??null)===self::identity($d); }
    /** Shared by the staff inbox, sync notice and Missing DNS row. */
    public static function limitNotice(Domain $d): ?string
    {
        return self::held($d)&&($d->observation['record_hold']['reason']??null)==='child_host_limit'
            ? "Missing: more than ".GlueDiscoveryLimit::HOSTS." child hosts to check. Ask your site admin to remove unused entries from this domain's saved discovery data, registrar nameservers and nameserver templates so at most ".GlueDiscoveryLimit::HOSTS." child hosts remain, then use Sync now." : null;
    }
    /** $detail is ReadFailure::detail: a failed read's fixed cause, or an unexpected error's class and place, saved only to diagnose it. */
    public static function hold(Domain $d, string $reason, \DateTimeImmutable $now, ?string $code=null, ?string $family=null, ?string $detail=null): void
    {
        $p=$d->observation??[];
        $p['record_hold']=['identity'=>self::identity($d),'reason'=>$reason,'at'=>$now->format(DATE_ATOM)];
        if ($code!==null) { $p['record_hold']['code']=$code; }
        if ($detail!==null) { $p['record_hold']['detail']=$detail; }
        if (in_array($family,['dns','srv','ds','glue','contacts','nameservers','flags'],true)) { $p['record_hold']['family']=$family; }
        $d->update(['observation'=>$p]);
    }
    /** Only the current registrar's check. A contact edit invalidates its destination until the next refresh. */
    public static function verification(Domain $d): array
    {
        try {
            if ($d->status!=='active') { return []; }
            $facts=$d->observation['facts']??[];
            return ($facts['owned']??false) && ObservationProjection::matches($d,$facts) ? ContactCheck::visible($facts['verification']??[]) : [];
        } catch (\Illuminate\Contracts\Encryption\DecryptException) { return []; }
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
