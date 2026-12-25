<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/runner-entry.php';
require_once __DIR__.'/Support/assertions.php';
require_once __DIR__.'/Support/default-rule.php';
require_once __DIR__.'/Support/refund-turn.php';
require_once __DIR__.'/Support/registrar-sites.php';
require_once __DIR__.'/Support/render-artifacts.php';
require_once __DIR__.'/Support/catalogue-columns.php';
require_once __DIR__.'/Support/money-facts.php';

spl_autoload_register(static function (string $name): void {
    $prefix = 'Paymenter\\Extensions\\Servers\\Domains\\';
    if (str_starts_with($name, $prefix)) {
        require dirname(__DIR__).'/Domains/'.str_replace('\\', '/', substr($name, strlen($prefix))).'.php';
    }
});

/** A management request's recorded attempt fields, for comparing snapshots of its evidence. */
function managementEvidence(\Paymenter\Extensions\Servers\Domains\Models\Operation $op): array
{
    $m = $op->managementAttempt();
    if ($m === null) { return []; }
    $fields = ['claim' => $m->facts?->token->claimKey, 'sealed_at' => $m->sealedAt()?->format(DATE_ATOM), 'send_state' => $m->sendState()?->value]
        + array_diff_key(get_object_vars($m), ['facts' => true, 'funding' => true]);
    return array_filter($fields, static fn ($v) => $v !== null && $v !== [] && $v !== false);
}

/** A Live fixture account approved as the switch would save it, without the readiness checks. The site must already list it. */
function syntheticApproval(Paymenter\Extensions\Servers\Domains\Models\Account $account): void
{
    $binding = Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account);
    $engine = new Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveActivation($account->registrar_key === 'namesilo'
        ? new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ActivationEvidence : new Paymenter\Extensions\Servers\Domains\Registrars\Enom\ActivationEvidence);
    $named = (new ReflectionMethod($engine, 'approval'))->invoke($engine, $binding);
    App\Models\Server::findOrFail($account->server_id)->settings()->updateOrCreate(['key' => $engine::KEY],
        ['encrypted' => true, 'type' => 'string', 'value' => json_encode($named, JSON_THROW_ON_ERROR)]);
}

/** A Live Enom fixture account listed on its site and approved: it sells and renews only inside the site's Live runtime.
 * With $renewals its Renewals switch is on as well, so it gets renewal invoices and sends paid renewals. */
function approvedEnomLiveFixture(int $serverId, bool $renewals = false): void
{
    $account = Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $serverId)->sole();
    config(['domains.enom_identity.environment' => 'live', 'domains.enom_live.site' => rtrim(config('app.url'), '/'), 'domains.enom_live.catalogue' => true,
        'domains.enom_live.registration' => true, 'domains.enom_live.renewal' => true, 'domains.enom_live.accounts' => [...config('domains.enom_live.accounts', []),
            $account->stable_identity => ['fingerprint' => $account->account_fingerprint, 'daily_call_cap' => 1000, 'daily_spend_limit_usd' => '1000.00']]]);
    Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema::install(); syntheticApproval($account);
    if (!$renewals) { return; }
    $binding = Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account); $renewal = Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal::class;
    App\Models\Server::findOrFail($serverId)->settings()->updateOrCreate(['key' => Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive::key($binding, $renewal::KEY)],
        ['type' => 'string', 'encrypted' => true, 'value' => json_encode(['fingerprint' => $binding->fingerprint, ...$renewal::protocol($binding)], JSON_THROW_ON_ERROR)]);
}

/** A Live NameSilo fixture account listed on its site with a dated answer and approved: customers buy only from an account that is on. */
function approvedNameSiloLiveFixture(int $serverId): void
{
    $account = Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $serverId)->sole(); $site = config('app.url'); $fingerprint = $account->account_fingerprint;
    $evidence = ['fingerprint' => $fingerprint, 'site' => $site, 'confirmed_on' => '2026-01-01', 'reference' => 'Offline synthetic answer',
        'sha256' => hash('sha256', 'Offline synthetic answer'), 'currency' => 'USD', 'complete_history' => true,
        'history' => ['registration' => ['timezone' => 'America/Los_Angeles', 'lag' => 600, 'retention' => 86400], 'renewal' => ['timezone' => 'America/Los_Angeles', 'lag' => 0, 'retention' => 86400],
            'transfer' => ['timezone' => 'America/Los_Angeles', 'lag' => 0, 'retention' => 86400]],
        'portal_controls' => ['reject_invalid_contacts' => true, 'restore_disabled' => true, 'auto_replenishment_disabled' => true]];
    config(['domains.namesilo_account.environment' => 'live', 'domains.namesilo_live.site' => $site, 'domains.namesilo_live.runtime_revision' => 'OFFLINE-v1',
        'domains.namesilo_live.accounts.'.$account->stable_identity => ['fingerprint' => $fingerprint, 'currency' => 'USD', 'balance_funding' => true, 'evidence' => $evidence]]);
    syntheticApproval($account);
}

/** Synthetic fixtures explicitly accept processing without installing a provider runtime. */
function syntheticActivation(): Closure
{
    return static fn () => null;
}
