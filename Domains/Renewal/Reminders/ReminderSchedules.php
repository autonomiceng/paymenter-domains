<?php
// Offsets adapted from Enom 444f31c Services/Reminders.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Reminders;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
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
    /** "30, 7 and 1 day before, 3 days after", or null with no days. @param list<int> $before @param list<int> $after */
    public static function describe(array $before,array $after):?string
    {
        rsort($before,SORT_NUMERIC);sort($after,SORT_NUMERIC);
        $list=static fn(array $v,string $side):?string=>$v===[]?null:(count($v)>1?implode(', ',array_slice($v,0,-1)).' and '.end($v):$v[0]).' '.(end($v)===1?'day':'days').' '.$side;
        return implode(', ',array_filter([$list($before,'before'),$list($after,'after')]))?:null;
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
    public static function next(int|\Paymenter\Extensions\Servers\Domains\Contracts\Clock $now,int $limit=25,int $accounts=1): \Generator
    {
        if($limit<1||$limit>25){throw new \InvalidArgumentException('Invalid reminder batch.');}
        foreach(FairDueScan::accounts('reminder',$accounts,$now,300) as $a){
            foreach(FairDueScan::rows('reminder',(int)$a->server_id,DB::table('domains_domains')->where('server_id',$a->server_id)->select('id'),$limit) as $row){yield (int)$row->id;}
        }
    }
}
