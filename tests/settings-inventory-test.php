<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Services\NativeActivationInformation;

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
        // Match PHP string literals. A saved Blade program is one string, checked separately below.
        foreach (token_get_all($source) as $token) {
            if ($token[0] !== T_CONSTANT_ENCAPSED_STRING) { continue; }
            $literal = str_replace('!_', '_', substr($token[1], 1, -1));
            if (preg_match('~^domains_([a-z0-9_]+)(?:\.%|\.\w+\.%)?$~i', $literal, $match)
                && !in_array($match[1], $other, true)) { $found[$path][] = $match[1]; }
        }
    }
    if ($path !== 'Services/ObligationAlerts.php' && ($writes = alertWrites($source))) {
        $found[$path][] = "alert writes $writes";
    }
}
ksort($found);
same([], $found, 'Settings keys belong in SettingsInventory and only ObligationAlerts writes alerts');
expect(str_contains(NativeActivationInformation::TEXT, "->where('key', '".SettingsInventory::ACTION."')"),
    'The stored activation program must look up the product action key');
echo "settings and alert ownership checked\n";
