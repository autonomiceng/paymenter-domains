<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier, Clock, WriteReservation};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment, Query, RenewalStatus};
use Paymenter\Extensions\Servers\Domains\Registrars\{Enom, NameSilo};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{IdentityRefused, TestCatalogue};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Accounts\NameSiloSandbox;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestCalls, EnomTestRegistration, EnomTestTransfer, EnomTestWriteReservation};
/** Account-bound registrar composition; local enrollment authenticates a key without claiming provider identity.
 * Enom continues to require its positive provider identity verifier.
 */
final class RegistrarFactories
{
    public const TEST_CATALOGUE_OFF='TEST catalogue reads are unavailable.';
    private static function runtimeProvider(AccountBinding $binding): ?string
    {
        return match ($binding->registrarKey) {
            'enom' => EnomTestRegistration::class,
            'namesilo' => $binding->environment === Environment::Test ? NameSilo\TestRuntime::class : NameSilo\LiveRuntime::class,
            default => null,
        };
    }

    public static function runtimeAvailable(AccountBinding $binding): bool
    {
        $provider = self::runtimeProvider($binding);
        return match ($provider) {
            EnomTestRegistration::class => EnomTestRegistration::runtimeEnabled($binding),
            null => false,
            default => $provider::enabled($binding),
        };
    }

    public static function runtimeFactory(AccountBinding $binding): \Closure
    {
        $provider = self::runtimeProvider($binding) ?? throw new \DomainException('Runtime provider acceptance is required.');
        return $provider::factory($binding);
    }

    public static function purchaseOrigin(AccountBinding $binding): string
    {
        return match ($binding->registrarKey) {
            'enom' => Enom\Api\Environment::from($binding->environment->value)->origin(),
            'namesilo' => ($binding->environment === Environment::Live ? NameSilo\Api\Environment::Live
                : NameSilo\Api\Environment::Sandbox)->origin().'/apibatch',
        };
    }

    /** @return \Closure(RenewalStatus, Query): array{string, array, \Closure} */
    public static function renewalCommand(AccountBinding $binding): \Closure
    {
        return match ($binding->registrarKey) {
            'enom' => Enom\Renewal::command(...),
            'namesilo' => static fn (RenewalStatus $mode, Query $query): array => NameSilo\Driver::renewalCommand($query),
        };
    }

    /** Whether a write left us, for every registrar and operation. Only its reservation says so, never the error that stopped it:
     * armed and not consumed means nothing was sent. The recovery keeps no error, so its cause is logged here. */
    public static function unsent(AccountBinding $binding, ?WriteReservation $reservation, string $write, int $id, ?\Throwable $error = null): bool
    {
        $unsent = match (true) {
            $reservation !== null => $reservation->unconsumed($id),
            $write === 'purchase' => EnomTestCalls::purchaseUnconsumed($binding->fingerprint, $id),
            default => EnomTestWriteReservation::unconsumed($binding, $write, $id),
        };
        if ($unsent && $error) {
            try { Log::warning('Domains request stopped before sending.', ['operation_id' => $id, 'registrar' => $binding->registrarKey, 'exception_class' => $error::class]); }
            catch (\Throwable) { /* The proof stands without the log. */ }
        }
        return $unsent;
    }

    /** A renewal runs inside the registrar's worker-local send scope, where it keeps one. */
    public static function withinRenewalScope(?AccountBinding $binding, int $id, \Closure $work): mixed
    { return $binding?->registrarKey === 'enom' && Enom\Accounts\EnomTestRenewal::enabled($binding) ? EnomTestWriteReservation::run($binding, 'renewal', $id, $work) : $work(); }

    /** Whether the registrar's own local check holds this order now. The binding is read only where such a check exists. */
    public static function locallyHeld(\Paymenter\Extensions\Servers\Domains\Models\Operation $op, \Closure $binding): bool
    { return $op->registrar_key === 'enom' && EnomTestRegistration::localHoldReason($binding(), $op) !== null; }

    /** Deployment opt-in. No default environment and no spending or scheduler port registration. */
    public static function bootstrap(RegistrarRegistry $registry): bool
    {
        $nameSilo=self::bootstrapNameSilo($registry) || NameSiloSandbox::bootstrap($registry);
        $environment = Environment::tryFrom((string)config('domains.enom_identity.environment', ''));
        if (!$environment) { return $nameSilo; }
        $registry->register('enom', RegistrarRegistry::CREDENTIAL_KEYS['enom'], new Enom\AccountVerifier($environment),
            static function(AccountBinding $binding, #[\SensitiveParameter] array $credentials) use ($environment): Enom\CataloguePreview {
                if ($binding->environment !== $environment) { throw new IdentityRefused(IdentityRefused::ENVIRONMENT_REFUSED); }
                if (!TestCatalogue::enabled($binding)) { throw new \DomainException(self::TEST_CATALOGUE_OFF); }
                $endings = self::endings($binding);
                $driver=new Enom\Driver(new Enom\ReadAdapter($binding, $credentials['uid'], $credentials['token']), $endings);
                return new Enom\CataloguePreview($driver, EnomTestRegistration::runtimeEnabled($binding));
            },
            static function(AccountBinding $binding, #[\SensitiveParameter] array $credentials) use ($environment): Enom\Driver {
                if ($binding->environment !== $environment) { throw new IdentityRefused(IdentityRefused::ENVIRONMENT_REFUSED); }
                return new Enom\Driver(new Enom\ReadAdapter($binding, $credentials['uid'], $credentials['token']), []);
            }, true,
            static function(AccountBinding $binding, #[\SensitiveParameter] array $credentials) use ($environment): Enom\Driver {
                if ($binding->environment !== $environment || !(EnomTestRegistration::enabled($binding)||EnomTestTransfer::enabled($binding))) {
                    throw new IdentityRefused(IdentityRefused::ENVIRONMENT_REFUSED);
                }
                $endings=self::endings($binding);
                return new Enom\Driver(new Enom\ReadAdapter($binding,$credentials['uid'],$credentials['token']),$endings);
            }, adoptionReaderFactory: self::enomAdoption($environment), readerEnvironment: $environment);
        return true;
    }
    /** Enom import reads through its own read transport, with the shared clock and read limiter. */
    private static function enomAdoption(?Environment $environment = null): \Closure
    {
        return static function(AccountBinding $binding, #[\SensitiveParameter] array $credentials, Clock $clock) use ($environment): Enom\EnomAdoptionReader {
            if ($environment !== null && $binding->environment !== $environment) { throw new IdentityRefused(IdentityRefused::ENVIRONMENT_REFUSED); }
            return new Enom\EnomAdoptionReader($binding, $credentials['uid'], $credentials['token'], Enom\ReadAdapter::transport(), $clock, Runtime::limiter());
        };
    }
    /** Local enrollment shares one admitted read runtime between domain and import reads. */
    public static function bootstrapNameSilo(RegistrarRegistry $registry, ?NameSilo\Api\DeadlineTransport $transport = null): bool
    {
        $environment = Environment::tryFrom((string) config('domains.namesilo_account.environment', ''));
        if (!$environment) { return false; }
        if (NameSiloSandbox::enabled()) { throw new \DomainException('Choose one NameSilo enrollment composition.'); }
        $runtime = static function(AccountBinding $binding, Clock $clock) use ($environment): \Closure {
            if($binding->environment!==$environment){throw new \DomainException('Credential environment changed.');}
            return $environment===Environment::Test?NameSilo\TestRuntime::reader($binding,$clock):NameSilo\LiveRuntime::reader($binding,$clock);
        };
        $registry->register('namesilo', RegistrarRegistry::CREDENTIAL_KEYS['namesilo'], new NameSilo\AccountVerifier,
            static fn(AccountBinding $binding): NameSilo\Driver => $runtime($binding, app(Clock::class))($binding),
            static function (AccountBinding $binding, #[\SensitiveParameter] array $credentials) use ($environment): NameSilo\Driver {
                if ($binding->environment !== $environment) { throw new \DomainException('Credential environment changed.'); }
                if($environment===Environment::Live){
                    return (NameSilo\LiveRuntime::reader($binding,app(Clock::class)))($binding);
                }
                return new NameSilo\Driver(new NameSilo\Client($binding, $credentials['api_key']), []);
            }, false,
            adoptionReaderFactory: static fn(AccountBinding $binding, #[\SensitiveParameter] array $credentials, Clock $clock): NameSilo\NameSiloAdoptionReader =>
                NameSilo\NameSiloAdoptionReader::factory($runtime($binding, $clock), Runtime::limiter())($binding, $credentials, $clock),
            authenticator: new NameSilo\CredentialAuthenticator($environment, $transport), readerEnvironment: $environment);
        return true;
    }
    /** Enom uses these suffixes for read/reconciliation parsing. Sending has separate fresh-fact gates. */
    private static function endings(AccountBinding $b): array
    { return ($caps=\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed()) ? $caps->identities($b) : throw new \DomainException(FreshInstallation::MESSAGE); }
    public static function install(RegistrarRegistry $registry, ?AccountVerifier $enom = null, ?AccountVerifier $namesilo = null): void
    {
        if ($enom) {
            $registry->register('enom', RegistrarRegistry::CREDENTIAL_KEYS['enom'], $enom, static function (AccountBinding $binding, #[\SensitiveParameter] array $credentials): Enom\Driver {
                $endings = self::endings($binding);
                return new Enom\Driver(new Enom\ReadAdapter($binding, $credentials['uid'], $credentials['token']), $endings);
            }, static fn(AccountBinding $binding, #[\SensitiveParameter] array $credentials): Enom\Driver =>
                new Enom\Driver(new Enom\ReadAdapter($binding, $credentials['uid'], $credentials['token']), []),
                adoptionReaderFactory: self::enomAdoption());
        }
        if ($namesilo) {
            $registry->register('namesilo', RegistrarRegistry::CREDENTIAL_KEYS['namesilo'], $namesilo, static function (AccountBinding $binding, #[\SensitiveParameter] array $credentials): NameSilo\Driver {
                if ($caps=\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed()) {
                    return new NameSilo\Driver(new NameSilo\Client($binding,$credentials['api_key']),$caps->actions($binding));
                }
                throw new \DomainException(FreshInstallation::MESSAGE);
            });
        }
    }
}
