<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Accounts\NameSiloSandbox;
/** Stable local lineage independent of credentials and provider contacts. */
final class LocalAccountEnrollment
{
    public const KEY = SettingsInventory::LOCAL_ENROLLMENT;
    public const PREFIX = 'local-account-enrollment:';
    public static function enrolled(Account $account): bool
    { return str_starts_with($account->stable_identity, self::PREFIX); }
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
        // An authenticated TEST upgrade or rotation retains its original OTE identity and all ledger bindings.
        $retainedTest = $account->registrar_key === 'namesilo' && $account->environment === Environment::Test->value && NameSiloSandbox::enrolled($account);
        if ((!self::enrolled($account) && !$retainedTest) || ($facts['contract'] ?? null) !== 'local_account_enrollment_v1'
            || ($facts['provider_confirmed_account'] ?? null) !== false || ($facts['identity'] ?? null) !== $account->stable_identity
            || ($facts['binding'] ?? null) !== $account->account_fingerprint
            || !is_string($facts['credential_revision'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $facts['credential_revision'])
            || ($facts['key_fingerprint'] ?? null) !== self::keyFingerprint($credentials)) {
            throw new \DomainException('Local account enrollment changed.');
        }
    }
}
