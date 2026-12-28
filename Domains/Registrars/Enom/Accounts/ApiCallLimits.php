<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
/** Our runaway guard. Staff caps live on the one account row for each environment and login. */
final class ApiCallLimits
{
    // Matches the existing TEST physical guard's upper bound. Staff cannot turn either guard off or remove its ceiling.
    public const MAX=100000;
    /** Enom publishes no rate, so this is ours: 40 new searches of 14 names a minute, well above a busy shop. The day's limit still holds. */
    public const PER_MINUTE=600;
    private static function query(Environment $environment,string $uid,?AccountFacts $facts): Builder|Collection
    {
        return ($facts?->accounts??DB::table('domains_accounts'))->where('identity_fingerprint',Account::identity('enom',$environment->value,strtolower($uid)))
            ->whereNotNull('call_limits');
    }
    /** Config remains the default until a login has a saved override. Invalid saved state fails closed. */
    public static function read(Environment $environment,string $uid,?AccountFacts $facts=null): array
    {
        $test=$environment===Environment::Test;
        $day=$test?config(TestReservationPolicy::PER_DAY,1000):(config('domains.enom_live.accounts',[])[$uid]['daily_call_cap']??0);
        $minute=$test?config(TestReservationPolicy::PER_MINUTE,self::PER_MINUTE):self::PER_MINUTE;
        $defaults=['day'=>is_int($day)&&$day>=0&&(!$test||$day<=self::MAX)?$day:null,
            'minute'=>is_int($minute)&&$minute>=0&&$minute<=self::MAX?$minute:null];
        if($uid===''){return $defaults;}
        try{
            $saved=self::query($environment,$uid,$facts)->value('call_limits');
            if($saved===null){return $defaults;}
            $saved=json_decode($saved,true,4,JSON_THROW_ON_ERROR);
            if(!is_array($saved)||array_diff(array_keys($saved),['day','minute'])){throw new \DomainException;}
            // A Live login saved before it had a minute limit keeps the default one.
            if(!$test){$saved+=['minute'=>$minute];}
            foreach(['day','minute'] as $key){if(!is_int($saved[$key]??null)||$saved[$key]<1||$saved[$key]>self::MAX){throw new \DomainException;}}
            return ['day'=>$saved['day'],'minute'=>$saved['minute']];
        }catch(\PDOException $error){throw $error;}catch(\Throwable){return ['day'=>null,'minute'=>null];}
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
            $uid=(string)$a->stable_identity;
            if($uid===''){throw new \DomainException('Fix the API connection first.');}
            $value=['day'=>self::number($data['day']??null),'minute'=>self::number($data['minute']??null)];
            if(self::forAccount($a)===$value){throw new \DomainException('Call limits unchanged.');}
            // The version before a Live minute limit refuses a saved one, so the default is not saved and a shop can go back.
            if($a->environment==='live'&&$value['minute']===self::PER_MINUTE){unset($value['minute']);}
            DB::table('domains_accounts')->where('id',$a->id)->update(['call_limits'=>json_encode($value,JSON_THROW_ON_ERROR)]);
        });
    }
}
