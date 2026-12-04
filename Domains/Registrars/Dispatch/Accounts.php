<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;

use Paymenter\Extensions\Servers\Domains\Contracts\RegistrarDriver;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, RequestContext};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\CataloguePreview;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{AccountGuard, ActivationEvidence, CredentialAuthenticator};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\DefaultContact;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, EnomLive, EnomTestManagement, EnomTestRegistration, EnomTestRenewal, EnomTestTransfer, NameSiloSandbox, RenewalBillingSettings, StaffSettingsReview};

final readonly class Accounts
{
    public const NAMESILO_EXPECTED_CONTACT = AccountGuard::EXPECTED;
    public const NAMESILO_CONTACT_PIN = AccountGuard::PIN;

    private const SWITCHES = ['renewal' => EnomTestRenewal::class, 'management' => EnomTestManagement::class, 'transfer' => EnomTestTransfer::class];

    public function __construct(private AccountBinding $binding) {}

    public static function displayName(string $registrar): ?string
    { return match ($registrar) { 'enom' => 'Enom', 'namesilo' => 'NameSilo', default => null }; }
    public static function nameserverLimit(string $registrar): int { return $registrar === 'enom' ? 12 : 13; }
    public static function nameserverSuffix(string $registrar, string $host, bool $purchase = false): bool
    { return $registrar !== 'namesilo' || ($purchase ? !preg_match('/\.[0-9]+$/D',$host) : (bool) preg_match('/[a-z]/',substr($host,strrpos($host,'.')+1))); }

    /** A retained choice remains available after deployment is turned off. */
    public function switch(string $feature): array
    {
        $class = self::SWITCHES[$feature];
        $b = $this->binding;
        $stored = $class::stored($b);
        $available = $stored || $class::enabled($b) || ($feature === 'renewal' && RenewalBillingSettings::anyOn($b->serverId));
        return ['available' => $available, 'on' => $feature === 'renewal' ? $class::on($b) : $stored];
    }

    public function managementAccepted(): bool
    { return EnomTestManagement::accepted($this->binding); }

    public function review(string $feature, StaffSettingsReview $review, array $data): void
    {
        if ($feature === 'management') {
            EnomTestManagement::review($review, $data, $this->binding);
        } else {
            self::SWITCHES[$feature]::review($review, $data);
        }
    }

    public function balanceReader(AccountBindings $bindings, ?Account $refresh = null): RegistrarDriver
    {
        $balanceOnly = $refresh === null || ($this->binding->registrarKey === 'namesilo' && NameSiloSandbox::enrolled($refresh)) || EnomLive::enabled($this->binding, 'catalogue');
        $reader = $bindings->reader($this->binding->serverId, $balanceOnly);
        $this->binding->requireMatch($reader->binding());
        if ($refresh !== null && $reader instanceof CataloguePreview) {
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

    public function guardPurchase(\Closure $context, #[\SensitiveParameter] \Closure $exchange): void
    {
        if ($this->binding->registrarKey === 'namesilo') { self::checkNameSiloAccount($this->binding, $context(), $exchange); }
    }

    public static function nameSiloLiveContactCreationDisabled(string $feature): bool
    {
        return ActivationEvidence::contactCreationDisabled($feature);
    }

    public static function checkNameSiloAccount(AccountBinding $binding, RequestContext $context, #[\SensitiveParameter] \Closure $exchange): void
    {
        AccountGuard::check($binding, $context, $exchange);
    }

    public static function checkNameSiloSandboxKey(#[\SensitiveParameter] array $credentials): void
    {
        CredentialAuthenticator::checkSandboxKey($credentials);
    }

    public static function nameSiloDefaultContactEmail(#[\SensitiveParameter] mixed $value): string
    {
        return DefaultContact::email($value);
    }
}
