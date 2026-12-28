<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;

use Illuminate\Support\Facades\RateLimiter;
use Paymenter\Extensions\Servers\Domains\Contracts\CallReservationPolicy;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, ReadDeferred};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;

/** Our Enom TEST safety limits apply to a login, including its first credential check. */
final class TestReservationPolicy implements CallReservationPolicy
{
    public const PER_DAY='domains.enom_test_sends_per_day';
    public const PER_MINUTE='domains.enom_test_sends_per_minute';

    public function limits(AccountBinding $binding): array
    {
        if ($binding->registrarKey !== 'enom' || $binding->environment !== Environment::Test) { throw new CallRefused; }
        return self::forLogin(Account::where('server_id',$binding->serverId)->sole()->stable_identity);
    }

    private static function forLogin(string $uid): array
    {
        ['day'=>$day,'minute'=>$minute]=ApiCallLimits::read(Environment::Test,$uid);
        if ($day===null || $minute===null) { throw new EnomSendRefused('bad_setting'); }
        $limits=['daily_call_cap'=>$day, 'daily_spend_limit_usd'=>'0.00'];
        // A configured zero closes the daily share before a worker claims a read.
        if ($day===0) { return $limits; }
        if (!$minute || $uid==='') { throw new EnomSendRefused; }
        $key=self::key($uid);
        return $limits + ['minute_left'=>$minute-self::count($key),
            'reserve_minute'=>static function () use ($key,$minute): void {
                $hits=RateLimiter::hit($key,60);
                if ($hits<1) { throw new EnomSendRefused('unreadable'); }
                if ($hits>$minute) { throw new EnomSendRefused('over_limit'); }
            }];
    }

    /** Check at the physical send. Nothing after admission can refund this attempt. */
    public static function admit(Environment $environment,string $uid,string $command,CallConsumer $consumer): void
    {
        if ($environment!==Environment::Test) { return; }
        try {
            $limits=self::forLogin($uid);
            if (!$limits['daily_call_cap'] || !preg_match('/^[A-Za-z_]{1,32}$/D',$command)) { throw new EnomSendRefused; }
            if ($limits['minute_left']<1) { throw new EnomSendRefused('over_limit'); }
            CallReservations::reserveLogin('enom',$uid,$limits,$consumer,$environment);
        } catch (EnomSendRefused $error) { EnomPurchaseSend::refuse($error->reason); }
        catch (CallRefused $error) { EnomPurchaseSend::refuse($error->dailyCap===null?'unreadable':'over_limit'); }
        catch (ReadDeferred $error) { throw $error; }
        catch (\Throwable) { EnomPurchaseSend::refuse('unreadable'); }
    }

    private static function key(string $uid): string { return 'domains.enom_test.'.hash('sha256',strtolower($uid)).':minute'; }
    private static function count(string $key): int
    {
        $count=RateLimiter::attempts($key);
        if((!is_int($count)&&!(is_string($count)&&ctype_digit($count)))||$count<0){throw new EnomSendRefused('unreadable');}
        return (int)$count;
    }
    /** The saved login, or null when it is missing or cannot be decrypted. */
    public static function login(Account $account): ?string
    { try{$uid=$account->stable_identity;return is_string($uid)&&$uid!==''?$uid:null;}catch(\Exception){return null;} }
    public static function usage(string $uid): array
    {
        ['day'=>$perDay,'minute'=>$perMinute]=ApiCallLimits::read(Environment::Test,$uid);
        try {
            ['used'=>$day,'until'=>$until]=$uid===''?['used'=>null,'until'=>null]:CallReservations::loginUsage('enom',$uid,Environment::Test);
            $minute=self::count(self::key($uid));
        } catch(\Throwable) { $day=$minute=$until=null; }
        return ['day'=>$day,'day_until'=>$until,'day_limit'=>$perDay,'minute'=>$minute,'minute_limit'=>$perMinute];
    }
    /** Plain staff facts for one login, or only the limits when the login is not known yet. $saved: the account exists, so staff can edit its limits. */
    public static function facts(?string $uid, bool $saved = true): string
    {
        $u=self::usage((string)$uid);
        // Before there is an account to edit, only the site's own settings hold the limits.
        $fix=!$saved?' '.self::PER_DAY.' and '.self::PER_MINUTE.' in the server config.':null;
        if($u['day_limit']===null||$u['minute_limit']===null){return 'Our Enom test call limits aren’t valid, so no test requests are sent. '.($fix===null?'Set them with Edit on API calls.':'Check'.$fix);}
        if($u['day_limit']===0||$u['minute_limit']===0){return 'Our Enom test call limit is 0, so no test requests are sent. '.($fix===null?'Raise it with Edit on API calls.':'Raise'.$fix);}
        if($uid===null||$uid===''){return 'Our test send limit allows '.$u['day_limit'].' Enom test requests per login per 24-hour window and '.$u['minute_limit'].' per minute.';}
        if($u['day']===null){return "Couldn't read our test send count, so no Enom test requests are sent. Try again.";}
        $summary=$u['day'].' of '.$u['day_limit'].' sends in this 24-hour window and '.$u['minute'].' of '.$u['minute_limit'].' in this minute for this login. Failed sends count too.';
        return $u['day']>=$u['day_limit']||$u['minute']>=$u['minute_limit']?$summary.' Limit reached. Try again later.':$summary;
    }
}
