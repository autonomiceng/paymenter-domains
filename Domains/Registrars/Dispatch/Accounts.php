<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Contracts\RegistrarDriver;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, Environment, RequestContext};
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{CataloguePreview, Profile as EnomProfile, TransferState};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{Environment as WireEnvironment, RegistrationCommand};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{AccountGuard, ActivationEvidence, CredentialAuthenticator};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Profile as NameSiloProfile;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, EnomLiveActivation, EnomTestManagement, LocalAccountEnrollment, NameSiloFeatureSettings, TestCatalogue,
};
use Paymenter\Extensions\Servers\Domains\Storefront\StorefrontCatalogueCache;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLateRenewal, EnomLive, EnomTestRegistration, EnomTestRenewal, EnomTestTransfer};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Accounts\NameSiloSandbox;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalBillingSettings;

final readonly class Accounts
{
    /** Every registrar this extension knows, by key, with the name pages show. */
    public const NAMES = ['enom' => EnomProfile::NAME, 'namesilo' => NameSiloProfile::NAME];
    private const SWITCHES = ['renewal' => EnomTestRenewal::class, 'management' => EnomTestManagement::class, 'transfer' => EnomTestTransfer::class];
    /** A renewal switch that does not fit this account or site, by environment. */
    public const RENEWAL_UNAVAILABLE = ['Live' => 'Live renewal deployment is unavailable.', 'TEST' => 'TEST renewal deployment is unavailable.'];
    /** The same for a management switch, raised by EnomTestManagement::review. */
    public const MANAGEMENT_UNAVAILABLE = ['Live' => 'Live management deployment is unavailable.', 'TEST' => 'TEST management deployment is unavailable.'];
    /** The same for a transfer switch. */
    public const TRANSFER_UNAVAILABLE = ['Live' => 'Live transfer deployment is unavailable.', 'TEST' => 'TEST transfer deployment is unavailable.'];

    public function __construct(private AccountBinding $binding) {}

    public static function displayName(string $registrar): ?string { return self::NAMES[$registrar] ?? null; }
    /** A saved row can hold any key, so each door refuses one we don't know in its own way. */
    public static function known(string $registrar): bool { return isset(self::NAMES[$registrar]); }

    /** The one reading of "may this account send": saved On and, on a Live account, an approval that still names it. */
    public static function sends(Account $account, bool $saved): bool
    {
        if (!$saved || $account->environment !== Environment::Live->value) { return $saved; }
        return \Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads::get(__METHOD__, (int) $account->server_id, static function () use ($account): bool {
            // An account that can't be read doesn't send. A database error is not an answer.
            try { return EnomLiveActivation::current(AccountBindings::binding($account)); } catch (\PDOException $error) { throw $error; } catch (\Exception) { return false; }
        });
    }
    /** Whether the saved On still stands: the account sends, or will again by itself once what stops it is gone.
     * Staff turn that off. A saved On that needs a new approval is turned on instead. */
    public static function stands(Account $account): bool
    {
        $saved = (bool) $account->getRawOriginal('processing_enabled');
        if (!$saved || $account->environment !== Environment::Live->value) { return $saved; }
        return \Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads::get(__METHOD__, (int) $account->server_id, static function () use ($account): bool {
            try { return EnomLiveActivation::stands(AccountBindings::binding($account)); } catch (\PDOException $error) { throw $error; } catch (\Exception) { return true; }
        });
    }
    /** A NameSilo TEST account not made by local enrollment, so it sells only with a saved enrollment of its own. */
    public static function unenrolled(AccountBinding $b, Account $account): bool
    { return $b->registrarKey === 'namesilo' && $b->environment === Environment::Test && !LocalAccountEnrollment::enrolled($account); }
    public static function usesApiUser(string $registrar): bool { return $registrar === 'enom'; }
    public static function transferStatusAddressable(string $registrar, mixed $reference): bool
    {
        return match ($registrar) {
            'enom' => TransferState::validReference($reference),
            'namesilo' => true, // The status lookup uses the sealed domain name.
            default => false,
        };
    }

    /** A retained choice remains available after deployment is turned off. */
    public function switch(string $feature): array
    {
        $class = self::SWITCHES[$feature];
        $b = $this->binding;
        $on = $feature === 'renewal' ? $this->renewalsOn() : $class::stored($b);
        return ['available' => $on || $class::enabled($b), 'on' => $on];
    }

    /** One switch over the send permission and scheduled invoices. Either half left on shows On, so the first click clears both. */
    public function renewalsOn(): bool
    { return $this->purchaseStored('renewal') || RenewalBillingSettings::scheduled($this->binding->serverId); }

    public function lateRenewalAvailable(): bool
    {
        return $this->binding->registrarKey === 'enom' ? EnomLateRenewal::available($this->binding)
            : RegistrarRegistry::lateRenewal($this->binding->registrarKey) && $this->purchaseAccepted('renewal');
    }

    public function purchaseEnabled(string $feature): bool
    {
        $b = $this->binding;
        return EnomLiveActivation::featureEnabled($b, $feature) || (TestCatalogue::testDeployment($b)
            && config('domains.enom_writes.'.$feature) === true && TestCatalogue::enabled($b));
    }

    public function purchaseAccepted(string $feature): bool
    {
        $b = $this->binding;
        return $b->registrarKey === 'namesilo' ? NameSiloFeatureSettings::accepted($b, $feature)
            : $this->purchaseEnabled($feature) && ($b->environment !== Environment::Live || EnomLiveActivation::accepts($b, $feature))
                && $this->purchaseStored($feature);
    }

    /** Retained switch state still allows staff to turn it off when deployment or evidence is withdrawn. */
    public function purchaseStored(string $feature): bool
    {
        $b = $this->binding;
        if ($b->registrarKey === 'namesilo') { return NameSiloFeatureSettings::stored($b, $feature); }
        try {
            $s = Server::findOrFail($b->serverId)->settings()->where('key', self::purchaseKey($b, $feature))->first();
            return $s?->encrypted === true && json_decode($s->value, true, 8, JSON_THROW_ON_ERROR) === self::purchaseEvidence($b, $feature);
        } catch (\PDOException $error) { throw $error; } catch (\Exception) { return false; }
    }

    private static function purchaseKey(AccountBinding $b, string $feature): string
    { return EnomLive::key($b, $feature === 'renewal' ? EnomTestRenewal::KEY : EnomTestTransfer::KEY); }

    private static function purchaseEvidence(AccountBinding $b, string $feature): array
    { return ['fingerprint' => $b->fingerprint, ...self::enomPurchaseProtocol($b, $feature)]; }

    /** The Enom endpoint for an account, or the TEST endpoint before an account is chosen. */
    public static function enomRoute(?AccountBinding $b): string
    { return ($b?->environment === Environment::Live ? WireEnvironment::Live : WireEnvironment::Test)->origin(); }

    public static function enomPurchaseProtocol(?AccountBinding $b, string $feature): array
    {
        return ['route' => self::enomRoute($b),
            'command' => ($feature === 'renewal' ? RegistrationCommand::Renew : RegistrationCommand::Transfer)->value,
            'interval' => RunOperation::REQUEST_SECONDS];
    }

    public function review(string $feature, StaffSettingsReview $review, array $data): void
    {
        if (!isset(self::SWITCHES[$feature])) { throw new \InvalidArgumentException('Unsupported feature review.'); }
        if ($feature === 'management') { EnomTestManagement::review($review, $data, $this->binding); return; }
        if ($this->binding->registrarKey === 'namesilo') { NameSiloFeatureSettings::review($review, $data, $feature, $this->binding); return; }
        $review->local(function () use ($review, $data, $feature): void {
            $b = AccountBindings::binding(Account::where('server_id', $review->serverId)->sole());
            $this->binding->requireMatch($b);
            $on = ($data['accept'] ?? false) === true;
            $live = $b->environment === Environment::Live;
            $label = $live ? 'Live' : 'TEST';
            $unavailable = ($feature === 'renewal' ? self::RENEWAL_UNAVAILABLE : self::TRANSFER_UNAVAILABLE)[$label];
            if (str_starts_with($review->action, 'live_') !== $live
                || ($on && !$this->purchaseEnabled($feature))) { throw new \DomainException($unavailable); }
            $value = null;
            if ($on) {
                EnomLiveActivation::requireFeature($review, $b, $feature);
                if (!$live && ($data['verified'] ?? false) !== true) {
                    throw new \DomainException('Independent '.$label.' '.$feature.' review required.');
                }
                $value = self::purchaseEvidence($b, $feature);
                if ($feature === 'renewal' && ($value['command'] !== 'Extend' || $value['interval'] < 25)) {
                    throw new \DomainException($unavailable);
                }
            }
            Server::findOrFail($b->serverId)->settings()->updateOrCreate(['key' => self::purchaseKey($b, $feature)],
                ['encrypted' => true, 'type' => 'string', 'value' => json_encode($value, JSON_THROW_ON_ERROR)]);
            if ($feature === 'renewal') { RenewalBillingSettings::setSwitch($b->serverId, $on); }
            elseif ($live) { StorefrontCatalogueCache::invalidateAfterCommit(); }
        });
    }

    /** Once the site names this registrar's environment, an account that can't send renewals gets no new invoice: a paid one
     * would sit with no renewal behind it. That includes an account from the other environment, which never sends. */
    public static function holdsRenewalInvoices(AccountBinding $binding): bool
    {
        $site = config($binding->registrarKey === 'enom' ? 'domains.enom_identity.environment' : 'domains.namesilo_account.environment');
        return Environment::tryFrom((string) $site) !== null && !(new self($binding))->purchaseAccepted('renewal');
    }

    public function managementAccepted(): bool
    { return EnomTestManagement::accepted($this->binding); }
    public function managementEnabled(): bool
    { return EnomTestManagement::enabled($this->binding); }

    public function balanceReader(AccountBindings $bindings, ?Account $refresh = null): RegistrarDriver
    {
        $balanceOnly = $refresh === null || ($this->binding->registrarKey === 'namesilo' && NameSiloSandbox::enrolled($refresh)) || EnomLive::enabled($this->binding, 'catalogue');
        $reader = $bindings->reader($this->binding->serverId, $balanceOnly);
        $this->binding->requireMatch($reader->binding());
        if ($refresh !== null && $reader instanceof CataloguePreview && !$reader->allowsReconciliation) {
            throw new \DomainException('Use the reviewed staff balance probe.');
        }
        return $reader;
    }

    public function targetedAcquisitionReads(?Action $action = null): bool
    {
        return $this->binding->registrarKey === 'enom'
            && (($action === null || $action === Action::Register) && EnomTestRegistration::enabled($this->binding)
                || ($action === null || $action === Action::Transfer) && EnomTestTransfer::enabled($this->binding));
    }

    public function guardPurchase(\Closure $context): void
    {
        if ($this->binding->registrarKey === 'namesilo') { self::checkNameSiloAccount($this->binding, $context()); }
    }

    public static function nameSiloLiveContactCreationDisabled(string $feature): bool
    {
        return ActivationEvidence::contactCreationDisabled($feature);
    }

    public static function checkNameSiloAccount(AccountBinding $binding, RequestContext $context): void
    {
        AccountGuard::check($binding, $context);
    }

    public static function checkNameSiloSandboxKey(#[\SensitiveParameter] array $credentials): void
    {
        CredentialAuthenticator::checkSandboxKey($credentials);
    }
}
