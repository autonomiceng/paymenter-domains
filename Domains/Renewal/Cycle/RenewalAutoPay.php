<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;

use Paymenter\Extensions\Servers\Domains\Money\StripeGateway;
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
use App\Models\{BillingAgreement, Gateway, Service, User};

/** Read-only consent display. */
final readonly class RenewalAutoPay
{
    /** Whether the service has an owned, supported and enabled saved payment method. */
    public static function ready(?Service $service): bool
    {
        $agreement = $service?->billingAgreement;
        return $agreement && (int)$agreement->user_id === (int)$service->user_id && StripeGateway::known($agreement->gateway) && (bool)$agreement->gateway->enabled;
    }

    /** Whether the account's Auto Pay switch on Payment methods reads On: an enabled gateway keeps an account-wide
     * default, or a renewing service is linked to one of the owner's saved methods. Errors read Off. */
    public static function account(?User $user): bool
    {
        return $user !== null && AccountPageReads::get(__METHOD__, $user->id, fn (): bool => self::consents($user));
    }

    private static function consents(User $user): bool
    {
        try {
            $gateways = Gateway::where('enabled', true)->get();
            foreach ($gateways as $gateway) {
                if (StripeGateway::known($gateway) && StripeGateway::checked($gateway)->consent($user)) { return true; }
            }
            return $user->services()->whereNull('subscription_id')->where('status', 'active')->where('price', '>', 0)
                ->whereDoesntHave('cancellation')->whereHas('plan', fn ($q) => $q->where('type', 'recurring'))
                ->whereIn('billing_agreement_id', BillingAgreement::where('user_id', $user->id)->whereIn('gateway_id', $gateways->filter(StripeGateway::known(...))->pluck('id'))->select('id'))
                ->exists();
        } catch (\Exception) { return false; }
    }
}
