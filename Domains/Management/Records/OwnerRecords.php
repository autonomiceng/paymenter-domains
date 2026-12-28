<?php
// Enom 444f31c DomainController DNS/glue projection; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Records;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementEvidence, ManagementForms, ManagementPayload, ManagementSequence, OwnerFormValidation};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Profiles, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
/** Whitelist proven records; DNS/SRV/DS unknown stays absent. Glue is explicitly partial history. No I/O. */
final class OwnerRecords
{
    public const HOSTS_UNREAD='Only SRV records are available. We couldn’t read the other DNS records.';
    public const SAVED_UNAVAILABLE='We couldn’t read the saved DNS records. Try again later.';
    public const SWITCH_CHANGED='The nameservers weren’t changed. These records were edited meanwhile, so check them first.';
    public const SAVED_EFFECT='These records take effect when you switch to the registrar’s nameservers.';
    public const REMOVE='Remove unsupported records';
    /** The two sources may also have unrelated records. Only an exact URL pair has one destination. */
    public static function redirects(array $rows): array
    { return array_filter($rows,fn($r)=>in_array($r['name'],['@','www'],true)&&in_array($r['type'],['URL','FRAME'],true)); }
    public static function pair(array $rows): string|false|null
    {
        $pair=self::redirects($rows);
        if (!$pair) { return false; }
        return count($pair)===2 && count(array_unique(array_column($pair,'name')))===2 && array_unique(array_column($pair,'type'))===['URL']
            && count(array_unique(array_column($pair,'address')))===1 ? reset($pair)['address'] : null;
    }
    /** False is off. True is on without a confirmed address. Null leaves individual redirects in DNS.
     * $change: its last change (ManagementProgress). While one runs the row stays even when the records or nameservers are unread. */
    public static function forwarding(Domain $d,array $records,array $change=[]): ?array
    {
        $profile=Profiles::of($d->registrar_key);$answers=RegistrationDns::registrarDns($d);
        $unread=$profile?->forwarding && ($change['pending']??false) && ($answers===null || $answers && !isset($records['dns']));
        if (!$profile || !$unread && $answers!==true) { return null; }
        $native=$profile->nativeForwarding;
        $state=$unread ? null : ($native ? ObservationRecords::current($d)['settings']['flags']['facts']['forwarding']??null : self::pair($records['dns']??[]));
        $blocked=$native && (bool)$state;
        $spare=$state===false && isset($records['dns']) && (!$profile->separateSrv || ($records['srv']??null)===[])
            && $profile->spare([...$records['dns'],...($records['dns_fixed']??[])]);
        $show=$profile->forwarding && ($state || $spare || !$native && $state===null || ($change['stopped']??false) && $state===false && isset($records['dns']));
        $unavailable=!$state && !$spare;
        if (!$show && !$blocked) { return null; }
        $value=match($state) { true=>'On · Destination unknown',false=>'Off',null=>$unread?State::NotReadYet->label():'In DNS records',default=>$state };
        $risk=$blocked?'This stops forwarding and may interrupt your website and email.':($state?'Forwarding won’t apply on the new nameservers. '.ManagementForms::NAMESERVERS_RISK:ManagementForms::NAMESERVERS_RISK);
        return compact('state','value','blocked','show','risk','unavailable','unread')+['digest'=>hash('sha256',serialize($state))];
    }
    /** Records a registrar takes for one domain, over all its lists. */
    public const LIMIT=50;
    public const FULL='Up to 50 records. Delete one first.', BUSY='You can edit records when the change in progress finishes.';
    /** Why a save was refused on the records page. The form comes back on the list as it is now, with what was typed. */
    public const CHANGED='The list changed. Your edit wasn’t saved. Check the list and try again.', WAITS='Your edit wasn’t saved. Try again when the other change finishes.', MOVING='Your record wasn’t saved. Try again after the nameserver change.',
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
        if (self::forwarding($d,$now)['blocked']??false) { throw new \DomainException(ManagementForms::RECORDS_REQUIRED); }
        // The registrar replaces all hosts. Only a separate, explicit removal may omit an unsupported row.
        if ($action==='dns' && array_column($saved,'unsupported')) {
            if (($p['remove_unsupported']??null)!=='1') { throw new \DomainException(ManagementForms::RECORDS_REQUIRED); }
            return ['records'=>array_values(array_filter($saved,fn($row)=>empty($row['unsupported']))),
                'preimage_digest'=>ManagementPayload::digest($saved)];
        }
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
            return [...array_map(fn($side)=>$open->pluck($side)->filter()->map(fn($row)=>DnsRecord::row(RegistrarRegistry::dnsFields($row)))->values()->all(),['before','after']),$done->isNotEmpty()];
        }
        $asked=array_map(DnsRecord::row(...),$management['input']['records']);$without=fn($rows,$others)=>array_values(array_filter($rows,fn($row)=>!in_array($row,$others,true)));
        return [$without($saved,$asked),$without($asked,$saved),false];
    }
    /** What a DNS request made of steps changed: each confirmed record as it was and as it is, null where it was added or deleted. */
    public static function changes(Operation $op,Domain $d,$operations): array
    {
        return ManagementSequence::steps($op,$operations)->filter(fn(Operation $step)=>$step->state==='succeeded'&&ManagementEvidence::resolved($step,$d))->map(function(Operation $step): array {
            ['before'=>$old,'after'=>$new]=$step->policy['management']['input']['delta']+['before'=>null,'after'=>null];
            return array_map(static fn($r)=>$r?DnsRecord::row(RegistrarRegistry::dnsFields($r)):null,[$old,$new]);
        })->values()->all();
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
        try { return RegistrarRegistry::indexedDns($inventory); } catch (\Throwable) { return null; }
    }
    private static function primaryFailed(Domain $d): bool
    { return !DepartureChecks::suspected($d)&&($d->observation['record_failure']['identity']??null)===ObservationRecords::identity($d); }
    public static function forDomain(Domain $d, ?array $sections=null): array
    {
        $facts=$sections??ObservationProjection::sections($d); $out=[]; $inventory=ObservationRecords::current($d);
        // Retained complete lists are historical after a wholly failed primary observation.
        $primaryFailed=self::primaryFailed($d);
        foreach (['dns','srv','ds'] as $kind) {
            try {
                if ($kind==='dns' && RegistrarRegistry::dnsDelta($d->registrar_key)) {
                    if ($view=self::nameSilo($d,$facts)) { ['records'=>$out['dns'],'fixed'=>$out['dns_fixed'],'digest'=>$out['dns_digest']]=RegistrarRegistry::dnsEditor($view); }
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
