<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;

use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier, AdoptionSource, AdmittedRegistrarDriver, Clock, CredentialAuthenticator, RegistrarDriver};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Management\Records\RecordInventory;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Dns, DnsSequence, Driver as NameSiloDriver, Glue};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{IdentityRefused, LocalAccountEnrollment};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\ApiCallLimits;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Accounts\NameSiloSandbox;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestCallLimit, EnomTestCalls};

/** The shared account registry: verifiers, credential fields and the provider reader factories for each registrar. */
final class RegistrarRegistry
{
    public const READER_UNAVAILABLE = 'Registrar reader could not be created.';
    public const READER_INVALID = 'Registrar reader factory returned an invalid handle.';
    public const CALL_LIMIT_MAX = ApiCallLimits::MAX;
    public const CREDENTIAL_MAX = 4096;
    public const CREDENTIAL_KEYS = ['enom' => ['uid', 'token'], 'namesilo' => ['api_key']];

    /** Local settings remain readable after a provider's deployment is withdrawn. */
    public static function settings(AccountBinding $binding): Accounts
    {
        return new Accounts($binding);
    }

    /** The last moment an ordinary renewal can be sent when only its expiry date is known. Enom sends until the expiry itself. */
    public static function renewalUntil(string $registrar, string $expiry): \DateTimeImmutable
    { return $registrar === 'namesilo' ? NameSiloDriver::renewalUntil($expiry) : new \DateTimeImmutable($expiry.'T00:00:00Z +1 day'); }

    public static function callLimits(Account $account): ?array { return ApiCallLimits::forAccount($account); }

    /** Enom quotes a yearly rate only, so a multi-year renewal that cost more than its quote waits for review. */
    public static function yearlyRateOnly(string $registrar): bool { return $registrar === 'enom'; }
    /** Whether the registrar quotes the renewal price for an owned name. */
    public static function pricesImports(string $registrar): bool { return $registrar === 'enom'; }
    /** @return array<string,\Paymenter\Extensions\Servers\Domains\Registrars\Contract\RegistrarProfile> Registrars with an account here. */
    public static function connected(): array
    { return array_intersect_key(Profiles::all(), array_flip(Account::distinct()->pluck('registrar_key')->all())); }
    /** @return array<string,\Paymenter\Extensions\Servers\Domains\Registrars\Contract\RegistrarProfile> Connected registrars offering late renewal. */
    public static function lateRenewals(): array { return array_filter(self::connected(), self::lateRenewal(...), ARRAY_FILTER_USE_KEY); }
    public static function lateRenewal(string $registrar): bool { return ($profile = Profiles::of($registrar)) && $profile->lateEndings !== []; }
    public static function glueAddress(string $registrar,#[\SensitiveParameter] mixed $input): string
    {
        if (Profiles::of($registrar)?->ipv4GlueOnly) { return implode(', ',Glue::addresses($input)); }
        $ip=ManagementPayload::text($input,64);
        ManagementPayload::publicIp($ip);
        return strtolower($ip);
    }
    public static function observationCapabilities(string $registrar, bool $extended=false): array
    {
        $families = Profiles::of($registrar)?->basicFamilies ?? RecordInventory::FAMILIES;
        if ($extended) { $families = [...$families, 'dns', 'ds']; }
        return ['revision'=>$registrar.'-records-1', 'families'=>array_replace(
            array_fill_keys(RecordInventory::FAMILIES, 'unsupported'), array_fill_keys($families, 'supported'))];
    }

    /** The DNS delta protocol uses the same sequence for editing, writing and reading back a list. */
    public static function dnsDelta(string $registrar): bool { return $registrar === 'namesilo'; }
    public static function retainsDiscovery(string $registrar): bool { return $registrar === 'namesilo'; }

    /** Only a complete list with unique registrar IDs can be edited one record at a time. */
    public static function indexedDns(array $inventory): array
    { DnsSequence::records($inventory); return $inventory; }
    public static function dnsEditor(array $inventory): array { return DnsSequence::editor($inventory); }
    public static function dnsReplacement(array $inventory,#[\SensitiveParameter] array $rows): array
    { return DnsSequence::replacement($inventory,$rows); }
    public static function dnsFields(array $row): array { return DnsSequence::fields($row); }
    public static function validateDnsRecord(array $row,string $domain): void { Dns::validateStored($row,$domain); }

    private array $entries = [];
    private array $boundReaders = [];

    public function register(string $key, array $credentialKeys, AccountVerifier $verifier, \Closure $readerFactory, ?\Closure $balanceFactory = null, bool $accountReadsOnly = false,
        ?\Closure $registrationPreflightFactory = null, ?\Closure $adoptionReaderFactory = null, ?CredentialAuthenticator $authenticator = null, ?Environment $readerEnvironment = null): void
    {
        if (!isset(self::CREDENTIAL_KEYS[$key]) || isset($this->entries[$key]) || $credentialKeys === []) {
            throw new \InvalidArgumentException('Unsupported or duplicate registrar.');
        }
        $keys = [];
        foreach ($credentialKeys as $name) {
            if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name) || isset($keys[$name])) {
                throw new \InvalidArgumentException('Invalid registrar credential fields.');
            }
            $keys[$name] = true;
        }
        $this->entries[$key] = [array_keys($keys), $verifier, $readerFactory, $balanceFactory, $accountReadsOnly, $registrationPreflightFactory, $adoptionReaderFactory, $authenticator, $readerEnvironment];
    }

    /** Deployment-owned read override for one exact account; refusal never falls back to another transport. */
    public function registerBoundReader(AccountBinding $binding, \Closure $factory): void
    {
        $this->entry($binding->registrarKey);
        if (isset($this->boundReaders[$binding->fingerprint])) { throw new \DomainException('Runtime reader already registered.'); }
        $this->boundReaders[$binding->fingerprint] = $factory;
    }

    public function localEnrollment(string $key): bool { return $this->entry($key)[7] !== null; }

    public function authenticate(string $key, Environment $environment, #[\SensitiveParameter] array $credentials): void
    {
        $authenticator = $this->entry($key)[7] ?? throw new \DomainException('Local enrollment unavailable.');
        try { $authenticator->authenticate($environment, $this->credentials($key, $credentials)); }
        catch (\Throwable $error) {
            $safe = $error instanceof \DomainException && in_array($error->getMessage(),[CredentialAuthenticator::UNANSWERED,CredentialAuthenticator::UNCONFIRMED,CredentialAuthenticator::REFUSED],true);
            throw new \DomainException($safe ? $error->getMessage() : 'Registrar key authentication failed.');
        }
    }

    public function keys(): array { return array_keys($this->entries); }

    /** Direct domain-reader factories must honor identity-only deployment composition too. */
    public function requireDomainReads(string $key): void
    { if ($this->entry($key)[4]) { throw new \DomainException('Domain reads require separate deployment composition.'); } }

    /** A declared TEST reader composition, never a guess from the factory or a bound override. */
    public function testReaderOrigin(AccountBinding $binding): ?string
    {
        if ($binding->environment !== Environment::Test || isset($this->boundReaders[$binding->fingerprint])
            || ($this->entries[$binding->registrarKey][8] ?? null) !== Environment::Test) { return null; }
        return match ($binding->registrarKey) {
            'enom' => \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Environment::Test->origin(),
            'namesilo' => \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment::Sandbox->origin(),
        };
    }

    public function credentialKeys(string $key): array { return $this->entry($key)[0]; }

    public function credentials(string $key, #[\SensitiveParameter] array $values): array
    {
        $keys = $this->credentialKeys($key); $clean = [];
        if (count($values) !== count($keys)) { throw new \InvalidArgumentException('Registrar credentials incomplete.'); }
        foreach ($keys as $name) {
            $value = $values[$name] ?? null;
            if (!is_string($value) || trim($value) === '' || strlen($value) > self::CREDENTIAL_MAX || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new \InvalidArgumentException('Registrar credentials invalid.');
            }
            $clean[$name] = $value;
        }
        return $clean;
    }

    public function verify(string $key, int $serverId, Environment $environment, #[\SensitiveParameter] array $credentials): array
    {
        $credentials = $this->credentials($key, $credentials);
        $refusals=EnomTestCalls::refusalGeneration();
        try { $identity = AccountBinding::canonicalIdentity($key, $this->entry($key)[1]->verify($environment, $credentials)); }
        catch (IdentityRefused $error) {
            if(EnomTestCalls::refusedSince($refusals)){throw new EnomTestCallLimit(EnomTestCalls::refusalReason());}
            throw new IdentityRefused($error->reason);
        }
        catch (\Throwable) { throw new \RuntimeException('Registrar account ownership could not be verified.'); }
        if(str_starts_with($identity,LocalAccountEnrollment::PREFIX)||($key==='namesilo'&&str_starts_with($identity,NameSiloSandbox::PREFIX))){throw new IdentityRefused(IdentityRefused::NAMESILO_UNAVAILABLE);}
        return [new AccountBinding($key, $serverId, $environment, $identity), $identity];
    }

    /** Reader factories cannot expose writer interfaces through this registry. */
    public function reader(AccountBinding $binding, #[\SensitiveParameter] array $credentials, bool $balanceOnly = false): RegistrarDriver
    {
        try { $entry = $this->entry($binding->registrarKey);
            $factory = $this->boundReaders[$binding->fingerprint] ?? ($balanceOnly ? ($entry[3] ?? $entry[2]) : $entry[2]);
            $driver = $factory($binding, $this->credentials($binding->registrarKey, $credentials)); }
        catch (IdentityRefused $error) { throw new IdentityRefused($error->reason); }
        catch (\PDOException $error) { throw $error; } catch (\Throwable) { throw new \RuntimeException(self::READER_UNAVAILABLE); }
        if (!$driver instanceof RegistrarDriver || $driver instanceof AdmittedRegistrarDriver || $driver instanceof RenewalWriter) {
            throw new \RuntimeException(self::READER_INVALID);
        }
        $binding->requireMatch($driver->binding());
        return $driver;
    }

    /** Targeted paid-registration preflight; never used by catalogue or background polling. */
    public function registrationPreflightReader(AccountBinding $binding, #[\SensitiveParameter] array $credentials): RegistrarDriver
    {
        try {
            $factory=$this->entry($binding->registrarKey)[5]??throw new \DomainException('Registration preflight reader is unavailable.');
            $driver=$factory($binding,$this->credentials($binding->registrarKey,$credentials));
        } catch (IdentityRefused $error) { throw new IdentityRefused($error->reason); }
        catch (\PDOException $error) { throw $error; } catch (\Throwable) { throw new \RuntimeException('Registrar preflight reader could not be created.'); }
        if (!$driver instanceof RegistrarDriver || $driver instanceof AdmittedRegistrarDriver || $driver instanceof RenewalWriter) {
            throw new \RuntimeException('Registrar preflight factory returned an invalid handle.');
        }
        $binding->requireMatch($driver->binding());return $driver;
    }

    /** Local composition check only: never construct a reader or invoke a provider. The import reader is its own
     * composition, so a deployment whose general reader is account-only can still import. */
    public function requireAdoptionSource(string $key): void
    { if ($this->entry($key)[6] === null) { throw new \DomainException('Import reader is unavailable.'); } }

    /** Named import handle, independent of the general domain reader and spending ports. */
    public function adoptionReader(AccountBinding $binding, #[\SensitiveParameter] array $credentials, Clock $clock): AdoptionSource
    {
        $this->requireAdoptionSource($binding->registrarKey);
        $factory = $this->entry($binding->registrarKey)[6];
        $reader = $factory($binding, $this->credentials($binding->registrarKey, $credentials), $clock);
        if (!$reader instanceof AdoptionSource || $reader instanceof AdmittedRegistrarDriver || $reader instanceof RenewalWriter) {
            throw new \DomainException('Invalid import reader.');
        }
        $binding->requireMatch($reader->binding());
        return $reader;
    }

    private function entry(string $key): array
    {
        if ($key === 'namesilo' && !isset($this->entries[$key])) { throw new IdentityRefused(IdentityRefused::NAMESILO_UNAVAILABLE); }
        return $this->entries[$key] ?? throw new \InvalidArgumentException('Registrar is not configured.');
    }
}
