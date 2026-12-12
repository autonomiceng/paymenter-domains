<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCalls;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestSendLimit;
/** Our runaway guard. Staff caps live on the one account row for each environment and login. */
final class ApiCallLimits
{
    public static function usage(\Paymenter\Extensions\Servers\Domains\Data\AccountBinding $binding): ?array
    {
        try {
            $account = Account::where('server_id', $binding->serverId)->sole();
            if (EnomLive::deployment($binding)) {
                $cap = EnomLive::account($binding)['daily_call_cap'] ?? 0;
                $used = (int) \Illuminate\Support\Facades\DB::table(EnomLiveCallSchema::TABLE)->where(['account' => hash('sha256', (string) $account->stable_identity), 'day' => EnomTestCalls::day()])->value('used');
                return ['used' => $used, 'limit' => is_int($cap) && $cap > 0 ? $cap : 0];
            }
            if (($uid = EnomTestSendLimit::login($account)) === null) { return null; }
            $usage = EnomTestSendLimit::usage($uid);
            if ($usage['day'] === null || $usage['day_limit'] === null || $usage['minute_limit'] === null) { return null; }
            return ['used' => $usage['day'], 'limit' => $usage['minute_limit'] === 0 ? 0 : $usage['day_limit']];
        } catch (\Exception) { return null; }
    }

    // Matches the existing TEST physical guard's upper bound. Staff cannot turn either guard off or remove its ceiling.
    public const MAX=100000;
    private static function query(Environment $environment,string $uid): \Illuminate\Database\Query\Builder
    {
        return DB::table('domains_accounts')->where('identity_fingerprint',Account::identity('enom',$environment->value,strtolower($uid)))
            ->whereNotNull('call_limits');
    }
    /** Config remains the default until a login has a saved override. Invalid saved state fails closed. */
    public static function read(Environment $environment,string $uid): array
    {
        $test=$environment===Environment::Test;
        $day=$test?config(EnomTestSendLimit::PER_DAY,1000):(config('domains.enom_live.accounts',[])[$uid]['daily_call_cap']??0);
        $minute=$test?config(EnomTestSendLimit::PER_MINUTE,60):null;
        $defaults=['day'=>is_int($day)&&$day>=0&&(!$test||$day<=self::MAX)?$day:null,
            'minute'=>$test&&is_int($minute)&&$minute>=0&&$minute<=self::MAX?$minute:null];
        if($uid===''){return $defaults;}
        try{
            $saved=self::query($environment,$uid)->value('call_limits');
            if($saved===null){return $defaults;}
            $saved=json_decode($saved,true,4,JSON_THROW_ON_ERROR);
            if(!is_array($saved)||array_diff(array_keys($saved),$test?['day','minute']:['day'])){throw new \DomainException;}
            foreach($test?['day','minute']:['day'] as $key){if(!is_int($saved[$key]??null)||$saved[$key]<1||$saved[$key]>self::MAX){throw new \DomainException;}}
            return ['day'=>$saved['day'],'minute'=>$test?$saved['minute']:null];
        }catch(\Throwable){return ['day'=>null,'minute'=>null];}
    }
    public static function forAccount(Account $a): ?array
    {
        if($a->registrar_key!=='enom'){return null;}
        try{return self::read(Environment::from($a->environment),(string)$a->stable_identity);}
        catch(\Throwable){return ['day'=>null,'minute'=>null];}
    }
    private static function number(mixed $value): int
    {
        if((!is_int($value)&&!is_string($value))||!preg_match('/^[1-9][0-9]{0,5}$/D',(string)$value)||(int)$value>self::MAX){
            throw new \DomainException('Enter a whole number from 1 to '.self::MAX.'.');
        }
        return (int)$value;
    }
    public static function save(StaffSettingsReview $r,array $data): void
    {
        $r->local(static function()use($r,$data):void {
            if($r->action!=='call_limits'||$r->tldId!==null){throw new \DomainException('Account call limit review required.');}
            $a=Account::where('server_id',$r->serverId)->sole();
            if($a->registrar_key!=='enom'){throw new \DomainException('Enom account required.');}
            $environment=Environment::from($a->environment);$uid=(string)$a->stable_identity;
            if($uid===''){throw new \DomainException('Fix the API connection first.');}
            $value=['day'=>self::number($data['day']??null)];
            if($environment===Environment::Test){$value['minute']=self::number($data['minute']??null);}
            if(self::forAccount($a)===['day'=>$value['day'],'minute'=>$value['minute']??null]){throw new \DomainException('Call limits unchanged.');}
            DB::table('domains_accounts')->where('id',$a->id)->update(['call_limits'=>json_encode($value,JSON_THROW_ON_ERROR)]);
        });
    }
}
