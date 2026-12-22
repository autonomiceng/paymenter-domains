<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Settings;

use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;

/** Stored keys and defaults. Owners validate values and decide what an absent provider receipt permits. */
final class SettingsInventory
{
    public const SCHEMA_VERIFIED = 'domains_schema_verified';
    public const CATALOGUE_ACTIVATION = 'domains_catalogue_activation';
    public const NEW_ACCOUNT_LIMITS = 'domains_new_account_limits';
    public const SUGGESTED_ENDINGS = 'domains_suggested_endings';
    public const DNS_RESOLVER = 'domains_dns_resolver';

    public const PRICING_RULE = 'pricing_rule';
    public const CARD_FEE = 'card_fee';
    public const SITE_DNS_TEMPLATE = 'site_dns_template';
    public const DNS_TEMPLATE_REVISION = 'dns_template_revision';

    public const SETUP_NOTE = 'domains_setup_note';
    public const STAFF_AUDIT = 'domains_staff_settings_audit';
    public const REMINDER_AUDIT = 'domains_reminder_audit';
    public const CREDENTIALS = 'domains_credentials';
    public const VERIFIED_CREDENTIALS = 'domains_verified_credentials';
    public const LOCAL_ENROLLMENT = 'domains_local_account_enrollment';
    public const SANDBOX_ENROLLMENT = 'domains_namesilo_sandbox_enrollment';
    public const LIVE_ACTIVATION = 'domains_live_activation';
    public const BILL_ZONE = 'domains_enom_bill_zone';
    public const BILLING_ENABLED = 'domains_billing_enabled';
    public const MANUAL_RENEWALS = 'domains_manual_renewals_enabled';
    public const ISSUE_DAYS = 'domains_issue_days';
    public const DUE_DAYS = 'domains_due_days';
    public const CALENDAR = [self::ISSUE_DAYS, self::DUE_DAYS];
    public const UNPAID_HOLD = 'domains_unpaid_hold_minutes';
    public const PRIVACY_PRICE = 'domains_privacy_price';
    public const DNS_TOOLS = 'domains_dns_tools';
    public const PRICE_FRESHNESS = 'domains_price_freshness_hours';
    public const TRANSFER_ENDINGS = 'domains_transfer_endings';
    public const CREATION_LOCK = 'domains_transfer_creation_lock_days';
    public const PREVIOUS_LOCK = 'domains_transfer_previous_lock_days';
    public const TRANSFER_LOCKS = [self::CREATION_LOCK, self::PREVIOUS_LOCK];

    public const HISTORY = 'domains_history_acceptance';
    public const HISTORY_RENEWAL = self::HISTORY.'_renewal';
    public const HISTORY_TRANSFER = self::HISTORY.'_transfer';
    public const ENOM_TRANSFER = 'domains_enom_test_transfer';
    public const ENOM_RENEWAL = 'domains_enom_test_renewal';
    public const ENOM_MANAGEMENT = 'domains_enom_test_management';
    public const ENOM_LATE_RENEWAL = 'domains_enom_test_late_renewal';
    private const NAMESILO = 'domains_namesilo_';
    public const NAMESILO_FEATURES = ['renewal', 'management', 'transfer'];

    public const CATALOGUE = 'domains_catalogue';
    public const TLD_ID = 'domains_tld_id';
    public const ACTION = 'domains_action';
    public const REGISTRAR = 'domains_registrar';
    public const MARKERS = [self::CATALOGUE, self::TLD_ID, self::ACTION, self::REGISTRAR];
    public const INITIALIZED = 'domains_activation_information_initialized';
    public const UPGRADED = 'domains_activation_information_upgraded';

    // Each row gives the owner class name, logical type and missing value. A null default leaves the choice unset.
    public const SITE = [
        self::SCHEMA_VERIFIED => ['owner'=>'Verification', 'type'=>'json', 'default'=>null],
        self::CATALOGUE_ACTIVATION => ['owner'=>'CatalogueActivation', 'type'=>'encrypted-json', 'default'=>['state'=>'absent', 'generation'=>0]],
        self::NEW_ACCOUNT_LIMITS => ['owner'=>'NewAccountLimits', 'type'=>'json', 'default'=>['age_days'=>60, 'limit_minor'=>2000]],
        self::SUGGESTED_ENDINGS => ['owner'=>'SuggestedEndings', 'type'=>'json', 'default'=>['com','net','org','co','io','ai','app','dev','us','info','biz','xyz']],
        self::DNS_RESOLVER => ['owner'=>'DnsResolverSettings', 'type'=>'encrypted-json', 'default'=>null],
    ];
    public const BUSINESS = [
        self::PRICING_RULE => ['owner'=>'PricingRules', 'type'=>'json', 'default'=>[...PricingRule::DEFAULT, 'mode'=>'markup_fee_percent', 'markup'=>'8.00', 'round_up'=>'ending_99']],
        self::CARD_FEE => ['owner'=>'CardFee', 'type'=>'json', 'default'=>['percent'=>'2.90', 'fixed'=>'0.30']],
        self::SITE_DNS_TEMPLATE => ['owner'=>'SiteDnsDefault', 'type'=>'id-string', 'default'=>null],
        self::DNS_TEMPLATE_REVISION => ['owner'=>'DnsTemplateWrites', 'type'=>'integer-string', 'default'=>0],
    ];
    public const SERVER = [
        self::SETUP_NOTE => ['owner'=>'Domains', 'type'=>'placeholder', 'default'=>null, 'fresh'=>true],
        self::STAFF_AUDIT => ['owner'=>'StaffSettingsReview', 'type'=>'json', 'default'=>null, 'fresh'=>true],
        self::CREDENTIALS => ['owner'=>'AccountBindings', 'type'=>'encrypted-json', 'default'=>null],
        self::VERIFIED_CREDENTIALS => ['owner'=>'AccountBindings', 'type'=>'encrypted-digest', 'default'=>null],
        self::LOCAL_ENROLLMENT => ['owner'=>'LocalAccountEnrollment', 'type'=>'encrypted-json', 'default'=>null],
        self::SANDBOX_ENROLLMENT => ['owner'=>'NameSiloSandbox', 'type'=>'encrypted-json', 'default'=>null],
        self::LIVE_ACTIVATION => ['owner'=>'LiveActivation', 'type'=>'encrypted-json', 'default'=>null],
        self::BILL_ZONE => ['owner'=>'EnomBillZones', 'type'=>'encrypted-json', 'default'=>['counts'=>[], 'orders'=>[]]],
        self::BILLING_ENABLED => ['owner'=>'RenewalBillingSettings', 'type'=>'boolean', 'default'=>false],
        self::MANUAL_RENEWALS => ['owner'=>'RenewalBillingSettings', 'type'=>'boolean', 'default'=>false],
        self::ISSUE_DAYS => ['owner'=>'RenewalBillingSettings', 'type'=>'integer', 'default'=>21],
        self::DUE_DAYS => ['owner'=>'RenewalBillingSettings', 'type'=>'integer', 'default'=>7],
        self::UNPAID_HOLD => ['owner'=>'UnpaidHoldSetting', 'type'=>'integer', 'default'=>60],
        self::PRIVACY_PRICE => ['owner'=>'ManagementPrivacy', 'type'=>'decimal-string', 'default'=>null],
        self::DNS_TOOLS => ['owner'=>'Accounts', 'type'=>'boolean', 'default'=>false],
        self::PRICE_FRESHNESS => ['owner'=>'CatalogueFreshness', 'type'=>'integer', 'default'=>48],
        self::TRANSFER_ENDINGS => ['owner'=>'TransferPrecheck', 'type'=>'csv', 'default'=>null],
        self::CREATION_LOCK => ['owner'=>'TransferPrecheck', 'type'=>'integer', 'default'=>60],
        self::PREVIOUS_LOCK => ['owner'=>'TransferPrecheck', 'type'=>'integer', 'default'=>60],
    ];
    private const PRODUCT = [
        self::CATALOGUE => ['owner'=>'Projection', 'type'=>'string', 'default'=>null],
        self::TLD_ID => ['owner'=>'Projection', 'type'=>'id-string', 'default'=>null],
        self::ACTION => ['owner'=>'Projection', 'type'=>'string', 'default'=>null],
        self::REGISTRAR => ['owner'=>'Projection', 'type'=>'string', 'default'=>null],
        self::INITIALIZED => ['owner'=>'NativeActivationInformation', 'type'=>'string', 'default'=>null],
        self::UPGRADED => ['owner'=>'NativeActivationInformation', 'type'=>'string', 'default'=>null],
    ];

    /** Exact exceptions only. Unknown keys and suffixed audit rows still prevent fresh enrollment. */
    public static function freshServerKeys(): array
    {
        return array_keys(array_filter(self::SERVER, static fn(array $row) => $row['fresh'] ?? false));
    }

    public static function namesilo(string $feature): string
    {
        return self::NAMESILO.$feature;
    }

    private static function accountKeys(): array
    {
        $keys = [
            self::STAFF_AUDIT.'.*' => ['owner'=>'StaffSettingsReview', 'type'=>'json', 'default'=>null],
            self::REMINDER_AUDIT.'.*' => ['owner'=>'StaffSettingsReview', 'type'=>'json', 'default'=>null],
        ];
        foreach ([self::HISTORY, self::HISTORY_RENEWAL, self::HISTORY_TRANSFER] as $key) {
            $keys[$key] = ['owner'=>'HistoryAcceptances', 'type'=>'encrypted-json', 'default'=>null];
        }
        foreach (self::NAMESILO_FEATURES as $feature) {
            $keys[self::namesilo($feature)] = ['owner'=>'NameSiloFeatureSettings', 'type'=>'encrypted-json', 'default'=>null];
        }
        foreach ([self::ENOM_TRANSFER=>'Accounts', self::ENOM_RENEWAL=>'Accounts',
            self::ENOM_MANAGEMENT=>'EnomTestManagement', self::ENOM_LATE_RENEWAL=>'EnomLateRenewal'] as $key=>$owner) {
            $keys[$key] = $keys[str_replace('_test_', '_live_', $key)] = ['owner'=>$owner, 'type'=>'encrypted-json', 'default'=>null];
        }
        return $keys;
    }

    /** @return array<string, array{scope:string, owner:string, type:string, default:mixed, fresh?:bool}> */
    public static function entries(): array
    {
        $entries = [];
        foreach (['global'=>self::SITE, 'business'=>self::BUSINESS, 'server'=>self::SERVER,
            'account'=>self::accountKeys(), 'product'=>self::PRODUCT] as $scope=>$rows) {
            foreach ($rows as $key=>$row) {
                $entries[$key] = ['scope'=>$scope] + $row;
            }
        }
        return $entries;
    }
}
