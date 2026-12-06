<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundCandidates;
/** Fair bounded selection only. Consumers must independently authorize timeout/credit under holding locks. */
final class ObservationCandidates
{
    public static function next(string $kind, int $accounts=8, int $limit=25,?Account $only=null): array
    {
        OperationClaims::outside();
        if (($only!==null&&$kind!=='refund')||!in_array($kind,['refund','timeout'],true)||$accounts<1||$accounts>32||$limit<1||$limit>100) { throw new \InvalidArgumentException('Invalid candidate batch.'); }
        return DB::transaction(function () use ($kind,$accounts,$limit,$only): array {
            $q=DB::table('domains_observation_queues'); $rows=(clone $q)->when($only,fn($q)=>$q->where('server_id',$only->server_id))->orderBy($kind.'_turn')->orderBy('server_id')->limit($accounts)->lockForUpdate()->get();
            // Operations-only installs need the same refund pages without enrolling observations.
            $cache=$only&&$rows->isEmpty()?'domains.refund-cursors.'.$only->server_id:null;
            if($cache){$rows->push((object)(['server_id'=>$only->server_id,'refund_cursor'=>0,'complimentary_cursor'=>0,...Cache::get($cache,[])]));}
            $turn=(int)$q->max($kind.'_turn'); $result=[];
            foreach ($rows as $row) {
                $cursor=$kind.'_cursor'; $ops=Operation::where('server_id',$row->server_id)->where('id','>',$row->$cursor);
                if ($kind==='refund') { RefundCandidates::paid($ops->withAcquisitionStep()); }
                else { RuntimeCandidates::transfer($ops->where('account_fingerprint',$row->account_fingerprint))->whereIn('state',['awaiting_code','awaiting_payment','held']); }
                $page=$ops->orderBy('id')->limit($limit)->get();
                $update=[$kind.'_turn'=>++$turn,$cursor=>$page->count()===$limit?$page->last()->id:0];
                $ids=($kind==='refund'?$page->reject(RefundCandidates::waitsForStaff(...)):$page)->modelKeys();
                if ($kind==='refund') { [$closures,$next]=self::closures($row,$limit); $ids=[...$ids,...$closures]; if ($next!==null) { $update['complimentary_cursor']=$next; } }
                $result[$row->server_id]=$ids;
                if($cache){Cache::forever($cache,array_intersect_key($update,['refund_cursor'=>true,'complimentary_cursor'=>true]));}else{(clone $q)->where('id',$row->id)->update($update);}
            }
            return $result;
        });
    }
    /** Complimentary closures move no money, and an unproven one stays unproven until its evidence changes.
     * They take a separate page and cursor, so they never delay a paid return and every page gets a turn.
     * Before the cursor column is installed the page starts over each turn: [ids, next cursor or null]. */
    private static function closures(object $row, int $limit): array
    {
        $stored=property_exists($row,'complimentary_cursor'); $cursor=$stored?(int)$row->{'complimentary_cursor'}:0;
        $ids=RefundCandidates::complimentary(Operation::where('server_id',$row->server_id)->where('account_fingerprint',$row->account_fingerprint)
            ->where('id','>',$cursor))->orderBy('id')->limit($limit)->pluck('id');
        return [$ids->all(),$stored?($ids->count()===$limit?$ids->last():0):null];
    }
}
