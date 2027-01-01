<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\OperationQueries;
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ReadStates;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
/** Exact holding binding, independent of today's seller. No financial interpretation of state labels. */
final class DomainQueries
{
    /** Domains the alert count holds at once. Each brings its saved registrar read, or its open requests and its alerts' evidence, and every staff page draws the count. */
    public const ALERT_BATCH=100;
    public static function operations(Domain $d): Builder
    {
        return $d->operations()->getQuery()->where('service_id',$d->service_id)->where('server_id',$d->server_id)
            ->where('registrar_key',$d->registrar_key)->where('account_fingerprint',$d->account_fingerprint)
            ->where('authority_generation',$d->authority_generation);
    }
    /** Rows whose status (DomainDecisions::status) falls in one of the DomainStatus::SET keys.
     * The rule reads encrypted request data and has one copy, so rows are sorted in PHP, 200 at a time.
     * $ordersOff: the OperationQueries::ordersOffAccounts() snapshot the list's rows read. */
    public static function status(Builder $q, array $keys, ?array $ordersOff=null): Builder
    {
        if (!$keys) { return $q; }
        if (in_array('under_review', $keys, true)) { $keys[] = 'on_hold'; }
        return self::rows($q,fn(array $status)=>in_array($status['key'],$keys,true),$ordersOff);
    }
    /** Rows whose visible Note asks staff to act, including a stopped sync or a missing account without an alert row.
     * The account page's count, the Open alerts filter and the menu badge all use this one rule.
     * It asks only whether staff must act (DomainDecisions::act), so it reads a batched domain and request inputs (StaffDomainInputs $release),
     * daily sync retries included: a stopped sync that reads again daily by itself needs no one. */
    public static function alerting(Builder $q): Builder
    {
        return self::rows($q,fn(array $status,array $inputs,Domain $d)=>DomainDecisions::act($status,$inputs['sync'],$inputs['no_account'],$d,$inputs['read']),candidates:self::candidates($q));
    }
    /** Every domain DomainDecisions::act can flag, and some it then clears. A new cause needs its condition here.
     * A stopped or held sync, a missing holding and unreadable data need the saved observation, read last. @return list<int> */
    private static function candidates(Builder $q): array
    {
        $own=static fn($rows,string $table)=>$rows->selectRaw('1')->from($table.' as row')->whereColumn('row.domain_id','domains_domains.id');
        $ids=(clone $q)->reorder()->where(fn($q)=>$q
            ->whereNotIn('domains_domains.status',['active','cancelled','registration_rejected','transfer_rejected','departed'])->orWhere('domains_domains.provenance','adoption_pending')
            ->orWhere(fn($q)=>$q->where('domains_domains.status','active')->where(fn($q)=>$q->whereNull('domains_domains.provider_expires_at')->orWhere('domains_domains.provider_expires_at','<',app(Clock::class)->now()->modify('+1 day')->format('Y-m-d'))))
            ->orWhereExists(fn($rows)=>$own($rows,'domains_obligation_alerts')->whereNull('row.resolved_at'))
            // PendingOrder reads returns on rejected orders, including those closed unpaid (OperationEvent::Close).
            // Keep both branches on the state index so the menu skips completed history.
            ->orWhereExists(fn($rows)=>$own($rows,'domains_operations')->where(fn($q)=>$q
                ->whereIn('row.state',['queued','held','uncertain'])
                ->orWhere(fn($q)=>$q->where('row.state','rejected')->where(fn($q)=>$q->whereNotNull('row.return_to')->orWhere('row.safe_code','refund_approved')))))
            ->orWhereNotExists(fn($rows)=>$rows->selectRaw('1')->from('domains_accounts as row')->whereColumn('row.server_id','domains_domains.server_id')
                ->whereColumn('row.registrar_key','domains_domains.registrar_key')->whereColumn('row.account_fingerprint','domains_domains.account_fingerprint')))
            ->toBase()->pluck('domains_domains.id')->all();
        // ReadStates needs the active holding's observation and identity. Leave the order snapshot and renewal policy out.
        (clone $q)->reorder()->where('domains_domains.status','active')->whereIntegerNotInRaw('domains_domains.id',$ids)
            ->select(['id','status','provenance','domain','server_id','registrar_key','account_fingerprint','authority_generation','provider_domain_id','observation'])
            ->chunkById(self::ALERT_BATCH,static function($page)use(&$ids):void {
            $reads=new ReadStates($page);
            foreach($page as $d){
                $read=$reads->of($d);
                if(!$read->readable||$read->stopped||$read->absent||$read->deadlineUnknown){$ids[]=(int)$d->id;}
            }
        },'domains_domains.id','id');
        return $ids;
    }
    /** Rows whose staff status (DomainDecisions::status) and its inputs pass $keep. $candidates: the only ids to judge, for the alert count. */
    private static function rows(Builder $q, \Closure $keep, ?array $ordersOff=null, ?array $candidates=null): Builder
    {
        $ids=[]; $release=$candidates!==null;
        (clone $q)->reorder()->when($release,fn($q)=>$q->whereIntegerInRaw('domains_domains.id',$candidates))->with(['latestAcquisition' => fn ($q) => $q->withAcquisitionStep()])->chunkById($release ? self::ALERT_BATCH : 200,function ($page) use (&$ids,$keep,$ordersOff,$release): void {
            $inputs=StaffDomainInputs::for($page,$ordersOff,$release);
            foreach ($page as $d) {
                if($release){
                    $account=$inputs[$d->id]['release']['accounts'][OperationQueries::accountKey($d->server_id,$d->registrar_key,$d->account_fingerprint)]??null;
                    $read=$inputs[$d->id]['reads']->of($d);
                    try{$sync=StaffDomainSync::sync($d,$account,$read->stopped,accountLoaded:true);}
                    catch(\Illuminate\Contracts\Encryption\DecryptException){$sync='failed';}
                    $inputs[$d->id]+=['sync'=>$sync,'no_account'=>$account===null,'read'=>$read];
                }
                if ($keep(DomainDecisions::status($d,$inputs[$d->id]),$inputs[$d->id],$d)) { $ids[]=$d->id; }
            }
        },'domains_domains.id','id');
        return $q->whereIntegerInRaw('domains_domains.id',$ids);
    }
    public static function attention(Builder $q, array $states = ['held','uncertain']): Builder
    {
        return self::related($q,fn($ops)=>$ops->whereIn('attention.state',$states));
    }
    /** Domains whose row shows an alert. The SQL alert rows only pick the candidates. */
    public static function openAlertCount(Builder $q): int
    {
        return self::alerting($q)->count();
    }
    private static function related(Builder $q, \Closure $conditions): Builder
    {
        // Correlated SQL keeps filters bounded and includes NameSilo's legitimate no-ID operations.
        return $q->whereExists(function ($ops) use ($conditions) {
            $ops->selectRaw('1')->from('domains_operations as attention')
                ->whereColumn('attention.domain_id','domains_domains.id')
                ->whereColumn('attention.service_id','domains_domains.service_id')
                ->whereColumn('attention.server_id','domains_domains.server_id')
                ->whereColumn('attention.registrar_key','domains_domains.registrar_key')
                ->whereColumn('attention.account_fingerprint','domains_domains.account_fingerprint')
                ->whereColumn('attention.authority_generation','domains_domains.authority_generation');
            $conditions($ops);
        });
    }
}
