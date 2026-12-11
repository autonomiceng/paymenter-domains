<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';

// Tables, properties, mail templates, session and checkout fields also use the extension prefix.
$other = explode(' ', implode(' ', [
    'accounts business_choices complimentary_accounts dns_templates domains enom_live_calls events native_intents',
    'obligation_alerts observation_work operation_attempts operation_evidence operation_steps operations prices',
    'public_read_pool read_budgets runtime_turns sales_policies tlds user_deletions',
    'credit_removed dispute_credit_applied domain_departed domain_expired domain_expiring domain_order_refunded',
    'transfer_code_ transfer_code_paid transfer_code_reminder pre_cancel_note_id',
    'check check_notice confirm credited_minor failed_form notice offer_rows offers price quote quoted_total',
    'server_unavailable status unattributed_minor',
]));

function alertWrites(string $source): int
{
    $write = '->\s*(?:insert\w*|update\w*|upsert|delete|increment|decrement|truncate)\s*\(';
    preg_match_all('~(?:(\$\w+)\s*=\s*)?(?:\w+::|->)table\s*\(\s*["\']domains_obligation_alerts(?: as \w+)?["\']\s*\)[^;]*~i', $source, $queries, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    $writes = 0;
    foreach ($queries as $query) {
        $writes += preg_match("~$write~i", $query[0][0]);
        if (isset($query[1])) {
            $after = substr($source, $query[0][1] + strlen($query[0][0]));
            $body = preg_split('~\n    (?:public|private|protected) ~', $after, 2)[0];
            $writes += preg_match_all('~'.preg_quote($query[1][0], '~').'\s*(?:->\w+\([^;]*?\)\s*)*'.$write.'~i', $body);
        }
    }
    return $writes;
}

$root = dirname(__DIR__).'/Domains/';
$found = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
    if ($file->getExtension() !== 'php') { continue; }
    $path = substr($file->getPathname(), strlen($root));
    $source = file_get_contents($file->getPathname());
    if ($path !== 'Staff/Settings/SettingsInventory.php') {
        preg_match_all('~["\']domains_([a-z0-9_]+)(?:\.%|\.\w+\.%)?["\']~i', str_replace('!_', '_', $source), $matches);
        foreach (array_diff($matches[1], $other) as $key) { $found[$path][] = $key; }
    }
    if ($path !== 'Services/ObligationAlerts.php' && ($writes = alertWrites($source))) {
        $found[$path][] = "alert writes $writes";
    }
}
ksort($found);
$expected = [
    'Admin/Support/PricingEditorNotice.php' => ['tld_id'],
    'Catalogue/CatalogueActivation.php' => ['catalogue_activation'],
    'Catalogue/Projection.php' => ['tld_id', 'catalogue', 'tld_id', 'action', 'registrar'],
    'Console/TestConfigure.php' => ['credentials'],
    'Data/CatalogueFreshness.php' => ['price_freshness_hours'],
    'Domains.php' => ['setup_note'],
    'Holding/Adoption/AdoptionMapping.php' => ['action', 'catalogue', 'tld_id', 'action', 'registrar', 'issue_days', 'due_days'],
    'Installation/Verification.php' => ['schema_verified'],
    'Management/Changes/DomainManagement.php' => ['dns_tools'],
    'Management/Changes/ManagementPrivacy.php' => ['privacy_price'],
    'Money/Returns/DisputeRecoveries.php' => ['alert writes 3'],
    'Money/Returns/RefundRepairs.php' => ['alert writes 1'],
    'Registrars/Dispatch/Accounts.php' => ['dns_tools', 'dns_tools'],
    'Registrars/Enom/Accounts/EnomBillZones.php' => ['enom_bill_zone'],
    'Registration/Checkout/NewAccountLimits.php' => ['new_account_limits'],
    'Renewal/BillingCalendar.php' => ['issue_days', 'due_days'],
    'Renewal/Cycle/RenewalBillingSettings.php' => ['billing_enabled', 'manual_renewals_enabled', 'issue_days', 'due_days'],
    'Renewal/Cycle/RenewalOwnership.php' => ['alert writes 1'],
    'Renewal/Execution/RenewalExecution.php' => ['alert writes 1'],
    'Renewal/Reminders/NoticeReviews.php' => ['alert writes 2'],
    'Renewal/Reminders/Reminders.php' => ['alert writes 1'],
    'Renewal/Reminders/RenewalReminders.php' => ['billing_enabled'],
    'Services/AccountBindings.php' => ['credentials', 'verified_credentials', 'setup_note'],
    'Services/AcquisitionPaymentReviews.php' => ['alert writes 1'],
    'Services/AcquisitionRetirement.php' => ['alert writes 2'],
    'Services/BalanceForecast.php' => ['issue_days', 'due_days'],
    'Services/DnsResolverSettings.php' => ['dns_resolver'],
    'Services/DomainBilling.php' => ['manual_renewals_enabled', 'billing_enabled'],
    'Services/EnomLateRenewal.php' => ['enom_test_late_renewal'],
    'Services/EnomLiveActivation.php' => ['namesilo_transfer'],
    'Services/EnomTestManagement.php' => ['enom_test_management'],
    'Services/EnomTestRenewal.php' => ['enom_test_renewal'],
    'Services/EnomTestTransfer.php' => ['enom_test_transfer'],
    'Services/FundsWaits.php' => ['alert writes 2'],
    'Services/HistoryAcceptances.php' => ['history_acceptance'],
    'Services/HoldingDeparture.php' => ['alert writes 1'],
    'Services/HoldingLocks.php' => ['credentials', 'verified_credentials', 'dns_tools'],
    'Services/HoldingNativeIdentity.php' => ['action', 'tld_id', 'catalogue', 'registrar', 'action', 'tld_id', 'catalogue', 'tld_id', 'action', 'registrar'],
    'Services/LiveActivation.php' => ['live_activation'],
    'Services/LocalAccountEnrollment.php' => ['local_account_enrollment'],
    'Services/NameSiloFeatureSettings.php' => ['namesilo_', 'namesilo_', 'namesilo_'],
    'Services/NameSiloSandbox.php' => ['namesilo_sandbox_enrollment'],
    'Services/NativeActivationInformation.php' => ['action', 'activation_information_initialized', 'activation_information_upgraded'],
    'Services/NativeCatalogue.php' => ['catalogue', 'tld_id', 'action', 'registrar', 'tld_id', 'tld_id', 'action', 'catalogue', 'registrar', 'tld_id', 'tld_id'],
    'Services/NativeDomainGuard.php' => ['catalogue'],
    'Services/NativeIdentity.php' => ['catalogue', 'tld_id', 'action', 'registrar'],
    'Services/OwnedDomains.php' => ['privacy_price'],
    'Services/StaffSettingsReview.php' => ['staff_settings_audit', 'reminder_audit'],
    'Services/UnpaidHoldSetting.php' => ['unpaid_hold_minutes'],
    'Staff/Holdings/DomainDecisions.php' => ['dns_tools'],
    'Storefront/Search/SuggestedEndings.php' => ['suggested_endings'],
    'Transfer/Input/TransferPrecheck.php' => ['transfer_endings', 'transfer_creation_lock_days', 'transfer_previous_lock_days', 'transfer_creation_lock_days', 'transfer_previous_lock_days'],
];
same($expected, $found, 'Settings keys belong in SettingsInventory and only ObligationAlerts writes alerts');
echo "settings and alert ownership checked\n";
