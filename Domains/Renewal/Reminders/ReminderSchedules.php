<?php
// Offsets adapted from Enom 444f31c Services/Reminders.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Reminders;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use App\Models\{Server,User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
/** New connections enroll with reminder delivery enabled. The schedule lives on the account row. */
final class ReminderSchedules
{
    /** Accounts enrolled in reminders. */
    public static function accounts(): \Illuminate\Database\Query\Builder
    {return DB::table('domains_accounts')->whereNotNull('reminder_revision');}
    public static function read(int $server,bool $lock=false): ?object
    {
        $r=self::accounts()->where('server_id',$server)->when($lock,fn($q)=>$q->lockForUpdate())
            ->first(['reminder_revision','reminders_enabled','reminder_before_days','reminder_after_days']);
        return $r?(object)['revision'=>(int)$r->reminder_revision,'enabled'=>(bool)$r->reminders_enabled,
            'before_days'=>(string)$r->reminder_before_days,'after_days'=>(string)$r->reminder_after_days]:null;
    }
    // Three days before is the last one every registrar still renews in time for.
    public const DEFAULT_BEFORE = [1, 3, 7, 30, 60];
    public const DEFAULT_AFTER = [3];

    /** Null means unreadable saved data, not an empty schedule. */
    public static function storedDays(mixed $value):?array
    {
        if(!is_string($value)){return null;}
        try{$days=json_decode($value,false,8,JSON_THROW_ON_ERROR);}catch(\JsonException){return null;}
        if(!is_array($days)){return null;}
        foreach($days as $day){if(!is_int($day)||$day<0||$day>365){return null;}}
        return $days;
    }
    /** "30, 7 and 1 day before, 3 days after", or null with no days. @param list<int> $before @param list<int> $after */
    public static function describe(array $before,array $after):?string
    {
        rsort($before,SORT_NUMERIC);sort($after,SORT_NUMERIC);
        $list=static fn(array $v,string $side):?string=>$v===[]?null:(count($v)>1?implode(', ',array_slice($v,0,-1)).' and '.end($v):$v[0])."\u{a0}".(end($v)===1?'day':'days')."\u{a0}".$side;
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
    public static function enroll(int $serverId):void
    {
        OperationClaims::outside();
        DB::transaction(function()use($serverId):void {
            Server::whereKey($serverId)->lockForUpdate()->firstOrFail();$a=Account::where('server_id',$serverId)->lockForUpdate()->firstOrFail();
            if($a->reminder_revision===null){DB::table('domains_accounts')->where('id',$a->id)->update(['reminder_revision'=>1,'reminders_enabled'=>true,
                'reminder_before_days'=>json_encode(self::DEFAULT_BEFORE),'reminder_after_days'=>json_encode(self::DEFAULT_AFTER)]);}
        });
    }
    public static function save(User $actor,int $serverId,int $revision,bool $enabled,string $before,string $after,string $reason):void
    {
        OperationClaims::outside();$b=self::offsets($before);$a=self::offsets($after);
        StaffReason::require($reason);
        DB::transaction(function()use($actor,$serverId,$revision,$enabled,$b,$a,$reason):void {
            $u=User::whereKey($actor->id)->lockForUpdate()->firstOrFail();$role=$u->role()->lockForUpdate()->first();$u->setRelation('role',$role);
            if(!$u->hasPermission(Staff::VIEW)||!$u->hasPermission(Staff::POLICY)){throw new \DomainException('Reminder policy permission required.');}
            $s=Server::whereKey($serverId)->lockForUpdate()->firstOrFail();$account=Account::where('server_id',$serverId)->lockForUpdate()->firstOrFail();
            $old=self::read($serverId,true);
            if(!$old||$s->extension!=='Domains'||$old->revision!==$revision){throw new \DomainException('Reload the reminder schedule.');}
            if(self::storedDays($old->before_days)===null||self::storedDays($old->after_days)===null){throw new \DomainException('Reload the reminder schedule.');}
            $next=['enabled'=>$enabled,'before_days'=>json_encode($b),'after_days'=>json_encode($a)];
            $entry=['actor_id'=>(int)$u->id,'reason'=>$reason,'at'=>now()->utc()->format(DATE_ATOM),'revision'=>$revision+1,
                'before'=>['enabled'=>(bool)$old->enabled,'before_days'=>$old->before_days,'after_days'=>$old->after_days],'after'=>$next];
            Audit::append((int)$s->id,'reminders',$entry);
            DB::table('domains_accounts')->where('id',$account->id)->update(['reminder_revision'=>$revision+1,'reminders_enabled'=>$enabled,
                'reminder_before_days'=>$next['before_days'],'reminder_after_days'=>$next['after_days']]);
        });
    }
    public static function next(int|\Paymenter\Extensions\Servers\Domains\Contracts\Clock $now,int $limit=25,int $accounts=1): \Generator
    {
        if($limit<1||$limit>25){throw new \InvalidArgumentException('Invalid reminder batch.');}
        foreach(FairDueScan::accounts('reminder',$accounts,$now,300) as $a){
            if(!self::read((int)$a->server_id)){continue;}
            foreach(FairDueScan::rows('reminder',(int)$a->server_id,DB::table('domains_domains')->where('server_id',$a->server_id)->select('id'),$limit) as $row){yield (int)$row->id;}
        }
    }
}
