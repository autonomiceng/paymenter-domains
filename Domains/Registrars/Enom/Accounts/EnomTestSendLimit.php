<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Support\Facades\RateLimiter;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CatalogueShare;
/**
 * Our safety limit per Enom TEST login: a 24-hour ceiling and a per-minute rate.
 * Checked once right before each physical send. Every admitted attempt stays counted, sent or not.
 * Catalogue sends also stop at our catalogue share, counted on catalogue sends only. Neither is an Enom limit.
 */
final class EnomTestSendLimit
{
    private static array $checkoutHeadroom=[];
    private static array $catalogue=[];
    /** Catalogue reads (prices and TLD facts) may use this share of our daily cap, counted on catalogue sends only. */
    public const CATALOGUE_PERCENT=CatalogueShare::PERCENT;
    /** A synchronous read scope narrows only this login's allowance; checkout keeps the original guard. */
    public static function withCheckoutHeadroom(string $uid,\Closure $read,int $dailyPercent=50): mixed
    {
        if($dailyPercent<1||$dailyPercent>50){throw new \InvalidArgumentException('Invalid daily read share.');}
        $account=self::account($uid);$prior=self::$checkoutHeadroom[$account]??null;
        self::$checkoutHeadroom[$account]=min($prior??100,$dailyPercent);
        try{return $read();}finally{if($prior===null){unset(self::$checkoutHeadroom[$account]);}else{self::$checkoutHeadroom[$account]=$prior;}}
    }
    /** Sends in this scope are catalogue sends: they stop at our catalogue share, and every send still stops at our cap. */
    public static function withCatalogueShare(string $uid,\Closure $read): mixed
    {
        $account=self::account($uid);$outer=isset(self::$catalogue[$account]);self::$catalogue[$account]=true;
        try{return $read();}finally{if(!$outer){unset(self::$catalogue[$account]);}}
    }
    public const PER_DAY='domains.enom_test_sends_per_day';
    public const PER_MINUTE='domains.enom_test_sends_per_minute';
    /** @return array{day:?int,minute:?int} null when the setting is invalid */
    public static function limits(string $uid=''): array
    { return ApiCallLimits::read(Environment::Test,$uid); }
    /** The saved login, or null when it is missing or cannot be decrypted. */
    public static function login(Account $account): ?string
    { try{$uid=$account->stable_identity;return is_string($uid)&&$uid!==''?$uid:null;}catch(\Exception){return null;} }
    /** The same key LIVE uses: server rows that share a login share a limit. */
    public static function account(string $uid): string { return hash('sha256',strtolower($uid)); }
    public static function admit(Environment $environment,string $uid,string $command): void
    {
        if($environment!==Environment::Test){return;}
        try {
            OperationClaims::outside(); // A database-backed cache must not inherit a rollback.
            ['day'=>$perDay,'minute'=>$perMinute]=self::limits($uid);
            if($perDay===null||$perMinute===null){throw new EnomTestCallLimit('bad_setting');}
            if(!$perDay||!$perMinute||$uid===''||!preg_match('/^[A-Za-z_]{1,32}$/D',$command)){throw new EnomTestCallLimit;}
            $account=self::account($uid);
            $catalogue=isset(self::$catalogue[$account])?CatalogueShare::limit($perDay,self::CATALOGUE_PERCENT):null;
            if(isset(self::$checkoutHeadroom[$account])){$perDay=CatalogueShare::limit($perDay,self::$checkoutHeadroom[$account]);}
            $key=self::key($uid);$caps=['day'=>[$perDay,86400],'minute'=>[$perMinute,60]];
            if($catalogue!==null){$caps['catalogue']=[$catalogue,86400];}
            foreach($caps as $name=>[$cap,$seconds]){if(self::count($key.$name)>=$cap){throw new EnomTestCallLimit('over_limit');}}
            foreach($caps as $name=>[$cap,$seconds]){$hits=RateLimiter::hit($key.$name,$seconds);if($hits<1){throw new EnomTestCallLimit('unreadable');}if($hits>$cap){throw new EnomTestCallLimit('over_limit');}}
        } catch(EnomTestCallLimit $error) { EnomTestCalls::refuse($error->reason); }
        catch(\Throwable) { EnomTestCalls::refuse('unreadable'); }
    }
    private static function key(string $uid): string { return 'domains.enom_test.'.self::account($uid).':'; }
    private static function count(string $key): int
    {
        $store=app('cache')->store(config('cache.limiter'))->getStore();
        // MemcachedStore returns null even on transport errors; only a genuine miss means zero.
        if($store instanceof MemcachedStore){
            $count=$store->get($key);$code=$store->getMemcached()->getResultCode();
            if($code===\Memcached::RES_NOTFOUND){return 0;}
            if($code!==\Memcached::RES_SUCCESS){throw new EnomTestCallLimit('unreadable');}
        }else{$count=RateLimiter::attempts($key);}
        if((!is_int($count)&&!(is_string($count)&&ctype_digit($count)))||$count<0){throw new EnomTestCallLimit('unreadable');}
        return (int)$count;
    }
    /** @return array{day:?int,day_limit:?int,minute:?int,minute_limit:?int,catalogue:?int,catalogue_limit:?int} counts are null when unreadable */
    public static function usage(string $uid): array
    {
        ['day'=>$perDay,'minute'=>$perMinute]=self::limits($uid);
        try {
            $key=self::key($uid);[$day,$minute,$catalogue]=array_map(fn($name)=>self::count($key.$name),['day','minute','catalogue']);
        } catch(\Throwable) { [$day,$minute,$catalogue]=[null,null,null]; }
        return ['day'=>$day,'day_limit'=>$perDay,'minute'=>$minute,'minute_limit'=>$perMinute,
            'catalogue'=>$catalogue,'catalogue_limit'=>$perDay===null?null:CatalogueShare::limit($perDay,self::CATALOGUE_PERCENT)];
    }
    /** Plain staff facts for one login, or only the limits when the login is not known yet. */
    public static function facts(?string $uid): string
    {
        $u=self::usage((string)$uid);
        if($u['day_limit']===null||$u['minute_limit']===null){return 'Our test send limit on this site is invalid, so no Enom test requests are sent. Ask your site admin to fix it.';}
        if($u['day_limit']===0||$u['minute_limit']===0){return 'Our test send limit is 0, so no Enom test requests are sent.';}
        if($uid===null||$uid===''){return 'Our test send limit allows '.$u['day_limit'].' Enom test requests per login per 24-hour window and '.$u['minute_limit'].' per minute.';}
        if($u['day']===null){return "Couldn't read our test send count, so no Enom test requests are sent. Try again.";}
        $summary=$u['day'].' of '.$u['day_limit'].' sends in this 24-hour window and '.$u['minute'].' of '.$u['minute_limit'].' in this minute for this login. Failed sends count too.';
        return $u['day']>=$u['day_limit']||$u['minute']>=$u['minute_limit']?$summary.' Limit reached. Try again later.':$summary;
    }
}
