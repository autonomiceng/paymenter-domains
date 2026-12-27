<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;
use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, PriceSource};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Capabilities, Cost, Facts, PricedFeed};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;
use Paymenter\Extensions\Servers\Domains\Registrars\{Enom, NameSilo};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, CatalogueShare, EnomLiveActivation, CallReservations, LocalAccountEnrollment, NameSiloFeatureSettings,
};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Accounts\NameSiloSandbox;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestRegistration, TestReservationPolicy};

/** Catalogue reads by registrar: the offer feed, our send share and allowance, sales feature gates.
 * Callers keep the credential revision fence and their own refusal handling. */
final class Offers
{
    public static function enomTestDeployment(AccountBinding $binding): bool { return Enom\Catalogue::testDeployment($binding); }

    /** The provider feed bound to one credential revision. `$current` rejects a rotation before each read. */
    public static function feed(AccountBindings $bindings, AccountBinding $binding, string $revision,
        #[\SensitiveParameter] array $credentials, \Closure $current, Clock $clock): PricedFeed
    {
        if ($binding->registrarKey === 'enom') {
            if (!Enom\Catalogue::readable($binding)) { throw new \DomainException('Offer reads are unavailable for this deployment.'); }
            $transport = new Enom\OfferTransport($bindings, $binding, $revision, current: $current);
            return new Enom\OfferFeed(new Enom\Driver(new Enom\ReadAdapter($binding, $credentials['uid'], $credentials['token'], $transport), []));
        }
        // #386 is an explicit dependency; never silently fall back to the unadmitted cURL transport.
        if ($binding->registrarKey !== 'namesilo' || !is_file(dirname(__DIR__, 2).'/Registrars/NameSilo/AdmittedTransport.php')
            || !class_exists(NameSilo\AdmittedTransport::class)) {
            throw new \DomainException('Admitted NameSilo offer transport unavailable.');
        }
        $transport = new NameSilo\AdmittedTransport($binding, function (bool $write) use ($bindings, $binding, $revision, $current): array {
            if ($write) { throw new \DomainException('Offer transport is read only.'); }
            $current();
            return $bindings->offerCredentials($binding, $revision);
        });
        return new NameSilo\OfferFeed(new NameSilo\Driver(new NameSilo\Client($binding, $credentials['api_key'], $transport), clock: $clock));
    }

    /** The scope that books one catalogue read group against our send share for this account. */
    public static function share(AccountBinding $binding, string $identity): \Closure
    {
        $share = $binding->registrarKey === 'namesilo' && $binding->environment === Environment::Test
            ? static fn (\Closure $read) => CallReservations::withCheckoutHeadroom($binding->registrarKey, $identity, $read, CatalogueShare::PERCENT, $binding->environment)
            : static fn (\Closure $read) => CallReservations::withCatalogueShare($binding->registrarKey, $identity, $read, $binding->environment);
        return $binding->registrarKey === 'namesilo' ? static fn (\Closure $read) => CallReservations::forConsumer(CallConsumer::Catalogue, fn () => $share($read)) : $share;
    }

    /** Catalogue reads still open to this account now, at most 25. `$revision` fences the current credentials
     * and may throw; the caller turns any failure into zero. */
    public static function allowance(AccountBinding $binding, \Closure $revision): int
    {
        if ($binding->registrarKey === 'enom' && !Enom\Catalogue::readable($binding)) { return 0; }
        $revision($binding);
        $policy = self::reservations($binding);
        if ($binding->registrarKey === 'enom' && !Enom\Catalogue::readable($binding)) { return 0; }
        if ($binding->registrarKey === 'namesilo') { $policy->requireFeature($binding, 'catalogue'); }
        $reservations = new CallReservations($policy, $binding->environment);
        if ($policy instanceof NameSilo\TestReservationPolicy) {
            $cap = $policy->limits($binding)['daily_call_cap'] ?? null;
            if (!is_int($cap) || $cap < 1 || $cap > 100000) { return 0; }
            return max(0, min(25, CatalogueShare::limit($cap) - $reservations->usage($binding)['used']));
        }
        return min(25, $reservations->catalogueAllowance($binding));
    }

    /** Whether this deployment reads the catalogue for the account at all; capacity is separate. A refused
     * NameSilo feature throws. */
    public static function catalogueReadable(AccountBinding $binding): bool
    {
        if ($binding->registrarKey === 'enom') { return Enom\Catalogue::readable($binding); }
        if ($binding->registrarKey !== 'namesilo' || !class_exists(NameSilo\AdmittedTransport::class)) { return false; }
        self::reservations($binding)->requireFeature($binding, 'catalogue');
        return true;
    }

    /** A sandbox account enrolled for its balance only is distinct from both an off deployment and unreadable credentials. */
    public static function balanceOnly(int $server): bool
    {
        return self::balanceEnrolled(Account::where('server_id', $server)->sole())
            && Server::find($server)?->settings()->where('key', LocalAccountEnrollment::KEY)->exists() === false;
    }

    public static function balanceEnrolled(Account $account): bool { return NameSiloSandbox::enrolled($account); }

    /** Saved Enom TEST send counts and limits for one account, without the catalogue share; null without a login. */
    public static function enomTestUsage(Account $account): ?array
    {
        $login = TestReservationPolicy::login($account);
        return $login === null ? null : TestReservationPolicy::usage($login);
    }

    public static function enomTestFacts(?Account $account, ?string $login = null): string
    {
        return TestReservationPolicy::facts($account ? TestReservationPolicy::login($account) : $login);
    }

    /** Whether a read held to this percentage of the account's daily calls could send now; an unreadable count throws. */
    public static function headroomOpen(AccountBinding $binding, int $percent): bool
    {
        return (new CallReservations(self::reservations($binding), $binding->environment))->headroomOpen($binding, $percent);
    }

    /** Runs one read with every send it makes held to this percentage of the account's daily calls. */
    public static function withHeadroom(AccountBinding $binding, int $percent, \Closure $read): mixed
    {
        $identity = Account::where('server_id', $binding->serverId)->sole()->stable_identity;
        return CallReservations::withCheckoutHeadroom($binding->registrarKey, $identity, $read, $percent, $binding->environment);
    }

    /** The daily call and spend limits that reserve this account's sends. */
    public static function reservations(AccountBinding $binding): \Paymenter\Extensions\Servers\Domains\Contracts\CallReservationPolicy
    {
        if ($binding->registrarKey === 'enom') {
            return $binding->environment === Environment::Test ? new TestReservationPolicy : new Enom\EnomLiveReservationPolicy;
        }
        return $binding->environment === Environment::Test ? new NameSilo\TestReservationPolicy : new NameSilo\NameSiloLiveReservationPolicy;
    }

    /** Adapter presence, independent of enrollment, credentials or deployment settings. */
    public static function supportsSales(string $registrar): bool { return in_array($registrar, ['enom', 'namesilo'], true); }

    /** Local deployment and protocol gates for selling one action, or any action when null. Setup asks whether the
     * action is switched on; a sale also needs its accepted evidence. */
    public static function salesFeature(AccountBinding $binding, ?string $action, bool $setup): bool
    {
        $feature = match ($action) { 'register'=>'registration','renew'=>'renewal','transfer'=>'transfer',null=>null,default=>'unsupported' };
        if (in_array($feature, ['renewal', 'transfer'], true)) {
            $accounts = new Accounts($binding);
            return $setup ? $accounts->featureEnabled($feature) : $accounts->featureAccepted($feature);
        }
        if ($binding->registrarKey === 'namesilo') {
            if ($binding->environment === Environment::Test) { return NameSilo\TestRuntime::enabled($binding, $feature); }
            return NameSiloFeatureSettings::enabled($binding, $feature ?? 'catalogue')
                && ($setup || $feature === null || EnomLiveActivation::current($binding));
        }
        return $binding->registrarKey === 'enom' && match ($action) {
            'register' => $setup ? EnomTestRegistration::enabled($binding) : EnomTestRegistration::sellable($binding),
            null => true,
            default => false,
        };
    }

    /** NameSilo's list sets the observation age for prices and facts together. */
    public static function priceFacts(AccountBinding $binding, string $tld, ?Cost $registration): ?Facts
    {
        return $binding->registrarKey === 'namesilo' && $registration?->source === PriceSource::NameSiloAnnual->value
            ? NameSilo\OfferFeed::metadata($tld, $registration->observedAt, $registration->freshUntil, $registration->enabled) : null;
    }

    /** What the registrar charges to restore an expired domain. A price sync's own cost for a TLD wins over these.
     * @return array{default: string, costs: array<string, string>, includes_year: bool} */
    public static function restore(string $registrar): array
    { return match ($registrar) { 'enom' => Enom\Driver::RESTORE, 'namesilo' => NameSilo\Driver::RESTORE }; }

    /** Apply the wire grammar locally, before a contact or transfer code is available. */
    public static function purchaseNameservers(string $registrar, array $servers, ?string $domain = null): array
    {
        return array_values($registrar === 'enom' ? Enom\Registration::nameservers($servers) : NameSilo\Api\PurchaseMapping::nameservers($servers, $domain));
    }

    public static function purchaseInput(string $registrar, string $domain, string $tld, #[\SensitiveParameter] mixed $registry,
        int $years, bool $privacy, array $servers, #[\SensitiveParameter] ?string $code = null): array
    {
        if ($registrar === 'enom') { return self::purchaseNameservers($registrar, $servers); }
        $nexus = RegistryInputs::nameSiloNexus($tld, $registry);
        if ($code !== null) { NameSilo\Api\PurchaseMapping::transfer($domain, $code, $privacy, '1', $servers, $nexus); }
        else { NameSilo\Api\PurchaseMapping::register($domain, $years, $privacy, '1', $servers, $nexus); }
        return array_map('strtolower', $servers);
    }

    /** Checkout and paid preflight also require current Enom approval and catalogue support. */
    public static function transferEnding(string $registrar, string $tld, ?int $serverId = null): bool
    {
        return self::supportsSales($registrar)
            && !in_array(substr($tld, (int) strrpos('.'.$tld, '.')), ['uk', 'ca', 'eu', 'ai', 'de'], true)
            && !str_ends_with($tld, '.us')
            && ($registrar === 'namesilo' || $serverId === null || in_array($tld, self::enomTransferEndings($serverId), true));
    }

    /** TLDs with Transfers on in TLDs & pricing, once the account may take transfers. A catalogue that can't be read throws. @return list<string> */
    private static function enomTransferEndings(int $serverId): array
    {
        $binding = AccountBindings::binding(Account::where('server_id', $serverId)->sole());
        return (new Accounts($binding))->featureAccepted('transfer')
            ? (Capabilities::routed() ?? throw new \DomainException(FreshInstallation::MESSAGE))->endings($binding, 'transfer') : [];
    }
}
