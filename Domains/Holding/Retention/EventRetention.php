<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Retention;

use App\Models\{Server,User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Carbon\CarbonImmutable;

/** Keep ordinary history cold before discarding payloads; preserve opaque replay identities. */
final class EventRetention
{
    /** The kinds ordinaryAt() can prove ordinary, by subject. History of any other kind is kept as it is, so the pass never reads it. */
    private const ORDINARY=['server'=>['catalogue_sync','staff_settings'],'domain'=>['notice_accepted','notice_suppressed','notice_reviewed','owner_auto_renew'],
        'dns_profile'=>['dns_profile_saved','dns_profile_deleted','deployment_dns_default'],'site_dns'=>['site_dns_default_changed']];
    public static function cutoff(int $now,int $months): int
    {return CarbonImmutable::createFromTimestampUTC($now)->subMonthsNoOverflow($months)->getTimestamp();}
    public static function tick(int $now,int $limit=100): void
    {
        OperationClaims::outside();
        if($now<0||$limit<1||$limit>100){throw new \InvalidArgumentException('Invalid retention sweep.');}
        $table=DB::table(Audit::TABLE);
        // Only rows a step below can move: 13 months for the cold mark, three years for a cold row's payload. Kinds that never
        // move would otherwise come round again every pass, each locking its owner or account.
        $before=static fn(int $months)=>gmdate('Y-m-d H:i:s',self::cutoff($now,$months));
        $kinds=array_merge(...array_values(self::ORDINARY));
        $due=(clone $table)->where('occurred_at','<',$before(13))->whereIn('kind',[...$kinds,...array_map(static fn($k)=>'cold:'.$k,$kinds)])
            ->where(static fn($q)=>$q->where('kind','not like','cold:%')->orWhere('occurred_at','<',$before(36)));
        foreach(FairDueScan::rows('event_retention',0,$due,$limit) as $hint){
            DB::transaction(static function()use($table,$hint,$now):void {
                if($hint->owner_id!==null&&!User::whereKey($hint->owner_id)->lockForUpdate()->exists()){return;}
                if($hint->subject_type==='domain'&&!$hint->owner_id){return;}
                if($hint->subject_type==='server'&&(int)$hint->subject_id!==0&&!Server::whereKey($hint->subject_id)->lockForUpdate()->exists()){return;}
                $q=(clone $table)->where('id',$hint->id);$r=(clone $q)->lockForUpdate()->first();
                if(!$r||$r!=$hint){return;}
                $kind=str_starts_with($r->kind,'cold:')?substr($r->kind,5):$r->kind;
                try{$entry=Audit::details($r);}catch(\DomainException){return;}
                $at=self::ordinaryAt($r,$kind,$entry);
                if($at===null||$at>=self::cutoff($now,13)){return;}
                if($now>CarbonImmutable::createFromTimestampUTC($at)->addYearsNoOverflow(3)->getTimestamp()){
                    if($r->notice_key===null){$q->delete();}
                    else{$q->update(Audit::remnant($r->owner_id!==null?null:Audit::digest($r->subject_type,(int)$r->subject_id,$kind,$entry)));}
                }elseif($kind===$r->kind){$q->update(['kind'=>'cold:'.$kind]);}
            });
        }
    }
    private static function ordinaryAt(object $r,string $kind,array $entry): ?int
    {
        // Only a complete identity proves ordinary history: a server event always carries its key, a subject is never unset.
        if($r->subject_id===null||($r->notice_key===null?$r->subject_type==='server':!preg_match('/^[a-f0-9]{64}$/D',(string)$r->notice_key))){return null;}
        if(($entry['actor_id']??null)!==($r->actor_id===null?null:(int)$r->actor_id)){return null;}
        if($r->subject_type==='server'){
            if(($entry['phase']??null)!=='completed'||isset($entry['input']['operation_id'])){return null;}
            $actions=match($kind){
                'catalogue_sync'=>['catalogue_feed','catalogue_facts','catalogue_republish','catalogue_sync'],
                'staff_settings'=>array_values(array_diff_key(StaffSettingsReview::ACTIONS,array_flip(['history','delivery_review','alert_review']))),
                default=>[],
            };
            if(!in_array($entry['action']??null,$actions,true)){return null;}
        }elseif($r->subject_type==='domain'&&in_array($kind,['notice_accepted','notice_suppressed','notice_reviewed'],true)){
            if(!$r->owner_id||$r->notice_key===null||!is_string($entry['template']??null)||!is_int($entry['claimed_at']??null)){return null;}
        }elseif($r->subject_type==='domain'&&$kind==='owner_auto_renew'){
            $enabled=$entry['data']['enabled']??null;
            if(!$r->owner_id||(int)$r->actor_id!==(int)$r->owner_id||!is_bool($enabled)
                ||($entry['before_revision']??null)!==($enabled?'off':'on')||($entry['after_revision']??null)!==($enabled?'on':'off')){return null;}
        }else{
            if(!in_array($kind,self::ORDINARY[$r->subject_type]??[],true)||!is_array($entry['data']??null)||!is_string($entry['after_revision']??null)){return null;}
        }
        try{
            $at=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$r->occurred_at,new \DateTimeZone('UTC'));
            if(!$at||\DateTimeImmutable::getLastErrors()!==false||$at->format(DATE_ATOM)!==($entry['at']??null)){return null;}
            return $at->getTimestamp()>0&&$at->getTimestamp()>=($entry['claimed_at']??0)?$at->getTimestamp():null;
        }catch(\Throwable){return null;}
    }
}
