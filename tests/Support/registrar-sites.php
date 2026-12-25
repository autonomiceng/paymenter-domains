<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

/** A site in Test mode at Enom. */
function enomTestSite(): void
{
    config(['domains.enom_identity.environment' => 'test']);
}

/** An account with Renewals, Transfers or DNS, nameservers and contacts ('renewal', 'transfer', 'management') turned on, as its account page saves them. */
function registrarFeaturesOn(int|App\Models\Server $server, string ...$features): void
{
    $server = is_int($server) ? App\Models\Server::findOrFail($server) : $server;
    $b = Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $server->id)->sole());
    $inventory = Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory::class;
    foreach ($features as $feature) {
        [$key, $value] = match (true) {
            $b->registrarKey === 'namesilo' => [$inventory::namesilo($feature), ['enabled' => true]],
            $feature === 'management' => [$inventory::ENOM_MANAGEMENT, ['feature' => 'management', 'version' => 1]],
            default => [$feature === 'renewal' ? $inventory::ENOM_RENEWAL : $inventory::ENOM_TRANSFER, Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts::enomPurchaseProtocol($b, $feature)],
        };
        if ($b->registrarKey === 'enom') { $key = Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive::key($b, $key); }
        $server->settings()->updateOrCreate(['key' => $key], ['type' => 'string', 'encrypted' => true, 'value' => json_encode(['fingerprint' => $b->fingerprint, ...$value], JSON_THROW_ON_ERROR)]);
        if ($feature === 'renewal') { $server->settings()->updateOrCreate(['key' => $inventory::BILLING_ENABLED], ['type' => 'boolean', 'encrypted' => false, 'value' => '1']); }
    }
}
