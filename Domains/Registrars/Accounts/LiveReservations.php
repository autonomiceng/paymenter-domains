<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\LiveReservationLimit,Dispatch\CallConsumer};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,LiveReservationPolicy};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment,Money};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;

/** Daily UTC call and spend reservations for admitted registrar requests. */
final class LiveReservations
{
    public const SHARE_USED='This daily read share is used.';
    private static array $checkoutHeadroom=[];
    private static array $catalogue=[];
    private static ?CallConsumer $consumer = null;

    public static function forConsumer(CallConsumer $consumer, \Closure $work): mixed
    {
        $prior = self::$consumer;
        self::$consumer = $consumer;
        try { return $work(); }
        finally { self::$consumer = $prior; }
    }
    public function __construct(private readonly LiveReservationPolicy $policy,private readonly Environment $environment=Environment::Live) {}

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
        if($binding->environment!==$this->environment||$this->environment===Environment::Test&&$binding->registrarKey!=='namesilo'){throw new LiveReservationLimit;}
        $account=Account::where('server_id',$binding->serverId)->sole();
        $binding->requireMatch(AccountBindings::binding($account));
        return self::key($binding->registrarKey,$account->stable_identity,$this->environment);
    }
    /** Narrow this consumer's atomic daily share; default background work keeps half for checkout. */
    public static function withCheckoutHeadroom(string $provider,#[\SensitiveParameter] string $identity,\Closure $read,int $dailyPercent=50,Environment $environment=Environment::Live): mixed
    {
        if($dailyPercent<1||$dailyPercent>50){throw new \InvalidArgumentException('Invalid daily read share.');}
        $account=self::key($provider,$identity,$environment);$prior=self::$checkoutHeadroom[$account]??null;
        self::$checkoutHeadroom[$account]=min($prior??100,$dailyPercent);
        try{return $read();}finally{if($prior===null){unset(self::$checkoutHeadroom[$account]);}else{self::$checkoutHeadroom[$account]=$prior;}}
    }
    /** Mark only this account/environment's catalogue reads; nested scopes restore on every exit. */
    public static function withCatalogueShare(string $provider,#[\SensitiveParameter] string $identity,\Closure $read,Environment $environment=Environment::Live): mixed
    {
        $key=self::key($provider,$identity,$environment);$outer=isset(self::$catalogue[$key]);self::$catalogue[$key]=true;
        try{return $read();}finally{if(!$outer){unset(self::$catalogue[$key]);}}
    }
    public static function day(): string
    {return app(Clock::class)->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');}
    private static function micros(string $amount): int
    {
        if(!preg_match('/^(?:0|[1-9][0-9]{0,8})\.[0-9]{1,6}$/D',$amount)){throw new LiveReservationLimit;}
        return (int)bcmul($amount,'1000000',0);
    }
    public function reserve(AccountBinding $binding, ?Money $cost = null): string
    {
        return $this->allocate($binding, $cost)[0];
    }

    /** A login no account holds yet. Its first check takes one call of the daily limit the site set for it, on the counter
     * its account will use. No limit, or zero, sends nothing. */
    public static function reserveUnheld(string $provider, #[\SensitiveParameter] string $identity, ?int $limit): string
    {
        OperationClaims::outside();
        if ($limit === null || $limit < 1) { throw new LiveReservationLimit; }
        $day = self::day(); $row = ['account'=>self::key($provider, $identity), 'day'=>$day];
        DB::table(EnomLiveCallSchema::TABLE)->insertOrIgnore([...$row, 'used'=>0, 'spend_micros'=>0]);
        if (DB::table(EnomLiveCallSchema::TABLE)->where($row)->where('used', '<', $limit)->update(['used'=>DB::raw('used + 1')]) !== 1) { throw new LiveReservationLimit($limit); }
        return $day;
    }

    /** The return callback owns only this unsent call's usage, including its original day's spend and share. */
    public function reserveCall(AccountBinding $binding, string $command, ?Money $cost = null, CallConsumer $consumer = CallConsumer::Other): array
    {
        [$day, $return] = $this->allocate($binding, $cost, $command, self::$consumer ?? $consumer);
        if ($day !== self::day()) { $return(); throw new LiveReservationLimit; }
        return [$day, $return];
    }

    private function allocate(AccountBinding $binding, ?Money $cost, ?string $command = null, CallConsumer $consumer = CallConsumer::Other): array
    {
        try {
            OperationClaims::outside();
            $row=$this->policy->limits($binding);$limit=$row['daily_call_cap']??0;$spend=$row['daily_spend_limit_usd']??'0.00';
            if(!is_int($limit)||$limit<1||!is_string($spend)||$cost!==null&&$cost->currency!=='USD'){throw new LiveReservationLimit;}
            $ceiling=self::micros($spend);$amount=$cost?self::micros($cost->amount):0;
            if($amount>$ceiling){throw new LiveReservationLimit;}
            $day=self::day();$key=$this->account($binding);
            $catalogue=isset(self::$catalogue[$key])?CatalogueShare::limit($limit):null;
            if(isset(self::$checkoutHeadroom[$key])){$limit=CatalogueShare::limit($limit,self::$checkoutHeadroom[$key]);}
            DB::table(EnomLiveCallSchema::TABLE)->insertOrIgnore(['account'=>$key,'day'=>$day,'used'=>0,'spend_micros'=>0]);
            $row = DB::table(EnomLiveCallSchema::TABLE)->where(['account'=>$key, 'day'=>$day]);
            $query = (clone $row)->where('used','<',$limit)->where('spend_micros','<=',$ceiling-$amount);
            $values=['used'=>DB::raw('used + 1'),'spend_micros'=>DB::raw('spend_micros + '.$amount)];
            if($catalogue!==null){$query->where('catalogue_used','<',$catalogue);$values['catalogue_used']=DB::raw('catalogue_used + 1');}
            $updated = $command === null ? $query->update($values) : DB::transaction(function () use ($row, $query, $values, $command, $consumer): int {
                if ($query->update($values) !== 1) { return 0; }
                self::countCall($row, $command, $consumer, 1);
                return 1;
            });
            if ($updated !== 1) {
                // A used-up narrower share waits for the next UTC day rather than failing its read; other refusals stay definite.
                $capped=(int)$row->value('used') >= $limit;
                if($capped&&isset(self::$checkoutHeadroom[$key])){throw new ReadDeferred(self::SHARE_USED);}
                throw new LiveReservationLimit($capped?$limit:null);
            }
            if ($command === null) {
                if ($day !== self::day()) { throw new LiveReservationLimit; }
                return [$day];
            }
            return [$day, static function () use ($row, $command, $consumer, $catalogue, $amount): void {
                DB::transaction(static function () use ($row, $command, $consumer, $catalogue, $amount): void {
                    $values = ['used'=>DB::raw('used - 1'), 'spend_micros'=>DB::raw('spend_micros - '.$amount)];
                    if ($catalogue !== null) { $values['catalogue_used'] = DB::raw('catalogue_used - 1'); }
                    $row->update($values);
                    self::countCall($row, $command, $consumer, -1);
                });
            }];
        }catch(ReadDeferred|LiveReservationLimit|\PDOException $error){throw $error;}
        catch(\Throwable){throw new LiveReservationLimit;}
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

    public function dailyCalls(AccountBinding $binding): array
    {
        $row = DB::table(EnomLiveCallSchema::TABLE)->where(['account'=>$this->account($binding), 'day'=>self::day()])->first();
        return ['used'=>(int)($row->used ?? 0), ...self::callCounts($row->call_counts ?? null)];
    }

    /** Read-only advice; reserve() repeats both ceilings in one conditional SQL update. */
    public function catalogueAllowance(AccountBinding $binding): int
    {
        try {
            $limit=$this->policy->limits($binding)['daily_call_cap']??null;
            if(!is_int($limit)||$limit<1||$limit>100000){throw new LiveReservationLimit;}
            $query=DB::table(EnomLiveCallSchema::TABLE)->where(['account'=>$this->account($binding),'day'=>self::day()]);
            $row=$query->first(['used','catalogue_used']);
            return max(0,min($limit-(int)($row->used??0),CatalogueShare::limit($limit)-(int)($row->catalogue_used??0)));
        }catch(\PDOException $error){throw $error;}catch(\Throwable){throw new LiveReservationLimit;}
    }
    /** Read-only advice: whether a withCheckoutHeadroom() scope of this share could reserve a call now. reserve() repeats it atomically. */
    public function headroomOpen(AccountBinding $binding,int $dailyPercent=50): bool
    {
        try {
            $limit=$this->policy->limits($binding)['daily_call_cap']??null;
            if(!is_int($limit)||$limit<1){throw new LiveReservationLimit;}
            return $this->usage($binding)['used']<CatalogueShare::limit($limit,$dailyPercent);
        }catch(\PDOException $error){throw $error;}catch(\Throwable){throw new LiveReservationLimit;}
    }
    /** @return array{used:int,spend_micros:int} Current counters, with no write or new send authority. */
    public function usage(AccountBinding $binding): array
    {
        try {
            $this->policy->limits($binding);
            $row=DB::table(EnomLiveCallSchema::TABLE)->where(['account'=>$this->account($binding),'day'=>self::day()])->first();
            return ['used'=>(int)($row->used??0),'spend_micros'=>(int)($row->spend_micros??0)];
        }catch(\PDOException $error){throw $error;}catch(\Throwable){throw new LiveReservationLimit;}
    }
}
