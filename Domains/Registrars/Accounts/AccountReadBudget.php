<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, ReadDeferred};
/** Local 60-wire/minute ceiling, shared across origins. Vendor limits are additional, never inferred. */
final class AccountReadBudget implements ReadLimiter
{
    /** Search and background work stop at 48 shared reads, leaving 12 of 60 for cart and checkout rechecks. */
    public const SEARCH_AND_BACKGROUND_LIMIT = 48;
    public const BINDING_CHANGED='Read budget binding changed.';
    public const UNAVAILABLE='Account read budget unavailable.';
    public function __construct(private readonly Clock $clock, private readonly int $backgroundLimit=60, private readonly int $interactiveLimit=60, private readonly bool $loginCheck=false) {if($backgroundLimit<1||$backgroundLimit>60||$interactiveLimit<1||$interactiveLimit>60){throw new \InvalidArgumentException;}}
    /** A narrower background consumer shares usage and leases without double counting. */
    public function restricted(int $limit): self { return new self($this->clock,min($limit,$this->backgroundLimit),$this->interactiveLimit); }
    public function forSearch(): self
    { return new self($this->clock, $this->backgroundLimit, min(self::SEARCH_AND_BACKGROUND_LIMIT, $this->interactiveLimit)); }
    /** Test connection and the daily balance read: the only calls sent while the saved login is refused. */
    public static function loginCheck(?ReadLimiter $limiter): ?ReadLimiter
    { return $limiter instanceof self ? new self($limiter->clock, $limiter->backgroundLimit, $limiter->interactiveLimit, true) : $limiter; }
    /** The one saved fact: what the registrar refused about this account's saved login (LoginRefused), and no key was saved or read passed since. */
    public static function loginRefused(int $server): ?string
    { return DB::table('domains_read_budgets')->where('server_id', $server)->value('login_refused'); }
    /** When the saved login was last refused, also after it works again. */
    public static function lastRefused(int $server): ?int
    { return DB::table('domains_read_budgets')->where('server_id', $server)->value('login_refused_at'); }
    /** A refused login hides a top-up until a balance read passes after it. */
    public static function balanceUnseen(Account $account): bool
    { return ($at = self::lastRefused((int) $account->server_id)) !== null && $at >= (int) ($account->balance_observation['read_at'] ?? 0); }
    /** Null ends the pause, after a saved key or a passed login check. The time of the last refusal stays. */
    public static function saveLoginRefused(AccountBinding $binding, ?string $refusal): void
    {
        DB::table('domains_read_budgets')->where('server_id', $binding->serverId)->where('account_fingerprint', $binding->fingerprint)
            ->update(['login_refused' => $refusal] + ($refusal === null ? [] : ['login_refused_at' => app(Clock::class)->now()->getTimestamp()]));
    }
    public function acquire(AccountBinding $binding, RequestOrigin $origin): string
    { return $this->reserve($binding,$origin,1); }
    /**
     * Reserve all physical reads before sending. One lease spans the bounded feed deadline. A search group reserves no
     * calls and gives its own short lease end: each of its wires is charged as it starts (charge()).
     */
    public function reserve(AccountBinding $binding, RequestOrigin $origin, int $calls, ?\DateTimeImmutable $until = null): string
    {
        if($calls<($until===null?1:0)||$calls>60){throw new \InvalidArgumentException('Invalid read group.');}
        OperationClaims::outside();
        $claim = function () use ($binding,$origin,$calls,$until): ?string {
            $a=Account::where('server_id',$binding->serverId)->lockForUpdate()->firstOrFail();
            $binding->requireMatch(AccountBindings::binding($a));
            $now=self::micros($this->clock->now()); $q=DB::table('domains_read_budgets');
            $row=(clone $q)->where('server_id',$binding->serverId)->lockForUpdate()->first();
            $leases=$row?json_decode($row->leases,true,8,JSON_THROW_ON_ERROR):[];
            if ($row && $row->account_fingerprint!==$binding->fingerprint) { throw new \DomainException(self::BINDING_CHANGED); }
            if ($row?->login_refused !== null && !$this->loginCheck) { throw new LoginRefused; }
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
            // A group charges later, but must not hold the slot when even its first read cannot start.
            if ($active >= $cap || $used + max(1, $calls) > ($interactive ? $this->interactiveLimit : $this->backgroundLimit)
                || (!$interactive && $shared && $waiting)) {
                if ($interactive && $shared && $active>=$cap && $row) {
                    $leases[self::WAITING]=['route'=>self::WAITING,'until'=>$now+self::WAIT_MICROS];
                    (clone $q)->where('server_id',$binding->serverId)->update(['leases'=>json_encode($leases,JSON_THROW_ON_ERROR)]);
                }
                return null;
            }
            if ($interactive && $waiting) { unset($leases[self::WAITING]); }
            if (!$shared && $interactive && $row && $now<(int)$row->next_api_at) {
                throw new ReadDeferred(self::UNAVAILABLE, (int)$row->next_api_at-$now);
            }
            $token=bin2hex(random_bytes(16)); $leases[$token]=['route'=>$route,'until'=>$until?self::micros($until):$now+max(30000000,$calls*25000000+5000000)];
            $values=['account_fingerprint'=>$binding->fingerprint,'window_at'=>$window,'used'=>$used+$calls,'leases'=>json_encode($leases,JSON_THROW_ON_ERROR),
                'next_api_at'=>!$shared && $interactive?$now+1000000:($row->next_api_at??0)];
            $q->updateOrInsert(['server_id'=>$binding->serverId],$values); return $token;
        };
        try { $token = DB::transaction($claim); }
        catch (ReadDeferred $e) {
            $delay = $e->retryAfterMicros;
            if ($delay === null || $delay >= 1_000_000) { throw $e; }
            // Only NameSilo interactive pacing supplies a delay. Recheck all limits once after releasing the locks.
            usleep($delay);
            $token = DB::transaction($claim);
        }
        // Thrown after commit, so a waiting search keeps its marker.
        if ($token===null) { throw new ReadDeferred(self::UNAVAILABLE); }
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
    /** Count one search group wire against the shared minute before it is sent; failed sends stay counted. */
    public function charge(AccountBinding $binding, string $token): void
    {
        OperationClaims::outside();
        $charged=DB::transaction(function () use ($binding,$token): bool {
            $a=Account::where('server_id',$binding->serverId)->lockForUpdate()->firstOrFail(); $binding->requireMatch(AccountBindings::binding($a));
            $q=DB::table('domains_read_budgets')->where('server_id',$binding->serverId); $row=(clone $q)->lockForUpdate()->firstOrFail();
            if ($row->account_fingerprint!==$binding->fingerprint) { throw new \DomainException(self::BINDING_CHANGED); }
            if ($row->login_refused !== null) { throw new LoginRefused; }
            $now=self::micros($this->clock->now()); $window=(int)$row->window_at; $used=(int)$row->used;
            if ($now-$window>=60000000) { $window=$now; $used=0; }
            $lease=json_decode($row->leases,true,8,JSON_THROW_ON_ERROR)[$token]??null;
            if (($lease['until']??0)<=$now || $used>=$this->interactiveLimit) { return false; }
            $q->update(['window_at'=>$window,'used'=>$used+1]); return true;
        });
        if (!$charged) { throw new ReadDeferred(self::UNAVAILABLE); }
    }
    /** The limiter of one search group's wires: each charges the minute under the group's lease, which stays held until released here. */
    public function group(string $token): ReadLimiter
    {
        return new class($this, $token) implements ReadLimiter {
            public function __construct(private readonly AccountReadBudget $budget, private readonly string $token) {}
            public function acquire(AccountBinding $binding, RequestOrigin $origin): string { $this->budget->charge($binding, $this->token); return $this->token; }
            public function release(AccountBinding $binding, RequestOrigin $origin, string $token): void {}
        };
    }
    private static function micros(\DateTimeImmutable $at): int { return (int)$at->format('U')*1000000+(int)$at->format('u'); }
}
