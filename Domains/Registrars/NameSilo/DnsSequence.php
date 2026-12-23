<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementForms, ManagementPayload};
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord;
/** Pure provider deltas and unique independent readback. No grants, queue or sender. */
final class DnsSequence
{
    public const DEFAULT_TTL=7207;

    /** Show only the editable fields and the TTLs. IDs remain on the server. */
    public static function editor(array $inventory): array
    {
        $digest=self::digest($inventory);$records=[];$ttls=[];$fixed=[];
        foreach ($inventory['records'] as $row) {
            if (in_array($row['type'],Dns::STANDARD,true)) {
                $records[]=['name'=>$row['name'],'type'=>$row['type'],'address'=>$row['address'],'mx_pref'=>$row['mx_pref']];$ttls[]=$row['ttl']??null;
            } else { $fixed[]=['name'=>$row['name'],'type'=>$row['type'],'address'=>$row['address'],'ttl'=>$row['ttl']??null]; }
        }
        return compact('records','ttls','fixed','digest');
    }
    public static function replacement(array $inventory,#[\SensitiveParameter] array $payload): array
    {
        if (self::digest($inventory)!==($payload['preimage_digest']??null)) { throw new \DomainException(ManagementForms::RECORDS_REQUIRED); }
        $saved=array_values(array_filter($inventory['records'],fn($row)=>in_array($row['type'],Dns::STANDARD,true)));
        $originals=ManagementPayload::recordSources($payload,$saved,'dns');$desired=[];
        foreach ($payload['records'] as $i=>$row) {
            $old=$originals[$i]??null;$type=strtoupper($row['type']);$keep=$old!==null&&$old['type']===$type;
            $desired[]=['name'=>$row['name'],'type'=>$type,'address'=>$row['address'],'mx_pref'=>$type==='MX'?$row['mx_pref']:10,
                ...($keep?['record_id'=>$old['record_id']]:[]),'ttl'=>$keep?$old['ttl']:self::DEFAULT_TTL];
        }
        // The form shows SRV without editing it, so a save keeps those records.
        return ['records'=>[...$desired,...array_values(array_filter($inventory['records'],fn($row)=>$row['type']==='SRV'))],'preimage'=>$inventory['records']];
    }
    private static function digest(array $inventory): string
    { return hash('sha256',json_encode(array_values(self::records($inventory,false)),JSON_THROW_ON_ERROR)); }

    public static function plan(string $name, array $inventory, array $desired): array
    {
        $before=self::records($inventory);
        if (!array_is_list($desired) || count($desired)>50) { throw new \DomainException('DNS record limit reached.'); }
        $seen=[];$updates=[];$adds=[];
        foreach ($desired as $record) {
            if (!is_array($record)) { throw new \DomainException('Invalid DNS record.'); }
            $id=$record['record_id']??null;$old=$id===null?null:($before[$id]??null);
            if ($id!==null && (!$old || isset($seen[$id]))) { throw new \DomainException('Current unique DNS record required.'); }
            if ($id!==null) { $seen[$id]=true; }
            if ($old===$record) { continue; }
            if ($old && !in_array($old['type'],DnsRecord::SHARED,true)) { throw new \DomainException('This DNS record cannot be changed.'); }
            $after=self::after($name,$record,$id);
            if ($old) {
                DnsMapping::update($name,$old,$after);
                if ($after!==$old) { $updates[]=['kind'=>'update','before'=>$old,'after'=>$after]; }
            } else { $adds[]=['kind'=>'add','after'=>$after]; }
        }
        $deletes=[];
        foreach ($before as $id=>$old) {
            if (!isset($seen[$id]) && in_array($old['type'],DnsRecord::SHARED,true)) { $deletes[]=['kind'=>'delete','before'=>$old]; }
        }
        $size=count($before);$steps=[];
        if (!$updates&&!$deletes&&!$adds || count($updates)+count($deletes)+count($adds)>50 || $size-count($deletes)+count($adds)>50) { throw new \DomainException('No bounded DNS changes to save.'); }
        // A failed step stops the rest, so an old record goes last. It goes first only when it is in the way of the next write or the list is full.
        foreach ([...$updates,...$adds] as $write) {
            $first=array_filter($deletes,fn($delete)=>self::clash($delete['before'],$write['after']));
            if (!$first && $write['kind']==='add' && $size>=50) { $first=array_slice($deletes,0,1,true); }
            $deletes=array_diff_key($deletes,$first);$size+=($write['kind']==='add')-count($first);
            $steps=[...$steps,...$first,$write];
        }
        return [...$steps,...$deletes];
    }
    /** Two records that can't both exist: a CNAME beside anything on its name, or the same record twice. */
    private static function clash(array $a,array $b): bool
    {
        $same=static fn(array $row)=>array_diff_key($row,['record_id'=>true,'ttl'=>true]);
        return $a['name']===$b['name'] && ($a['type']==='CNAME' || $b['type']==='CNAME' || $same($a)===$same($b));
    }
    /**
     * A replaced identical request keeps the rows its earlier changes added. A desired row without an ID takes the ID
     * that one earlier add confirmed, only while that exact row is still in the inventory.
     */
    public static function correlate(string $name,array $inventory,array $desired,array $confirmed): array
    { return self::reuse($name,$inventory,$desired,$confirmed)[0]; }
    /**
     * Also returns each reused row as a carried entry, so a later identical replacement keeps it without reading back
     * through every earlier request. A carried row is reused again only while it is unchanged in the inventory.
     */
    public static function reuse(string $name,array $inventory,array $desired,array $confirmed): array
    {
        $now=self::records($inventory);$named=[];$made=[];$kept=[];
        foreach ($desired as $record) { if (is_array($record) && isset($record['record_id'])) { $named[$record['record_id']]=true; } }
        foreach ($confirmed as $step) {
            if (is_array($step['row']??null)) { $row=$step['row']; }
            else {
                $delta=$step['input']['delta']??null;
                if (!is_array($delta) || ($delta['kind']??null)!=='add' || !is_array($step['before']??null) || !is_array($step['after']??null)) { continue; }
                try { $new=array_diff_key(self::records($step['after']),self::records($step['before'])); } catch (\DomainException) { continue; }
                if (count($new)!==1) { continue; }
                $row=reset($new);$wanted=$delta['after'];unset($wanted['record_id']);$actual=$row;unset($actual['record_id']);
                if ($wanted!==$actual) { continue; }
            }
            $id=$row['record_id']??null;$wanted=$row;unset($wanted['record_id']);
            if (is_string($id) && ($now[$id]??null)===$row && !isset($named[$id])) { $named[$id]=true;$made[]=[$id,$wanted,$row]; }
        }
        foreach ($desired as $i=>$record) {
            if (!$made || !is_array($record) || array_key_exists('record_id',$record) || !in_array($record['type']??null,DnsRecord::SHARED,true)) { continue; }
            try { $after=self::after($name,$record,null); } catch (\DomainException) { continue; }
            foreach ($made as $k=>[$id,$wanted,$row]) {
                if ($wanted===$after) { $desired[$i]['record_id']=$id;$kept[]=['row'=>$row];unset($made[$k]);break; }
            }
        }
        return [$desired,$kept];
    }
    private static function after(string $name,array $record,?string $id): array
    { $wire=DnsMapping::add($name,$record)->parameters(); return Dns::expected($wire['rrtype'],$wire,$id); }
    public static function mapping(string $name,array $delta): DnsMapping
    {
        return match($delta['kind']??null) {
            'add'=>DnsMapping::add($name,$delta['after']),
            'update'=>DnsMapping::update($name,$delta['before'],$delta['after']),
            'delete'=>DnsMapping::delete($name,$delta['before']['record_id']),
            default=>throw new \DomainException('Invalid DNS delta.'),
        };
    }
    /** Accept exactly one attributable delta, retaining every unrelated row, ID and TTL. */
    public static function confirm(array $before,array $observed,array $delta,?string $ack): ?array
    {
        try { $old=self::records($before);$next=self::records($observed); }
        catch (\DomainException) { return null; }
        $kind=$delta['kind']??null;
        if (in_array($kind,['update','delete'],true)) {
            $id=$delta['before']['record_id'];
            if (($old[$id]??null)!==$delta['before'] || isset($next[$id])) { return null; }
            unset($old[$id]);
        }
        if ($kind!=='delete') {
            $candidates=array_diff_key($next,$old);
            if (count($candidates)!==1) { return null; }
            $record=reset($candidates);$id=$record['record_id'];
            if ($ack!==null && $ack!==$id) { return null; }
            $wanted=$delta['after'];unset($wanted['record_id']);$actual=$record;unset($actual['record_id']);
            if ($wanted!==$actual) { return null; }
            unset($next[$id]);
        }
        return $old===$next ? $observed : null;
    }
    /** Validated inventory keyed by observed ID; comparisons ignore order, while editor source indexes preserve it. */
    public static function records(array $inventory,bool $sort=true): array
    {
        if (($inventory['state']??null)!=='complete' || !is_array($inventory['records']??null)
            || !array_is_list($inventory['records']) || count($inventory['records'])>50) { throw new \DomainException('Complete DNS inventory required.'); }
        $records=[];
        foreach ($inventory['records'] as $r) {
            if (!is_array($r) || !isset($r['record_id']) || isset($records[$r['record_id']])) { throw new \DomainException('Unique DNS inventory required.'); }
            Dns::id($r['record_id']);$records[$r['record_id']]=$r;
        }
        if ($sort) { ksort($records); } return $records;
    }
}
