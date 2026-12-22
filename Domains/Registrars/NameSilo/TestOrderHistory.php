<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, Environment};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
/** TEST fallback for orders without a usable reference. Interpreted as UTC, the OTE registration
 * was dated within seconds of dispatch and the renewal three seconds after its send window.
 * Saved settings take precedence. Live requires configured order history. */
final class TestOrderHistory
{
    public const TIMEZONE='UTC',LAG=120,RETENTION=2592000;
    public static function acceptance(AccountBinding $binding,Action $action): ?HistoryAcceptance
    {
        if(!in_array($action,[Action::Register,Action::Renew],true)||$binding->registrarKey!=='namesilo'||$binding->environment!==Environment::Test
            ||config('domains.namesilo_account.environment')!=='test'){return null;}
        return new HistoryAcceptance($binding,self::TIMEZONE,self::LAG,self::RETENTION,$action===Action::Renew?'namesilo_renewal_v1':'namesilo_registration_v1');
    }
}
