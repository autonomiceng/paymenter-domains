<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection,ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Presentation\DsState;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
/** Browser input grammar only. Provider and operation validation still apply. */
final class OwnerNameservers
{
    public const KEEP='Keep your current nameservers during this transfer.',
        GLUE_FIRST='Nameservers under this domain need glue records. Add them first if you haven’t.',
        UNCHECKED='We couldn’t check your current nameservers. Try again later or open a ticket.';
    public static function lines(#[\SensitiveParameter] mixed $text): array
    {
        return is_string($text)?array_values(array_filter(array_map('trim',preg_split('/\r\n|\n|\r/',$text)),static fn($v)=>$v!=='')):[];
    }
    public static function parse(#[\SensitiveParameter] mixed $text,bool $defaults,string $registrar,?string $purchaseDomain=null): array
    {
        $profile=Profiles::of($registrar); $max=$profile?->maxNameservers??Profiles::MAX_NAMESERVERS;
        $fail=static function(string $kind,?int $row=null)use($defaults,$max):never {
            throw new OwnerFormValidation(['nameservers'],['kind'=>$kind,'row'=>$row,'defaults'=>$defaults,'max'=>$max]);
        };
        // Native ConvertEmptyStringsToNull turns an empty textarea into null.
        if ($text!==null&&!is_string($text)) { $fail('format'); }
        $lines=self::lines($text);
        if (!$lines&&$defaults) { return []; }
        if (count($lines)<2) { $fail('few'); }
        if (count($lines)>$max) { $fail('many'); }
        $out=[];
        foreach ($lines as $i=>$line) {
            $host=strtolower(str_ends_with($line,'.')?substr($line,0,-1):$line);
            if (strlen($host)>253||str_ends_with($host,'.')||!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)||!str_contains($host,'.')
                ||filter_var($host,FILTER_VALIDATE_IP)||$profile?->acceptsSuffix($host,$purchaseDomain!==null)===false) { $fail('hostname',$i); }
            if ($purchaseDomain!==null&&$profile?->externalPurchaseHosts) {
                foreach (explode('.',$host) as $label) { if (str_starts_with($label,'xn--')) { $fail('hostname',$i); } }
                if ($host===$purchaseDomain||str_ends_with($host,'.'.$purchaseDomain)) { $fail('external',$i); }
            }
            if (in_array($host,$out,true)) { $fail('duplicate',$i); }
            $out[]=$host;
        }
        return $out;
    }
    /** The one DNSSEC rule for a switch: why the domain can't use these nameservers yet, null when it can. A DS record names the keys of the host that signs today,
     * so any other host would break the domain. While nobody has read the DS records, only the registrar's own nameservers, which never sign, are refused.
     * $signed: before a transfer we have no DS list, so these are the present nameservers of a domain the registry calls signed,
     * empty when the registry doesn't name them. */
    public static function refusal(Domain $d,array $servers,?array $signed=null): ?array
    {
        $now=$signed??ObservationProjection::nameservers($d)?->nameservers??[];
        if (!array_diff($now,$servers)&&!array_diff($servers,$now)) { return null; }
        // A registrar that takes no host under the domain can't keep a domain signed by one: nothing typed here would pass.
        $inside=$signed&&Profiles::of($d->registrar_key)?->externalPurchaseHosts&&array_filter($signed,static fn(string $host):bool=>$host===$d->domain||str_ends_with($host,'.'.$d->domain));
        if ($signed!==null) { return ['kind'=>$inside?'signed_inside':'transfer','now'=>$signed]; }
        $wait=DsState::nameserversWait($d);
        return $wait===null||$wait===false&&!Profiles::of($d->registrar_key)?->hostsDns($servers)?null:['kind'=>'ds','wait'=>$wait];
    }
    /** Whether a typed list names a host under the domain, which needs a glue record (GLUE_FIRST). */
    public static function under(string $domain,?string $text): bool
    { return array_filter(self::lines($text),static fn(string $host):bool=>str_ends_with(strtolower(rtrim($host,'.')),'.'.$domain))!==[]; }
    /** The nameservers a form asks for: the typed ones, or the registrar's own. The set already in use is refused, so nothing is sent for it.
     * $glue: whether to refuse a host without a glue record. Staff have no place to add one, so the registrar answers them. */
    public static function change(Domain $d,#[\SensitiveParameter] array $p,bool $glue=true): array
    {
        $profile=Profiles::of($d->registrar_key); $own=($p['set']??null)==='registrar';
        $servers=$own?($profile?->nameservers??Profiles::FALLBACK_HOSTS):self::parse($p['nameservers']??null,false,$d->registrar_key);
        $now=ObservationProjection::nameservers($d)?->nameservers??[];
        if ($own?$profile?->hostsDns($now):$now&&!array_diff($now,$servers)&&!array_diff($servers,$now)) { throw new OwnerFormValidation(['nameservers'],['kind'=>'same']); }
        if ($refusal=self::refusal($d,$servers)) { throw new OwnerFormValidation(['nameservers'],$refusal); }
        // A nameserver under this domain answers only once the registry has its glue record. A registrar whose full list we read refuses a host without one; elsewhere the confirm step says GLUE_FIRST.
        $inside=array_filter($servers,static fn(string $host):bool=>str_ends_with($host,'.'.$d->domain));
        if ($glue&&$inside&&!$profile?->glueByHost&&(ObservationRecords::current($d)['families']['glue']['state']??null)==='complete'
            &&($bare=array_values(array_diff($inside,array_column(OwnerRecords::forDomain($d)['glue'],'host'))))) { throw new OwnerFormValidation(['nameservers'],['kind'=>'glue','hosts'=>$bare]); }
        return $own&&$profile?->resetToDefault?['nameservers'=>[],'use_default'=>true]:['nameservers'=>$servers];
    }
    /** Whether a save of these nameservers would pass now, for a link that offers them. */
    public static function takes(Domain $d,array $servers): bool
    { try { return self::change($d,['nameservers'=>implode("\n",$servers)])!==[]; } catch (OwnerFormValidation) { return false; } }
    public static function message(array $reason,#[\SensitiveParameter] mixed $text,string $domain): string
    {
        $line=self::lines($text)[$reason['row']??-1]??'';
        $value=mb_strcut($line,0,254,'UTF-8');
        $duplicate=strtolower(str_ends_with($value,'.')?substr($value,0,-1):$value);
        return match($reason['kind']??null) {
            'few'=>'Enter at least two nameservers'.(($reason['defaults']??false)?' or leave blank.':'.'),
            'many'=>'Enter no more than '.$reason['max'].' nameservers.',
            'hostname'=>$value." isn't a valid hostname. Use a name like ns1.example.com.",
            'duplicate'=>$duplicate.' is listed more than once.',
            'external'=>'Use nameservers outside '.$domain.', such as ns1.example.com.',
            'ds'=>DsState::waitText($reason['wait']),
            'signed_inside'=>'We can’t set up this transfer while DNSSEC is on and a nameserver is under '.$domain.'. Open a ticket.',
            'transfer'=>$reason['now']?'Enter your current nameservers for this transfer ('.implode(', ',$reason['now']).').':self::UNCHECKED,
            'format'=>'Enter nameservers as hostnames, one per line.',
            'same'=>'These nameservers are already in use.',
            'glue'=>implode(' and ',$reason['hosts']).(count($reason['hosts'])===1?' has':' have').' no glue record. Add glue records, then save again.',
            default=>'These nameservers cannot be used for this domain. Contact support.',
        };
    }
}
