<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
/** The site's list is the authority for the built-in live composition: one entry per Live login. No implicit account. */
final class EnomLive
{
    public static function site(): string
    {
        try{return AccountBindings::site();}
        catch(\DomainException){throw new \DomainException('Live sales are not set up on this site yet. Ask your site admin.');}
    }
    public static function deployment(AccountBinding $b): bool
    {return $b->registrarKey==='enom'&&$b->environment===Environment::Live&&config('domains.enom_identity.environment')==='live';}
    /** The one decision on a Live login's reads, for its first check and every later call: this Live site, the entry the
     * site's list has for the login, and the daily limit set for it. */
    public static function entry(#[\SensitiveParameter] string $uid): array
    {
        self::site();$row=config('domains.enom_live.accounts',[])[$uid]??null;
        if(!is_array($row)){throw new \DomainException(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveActivation::UNLISTED);}
        return [...$row,'daily_call_cap'=>ApiCallLimits::read(Environment::Live,$uid)['day']];
    }
    public static function account(AccountBinding $b): array
    {
        if(!self::deployment($b)){
            throw new \DomainException('Live Enom account required.');
        }
        $a=Account::where('server_id',$b->serverId)->sole();$uid=(string)$a->stable_identity;$row=self::entry($uid);
        if(($row['fingerprint']??null)!==$b->fingerprint){throw new \DomainException(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveActivation::UNLISTED);}
        $b->requireMatch(AccountBindings::binding($a));
        if(($a->live_site??self::site())!==self::site()){throw new \DomainException('This account belongs to another site.');}
        foreach(Account::where('registrar_key','enom')->where('environment','test')->get() as $test){
            if($test->stable_identity===$uid){throw new \DomainException('An Enom TEST account cannot be used live.');}
        }
        return $row;
    }
    public static function enabled(AccountBinding $b,string $action): bool
    {
        if(!in_array($action,['catalogue','registration','transfer','renewal','management'],true)){return false;}
        try{self::account($b);return true;}catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
    }
    public static function key(AccountBinding $b,string $testKey): string
    {return $b->environment===Environment::Live?str_replace('_test_','_live_',$testKey):$testKey;}
}
