<?php
// Offsets adapted from Enom 444f31c Services/Reminders.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use App\Models\{Server,User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
/** New connections enroll with reminder delivery enabled. */
final class ReminderSchedules
{
    public const KEY='domains_reminder_schedule';
    public static function settings(): \Illuminate\Database\Query\Builder
    {return DB::table('settings')->where('settingable_type',(new Server)->getMorphClass())->where('key',self::KEY);}
    public static function read(int $server,bool $lock=false): ?object
    {
        $r=self::settings()->where('settingable_id',$server)->when($lock,fn($q)=>$q->lockForUpdate())->first();
        if(!$r){return null;}
        $v=json_decode((string)$r->value,true);
        return (object)(is_array($v)&&is_string($v['account_fingerprint']??null)&&is_bool($v['enabled']??null)&&is_int($v['revision']??null)
            &&is_string($v['before_days']??null)&&is_string($v['after_days']??null)?$v:['enabled'=>false,'account_fingerprint'=>null,'revision'=>null,'before_days'=>'','after_days'=>'']);
    }
    public const DEFAULT_BEFORE = [1, 7, 30, 60];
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
            $row=self::read($serverId,true);
            if($row&&$row->account_fingerprint!==$a->account_fingerprint){throw new \DomainException('Reminder account changed.');}
            if(!$row){DB::table('settings')->insert(['settingable_type'=>(new Server)->getMorphClass(),'settingable_id'=>$serverId,'key'=>self::KEY,'type'=>'string',
                'value'=>json_encode(['account_fingerprint'=>$a->account_fingerprint,'revision'=>1,'enabled'=>true,'before_days'=>json_encode(self::DEFAULT_BEFORE),'after_days'=>json_encode(self::DEFAULT_AFTER)],JSON_THROW_ON_ERROR)]);}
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
            $q=self::settings()->where('settingable_id',$serverId);$old=self::read($serverId,true);
            if(!$old||$s->extension!=='Domains'||$old->account_fingerprint!==$account->account_fingerprint||(int)$old->revision!==$revision){throw new \DomainException('Reload the reminder schedule.');}
            if(self::storedDays($old->before_days)===null||self::storedDays($old->after_days)===null){throw new \DomainException('Reload the reminder schedule.');}
            $next=['enabled'=>$enabled,'before_days'=>json_encode($b),'after_days'=>json_encode($a)];
            $entry=['actor_id'=>(int)$u->id,'reason'=>$reason,'at'=>now()->utc()->format(DATE_ATOM),'revision'=>$revision+1,
                'before'=>['enabled'=>(bool)$old->enabled,'before_days'=>$old->before_days,'after_days'=>$old->after_days],'after'=>$next];
            Audit::append((int)$s->id,'reminders',$entry);
            $q->update(['value'=>json_encode([...((array)$old),...$next,'revision'=>$revision+1],JSON_THROW_ON_ERROR)]);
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
