<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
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
    /** @return list<string> TLDs with Transfers on in What you sell, once the switch is on. */
    public static function endings(int $serverId): array
    {
        try{
            $b=AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$serverId)->sole());
            if ($caps=\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed()) { return self::accepted($b)?$caps->endings($b,'transfer'):[]; }
            return [];
        }catch(\PDOException $error){throw $error;}catch(\Exception){return [];}
    }
    public static function deploymentEnabled(): bool
    { return config('domains.enom_writes.transfer')===true&&config('domains.enom_identity.environment')==='test'&&config('domains.enom_catalogue.enabled')===true
        ||config('domains.enom_identity.environment')==='live'&&config('domains.enom_live.transfer')===true; }
}
