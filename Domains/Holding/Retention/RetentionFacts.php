<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Retention;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Services\RetentionSchema;
/** An epoch means closed ordinary history; null means current/open; a reason means unclassifiable. */
final class RetentionFacts
{
    public static function at(string $family,object $r): int|string|null
    {
        if($family==='reminders'){
            if(in_array($r->state,['handoff','uncertain'],true)){return null;}
            if($r->state==='reviewed'){return self::epoch(self::recordedAt($family,(int)$r->id));}
            if(!in_array($r->state,['accepted','suppressed'],true)){return 'unknown_reminder_state';}
            return self::epoch($r->state==='accepted'?$r->accepted_at:$r->created_at);
        }
        return 'unclassified_family';
    }
    private static function recordedAt(string $family,int $id): mixed
    {return DB::table(RetentionSchema::MARKS)->where('family',$family)->where('source_id',$id)->value('recorded_at');}
    private static function epoch(mixed $value): int|string
    {return (is_int($value)||is_string($value)&&ctype_digit($value))&&(int)$value>0?(int)$value:'unknown_time';}
}
