<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\CallRefused,Dispatch\CallConsumer,Dispatch\CallLimits};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,CallReservationPolicy};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment,Money};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{DailyLimit, ReadDeferred, ReadRefusal};

/** Daily call and spend reservations for admitted registrar requests. */
final class CallReservations
{
    public const SHARE_USED='This daily read share is used.';
    /** @var array<int,CallConsumer> The reads of one search run in fibers side by side, so each fiber keeps its own. */
    private static array $consumers = [];

    /** Only RequestContext opens this scope, and the login check, which has no context yet. */
    public static function forConsumer(CallConsumer $consumer, \Closure $work): mixed
    {
        $fiber = self::fiber(); $prior = self::$consumers[$fiber] ?? null;
        self::$consumers[$fiber] = $consumer;
        try { return $work(); }
        finally { if ($prior === null) { unset(self::$consumers[$fiber]); } else { self::$consumers[$fiber] = $prior; } }
    }
    private static function fiber(): int { return ($fiber = \Fiber::getCurrent()) === null ? 0 : spl_object_id($fiber); }
    /** Who the call about to be sent is for. */
    public static function consumer(): CallConsumer { return self::$consumers[self::fiber()] ?? throw new CallRefused; }
    public function __construct(private readonly CallReservationPolicy $policy,private readonly Environment $environment=Environment::Live) {}

    private static function key(string $provider,#[\SensitiveParameter] string $identity,Environment $environment=Environment::Live): string
    {
        $identity=AccountBinding::canonicalIdentity($provider,$identity);
        // Keep deployed Enom keys exactly; all other providers get an independent namespace.
        return hash('sha256',$provider==='enom'&&$environment===Environment::Live?$identity:$provider."\0".$environment->value."\0".$identity);
    }
    private function account(AccountBinding $binding): string
    {
        if($binding->environment!==$this->environment||$this->environment===Environment::Test&&!in_array($binding->registrarKey,['enom','namesilo'],true)){throw new CallRefused;}
        $account=Account::where('server_id',$binding->serverId)->sole();
        $binding->requireMatch(AccountBindings::binding($account));
        return self::key($binding->registrarKey,$account->stable_identity,$this->environment);
    }
    public static function day(): string
    {return app(Clock::class)->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');}
    private static function micros(string $amount): int
    {
        if(!preg_match('/^(?:0|[1-9][0-9]{0,8})\.[0-9]{1,6}$/D',$amount)){throw new CallRefused;}
        return (int)bcmul($amount,'1000000',0);
    }
    public function reserve(AccountBinding $binding, CallConsumer $consumer, ?Money $cost = null): string
    {
        return $this->allocate($binding, $consumer, $cost)[0];
    }

    /** The first check of a login no account holds yet: one call under the limits its site entry sets, on the counter
     * its account will use. */
    public static function reserveLogin(string $provider, #[\SensitiveParameter] string $identity, array $limits, CallConsumer $consumer, Environment $environment = Environment::Live): string
    {
        return self::take($consumer, static fn (): array => [$limits, self::key($provider, $identity, $environment), self::windowed($provider, $environment),
            static fn (): int => CallLimits::loginSearch($provider, $identity, $environment)], null)[0];
    }

    /** The return callback owns only this unsent call's usage, including its original day's spend and share. */
    public function reserveCall(AccountBinding $binding, string $command, CallConsumer $consumer, ?Money $cost = null): array
    {
        [$day, $return] = $this->allocate($binding, $consumer, $cost, $command);
        if ($day !== self::day()) { $return(); throw new CallRefused; }
        return [$day, $return];
    }

    private function allocate(AccountBinding $binding, CallConsumer $consumer, ?Money $cost, ?string $command = null): array
    {
        return self::take($consumer, fn (): array => [$this->policy->limits($binding), $this->account($binding),
            self::windowed($binding->registrarKey, $binding->environment), static fn (): int => CallLimits::search($binding->serverId)], $cost, $command);
    }

    /** One conditional update takes the call from the limits and the counter $entry names: [limits, counter key, first-use windows,
     * search's share].
     * The consumer's share of the day is held here and nowhere else, so no path to a registrar can pass it. */
    private static function take(CallConsumer $consumer, \Closure $entry, ?Money $cost, ?string $command = null): array
    {
        try {
            OperationClaims::outside();
            [$row,$key,$windowed,$search]=$entry();$limit=$row['daily_call_cap']??0;$spend=$row['daily_spend_limit_usd']??'0.00';
            if(!is_int($limit)||$limit<1||!is_string($spend)||$cost!==null&&$cost->currency!=='USD'){throw new CallRefused;}
            $ceiling=self::micros($spend);$amount=$cost?self::micros($cost->amount):0;
            if ($amount > $ceiling) { throw new CallRefused(limit: DailyLimit::AboveCeiling); }
            $minute=$row['reserve_minute']??null;
            if ($windowed !== ($minute instanceof \Closure) || ($windowed && $command !== null)) { throw new CallRefused; } // First-use windows never refund attempts.
            $day=$windowed ? CallWindows::day() : self::day();
            $share=$consumer->limit($limit,$search);$limit=$share??$limit;
            DB::table(EnomLiveCallSchema::TABLE)->insertOrIgnore(['account'=>$key,'day'=>$day,'used'=>0,'spend_micros'=>0]);
            $row = DB::table(EnomLiveCallSchema::TABLE)->where(['account'=>$key, 'day'=>$day]);
            $query = (clone $row)->where('used','<',$limit)->where('spend_micros','<=',$ceiling-$amount);
            $values=['used'=>DB::raw('used + 1'),'spend_micros'=>DB::raw('spend_micros + '.$amount)];
            $updated = !$windowed && $command === null ? $query->update($values) : DB::transaction(static function () use (
                $row, $key, $query, $values, $minute, $day, $command, $consumer, $limit, $share
            ): int {
                if ($minute instanceof \Closure) {
                    // Lock today's row first, including on its first use. Only a successful reservation starts a window.
                    $row->update(self::windows($key, true)->counters());
                    if ($query->update($values) !== 1) { throw $share === null ? new CallRefused($limit) : new ReadDeferred(self::SHARE_USED); }
                    $minute();
                    if ($day !== CallWindows::day()) { throw new CallRefused; }
                } else {
                    if ($query->update($values) !== 1) { return 0; }
                    self::countCall($row, $command, $consumer, 1);
                }
                return 1;
            });
            if ($updated !== 1) {
                // A used-up narrower share waits for the next UTC day rather than failing its read; other refusals stay definite.
                $capped=(int)$row->value('used') >= $limit;
                if($capped&&$share!==null){throw new ReadDeferred(self::SHARE_USED);}
                if ($capped) { throw new CallRefused($limit); }
                throw new CallRefused(limit: (int) $row->value('spend_micros') > $ceiling - $amount ? DailyLimit::Spend : null);
            }
            if ($command === null) {
                if (!$windowed && $day !== self::day()) { throw new CallRefused; }
                return [$day];
            }
            return [$day, static function () use ($row, $command, $consumer, $amount): void {
                DB::transaction(static function () use ($row, $command, $consumer, $amount): void {
                    $row->update(['used'=>DB::raw('used - 1'), 'spend_micros'=>DB::raw('spend_micros - '.$amount)]);
                    self::countCall($row, $command, $consumer, -1);
                });
            }];
        }catch(ReadRefusal|\PDOException $error){throw $error;}
        catch(\Throwable){throw new CallRefused;}
    }
    private static function countCall(\Illuminate\Database\Query\Builder $row, string $command, CallConsumer $consumer, int $change): void
    {
        $counts = self::callCounts((clone $row)->value('call_counts'));
        foreach (['commands'=>$command, 'consumers'=>$consumer->value] as $group=>$label) {
            $total = ($counts[$group][$label] ?? 0) + $change;
            if ($total > 0) { $counts[$group][$label] = $total; }
            else { unset($counts[$group][$label]); }
        }
        $row->update(['call_counts'=>json_encode($counts, JSON_THROW_ON_ERROR)]);
    }

    private static function callCounts(?string $json): array
    {
        return $json === null ? ['commands'=>[], 'consumers'=>[]] : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function windowed(string $provider, Environment $environment): bool
    { return $provider === 'enom' && $environment === Environment::Test; }

    private static function windows(string $key, bool $write): CallWindows
    {
        // Today's insert can still be empty. Only yesterday can have an unexpired window to carry forward.
        $rows = DB::table(EnomLiveCallSchema::TABLE)->where('account', $key)->latest('day')->limit(2);
        $locked = ($write ? $rows->lockForUpdate() : $rows->sharedLock())->get();
        return CallWindows::read($locked->first(static fn ($row) => $row->used));
    }

    /** As for reserveLogin(), the first credential check may predate the account. 'until' is when a started 24-hour window ends.
     * @return array{used:int,until:?int} */
    public static function loginUsage(string $provider, #[\SensitiveParameter] string $identity, Environment $environment): array
    {
        $counts = self::counts(self::key($provider, $identity, $environment), self::windowed($provider, $environment));
        return ['used'=>(int)($counts->used ?? 0), 'until'=>$counts instanceof CallWindows && $counts->used > 0 ? $counts->dayUntil : null];
    }

    private static function counts(string $key, bool $windowed): ?object
    {
        return $windowed ? self::windows($key, false)
            : DB::table(EnomLiveCallSchema::TABLE)->where(['account'=>$key,'day'=>self::day()])->first();
    }

    public function dailyCalls(AccountBinding $binding): array
    {
        $row = self::counts($this->account($binding), self::windowed($binding->registrarKey, $binding->environment));
        return ['used'=>(int)($row->used ?? 0), ...self::callCounts($row->call_counts ?? null)];
    }

    /** Read-only advice: the calls this consumer has left today. take() decides. */
    public function left(AccountBinding $binding,CallConsumer $consumer): int
    {
        try {
            $limit=$this->policy->limits($binding)['daily_call_cap']??null;
            $windowed=self::windowed($binding->registrarKey, $binding->environment);
            if($windowed && $limit===0){return 0;}
            if(!is_int($limit)||$limit<1){throw new CallRefused;}
            $row=self::counts($this->account($binding), $windowed);
            return max(0,($consumer->limit($limit,static fn():int=>CallLimits::search($binding->serverId))??$limit)-(int)($row->used??0));
        }catch(\PDOException $error){throw $error;}catch(\Throwable){throw new CallRefused;}
    }
    /** @return array{used:int,spend_micros:int} Current counters, with no write or new send authority. */
    public function usage(AccountBinding $binding): array
    {
        try {
            $this->policy->limits($binding);
            $row=self::counts($this->account($binding), self::windowed($binding->registrarKey, $binding->environment));
            return ['used'=>(int)($row->used??0),'spend_micros'=>(int)($row->spend_micros??0)];
        }catch(\PDOException $error){throw $error;}catch(\Throwable){throw new CallRefused;}
    }
}
