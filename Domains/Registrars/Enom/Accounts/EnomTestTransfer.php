<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities;
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
/** Enom inbound transfers reuse the audited catalogue route, annual terms and USD predicates.
 * enabled() and accepted() gate new work; Live captured attempts reconcile under catalogue authority. */
final class EnomTestTransfer
{
    public const KEY=SettingsInventory::ENOM_TRANSFER;
    public static function enabled(AccountBinding $b): bool { return (new Accounts($b))->purchaseEnabled('transfer'); }
    public static function accepted(AccountBinding $b): bool { return (new Accounts($b))->purchaseAccepted('transfer'); }
    public static function stored(AccountBinding $b): bool { return (new Accounts($b))->purchaseStored('transfer'); }
    public static function protocol(?AccountBinding $b = null): array { return Accounts::enomPurchaseProtocol($b, 'transfer'); }
    /** TLDs with Transfers on in TLDs & pricing, once the switch is on. A catalogue that can't be read throws. @return list<string> */
    public static function endings(int $serverId): array
    {
        $b=AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$serverId)->sole());
        return self::accepted($b)?(Capabilities::routed()??throw new \DomainException(FreshInstallation::MESSAGE))->endings($b,'transfer'):[];
    }
    public static function deploymentEnabled(): bool
    { return config('domains.enom_writes.transfer')===true&&config('domains.enom_identity.environment')==='test'&&config('domains.enom_catalogue.enabled')===true
        ||config('domains.enom_identity.environment')==='live'&&config('domains.enom_live.transfer')===true; }
}
