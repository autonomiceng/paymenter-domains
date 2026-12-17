<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{OperationQueries,StaffDomainInputs};
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
/** Exact holding binding, independent of today's seller. No financial interpretation of state labels. */
final class DomainQueries
{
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
     * It asks only whether staff must act (DomainDecisions::act), so it reads a fixed number of queries per 200 rows (StaffDomainInputs $release),
     * daily sync retries included: a stopped sync that reads again daily by itself needs no one. */
    public static function alerting(Builder $q): Builder
    {
        return self::rows($q,fn(array $status,array $inputs,Domain $d)=>DomainDecisions::act($status,$inputs['sync'],$inputs['no_account'],$d,$inputs['retries']),release:true);
    }
    /** Rows whose staff status (DomainDecisions::status) and its inputs pass $keep. */
    private static function rows(Builder $q, \Closure $keep, ?array $ordersOff=null, bool $release=false): Builder
    {
        $ids=[];
        (clone $q)->reorder()->with(['latestAcquisition' => fn ($q) => $q->withAcquisitionStep()])->chunkById(200,function ($page) use (&$ids,$keep,$ordersOff,$release): void {
            $inputs=StaffDomainInputs::for($page,$ordersOff,$release);
            $stopped=$release?\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::stoppedIds($page):[];
            foreach ($page as $d) {
                if($release){
                    $account=$inputs[$d->id]['release']['accounts'][OperationQueries::accountKey($d->server_id,$d->registrar_key,$d->account_fingerprint)]??null;
                    try{$sync=DomainDecisions::sync($d,$account,isset($stopped[$d->id]),accountLoaded:true);}
                    catch(\Illuminate\Contracts\Encryption\DecryptException){$sync='failed';}
                    $inputs[$d->id]+=['sync'=>$sync,'no_account'=>$account===null];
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
    public static function registrarRejected(Builder $q): Builder
    {
        return self::related($q,fn($ops)=>$ops->where('attention.action','transfer')->where('attention.state','rejected')
            ->where('attention.safe_code','transfer_provider_rejected'));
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
