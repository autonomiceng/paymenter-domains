<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;

use Paymenter\Extensions\Servers\Domains\Contracts\RegistrarDriver;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, Environment, RequestContext};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Api\ReadCommand as EnomRead, CataloguePreview, Profile as EnomProfile};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\AccountGuard;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Profile as NameSiloProfile;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, AccountFacts, LiveApproval, LocalAccountEnrollment,
};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalHold;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLateRenewal, EnomLive, EnomSales};

final readonly class Accounts
{
    /** Every registrar this extension knows, by key, with the name pages show. */
    public const NAMES = ['enom' => EnomProfile::NAME, 'namesilo' => NameSiloProfile::NAME];

    public function __construct(private AccountBinding $binding) {}

    public static function displayName(string $registrar): ?string { return self::NAMES[$registrar] ?? null; }
    /** A saved row can hold any key, so each door refuses one we don't know in its own way. */
    public static function known(string $registrar): bool { return isset(self::NAMES[$registrar]); }

    /** The worker's turn for an account. A dated transfer answer added while requests are on gets its History saved here, so nobody toggles the switch. */
    public static function saveTransferHistory(Account $account): void { LiveApproval::saveTransferHistory($account); }

    /** The one reading of "may this account send": saved On and, on a Live account, an approval that still names it. */
    public static function sends(Account $account, bool $saved): bool
    {
        if (!$saved || $account->environment !== Environment::Live->value) { return $saved; }
        return \Paymenter\Extensions\Servers\Domains\Support\AccountPageReads::get(__METHOD__, (int) $account->server_id, static function () use ($account): bool {
            // An account that can't be read doesn't send. A database error is not an answer.
            try { return LiveApproval::current(AccountBindings::binding($account), AccountFacts::page()); } catch (\PDOException $error) { throw $error; } catch (\Exception) { return false; }
        });
    }
    /** Whether the saved On still stands: the account sends, or will again by itself once what stops it is gone.
     * Staff turn that off. A saved On that needs a new approval is turned on instead. */
    public static function stands(Account $account): bool
    {
        $saved = (bool) $account->getRawOriginal('processing_enabled');
        if (!$saved || $account->environment !== Environment::Live->value) { return $saved; }
        return \Paymenter\Extensions\Servers\Domains\Support\AccountPageReads::get(__METHOD__, (int) $account->server_id, static function () use ($account): bool {
            try { return LiveApproval::stands(AccountBindings::binding($account)); } catch (\PDOException $error) { throw $error; } catch (\Exception) { return true; }
        });
    }
    /** The one reading of "does this account take new sales": null when it does, or what stops registrations and transfers in.
     * Renewals and everything about domains held here need only that it sends. */
    public static function salesStop(Account $account): ?RuntimeReason
    { return !$account->processing_enabled ? RuntimeReason::ProcessingOff : ($account->sales_enabled ? null : RuntimeReason::SalesOff); }
    /** A NameSilo TEST account not made by local enrollment, so it sells only with a saved enrollment of its own. */
    public static function unenrolled(AccountBinding $b, Account $account): bool
    { return $b->registrarKey === 'namesilo' && $b->environment === Environment::Test && !LocalAccountEnrollment::enrolled($account); }
    public static function usesApiUser(string $registrar): bool { return isset(Profiles::of($registrar)?->credentialLabels['uid']); }
    public static function transferStatusAddressable(string $registrar, mixed $reference): bool
    {
        return match ($registrar) {
            'enom' => EnomRead::validOrderId($reference),
            'namesilo' => true, // The status lookup uses the sealed domain name.
            default => false,
        };
    }

    public function lateRenewalAvailable(): bool
    {
        return $this->binding->registrarKey === 'enom' ? EnomLateRenewal::available($this->binding)
            : RegistrarRegistry::lateRenewal($this->binding->registrarKey) && $this->featureAccepted('renewal');
    }

    public function featureEnabled(string $feature): bool
    {
        $b = $this->binding;
        return LiveApproval::featureEnabled($b, $feature) || Offers::enomTestDeployment($b);
    }

    /** Whether the account may use this feature: the site composes it and, on Live, its approval stands. A Live transfer also needs its dated answer. */
    public function featureAccepted(string $feature): bool
    {
        $b = $this->binding;
        return $this->featureEnabled($feature) && ($b->environment !== Environment::Live || LiveApproval::accepts($b, $feature));
    }

    /** Whether renewal invoices go out by themselves for this account: Registrar requests are on and nothing holds them. */
    public static function billsRenewals(Account $account): bool
    { return $account->processing_enabled && !self::holdsRenewalInvoices(AccountBindings::binding($account)); }
    /** billsRenewals() with the reason, read once per page. A database error is not an answer. */
    public static function renewalHold(Account $account): ?RenewalHold
    {
        return \Paymenter\Extensions\Servers\Domains\Support\AccountPageReads::get(__METHOD__, (int) $account->server_id, static function () use ($account): ?RenewalHold {
            try {
                $binding = AccountBindings::binding($account); $site = self::siteEnvironment($binding);
                return match (true) {
                    self::billsRenewals($account) => null,
                    $site !== null && $site !== $binding->environment => RenewalHold::Site,
                    default => $account->getRawOriginal('processing_enabled') ? RenewalHold::Approval : RenewalHold::Requests,
                };
            } catch (\PDOException $error) { throw $error; } catch (\Exception|\ValueError) { return RenewalHold::Unreadable; }
        });
    }

    /** Once the site names this registrar's environment, an account that can't send renewals gets no new invoice: a paid one
     * would sit with no renewal behind it. That includes an account from the other environment, which never sends. */
    public static function holdsRenewalInvoices(AccountBinding $binding): bool
    {
        return self::siteEnvironment($binding) !== null && !(new self($binding))->featureAccepted('renewal');
    }
    /** The environment this site names for the registrar, or null when it names none. */
    private static function siteEnvironment(AccountBinding $binding): ?Environment
    { return Environment::tryFrom((string) config($binding->registrarKey === 'enom' ? 'domains.enom_identity.environment' : 'domains.namesilo_account.environment')); }

    /** Built-in Enom discovery needs management acceptance. Other runtimes supply their own reader. */
    public function recordDiscoveryAccepted(): bool
    {
        return (!Offers::enomTestDeployment($this->binding) && !EnomLive::deployment($this->binding))
            || $this->featureAccepted('management');
    }

    /** A runtime with purchases enabled waits for management before refreshing holdings. */
    public function deferObservation(): bool
    {
        return !$this->featureAccepted('management') && (EnomSales::enabled($this->binding)
            || $this->featureEnabled('renewal') || $this->featureEnabled('transfer'));
    }

    public function balanceReader(AccountBindings $bindings, ?Account $refresh = null): RegistrarDriver
    {
        $balanceOnly = $refresh === null || EnomLive::enabled($this->binding, 'catalogue');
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
            && (($action === null || $action === Action::Register) && EnomSales::enabled($this->binding)
                || ($action === null || $action === Action::Transfer) && $this->featureEnabled('transfer'));
    }

    public function guardPurchase(\Closure $context): void
    {
        if ($this->binding->registrarKey === 'namesilo') { self::checkNameSiloAccount($this->binding, $context()); }
    }

    public static function checkNameSiloAccount(AccountBinding $binding, RequestContext $context): void
    {
        AccountGuard::check($binding, $context);
    }
}
