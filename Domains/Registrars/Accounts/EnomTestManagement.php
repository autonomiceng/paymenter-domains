<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementDeferred;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive;
/** DNS, nameserver and contact changes have no switch of their own: the account's Registrar requests switch stops and starts them. */
final class EnomTestManagement
{
    /** The site composes changes for this account. */
    public static function enabled(AccountBinding $b): bool
    { if($b->registrarKey==='namesilo'){return NameSiloFeatureSettings::enabled($b,'management');} return EnomLive::enabled($b,'management') || TestCatalogue::testDeployment($b); }
    /** Whether changes may be sent once the switch is on. On a Live account the approval must still name it. */
    public static function accepted(AccountBinding $b): bool
    { return self::enabled($b)&&($b->environment!==Environment::Live||EnomLiveActivation::current($b)); }
    public static function requireAction(AccountBinding $b,string $action,bool $correction=false): void
    {
        $message=($b->environment===Environment::Live?'Live':'TEST').' management acceptance required.';
        if(!self::accepted($b)){throw new ManagementDeferred($message);}
        // The engine validates the original acquisition's funding, ownership and frozen correction link.
        if(!in_array($action,['nameservers','lock','privacy_enable','privacy_disable','contacts','forwarding','auth_code_email','dns','srv','ds_add','ds_delete','glue_add','glue_update','glue_delete'],true)&&!($correction&&$action==='auto_renew_off')){throw new \DomainException($message);}
    }
}
