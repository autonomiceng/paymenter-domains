<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\Account;
/** Local 60-wire/minute ceiling, shared across origins. Vendor limits are additional, never inferred. */
final class AccountReadBudget implements ReadLimiter
{
    public function __construct(private readonly Clock $clock, private readonly int $backgroundLimit=60, private readonly int $interactiveLimit=60) {if($backgroundLimit<1||$backgroundLimit>60||$interactiveLimit<1||$interactiveLimit>60){throw new \InvalidArgumentException;}}
    /** A narrower background consumer shares usage and leases without double counting. */
    public function restricted(int $limit): self { return new self($this->clock,min($limit,$this->backgroundLimit),$this->interactiveLimit); }
    public function acquire(AccountBinding $binding, RequestOrigin $origin): string
    { return $this->reserve($binding,$origin,1); }
    /** Reserve all physical reads before sending. One lease spans the bounded feed deadline. */
    public function reserve(AccountBinding $binding, RequestOrigin $origin, int $calls): string
    {
        if($calls<1||$calls>60){throw new \InvalidArgumentException('Invalid read group.');}
        OperationClaims::outside();
        $token=DB::transaction(function () use ($binding,$origin,$calls): ?string {
            $a=Account::where('server_id',$binding->serverId)->lockForUpdate()->firstOrFail();
            $binding->requireMatch(AccountBindings::binding($a));
            $now=$this->micros(); $q=DB::table('domains_read_budgets');
            $row=(clone $q)->where('server_id',$binding->serverId)->lockForUpdate()->first();
            $leases=$row?json_decode($row->leases,true,8,JSON_THROW_ON_ERROR):[];
            if ($row && $row->account_fingerprint!==$binding->fingerprint) { throw new \DomainException('Read budget binding changed.'); }
            // Lease outlives the adapter's fixed25s timeout. Crashed senders cannot free a live slot early.
            $leases=array_filter($leases,static fn($l)=>$l['until']>$now);
            $shared = $binding->registrarKey !== 'namesilo';
            $interactive = $origin === RequestOrigin::Interactive;
            $route = $shared ? 'enom' : $origin->value;
            $active=count(array_filter($leases,static fn($l)=>$l['route']===$route));
            $cap=!$shared && !$interactive ? 2 : 1;
            $window=$row?(int)$row->window_at:$now; $used=$row?(int)$row->used:0;
            if ($now-$window>=60000000) { $window=$now; $used=0; }
            // Enom searches and background reads share one slot. A search that found it busy leaves a short marker,
            // and background reads give way until it expires, so the search gets the next free slot.
            $waiting=isset($leases[self::WAITING]);
            if ($active >= $cap || $used + $calls > ($interactive ? $this->interactiveLimit : $this->backgroundLimit)
                || (!$interactive && $shared && $waiting)) {
                if ($interactive && $shared && $active>=$cap && $row) {
                    $leases[self::WAITING]=['route'=>self::WAITING,'until'=>$now+self::WAIT_MICROS];
                    (clone $q)->where('server_id',$binding->serverId)->update(['leases'=>json_encode($leases,JSON_THROW_ON_ERROR)]);
                }
                return null;
            }
            if ($interactive && $waiting) { unset($leases[self::WAITING]); }
            if (!$shared && $interactive && $row && $now<(int)$row->next_api_at) {
                throw new ReadDeferred('Account read budget unavailable.', (int)$row->next_api_at-$now);
            }
            $token=bin2hex(random_bytes(16)); $leases[$token]=['route'=>$route,'until'=>$now+max(30000000,$calls*25000000+5000000)];
            $values=['account_fingerprint'=>$binding->fingerprint,'window_at'=>$window,'used'=>$used+$calls,'leases'=>json_encode($leases,JSON_THROW_ON_ERROR),
                'next_api_at'=>!$shared && $interactive?$now+1000000:($row->next_api_at??0)];
            $q->updateOrInsert(['server_id'=>$binding->serverId],$values); return $token;
        });
        // Thrown after commit, so a waiting search keeps its marker.
        if ($token===null) { throw new ReadDeferred('Account read budget unavailable.'); }
        return $token;
    }
    /** Time is read after both locks, so waiting behind another account transaction never shortens the shared minute. */
    public static function claimBalance(Account $account,string $field,Clock $clock,int $seconds): ?int
    {
        return DB::transaction(static function()use($account,$field,$clock,$seconds):?int {
            $a=Account::whereKey($account->id)->lockForUpdate()->sole();
            AccountBindings::binding($account)->requireMatch(AccountBindings::binding($a));
            $q=DB::table('domains_read_budgets')->where('server_id',$a->server_id);
            $row=(clone $q)->lockForUpdate()->first();$now=$clock->now()->getTimestamp();
            $shared=$a->registrar_key==='enom'&&$a->environment==='live';
            if($row&&($row->account_fingerprint!==$a->account_fingerprint||$row->$field>$now||$shared&&$row->manual_due_at>$now)){return null;}
            $values=[$field=>$now+$seconds]+($shared?['manual_due_at'=>$now+60]:[]);
            if($row){$q->update($values);}else{DB::table('domains_read_budgets')->insert($values+['server_id'=>$a->server_id,'account_fingerprint'=>$a->account_fingerprint,'window_at'=>$now*1000000,'leases'=>'[]']);}
            return $now+$seconds;
        });
    }
    public static function retryBalance(Account $a,int $claimedUntil,int $now): void
    {
        DB::table('domains_read_budgets')->where('server_id',$a->server_id)->where('account_fingerprint',$a->account_fingerprint)
            ->where('daily_due_at',$claimedUntil)->update(['daily_due_at'=>$now+60]);
    }
    /** Lease key of a waiting Enom search. It never counts as a lease of its own. */
    public const WAITING='search_waiting';
    /** Longer than one search admission pause, shorter than a background retry. */
    private const WAIT_MICROS=2000000;
    public function release(AccountBinding $binding, RequestOrigin $origin, string $token): void
    {
        OperationClaims::outside();
        DB::transaction(function () use ($binding,$token): void {
            $a=Account::where('server_id',$binding->serverId)->lockForUpdate()->firstOrFail(); $binding->requireMatch(AccountBindings::binding($a));
            $q=DB::table('domains_read_budgets')->where('server_id',$binding->serverId); $row=(clone $q)->lockForUpdate()->firstOrFail();
            $leases=json_decode($row->leases,true,8,JSON_THROW_ON_ERROR); unset($leases[$token]);
            $q->update(['leases'=>json_encode($leases,JSON_THROW_ON_ERROR)]);
        });
    }
    private function micros(): int { $now=$this->clock->now(); return (int)$now->format('U')*1000000+(int)$now->format('u'); }
}
