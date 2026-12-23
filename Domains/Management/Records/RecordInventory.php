<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Records;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, Profiles, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload;
/** Stored record evidence, canonical rows and completeness. */
final class RecordInventory
{
    public const FAMILIES = ['dns','srv','ds','glue'];
    public const SETTINGS = ['nameservers','contacts','flags'];

    public static function read(array $record,string $registrar,?string $domain=null): ?array
    {
        if (!is_array($record['families']??null)) { return null; }
        if (!array_intersect(['format','capability_revision','expected_families'],array_keys($record))) {
            // Only the families covered by the original reader can count as observed.
            foreach (array_diff(self::FAMILIES, Profiles::of($registrar)?->basicFamilies ?? self::FAMILIES) as $kind) {
                $record['families'][$kind]=['state'=>'unknown'];
            }
            return $record;
        }
        $expected=$record['expected_families']??null;
        if (($record['format']??null)!==1 || !Accounts::known($registrar)
            || ($record['capability_revision']??null)!==$registrar.'-records-1' || !is_array($expected)
            || count($expected)!==count(self::FAMILIES) || array_diff(self::FAMILIES,array_keys($expected))
            || array_filter($expected,static fn($value)=>!in_array($value,['supported','unsupported'],true))) { return null; }
        foreach (self::FAMILIES as $kind) {
            $family=$record['families'][$kind]??null;
            if ($expected[$kind]==='unsupported'||!is_array($family)||!in_array($family['state']??null,['complete','partial','unknown'],true)
                ||!is_array($family['records']??null)||count($family['records'])>50||($kind!=='glue'&&!array_is_list($family['records']))) {
                $family=['state'=>'unknown'];
            }
            $record['families'][$kind]=$domain!==null&&$kind!=='glue'?array_replace($family,self::family($kind,$family,$registrar,$domain)):$family;
        }
        if (isset($record['settings'])) { $record['settings']=self::settings($record['settings']); }
        return $record;
    }
    public static function family(string $kind,mixed $family,string $registrar,string $name): array
    {
        if (!is_array($family)||!in_array($family['state']??null,['complete','partial'],true)
            ||!is_array($family['records']??null)||!array_is_list($family['records'])) { return ['state'=>'unknown','records'=>[]]; }
        $state=count($family['records'])>50?'partial':$family['state'];$rows=[];$seen=[];
        foreach (array_slice($family['records'],0,50) as $row) {
            try {
                if (!is_array($row)) { throw new \DomainException; }
                if ($kind==='dns'&&Profiles::of($registrar)?->dnsRecordIds) {
                    RegistrarRegistry::validateDnsRecord($row,$name);
                    if (isset($seen[$row['record_id']])) { throw new \DomainException; }
                    $seen[$row['record_id']]=true;
                } else { ManagementPayload::canonical($kind,[$row]); }
                $rows[]=$row;
            } catch (\Throwable) { $state='partial'; }
        }
        return ['state'=>$state,'records'=>$rows];
    }
    public static function settings(mixed $settings): array
    {
        $out=[];
        foreach (self::SETTINGS as $kind) {
            $f=is_array($settings)?($settings[$kind]??[]):[];
            $out[$kind]=is_array($f)&&in_array($f['state']??null,['complete','partial','unknown'],true)&&is_array($f['facts']??null)
                ? array_intersect_key($f,array_flip(['state','facts','at','last_good','profile_stamp'])):['state'=>'unknown','facts'=>[]];
        }
        return $out;
    }
    public static function firstIncomplete(array $record, bool $legacySave=false): ?string
    {
        $registrar=$record['identity']['registrar']??'';
        $expected=$record['expected_families']??RegistrarRegistry::observationCapabilities($registrar)['families'];
        foreach (self::FAMILIES as $kind) {
            if (($expected[$kind]??'supported')==='unsupported') { continue; }
            $f=$record['families'][$kind]??[];$state=$f['state']??null;
            $complete=$kind==='glue'&&Profiles::of($registrar)?->glueByHost
                ? !($f['read_failed']??false)&&in_array($state,$legacySave?['complete','partial']:['complete','partial','unknown'],true)
                : $state==='complete';
            if (!$complete) { return $kind; }
        }
        foreach ($record['settings']??[] as $kind=>$family) { if (($family['state']??null)!=='complete') { return $kind; } }
        return null;
    }
}
