<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalBillingSettings;
/** Independent renewal opt-in. Catalogue renewal-safe acceptance remains mandatory. */
final class EnomTestRenewal
{
    public const KEY=SettingsInventory::ENOM_RENEWAL;
    public static function enabled(AccountBinding $b): bool { return (new Accounts($b))->purchaseEnabled('renewal'); }
    public static function accepted(AccountBinding $b): bool { return (new Accounts($b))->purchaseAccepted('renewal'); }
    public static function stored(AccountBinding $b): bool { return (new Accounts($b))->purchaseStored('renewal'); }
    public static function protocol(?AccountBinding $b = null): array { return Accounts::enomPurchaseProtocol($b, 'renewal'); }
    /** One switch over the send permission and billing flags. Any half left on shows On, so the first click clears them all. */
    public static function on(AccountBinding $b): bool
    {
        return self::stored($b)||RenewalBillingSettings::anyOn($b->serverId);
    }
    /** Once the site has an Enom identity, an account that can't send gets no new invoice: a paid one would sit with no renewal behind it. That includes an account from the other environment, which never sends. NameSilo has its own send rule. */
    public static function holdsInvoices(AccountBinding $b): bool
    {
        return $b->registrarKey==='enom'&&\Paymenter\Extensions\Servers\Domains\Data\Environment::tryFrom((string)config('domains.enom_identity.environment'))!==null&&!self::accepted($b);
    }
    public static function acceptance(AccountBinding $b): RenewalAcceptance
    { return new RenewalAcceptance($b,true,true,self::protocol($b)['interval'],EnomLateRenewal::accepted($b),static fn(AccountBinding $current):bool=>$b->matches($current)&&self::accepted($current)); }
}
