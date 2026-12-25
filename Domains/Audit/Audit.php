<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Audit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Crypt,DB};

/** Encrypted, subject-scoped history. The caller supplies safe facts under the change's locks. */
final class Audit
{
    public const TABLE='domains_events';
    public const TOO_LARGE='Audit entry too large. Changes held.';
    public static function append(int $subject,string $kind,array $entry,?string $key=null,string $type='server',?int $owner=null): int
    {
        if(DB::transactionLevel()<1){throw new \LogicException('Audit transaction required.');}
        $time=$entry['at']??now();
        if(is_string($time)){
            $time=new \DateTimeImmutable($time);
            if(\DateTimeImmutable::getLastErrors()!==false){throw new \DomainException('Invalid audit time.');}
        }
        $at=CarbonImmutable::instance($time)->utc();
        $entry['at']=$at->format(DATE_ATOM);
        $actor=$entry['actor_id']??null;
        if($type==='domain'&&(!$owner||$owner<1)){throw new \DomainException('Owner audit identity required.');}
        $json=json_encode($entry,JSON_THROW_ON_ERROR);$facts=json_decode($json,true,32,JSON_THROW_ON_ERROR); // As stored: 1.0 reads back as 1.
        $payload=Crypt::encryptString($json);
        if(strlen($payload)>64000){throw new \DomainException(self::TOO_LARGE);}
        $key??=$type==='server'?bin2hex(random_bytes(32)):null;
        if($key!==null&&!preg_match('/^[a-f0-9]{64}$/D',$key)){throw new \InvalidArgumentException('Invalid event identity.');}
        $row=['subject_type'=>$type,'subject_id'=>$subject,'kind'=>$kind,'actor_id'=>$actor,'owner_id'=>$owner,'occurred_at'=>$at->format('Y-m-d H:i:s'),'details'=>$payload,'notice_key'=>$key];
        if($key!==null){
            $old=DB::table(self::TABLE)->where('notice_key',$key)->lockForUpdate()->first();
            if($old){
                $same=$old->kind==='expired'?$old->details!==null&&hash_equals($old->details,self::digest($type,$subject,$kind,$facts))
                    :$old->subject_type===$type&&($old->owner_id===null?null:(int)$old->owner_id)===$owner&&(int)$old->subject_id===$subject&&in_array($old->kind,[$kind,'cold:'.$kind],true)&&self::details($old)===$facts;
                if(!$same){throw new \DomainException('Audit event identity changed.');}
                return (int)$old->id;
            }
        }
        return DB::table(self::TABLE)->insertGetId($row);
    }
    public static function closeNotice(int $id,string $kind,int $now): bool
    {
        if(!in_array($kind,['notice_accepted','notice_suppressed','notice_reviewed','balance_recovered'],true)){throw new \InvalidArgumentException('Invalid notice outcome.');}
        return DB::transaction(static function()use($id,$kind,$now):bool {
            $q=DB::table(self::TABLE)->where('id',$id);
            if($kind==='balance_recovered'){$q->where('subject_type','account')->whereIn('kind',['notice_open','notice_accepted']);}else{$q->where('kind','notice_open');}
            $r=(clone $q)->lockForUpdate()->first();
            if(!$r){return false;}
            $entry=self::details($r);$entry['at']=gmdate(DATE_ATOM,$now);
            return $q->update(['kind'=>$kind,'occurred_at'=>gmdate('Y-m-d H:i:s',$now),'details'=>Crypt::encryptString(json_encode($entry,JSON_THROW_ON_ERROR))])===1;
        });
    }
    public static function deferNotice(object $row,int $now): void
    {
        $entry=self::details($row);$attempts=min(6,(int)($entry['attempts']??0));
        $entry['attempts']=$attempts+1;$entry['retry_at']=$now+min(3600,60*(2**$attempts));
        DB::table(self::TABLE)->where('id',$row->id)->where('kind','notice_open')
            ->update(['details'=>Crypt::encryptString(json_encode($entry,JSON_THROW_ON_ERROR))]);
    }
    public static function openNotices(int $domain,int $owner): \Illuminate\Database\Query\Builder
    {return DB::table(self::TABLE)->where('subject_type','domain')->where('subject_id',$domain)->where('owner_id',$owner)->where('kind','notice_open');}
    public static function digest(string $type,int $subject,string $kind,array $entry): string
    {return hash('sha256',json_encode([$type,$subject,$kind,$entry],JSON_THROW_ON_ERROR));}

    public static function details(object $row): array
    {
        try{$entry=json_decode(Crypt::decryptString($row->details),true,32,JSON_THROW_ON_ERROR);
            if(!is_array($entry)){throw new \DomainException;}return $entry;
        }catch(\Throwable){throw new \DomainException('Audit unavailable. Changes held.');}
    }
    public static function used(string $key,bool $lock=false): bool
    {return DB::table(self::TABLE)->where('notice_key',$key)->when($lock,fn($q)=>$q->lockForUpdate())->exists();}
    public static function rows(string $type,int $subject,string|array|null $kind,int $limit,bool $lock=false,?int $owner=null): \Illuminate\Support\Collection
    {
        if($limit<1||$limit>100){throw new \InvalidArgumentException('Invalid audit window.');}
        return DB::table(self::TABLE)->where('subject_type',$type)->where('subject_id',$subject)
            ->when($kind!==null,fn($q)=>$q->whereIn('kind',(array)$kind),fn($q)=>$q->where('kind','not like','cold:%'))
            ->when($owner!==null,fn($q)=>$q->where('owner_id',$owner))
            ->orderByDesc('id')->limit($limit)->when($lock,fn($q)=>$q->lockForUpdate())->get();
    }
    public static function recent(int $server,string $family,int $limit=50,bool $lock=false): array
    {return array_values(self::recentById($server,$family,$limit,$lock));}
    public static function recentById(int $server,string $family,int $limit=50,bool $lock=false): array
    {return array_reverse(self::rows('server',$server,$family,$limit,$lock)->mapWithKeys(fn($r)=>[(int)$r->id=>self::details($r)])->all(),true);}
    /** Erase owner history with the native deletion fence; keyed remnants can never be claimed again. */
    public static function eraseOwner(int $owner): void
    {
        $q=DB::table(self::TABLE)->where('owner_id',$owner);
        (clone $q)->whereNull('notice_key')->delete();
        $q->update(self::remnant());
    }
    public static function remnant(?string $digest=null): array
    {return ['subject_type'=>'expired','subject_id'=>null,'actor_id'=>null,'owner_id'=>null,'occurred_at'=>null,'kind'=>'expired','details'=>$digest];}
}
