<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Account;

/** Advisory positions only. Commit each advance before invoking owned work. */
final class FairDueScan
{
    private static ?\Closure $remaining=null;
    public static function room(int $seconds=0): bool {return self::$remaining===null||(self::$remaining)()>$seconds;}
    public static function position(string $producer,int $server=0): object
    {return self::query($producer,$server)->first()??(object)['after_id'=>0,'pending'=>null,'due_at'=>0,'finished_at'=>0];}
    private static function query(string $producer,int $server)
    {return DB::table('domains_runtime_turns')->where(['producer'=>$producer,'server_id'=>$server]);}
    public static function save(string $producer,int $server,array $values): void
    {DB::table('domains_runtime_turns')->upsert([['producer'=>$producer,'server_id'=>$server,...$values]],['producer','server_id'],array_keys($values));}
    /** When the pass over requests last ended ('operation'), or a runtime turn that gave every producer its turn ('runtime'). */
    public static function finished(string $producer='operation'): ?int
    { $at=self::query($producer,0)->value('finished_at');return $at===null?null:(int)$at; }

    public static function ring(Clock $clock,array $producers,?\Closure $after=null): void
    {
        $start=$clock->now()->getTimestamp();$wall=hrtime(true);
        self::$remaining=static fn()=>780-max((hrtime(true)-$wall)/1e9,$clock->now()->getTimestamp()-$start);
        try {
            DB::table('domains_runtime_turns')->insertOrIgnore(['producer'=>'runtime','server_id'=>0]);
            $n=count($producers);$last=(int)self::position('runtime')->after_id;$first=$last%$n;
            for($i=0;$i<$n;$i++){
                $at=($first+$i)%$n;[$reserve,$run]=$producers[$at];
                if(!$run){continue;}
                // A tick that moved the ring on owns it now. Without headroom, this producer stays next.
                if(!self::advance('runtime',0,['after_id'=>$last],['after_id'=>($at+1)%$n],$reserve)){
                    self::advance('runtime',0,['after_id'=>$last],['after_id'=>$at]);return;
                }
                $last=($at+1)%$n;$run();
            }
            $next=($first+1)%$n; // A paired follow-up may resume an interrupted ring, but is not a fresh start.
            $finished=self::advance('runtime',0,['after_id'=>$last],['after_id'=>($producers[$next]['resume_only']??false)?($next+1)%$n:$next]);
            if ($finished && $after) { $after(); }
        } finally {self::$remaining=null;}
    }
    public static function accounts(string $producer,int $limit,int|Clock $now=0,int $pace=0,int $reserve=0): \Generator
    {
        Authority\AcquisitionAuthority::outside();$seen=[];
        while(count($seen)<$limit){
            $atTime=$now instanceof Clock?$now->now()->getTimestamp():$now;
            $account=DB::transaction(function()use($producer,$seen,$atTime,$pace,$reserve){
                DB::table('domains_runtime_turns')->insertOrIgnore(['producer'=>$producer,'server_id'=>0]);
                $at=(int)self::query($producer,0)->lockForUpdate()->value('after_id');
                if(!self::room($reserve)){return null;}
                $q=Account::whereNotIn('server_id',$seen)->whereNotIn('server_id',DB::table('domains_runtime_turns')->where('producer',$producer)->where('due_at','>',$atTime)->select('server_id'))->orderBy('server_id');
                $a=(clone $q)->where('server_id','>',$at)->first()??$q->first();
                if($a){self::save($producer,0,['after_id'=>$a->server_id]);if($pace){self::save($producer,(int)$a->server_id,['due_at'=>$atTime+$pace]);}}
                return $a;
            });
            if(!$account){break;}
            $seen[]=$account->server_id;yield $account;
        }
    }
    /** Ordered pages save one ID at a time. Reordered pages retain only their unentered IDs and end boundary.
     * $page receives each fetched page before its first row enters, for reads its rows share. */
    public static function rows(string $producer,int $server,$query,int $limit,?\Closure $priority=null,?\Closure $page=null): \Generator
    {
        Authority\AcquisitionAuthority::outside();if(!self::room()){return;}
        DB::table('domains_runtime_turns')->insertOrIgnore(['producer'=>$producer,'server_id'=>$server]);
        $p=self::position($producer,$server);
        $tail=$p->pending===null?null:json_decode($p->pending,true,8,JSON_THROW_ON_ERROR);
        $rows=$tail===null?(clone $query)->where('id','>',$p->after_id)->orderBy('id')->limit($limit)->get():
            (clone $query)->whereIn('id',$tail['ids'])->get();
        $end=$tail['end']??($rows->count()===$limit?(int)$rows->last()->id:0);
        $ids=$tail['ids']??($priority?$rows->sortBy($priority):$rows)->pluck('id')->values()->all();
        $reordered=$tail!==null||$ids!==$rows->pluck('id')->all();
        $byId=$rows->keyBy('id');if($page&&$rows->isNotEmpty()){$page($rows);}
        do {
            $id=array_shift($ids);
            $next=['after_id'=>!$ids?$end:($reordered?$p->after_id:$id),'pending'=>$reordered&&$ids?json_encode(['end'=>$end,'ids'=>$ids],JSON_THROW_ON_ERROR):null];
            if(!self::advance($producer,$server,['after_id'=>$p->after_id,'pending'=>$p->pending],$next,0)){return;}
            $p=(object)$next;
            if($id!==null&&$byId->has($id)){yield $byId->get($id);}
        } while($ids);
    }
    /** Moves a position only from the values this scan last saw, so a stale scan never overwrites a concurrent advance.
     * A reserve is checked after the update holds the position lock, so a lock wait cannot let work enter late. */
    private static function advance(string $producer,int $server,array $from,array $to,?int $reserve=null): bool
    {
        DB::beginTransaction();
        try {$moved=($from==$to||self::query($producer,$server)->where($from)->update($to)>0)&&($reserve===null||self::room($reserve));}
        catch(\Throwable $e){DB::rollBack();throw $e;}
        $moved?DB::commit():DB::rollBack();
        return $moved;
    }
}
