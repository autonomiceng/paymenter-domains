<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;

use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLateRenewal, EnomTestRenewal};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;

/** One site switch. Both invoice and send check the current account and the registrar's terms. */
final class LateRenewal
{
    public const PAUSED='late_renewal_paused';
    public const HELP='Renews expired domains for one year after fresh registrar checks. The invoice uses the current cost plus the regular margin. Auto Pay follows the domain’s settings and tries once. Redemption needs support.';

    public static function admission(AccountBinding $b): RenewalAcceptance
    {
        return $b->registrarKey === 'enom' ? EnomTestRenewal::acceptance($b)
            : new RenewalAcceptance($b, true, true, 25, localCheck: self::accepted(...));
    }

    public static function accepted(AccountBinding $b): bool
    {
        if (!SiteRules::on('late_renewal')) { return false; }
        if ($b->registrarKey === 'enom') { return EnomLateRenewal::available($b); }
        return RegistrarRegistry::lateRenewal($b->registrarKey) && (new Accounts($b))->purchaseAccepted('renewal')
            && !self::chargeChanged($b->fingerprint);
    }

    /** A charge difference on a late order stops the account. The sealed order and staff alert stay intact. */
    public static function chargeChanged(string $fingerprint): bool
    {
        return Operation::where('account_fingerprint', $fingerprint)->where('action', 'renew')
            ->where('safe_code', 'actual_charge_changed')->get(['policy'])
            ->contains(static fn(Operation $op) => isset($op->policy['renewal']['late']));
    }
}
