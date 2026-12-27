<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Checkout;

use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestDeadlineReached};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PricingRules};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget, CallReservations, IdentityRefused};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    AcquisitionOffers, CheckoutEligibility, EligibilityUnconfirmed, RegistryInputs,
};

/** Exact class/message pairs only. Never return exception text, arguments or previous causes. */
final class CartHandoffFailure
{
    /** A bare DomainException carries no sentence: the storefront raises one for an invalid action or term. */
    private const BARE = '';
    private const MESSAGES = [
        \DomainException::class => [
            self::BARE => 'invalid_action_or_term',
            AcquisitionOffers::OFFER_UNAVAILABLE => 'offer_unavailable',
            RegistryInputs::UNSUPPORTED => 'registry_details_unsupported',
            PricingRules::ACCOUNT_REQUIRED => 'bound_account_required',
            PricingRules::DEFAULT_INVALID => 'default_pricing_rule_invalid',
            NativeCatalogue::SLUG_COLLISION => 'product_slug_collision',
            NativeCatalogue::DUPLICATE_PRODUCT => 'duplicate_domain_product',
            NativeCatalogue::IDENTITY_CHANGED => 'product_identity_changed',
            NativeCatalogue::PRODUCT_MAPPING_INVALID => 'product_mapping_invalid',
            NativeCatalogue::PLAN_MAPPING_INVALID => 'plan_mapping_invalid',
            CartAdmission::LINE_INVALID => 'domain_line_invalid',
            CartAdmission::NAME_MISSING => 'domain_name_missing',
            CartAdmission::ALREADY_IN_CART => 'domain_already_in_cart',
            CartAdmission::REGISTRAR_CHANGED => 'registrar_changed',
            CheckoutEligibility::ACTION_UNAVAILABLE => 'eligibility_action_unavailable',
            CheckoutEligibility::ACCOUNT_CHANGED => 'eligibility_account_changed',
            AccountBindings::SERVER_OFF => 'domains_server_unavailable',
            AccountBindings::BINDING_MISMATCH => 'registrar_binding_mismatch',
            AccountBindings::CONFIGURATION_UNVERIFIED => 'registrar_configuration_unverified',
            AccountBindings::ENCRYPTION_REQUIRED => 'encrypted_settings_required',
            AccountReadBudget::BINDING_CHANGED => 'read_budget_binding_changed',
            CheckoutEligibility::TRANSFERS_UNCONFIGURED => 'transfer_eligibility_unconfigured',
            TransferPrecheck::ENDING_REFUSED => 'transfer_ending_unaccepted',
            TransferPrecheck::LOCK_POLICY_INVALID => 'transfer_lock_policy_invalid',
            TransferPrecheck::CHECK_EXPIRED => 'transfer_check_expired',
            \Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation::INVALID_STATE => 'catalogue_activation_state_invalid',
            \Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation::INVALID_CONTRACT => 'catalogue_contract_invalid',
            \Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation::INVALID_INTENT => 'initialization_intent_invalid',
            FreshInstallation::MESSAGE => 'catalogue_activation_required',
        ],
        RuntimeIneligible::class => [RuntimeIneligible::PROCESSING_DISABLED => 'processing_disabled'],
        ReadDeferred::class => [AccountReadBudget::UNAVAILABLE => 'account_read_budget_unavailable', CallReservations::SHARE_USED => 'daily_share_used'],
        EnomSendRefused::class => [EnomSendRefused::MESSAGE => 'test_call_limit'],
        IdentityRefused::class => [
            IdentityRefused::CREDENTIALS_REFUSED => 'identity_credentials_refused',
            IdentityRefused::UNAVAILABLE => 'identity_unavailable',
            IdentityRefused::ENVIRONMENT_REFUSED => 'identity_environment_refused',
            IdentityRefused::ACCOUNT_CHANGED => 'identity_account_changed',
            IdentityRefused::NAMESILO_UNAVAILABLE => 'namesilo_identity_unavailable',
        ],
        WriteHeld::class => [WriteHeld::MESSAGE => 'write_held'],
        \LogicException::class => [CheckoutEligibility::CART_LOCKED => 'eligibility_cart_locked'],
        RequestDeadlineReached::class => [RequestContext::DEADLINE_REACHED => 'request_deadline_reached'],
        \RuntimeException::class => [
            RegistrarRegistry::READER_UNAVAILABLE => 'registrar_reader_unavailable',
            RequestBudget::EXHAUSTED => 'request_budget_exhausted',
        ],
    ];
    /** Saved catalogue state that requires staff attention. */
    public const PERSISTENT = ['catalogue_activation_state_invalid', 'catalogue_contract_invalid', 'initialization_intent_invalid',
        'catalogue_activation_required'];

    /** Closed context only. Unknown messages, nested exceptions and names never enter logs. */
    public static function context(\Throwable $error,string $phase): array
    {
        if(!in_array($phase,['cart_handoff','checkout_check','search'],true)){throw new \InvalidArgumentException('Unknown read phase.');}
        $key=self::key($error);
        return ['exception_class'=>$error::class,'exception_message_key'=>$key,'phase'=>$phase,
            'cause'=>$error instanceof WriteHeld?$error->reason:($error instanceof ReadDeferred?'read_deferred':$key),
            'disposition'=>$error instanceof ReadDeferred||$error instanceof EnomSendRefused?'deferred':'refused',
            ...($error instanceof EligibilityUnconfirmed&&$error->registrarCode!==null?['registrar_code'=>$error->registrarCode]:[])];
    }
    public static function key(\Throwable $error): string
    {
        return $error instanceof EligibilityUnconfirmed?'eligibility_unconfirmed':(self::MESSAGES[$error::class][$error->getMessage()] ?? 'unclassified');
    }
}
