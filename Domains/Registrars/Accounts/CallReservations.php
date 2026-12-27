<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\CallRefused,Dispatch\CallConsumer,Dispatch\ReadShare};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,CallReservationPolicy};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment,Money};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{ReadDeferred, ReadRefusal};

/** Daily call and spend reservations for admitted registrar requests. */
final class CallReservations
{
    public const SHARE_USED='This daily read share is used.';
    /** @var array<string,ReadShare> */
    private static array $shares=[];
    private static ?CallConsumer $consumer = null;

    public static function forConsumer(CallConsumer $consumer, \Closure $work): mixed
    {
        $prior = self::$consumer;
        self::$consumer = $consumer;
        try { return $work(); }
        finally { self::$consumer = $prior; }
    }
    public function __construct(private readonly CallReservationPolicy $policy,private readonly Environment $environment=Environment::Live) {}

    public static function forManagement(Operation $op, \Closure $work, bool $reviewed = false): mixed
    {
        // RuntimePorts already attributes corrections to their purchase.
        $attributed = self::$consumer !== null && self::$consumer !== CallConsumer::Other;
        if ($op->registrar_key !== 'namesilo' || (!$reviewed && $attributed)) { return $work(); }
        $owner = !$reviewed && ($op->policy['management']['reason'] ?? null) === 'owner_request';
        return self::forConsumer($owner ? CallConsumer::CustomerManagement : CallConsumer::StaffManagement, $work);
    }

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
    /** Hold this account's sends to a daily share. A nested scope can only narrow it, and restores the outer one on every exit. */
    public static function withShare(ReadShare $share,string $provider,#[\SensitiveParameter] string $identity,\Closure $read,Environment $environment=Environment::Live): mixed
    {
        $account=self::key($provider,$identity,$environment);$prior=self::$shares[$account]??null;
        self::$shares[$account]=$prior!==null&&$prior->value<$share->value?$prior:$share;
        try{return $read();}finally{if($prior===null){unset(self::$shares[$account]);}else{self::$shares[$account]=$prior;}}
    }
    public static function day(): string
    {return app(Clock::class)->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');}
    private static function micros(string $amount): int
    {
        if(!preg_match('/^(?:0|[1-9][0-9]{0,8})\.[0-9]{1,6}$/D',$amount)){throw new CallRefused;}
        return (int)bcmul($amount,'1000000',0);
    }
    public function reserve(AccountBinding $binding, ?Money $cost = null): string
    {
        return $this->allocate($binding, $cost)[0];
    }

    /** The first check of a login no account holds yet: one call under the limits its site entry sets, on the counter
     * its account will use. */
    public static function reserveLogin(string $provider, #[\SensitiveParameter] string $identity, array $limits, Environment $environment = Environment::Live): string
    {
        return self::take(static fn (): array => [$limits, self::key($provider, $identity, $environment), self::windowed($provider, $environment)], null)[0];
    }

    /** The return callback owns only this unsent call's usage, including its original day's spend and share. */
    public function reserveCall(AccountBinding $binding, string $command, ?Money $cost = null, CallConsumer $consumer = CallConsumer::Other): array
    {
        [$day, $return] = $this->allocate($binding, $cost, $command, self::$consumer ?? $consumer);
        if ($day !== self::day()) { $return(); throw new CallRefused; }
        return [$day, $return];
    }

    private function allocate(AccountBinding $binding, ?Money $cost, ?string $command = null, CallConsumer $consumer = CallConsumer::Other): array
    {
        return self::take(fn (): array => [$this->policy->limits($binding), $this->account($binding),
            self::windowed($binding->registrarKey, $binding->environment)], $cost, $command, $consumer);
    }

    /** One conditional update takes the call from the limits and the counter $entry names: [limits, counter key, first-use windows]. */
    private static function take(\Closure $entry, ?Money $cost, ?string $command = null, CallConsumer $consumer = CallConsumer::Other): array
    {
        try {
            OperationClaims::outside();
            [$row,$key,$windowed]=$entry();$limit=$row['daily_call_cap']??0;$spend=$row['daily_spend_limit_usd']??'0.00';
            if(!is_int($limit)||$limit<1||!is_string($spend)||$cost!==null&&$cost->currency!=='USD'){throw new CallRefused;}
            $ceiling=self::micros($spend);$amount=$cost?self::micros($cost->amount):0;
            if($amount>$ceiling){throw new CallRefused(spend:true);}
            $minute=$row['reserve_minute']??null;
            if ($windowed !== ($minute instanceof \Closure) || ($windowed && $command !== null)) { throw new CallRefused; } // First-use windows never refund attempts.
            $day=$windowed ? CallWindows::day() : self::day();
            $share=self::$shares[$key]??null;$limit=$share?->of($limit)??$limit;
            DB::table(EnomLiveCallSchema::TABLE)->insertOrIgnore(['account'=>$key,'day'=>$day,'used'=>0,'spend_micros'=>0]);
            $row = DB::table(EnomLiveCallSchema::TABLE)->where(['account'=>$key, 'day'=>$day]);
            $query = (clone $row)->where('used','<',$limit)->where('spend_micros','<=',$ceiling-$amount);
            $values=['used'=>DB::raw('used + 1'),'spend_micros'=>DB::raw('spend_micros + '.$amount)];
            $updated = !$windowed && $command === null ? $query->update($values) : DB::transaction(static function () use (
                $row, $key, $query, $values, $minute, $day, $command, $consumer, $limit
            ): int {
                if ($minute instanceof \Closure) {
                    // Lock today's row first, including on its first use. Only a successful reservation starts a window.
                    $row->update(self::windows($key, true)->counters());
                    if ($query->update($values) !== 1) { throw new CallRefused($limit); }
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
                throw new CallRefused($capped?$limit:null,!$capped&&(int)$row->value('spend_micros')>$ceiling-$amount);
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

    /** As for reserveLogin(), the first credential check may predate the account. */
    public static function loginUsage(string $provider, #[\SensitiveParameter] string $identity, Environment $environment): int
    {
        return (int)(self::counts(self::key($provider, $identity, $environment), self::windowed($provider, $environment))->used ?? 0);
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

    /** Read-only advice: the calls this share has left today. withShare() enforces it again in the one conditional SQL update. */
    public function left(AccountBinding $binding,ReadShare $share): int
    {
        try {
            $limit=$this->policy->limits($binding)['daily_call_cap']??null;
            $windowed=self::windowed($binding->registrarKey, $binding->environment);
            if($windowed && $limit===0){return 0;}
            if(!is_int($limit)||$limit<1){throw new CallRefused;}
            $row=self::counts($this->account($binding), $windowed);
            return max(0,$share->of($limit)-(int)($row->used??0));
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
