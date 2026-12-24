<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;

use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;

/** One site switch. Both invoice and send check the current account and the registrar's terms. */
final class LateRenewal
{
    public const PAUSED='late_renewal_paused';
    public const HELP='Renews expired domains for one year after fresh registrar checks. The invoice uses the current cost plus the regular margin. Auto Pay skips late renewals. Pay the invoice yourself. Redemption needs support.';

    public static function admission(AccountBinding $b): RenewalAcceptance
    {
        return new RenewalAcceptance($b, true, true, RunOperation::REQUEST_SECONDS, localCheck: self::accepted(...));
    }

    public static function accepted(AccountBinding $b): bool
    {
        return SiteRules::on('late_renewal') && (new Accounts($b))->lateRenewalAvailable()
            && !self::chargeChanged($b->registrarKey, $b->fingerprint);
    }

    /** A charge difference on a late order stops the account. The sealed order and staff alert stay intact. */
    public static function chargeChanged(string $registrar, string $fingerprint): bool
    {
        if (!Profiles::of($registrar)?->pauseLateOnDifference) { return false; }
        return Operation::where('account_fingerprint', $fingerprint)->where('action', 'renew')
            ->where('safe_code', 'actual_charge_changed')->get(['policy'])
            ->contains(static fn(Operation $op) => isset($op->policy['renewal']['late']));
    }
}
