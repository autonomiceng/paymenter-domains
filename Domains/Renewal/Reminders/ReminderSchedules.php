<?php
// Offsets adapted from Enom 444f31c Services/Reminders.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Reminders;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Operations\Work\ReadSweep;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SettingsInventory};
/** One reminder schedule for the whole site, on until staff turn it off. */
final class ReminderSchedules
{
    /** Null when the saved schedule can't be read, which is never an empty one. @return ?array{enabled:bool,before:list<int>,after:list<int>} */
    public static function read(): ?array
    {
        $saved=BusinessSetting::value(SettingsInventory::REMINDERS);
        if(!is_bool($saved['enabled']??null)){return null;}
        foreach(['before','after'] as $side){
            if(!is_array($saved[$side]??null)){return null;}
            foreach($saved[$side] as $day){if(!is_int($day)||$day<0||$day>365){return null;}}
        }
        return $saved;
    }
    public const LABEL='Expiry reminder emails';
    /** "60, 30 and 7 days before expiry, 1 day before and 3 days after", or null with no days. Day 0 is "on the expiry date". @param list<int> $before @param list<int> $after */
    public static function describe(array $before,array $after):?string
    {
        rsort($before,SORT_NUMERIC);sort($after,SORT_NUMERIC);
        $list=static fn(array $v,string $side):?string=>$v===[]?null:(count($v)>1?implode(', ',array_slice($v,0,-1)).' and '.end($v):$v[0]).' '.(end($v)===1?'day':'days').' '.$side;
        $parts=array_filter([$list(array_values(array_diff($before,[0,1])),'before'),in_array(1,$before,true)?'1 day before':null,in_array(0,[...$before,...$after],true)?'on the expiry date':null,$list(array_values(array_diff($after,[0])),'after')]);
        $last=array_pop($parts);
        return $last===null?null:preg_replace('/ (before|after)/',' $1 expiry',($parts?implode(', ',$parts).' and ':'').$last,1);
    }
    public static function offsets(string $value):array
    {
        if(strlen($value)>200){throw new \InvalidArgumentException('Reminder schedule too long.');}$days=[];
        foreach(preg_split('/[\s,]+/',trim($value),-1,PREG_SPLIT_NO_EMPTY)?:[] as $part){
            if(!ctype_digit($part)||(int)$part>365){throw new \InvalidArgumentException('Use reminder days from 0 to 365.');}
            $days[]=(int)$part;
        }
        $days=array_values(array_unique($days));sort($days);return $days;
    }
    public const PAGE=200;
    public static function next(int|\Paymenter\Extensions\Servers\Domains\Contracts\Clock $now,int $limit=self::PAGE,int $accounts=8): \Generator
    {
        if($limit<1||$limit>self::PAGE){throw new \InvalidArgumentException('Invalid reminder batch.');}
        foreach(FairDueScan::accounts('reminder',$accounts,$now,300,ReadSweep::RESERVE) as $a){
            foreach(FairDueScan::rows('reminder',(int)$a->server_id,DB::table('domains_domains')->where('server_id',$a->server_id)->select('id'),$limit,reserve:ReadSweep::RESERVE) as $row){yield (int)$row->id;}
        }
    }
}
