<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\TestOrderHistory;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\TestOrderHistory as EnomTestOrderHistory;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
/** Explicit, revocable account contract; future install/staff workflows supply validated acceptance. */
final class HistoryAcceptances
{
    public const KEY = SettingsInventory::HISTORY;
    /** $loaded: this server with its settings already read, used only outside transactions (a writer reads it under lock).
     * $lock false: a gate that saves nothing asks without the lock. */
    public static function load(AccountBinding $binding, Action $action = Action::Register, ?Server $loaded = null, bool $lock = true): ?HistoryAcceptance
    {
        $setting = self::setting($binding, $action, $loaded, $lock);
        if (!$setting) { return TestOrderHistory::acceptance($binding, $action) ?? EnomTestOrderHistory::acceptance($binding, $action); }
        try {
            if (!$setting->encrypted) { throw new \DomainException; }
            $data = json_decode($setting->value, true, 16, JSON_THROW_ON_ERROR);
            if (($data['fingerprint'] ?? null) !== $binding->fingerprint || ($data['complete'] ?? null) !== true
                || ($data['currency'] ?? null) !== 'USD') { throw new \DomainException; }
            return new HistoryAcceptance($binding, $data['timezone'], $data['lag'], $data['retention'], $data['vocabulary']);
        } catch (\Throwable) { throw new \DomainException('History acceptance is unavailable.'); }
    }
    /** No saved setting: the values in use are the registrar's built-in TEST values. */
    public static function builtIn(AccountBinding $binding, Action $action): bool
    { return self::setting($binding, $action, null) === null && (TestOrderHistory::acceptance($binding, $action) ?? EnomTestOrderHistory::acceptance($binding, $action)) !== null; }
    private static function setting(AccountBinding $binding, Action $action, ?Server $loaded, bool $lock = true): mixed
    {
        $key = match ($action) { Action::Renew => SettingsInventory::HISTORY_RENEWAL, Action::Transfer => SettingsInventory::HISTORY_TRANSFER, default => self::KEY };
        if ($loaded !== null && (int) $loaded->id === $binding->serverId && $loaded->relationLoaded('settings') && DB::transactionLevel() === 0) {
            return $loaded->settings->firstWhere('key', $key);
        }
        $query = Server::findOrFail($binding->serverId)->settings()->where('key', $key);
        if ($lock && DB::transactionLevel() > 0) { $query->lockForUpdate(); }
        return $query->first();
    }
    public static function save(HistoryAcceptance $acceptance, ?StaffSettingsReview $review = null): void
    {
        OperationClaims::outside(); $binding = $acceptance->binding;
        DB::transaction(static function () use ($binding, $acceptance, $review): void {
            $review?->lockActor(); $review?->lockAccounts(); $review?->check();
            if ($review && ($review->action !== 'history' || $review->serverId !== $binding->serverId)) { throw new \DomainException('History review mismatch.'); }
            $server = Server::whereKey($binding->serverId)->lockForUpdate()->firstOrFail();
            $account = Account::where('server_id', $binding->serverId)->lockForUpdate()->firstOrFail();
            $binding->requireMatch(AccountBindings::binding($account));
            if (!$server->enabled || $server->extension !== 'Domains') { throw new \DomainException('Unavailable server.'); }
            self::saveLocked($acceptance); $review?->record();
        });
    }
    /** Caller owns the same account/settings mutex; used when turning on after checking the dated Live answer. */
    public static function saveLocked(HistoryAcceptance $acceptance): void
    {
        if(DB::transactionLevel()===0){throw new \LogicException('Outer history transaction required.');}
        $binding=$acceptance->binding;EnomLiveActivation::requireHistory($acceptance);
        $server=Server::whereKey($binding->serverId)->lockForUpdate()->firstOrFail();
        $binding->requireMatch(AccountBindings::binding(Account::where('server_id',$binding->serverId)->lockForUpdate()->sole()));
        $key = match (true) {
            str_ends_with($acceptance->vocabulary, '_renewal_v1') => SettingsInventory::HISTORY_RENEWAL,
            str_ends_with($acceptance->vocabulary, '_transfer_v1') => SettingsInventory::HISTORY_TRANSFER,
            default => self::KEY,
        };
        $setting = $server->settings()->where('key', $key)->lockForUpdate()->first()
            ?? $server->settings()->make(['key' => $key]);
        $setting->encrypted = true; $setting->type = 'string';
        $setting->value = json_encode(['fingerprint' => $binding->fingerprint, 'complete' => true, 'currency' => 'USD',
            'timezone' => $acceptance->timezone, 'lag' => $acceptance->lagSeconds, 'retention' => $acceptance->retentionSeconds,
            'vocabulary' => $acceptance->vocabulary], JSON_THROW_ON_ERROR);
        $setting->save();
    }
    public static function revokeLocked(AccountBinding $binding, Action $action): void
    {
        if (DB::transactionLevel() !== 1) { throw new \LogicException('Outer history transaction required.'); }
        $server = Server::whereKey($binding->serverId)->lockForUpdate()->firstOrFail();
        $binding->requireMatch(AccountBindings::binding(Account::where('server_id', $binding->serverId)->lockForUpdate()->firstOrFail()));
        $key = match ($action) {
            Action::Register => self::KEY,
            Action::Renew => SettingsInventory::HISTORY_RENEWAL,
            Action::Transfer => SettingsInventory::HISTORY_TRANSFER,
            default => throw new \DomainException('History action required.'),
        };
        $server->settings()->where('key', $key)->delete();
    }
}
