<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\Account;
/** Stable local lineage independent of credentials and provider contacts. */
final class LocalAccountEnrollment
{
    public const KEY = SettingsInventory::LOCAL_ENROLLMENT;
    public const PREFIX = 'local-account-enrollment:';
    public static function enrolled(Account $account): bool
    { return str_starts_with($account->stable_identity, self::PREFIX); }
    /** Whether the server holds the enrollment record, readable or not. */
    public static function recorded(Server $server): bool
    { return $server->settings()->where('key', self::KEY)->exists(); }
    /** Encoding failures must never retain a built-in trace containing the submitted key. */
    public static function keyFingerprint(#[\SensitiveParameter] array $credentials): string
    {
        try { return hash('sha256', json_encode($credentials, JSON_THROW_ON_ERROR)); }
        catch (\Throwable) { throw new \InvalidArgumentException('Registrar credentials invalid.'); }
    }
    public static function facts(AccountBinding $binding, string $identity, #[\SensitiveParameter] array $credentials): array
    {
        return ['contract' => 'local_account_enrollment_v1', 'binding' => $binding->fingerprint, 'identity' => $identity,
            'provider_confirmed_account' => false, 'credential_revision' => bin2hex(random_bytes(16)),
            'key_fingerprint' => self::keyFingerprint($credentials)];
    }
    public static function validate(Account $account, #[\SensitiveParameter] array $facts, #[\SensitiveParameter] array $credentials): void
    {
        // The record proves the enrollment, not the identity's prefix: some accounts were connected before it existed and keep their identity.
        if (($facts['contract'] ?? null) !== 'local_account_enrollment_v1'
            || ($facts['provider_confirmed_account'] ?? null) !== false || ($facts['identity'] ?? null) !== $account->stable_identity
            || ($facts['binding'] ?? null) !== $account->account_fingerprint
            || !is_string($facts['credential_revision'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $facts['credential_revision'])
            || ($facts['key_fingerprint'] ?? null) !== self::keyFingerprint($credentials)) {
            throw new \DomainException('Local account enrollment changed.');
        }
    }
}
