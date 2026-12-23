<?php
// Enom 444f31c DomainController DNS/glue projection; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Records;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementForms, ManagementPayload, ManagementSequence, OwnerFormValidation};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\DnsSequence;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
/** Whitelist proven records; DNS/SRV/DS unknown stays absent. Glue is explicitly partial history. No I/O. */
final class OwnerRecords
{
    /** Records a registrar takes for one domain, over all its lists. */
    public const LIMIT=50;
    public const FULL='Up to 50 records. Delete one first.';
    /** Why a save was refused on the records page. The form comes back on the list as it is now, with what was typed. */
    public const CHANGED='The list changed. Your edit wasn’t saved. Check the list and try again.', WAITS='Your edit wasn’t saved. Try again when the other change finishes.',
        NOW_LIVE='These records are now in use. Your edit wasn’t saved. Check it before saving again.',
        NOT_LIVE='These records are no longer in use. Your edit wasn’t saved. Check it before saving again.',
        KEPT='The list changed. We didn’t delete anything. Check whether the record is still there.';
    /** One save on the list a form opened on. A row left as it was stays as the registrar has it; any other is fixed, checked and put in the engine's shape. */
    public static function replacement(Domain $d,string $action,#[\SensitiveParameter] array $p): array
    {
        // One read, so the change is built from the list whose digest was compared.
        $sections=ObservationProjection::sections($d);$now=self::forDomain($d,$sections);$saved=$now[$action]??null;$digest=$p['preimage_digest']??null;$rows=$p['records']??null;
        // Nothing saved and nothing asked is no change either.
        if ($saved===null||$now[$action.'_digest']!==$digest||!is_array($rows)||!$saved&&!$rows) { throw new \DomainException(ManagementForms::RECORDS_REQUIRED); }
        $typed=$out=$wrong=[];
        foreach (array_values($rows) as $i=>$in) {
            $source=$in['_source']??'';$source=isset($saved[$source])?(int)$source:null;$was=$source===null?null:DnsRecord::row($saved[$source]);
            $same=$was!==null&&!array_diff_assoc($was,$in);$typed[$i]=$same?$was:DnsRecord::typed($in,$d->domain);$out[$i]=[$same,$source];
        }
        $rest=array_map(DnsRecord::row(...),[...$now[$action==='dns'?'srv':'dns']??[],...$now['dns_fixed']??[]]);
        if (count($typed)>count($saved)&&count($typed)+count($rest)>self::LIMIT) { throw new \DomainException(self::FULL); }
        foreach ($out as $i=>[$same,$source]) {
            $errors=$same?[]:DnsRecord::errors($typed[$i],$d->domain,[...array_diff_key($typed,[$i=>true]),...$rest]);
            foreach ($errors as $field=>$text) { $wrong[$action.'.records.'.$i.'.'.$field]=$text; }
            if (!$errors) { $out[$i][0]=$same?null:DnsRecord::record($typed[$i]); }
        }
        if ($wrong) { throw new OwnerFormValidation(array_keys($wrong),refusals:$wrong); }
        return RegistrarRegistry::dnsDelta($d->registrar_key) ? RegistrarRegistry::dnsReplacement(self::nameSilo($d,$sections),$out)
            : ['records'=>array_map(static fn(array $row)=>$row[0]??$saved[$row[1]],$out),'preimage_digest'=>ManagementPayload::digest($saved,$action)];
    }
    /** What a DNS request has still to do: the records it takes away and the ones it writes, and whether some of it is done already. A sequence
     * knows from its steps. Any other request sends its list at once, so all that differs from the $saved rows is left. */
    public static function left(Operation $op,array $saved): array
    {
        $management=$op->policy['management'];
        if (ManagementSequence::plan($management)!==null) {
            [$done,$open]=ManagementSequence::members($op,ManagementSequence::retained($op,$op->domain))->partition(fn($step)=>$step->state==='succeeded');$open=$open->map(fn($step)=>$step->policy['management']['input']['delta']);
            return [...array_map(fn($side)=>$open->pluck($side)->filter()->map(fn($row)=>DnsRecord::row($row))->values()->all(),['before','after']),$done->isNotEmpty()];
        }
        $asked=array_map(DnsRecord::row(...),$management['input']['records']);$without=fn($rows,$others)=>array_values(array_filter($rows,fn($row)=>!in_array($row,$others,true)));
        return [$without($saved,$asked),$without($asked,$saved),false];
    }
    /** The lists and a form's source indexes use the same order; evidence digests keep their canonical order. */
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
    /** What we read but can't write. */
    public const FIXED='CAA records can’t be changed here yet. Saving keeps them as they are. To change one, contact support.';
    public static function forDomain(Domain $d, ?array $sections=null): array
    {
        $facts=$sections??ObservationProjection::sections($d); $out=[]; $inventory=ObservationRecords::current($d);
        // Retained complete lists are historical after a wholly failed primary observation.
        $primaryFailed=self::primaryFailed($d);
        foreach (['dns','srv','ds'] as $kind) {
            try {
                if ($kind==='dns' && RegistrarRegistry::dnsDelta($d->registrar_key)) {
                    if ($view=self::nameSilo($d,$facts)) { ['records'=>$out['dns'],'fixed'=>$out['dns_fixed'],'digest'=>$out['dns_digest']]=DnsSequence::editor($view); }
                    continue;
                }
                if (in_array($kind,['dns','srv'],true)&&($primaryFailed||!$inventory||($inventory['families'][$kind]['state']??null)!=='complete')) { continue; }
                $rows=$facts[$kind]['facts']['records']??null;
                if (!is_array($rows)||!array_is_list($rows)||count($rows)>50) { continue; }
                $out[$kind]=self::ordered($kind,ManagementPayload::canonical($kind,$rows));$out[$kind.'_digest']=ManagementPayload::digest($rows,$kind);
            } catch (\Throwable) {}
        }
        // A form is bound to its list and to whether that list answers, so records prepared for later never replace the ones in use.
        foreach (['dns_digest','srv_digest'] as $key) { if (isset($out[$key])) { $out[$key]=hash('sha256',json_encode([$out[$key],RegistrationDns::registrarDns($d)])); } }
        $out['glue']=[];
        foreach (array_slice($facts['known_glue']??[],0,50,true) as $host=>$ip) {
            try { $out['glue'][]=ManagementPayload::normalize('glue_add',['host'=>$host,'ip'=>$ip],$d->domain,$d->registrar_key); }
            catch (\Throwable) {}
        }
        return $out;
    }
}
