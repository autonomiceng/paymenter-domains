<?php
// Enom 444f31c DomainController DNS/glue projection; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Records;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementPayload, OwnerFormValidation};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\DnsSequence;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
/** Whitelist proven records; DNS/SRV/DS unknown stays absent. Glue is explicitly partial history. No I/O. */
final class OwnerRecords
{
    public static function restoreSrv(Domain $d,array $p): array
    {
        $known=array_map(DnsRecord::srv(...),ObservationProjection::sections($d)['srv']['facts']['records']??[]);
        if (array_filter($p['record_sources']??[],static fn($source)=>$source!=='')
            && ManagementPayload::digest($known,'srv')!==($p['preimage_digest']??null)) { throw new OwnerFormValidation(['srv.records']); }
        foreach (ManagementPayload::recordSources($p,self::ordered('srv',$known),'srv') as $i=>$row) {
            // The form has no field for it, so a saved record keeps its name.
            if (isset($row['name'])) { $p['records'][$i]+=['name'=>$row['name']]; }
        }
        unset($p['record_sources']);return $p;
    }
    /** Presentation and SRV source indexes use the same order; evidence digests keep their canonical order. */
    private static function ordered(string $kind,array $rows): array
    {
        if ($kind==='ds') { return $rows; }
        $field=$kind==='dns'?'name':'service';
        usort($rows,static fn($a,$b)=>strnatcmp($a[$field],$b[$field])
            ?: strcmp(json_encode(ManagementPayload::canonical($kind,[$a])[0]),json_encode(ManagementPayload::canonical($kind,[$b])[0])));
        return $rows;
    }
    /** The last complete DNS inventory, with provider IDs kept on the server. */
    public static function nameSilo(Domain $d,?array $sections=null): ?array
    {
        if (self::primaryFailed($d)) { return null; }
        $facts=($sections??ObservationProjection::sections($d))['dns']['facts']??[];
        $inventory=$facts['sequence_preimage']??(isset($facts['records'])?['state'=>'complete','records'=>$facts['records']]:[]);
        try { DnsSequence::records($inventory); return $inventory; } catch (\Throwable) { return null; }
    }
    private static function primaryFailed(Domain $d): bool
    { return !DepartureChecks::suspected($d)&&($d->observation['record_failure']['identity']??null)===ObservationRecords::identity($d); }
    public static function fixedNotes(array $fixed): array
    {
        $types=array_unique(array_column($fixed,'type'));sort($types);
        return array_map(fn($type)=>$type.' records can’t be changed here yet'.($type==='SRV'?', because we can’t read their priority':'').'. Saving keeps them as they are. To change one, contact support.',$types);
    }
    public static function forDomain(Domain $d, ?array $sections=null): array
    {
        $facts=$sections??ObservationProjection::sections($d); $out=[]; $inventory=ObservationRecords::current($d);
        // Retained complete lists are historical after a wholly failed primary observation.
        $primaryFailed=self::primaryFailed($d);
        foreach (['dns','srv','ds'] as $kind) {
            try {
                if ($kind==='dns' && RegistrarRegistry::dnsDelta($d->registrar_key)) {
                    if ($view=self::nameSilo($d,$facts)) { ['records'=>$out['dns'],'ttls'=>$out['dns_ttls'],'fixed'=>$out['dns_fixed'],'digest'=>$out['dns_digest']]=DnsSequence::editor($view); }
                    continue;
                }
                if (in_array($kind,['dns','srv'],true)&&($primaryFailed||!$inventory||($inventory['families'][$kind]['state']??null)!=='complete')) { continue; }
                $rows=$facts[$kind]['facts']['records']??null;
                if (!is_array($rows)||!array_is_list($rows)||count($rows)>50) { continue; }
                $out[$kind]=self::ordered($kind,ManagementPayload::canonical($kind,$rows));
            } catch (\Throwable) {}
        }
        $out['glue']=[];
        foreach (array_slice($facts['known_glue']??[],0,50,true) as $host=>$ip) {
            try { $out['glue'][]=ManagementPayload::normalize('glue_add',['host'=>$host,'ip'=>$ip],$d->domain,$d->registrar_key); }
            catch (\Throwable) {}
        }
        return $out;
    }
}
