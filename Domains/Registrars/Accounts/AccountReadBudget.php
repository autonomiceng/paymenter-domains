<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Operations\Work\ReadSweep;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, ReadDeferred, RegistrarDown};
use Paymenter\Extensions\Servers\Domains\Registrars\{CurlExchange, CurlGroup, Dispatch\RegistrarRegistry};
/**
 * Our own ceiling on an account's reads, by the minute and at once. NameSilo publishes its pace, so its searches and
 * background reads share 60 a minute. Enom publishes none: shoppers and staff get the account's Calls per minute, and
 * background reads go one at a time beside them with their own small count, so neither uses up the other's.
 */
final class AccountReadBudget implements ReadLimiter
{
    /** Background work stops at 48 reads a minute. At NameSilo search does too, leaving 12 of 60 for cart and checkout rechecks. */
    public const SEARCH_AND_BACKGROUND_LIMIT = 48;
    /** The part of an account's reads that search may use. Cart and checkout have the rest. */
    private const SEARCH_PERCENT = 80;
    /** Reads a minute for each shopper served at the same moment: 8 at 600. One search is one of them, and sends up to six checks together. */
    private const PER_PLACE = 75;
    // Leave eight reads for other background work at Enom, or search at NameSilo.
    public const SCHEDULED_LIMIT = self::SEARCH_AND_BACKGROUND_LIMIT - 8;
    /** Take the share once per account turn. The second queue starts at the usage the first left behind.
     * A holding can need its full 25-wire context. The catalogue gets the other 15 when both have work.
     * This is an advisory ceiling only. reserve() checks live usage and leases under the account lock. */
    public static function turnLimit(AccountBinding $binding, CallConsumer $queue, \DateTimeImmutable $at, bool $otherDue): int
    {
        $limit = ReadSweep::ceiling($binding, $at);
        if (!$otherDue) { return $limit; }
        $share = match ($queue) {
            CallConsumer::Holding => 25,
            CallConsumer::Catalogue => self::SCHEDULED_LIMIT - 25,
        };
        $now = self::micros($at);
        $row = DB::table('domains_read_budgets')->where('server_id', $binding->serverId)
            ->where('window_at', '>', $now - 60000000)->first(['used', 'leases']);
        $used = (int) ($row->used ?? 0);
        if ($row && $binding->registrarKey !== 'namesilo') {
            $background = json_decode($row->leases, true, 8, JSON_THROW_ON_ERROR)[self::BACKGROUND] ?? null;
            $used = ($background['until'] ?? 0) > $now ? $background['calls'] : 0;
        }
        return min($limit, $used + $share);
    }

    public const BINDING_CHANGED='Read budget binding changed.';
    public const UNAVAILABLE='Account read budget unavailable.';
    public function __construct(private readonly Clock $clock, private readonly int $backgroundLimit=60, private readonly ?int $interactiveLimit=null, private readonly bool $loginCheck=false, private readonly bool $read=false, private readonly bool $search=false)
    { if ($backgroundLimit < 1 || $backgroundLimit > 60 || $interactiveLimit !== null && ($interactiveLimit < 1 || $interactiveLimit > 60)) { throw new \InvalidArgumentException; } }
    /** A narrower background consumer shares usage and leases without double counting. */
    public function restricted(int $limit): self { return new self($this->clock,min($limit,$this->backgroundLimit),$this->interactiveLimit === null ? null : min($limit,$this->interactiveLimit)); }
    public function forSearch(): self
    { return new self($this->clock, $this->backgroundLimit, $this->interactiveLimit, search: true); }
    /** The reads a minute and at once that this budget gives shoppers and staff. @return array{int,int} */
    private function interactive(Account $account): array
    {
        $limits = RegistrarRegistry::callLimits($account);
        // A limit of 0 or one that can't be read stops at the send guard, which names it.
        $minute = ($limits['minute'] ?? 0) ?: 60; $once = $limits === null ? 1 : max(2, intdiv($minute, self::PER_PLACE));
        if ($this->search) { [$minute, $once] = [intdiv($minute * self::SEARCH_PERCENT, 100), max(1, intdiv($once * self::SEARCH_PERCENT, 100))]; }
        return [min($minute, $this->interactiveLimit ?? $minute), $once];
    }
    /** This minute's reads counted against Calls per minute, so without background ones, and when search was last refused for the minute in the past day. @return array{used:int,reached:?array{at:int,limit:int}} */
    public static function minute(int $server): array
    {
        $row = DB::table('domains_read_budgets')->where('server_id', $server)->first(['window_at', 'used', 'leases']);
        $now = self::micros(app(Clock::class)->now()); $notes = $row ? json_decode($row->leases, true, 8, JSON_THROW_ON_ERROR) : [];
        $reached = $notes[self::REACHED] ?? null;
        return ['used' => $row && $now - (int) $row->window_at < 60000000 ? (int) $row->used : 0,
            'reached' => $reached !== null && $reached['until'] > $now ? ['at' => intdiv($reached['until'], 1000000) - 86400, 'limit' => $reached['limit']] : null];
    }
    /** Test connection and the daily balance read: the only calls sent while the saved login is refused. */
    public static function loginCheck(?ReadLimiter $limiter): ?ReadLimiter
    { return $limiter instanceof self ? new self($limiter->clock, $limiter->backgroundLimit, $limiter->interactiveLimit, true) : $limiter; }
    /** A domain's own refresh and the balance read: the only calls that may be a waiting account's test. A request, a send, a search and a wrapped budget never are. */
    public static function reading(?ReadLimiter $limiter): ?ReadLimiter
    { return $limiter instanceof self ? new self($limiter->clock, $limiter->backgroundLimit, $limiter->interactiveLimit, $limiter->loginCheck, true) : $limiter; }
    /** The outage wait: since when the registrar has not answered and when the next test may go, or null while nothing waits.
     * It starts at the second background call in a row that was sent and got no HTTP 200, and any HTTP 200 ends it.
     * @return ?array{since:int,until:int} */
    public static function down(int $server): ?array
    {
        $row = DB::table('domains_read_budgets')->where('server_id', $server)->first(['down_since', 'down_until']);
        return $row && (int) $row->down_until > 0 ? ['since' => (int) $row->down_since, 'until' => (int) $row->down_until] : null;
    }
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
            $interactive = $origin === RequestOrigin::Interactive;
            // While the account waits only a login check passes at any time. Past the test time one background read does, and
            // taking that turn moves the next test: 1, 2, 4 and 8 minutes after the wait began, then 10 minutes apart.
            $at = intdiv($now, 1000000); $test = (int) ($row->down_until ?? 0);
            if ($test > 0 && !$this->loginCheck) {
                if (!$this->read || $interactive || $test > $at) { throw new RegistrarDown; }
                $test = $at + min(600, max(60, $at - (int) $row->down_since));
            }
            // Lease outlives the adapter's fixed25s timeout. Crashed senders cannot free a live slot early.
            $leases=array_filter($leases,static fn($l)=>$l['until']>$now);
            $shared = $binding->registrarKey !== 'namesilo';
            $route = $origin->value;
            $active=count(array_filter($leases,static fn($l)=>$l['route']===$route));
            [$minute, $once] = $this->interactive($a);
            $cap = $interactive ? $once : ($shared ? 1 : 2);
            $window=$row?(int)$row->window_at:$now; $used=$row?(int)$row->used:0;
            if ($now-$window>=60000000) { $window=$now; $used=0; unset($leases[self::BACKGROUND]); }
            // At Enom background reads have their own count, so neither side uses up the other's minute. The price sync counts there
            // also when staff start it.
            $own = $shared && (!$interactive || $this->interactiveLimit !== null); $count = $own ? $leases[self::BACKGROUND]['calls'] ?? 0 : $used;
            // A search that found every place taken leaves a short marker, and background reads give way until it expires.
            $waiting=isset($leases[self::WAITING]);
            // A group charges later, but must not hold a place when even its first read cannot start.
            if ($active >= $cap || $count + max(1, $calls) > ($interactive ? $minute : $this->backgroundLimit)
                || (!$interactive && $shared && $waiting)) {
                if ($interactive && $shared && $row) {
                    if ($active >= $cap) { $leases[self::WAITING]=['route'=>self::WAITING,'until'=>$now+self::WAIT_MICROS]; }
                    elseif ($this->search) { $leases[self::REACHED]=self::reached($now,$a); }
                    (clone $q)->where('server_id',$binding->serverId)->update(['leases'=>json_encode($leases,JSON_THROW_ON_ERROR)]);
                }
                return null;
            }
            if ($interactive && $waiting) { unset($leases[self::WAITING]); }
            if (!$shared && $interactive && $row && $now<(int)$row->next_api_at) {
                throw new ReadDeferred(self::UNAVAILABLE, (int)$row->next_api_at-$now);
            }
            $token=bin2hex(random_bytes(16)); $leases[$token]=['route'=>$route,'until'=>$until?self::micros($until):$now+max(30000000,$calls*25000000+5000000)];
            if ($own) { $leases[self::BACKGROUND]=['route'=>self::BACKGROUND,'until'=>$window+60000000,'calls'=>$count+$calls]; }
            $values=['account_fingerprint'=>$binding->fingerprint,'window_at'=>$window,'used'=>$own?$used:$used+$calls,'leases'=>json_encode($leases,JSON_THROW_ON_ERROR),
                'next_api_at'=>!$shared && $interactive?$now+1000000:($row->next_api_at??0),'down_until'=>$test];
            $q->updateOrInsert(['server_id'=>$binding->serverId],$values); CurlExchange::$answered = null; return $token;
        };
        try { $token = DB::transaction($claim); }
        catch (ReadDeferred $e) {
            $delay = $e->retryAfterMicros;
            if ($delay === null || $delay >= 1_000_000) { throw $e; }
            // Only NameSilo interactive pacing supplies a delay. Recheck all limits once after releasing the locks.
            CurlGroup::pause($delay);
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
    /** Lease key of a waiting Enom search. It holds no place. */
    public const WAITING='search_waiting';
    /** Longer than one search admission pause, shorter than a background retry. */
    private const WAIT_MICROS=2000000;
    /** Lease key of Enom's background reads in this minute. It ends with the minute and holds no place. */
    public const BACKGROUND='background_reads';
    /** Lease key of the last search the minute's limit refused. Staff see it on the account's page for a day. */
    private const REACHED='minute_reached';
    /** The lease keys that hold no place. */
    public const NOTES=[self::WAITING=>true,self::BACKGROUND=>true,self::REACHED=>true];
    private static function reached(int $now, Account $a): array
    { return ['route'=>self::REACHED,'until'=>$now+86400000000,'limit'=>RegistrarRegistry::callLimits($a)['minute']??0]; }
    public function release(AccountBinding $binding, RequestOrigin $origin, string $token): void
    {
        OperationClaims::outside();
        // One lease, one answer: true once any of its exchanges got an HTTP 200, false when some went out and none did.
        $answered=CurlExchange::$answered; CurlExchange::$answered=null;
        $waited=DB::transaction(function () use ($binding,$origin,$token,$answered): bool {
            $a=Account::where('server_id',$binding->serverId)->lockForUpdate()->firstOrFail(); $binding->requireMatch(AccountBindings::binding($a));
            $q=DB::table('domains_read_budgets')->where('server_id',$binding->serverId); $row=(clone $q)->lockForUpdate()->firstOrFail();
            $leases=json_decode($row->leases,true,8,JSON_THROW_ON_ERROR); unset($leases[$token]); $now=$this->clock->now()->getTimestamp();
            // Any HTTP 200 ends the wait. A background lease sent without one marks the first failure, and the next such lease starts
            // the wait. A login check and a shopper's or staff's own call start nothing, and a failed test changes nothing: its turn moved the next test.
            $q->update(['leases'=>json_encode($leases,JSON_THROW_ON_ERROR)]+match(true){
                $answered===true=>['down_since'=>null,'down_until'=>0],
                $answered===null||$origin!==RequestOrigin::Background||$this->loginCheck||(int)$row->down_until>0=>[],
                default=>$row->down_since===null?['down_since'=>$now]:['down_until'=>$now+60]});
            return (int)$row->down_until>0;
        });
        if ($waited && $answered === true) { RegistrarBalances::unanswered($binding->serverId); }
        // A failed test ends as the wait's refusal, so the refresh that took the turn spends nothing.
        if ($waited && $answered === false && $this->read) { throw new RegistrarDown; }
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
            if ((int) $row->down_until > 0) { throw new RegistrarDown; }
            $now=self::micros($this->clock->now()); $window=(int)$row->window_at; $used=(int)$row->used;
            if ($now-$window>=60000000) { $window=$now; $used=0; }
            $leases=json_decode($row->leases,true,8,JSON_THROW_ON_ERROR);
            if (($leases[$token]['until']??0)<=$now) { return false; }
            if ($used>=$this->interactive($a)[0]) {
                if ($binding->registrarKey!=='namesilo') { $q->update(['leases'=>json_encode([self::REACHED=>self::reached($now,$a)]+$leases,JSON_THROW_ON_ERROR)]); }
                return false;
            }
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
