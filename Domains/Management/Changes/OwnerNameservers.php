<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Presentation\DsState;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, RegistrarRegistry};
/** Browser input grammar only. Provider and operation validation still apply. */
final class OwnerNameservers
{
    public static function lines(#[\SensitiveParameter] mixed $text): array
    {
        return is_string($text)?array_values(array_filter(array_map('trim',preg_split('/\r\n|\n|\r/',$text)),static fn($v)=>$v!=='')):[];
    }
    public static function parse(#[\SensitiveParameter] mixed $text,bool $defaults,string $registrar,?string $purchaseDomain=null): array
    {
        $max=Accounts::nameserverLimit($registrar);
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
                ||filter_var($host,FILTER_VALIDATE_IP)||!Accounts::nameserverSuffix($registrar,$host,$purchaseDomain!==null)) { $fail('hostname',$i); }
            if ($purchaseDomain!==null&&$registrar==='namesilo') {
                foreach (explode('.',$host) as $label) { if (str_starts_with($label,'xn--')) { $fail('hostname',$i); } }
                if ($host===$purchaseDomain||str_ends_with($host,'.'.$purchaseDomain)) { $fail('external',$i); }
            }
            if (in_array($host,$out,true)) { $fail('duplicate',$i); }
            $out[]=$host;
        }
        return $out;
    }
    /** The nameservers a form asks for: the typed ones, or the registrar's own. Those don't sign, so a DS record that could still break the domain refuses them from every form. */
    public static function change(Domain $d,#[\SensitiveParameter] array $p): array
    {
        $own=($p['registrar']??null)==='1';$servers=$own?RegistrarRegistry::nameservers($d->registrar_key):self::parse($p['nameservers']??null,false,$d->registrar_key);
        if (RegistrarRegistry::registrarDns($d->registrar_key,$servers)&&($wait=DsState::nameserversWait($d))!==null) { throw new OwnerFormValidation(['nameservers'],['kind'=>'ds','wait'=>$wait]); }
        return $own&&$d->registrar_key==='enom'?['nameservers'=>[],'use_default'=>true]:['nameservers'=>$servers];
    }
    public static function message(array $reason,#[\SensitiveParameter] mixed $text,string $domain): string
    {
        $line=self::lines($text)[$reason['row']??-1]??'';
        $value=mb_strcut($line,0,254,'UTF-8');
        $duplicate=strtolower(str_ends_with($value,'.')?substr($value,0,-1):$value);
        return match($reason['kind']??null) {
            'few'=>'Enter at least two nameservers'.(($reason['defaults']??false)?', or leave this blank to use '.\Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::nameservers().'.':'.'),
            'many'=>'Enter no more than '.$reason['max'].' nameservers.',
            'hostname'=>$value." isn't a valid hostname. Use a name like ns1.example.com.",
            'duplicate'=>$duplicate.' is listed more than once.',
            'external'=>'Use nameservers outside '.$domain.', such as ns1.example.com.',
            'ds'=>DsState::waitText($reason['wait']),
            'format'=>'Enter nameservers as hostnames, one per line.',
            default=>'These nameservers cannot be used for this domain. Contact support.',
        };
    }
}
