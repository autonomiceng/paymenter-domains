<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\NativeActivationInformation;

use Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
use Paymenter\Extensions\Servers\Domains\Services\AcquisitionRetirement;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementSequence;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ManagementProfiles;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationInvariants;

// Tables, properties, mail templates, session and checkout fields also use the extension prefix.
$other = explode(' ', implode(' ', [
    'accounts business_choices complimentary_accounts dns_templates domains enom_live_calls events native_intents',
    'obligation_alerts observation_work operation_attempts operation_evidence operation_steps operations prices',
    'public_read_pool read_budgets runtime_turns sales_policies tlds user_deletions',
    'credit_removed dispute_credit_applied domain_departed domain_expired domain_expiring domain_order_refunded',
    'transfer_code_ transfer_code_paid transfer_code_reminder pre_cancel_note_id',
    'check check_notice confirm credited_minor failed_form notice offer_rows offers price quote quoted_total refused',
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

// Each reader takes the map that contains its field. A stored null can still reserve a key.
$readers = [
    'new_account_review' => [NewAccountLimits::class, 'decision'],
    'renewal_replacement' => [RenewalReplacements::class, 'decision'],
    'unpaid_retirement.notice' => [AcquisitionRetirement::class, 'notice'],
    'management.sequence' => [ManagementSequence::class, 'plan'],
    'management.sequence_index' => [ManagementSequence::class, 'index'],
    'management.sequence_parent' => [ManagementSequence::class, 'parentKey'],
    'management.intent' => [ManagementSequence::class, 'intent'],
    'management.prerequisite' => [ManagementSequence::class, 'prerequisite'],
    'management.input.profile_operation' => [ManagementProfiles::class, 'profileKey'],
];
same([], array_keys(array_filter($readers, static fn($reader)=>!is_callable($reader))), 'All decision fields have readers');
foreach ($readers as $path=>$read) {
    expect(isset(OperationInvariants::POLICY_KEYS[$path]), 'Unregistered policy field '.$path);
    $parts = explode('.', $path); $key = end($parts);
    same(null, $read([]), 'Missing '.$path);
    same(null, $read([$key=>null]), 'Null '.$path);
}
same(false, RenewalReplacements::recorded([]), 'Missing authority allows replacement review');
same(true, RenewalReplacements::recorded(['renewal_replacement'=>null]), 'Null authority cannot be replaced');
same(false, RenewalReplacements::retained(['renewal_replacement'=>null], ['renewal_replacement'=>[]]), 'Null authority cannot become a record');
same(false, ManagementSequence::linked([]), 'Standalone changes have no links');
foreach (['sequence','sequence_parent','prerequisite'] as $link) {
    same(true, ManagementSequence::linked([$link=>null]), 'Even a null link blocks staff failure');
}
$prior = ['retained'=>1];
$review = ['total_minor'=>125,'limit_minor'=>null,'required'=>true];
$decision = NewAccountLimits::withDecision($prior, $review);
same($prior + ['new_account_review'=>$review], $decision, 'Keep unrelated evidence and an unavailable limit');
same($review, NewAccountLimits::decision($decision), 'Review remains required');
$replacement = ['actor_id'=>null,'operation_key'=>'renew','generation'=>1,'expiry'=>'2026-11-01','at'=>'2026-10-01T00:00:00+00:00'];
$saved = RenewalReplacements::withDecision($prior, $replacement);
same($prior + ['renewal_replacement'=>$replacement], $saved, 'Retain the system decision without an actor');
same($replacement, RenewalReplacements::decision($saved), 'Read the replacement record');
$notice = ['why'=>'unavailable'];
$audit = AcquisitionRetirement::withNotice($prior, $notice);
same($prior + ['notice'=>$notice], $audit, 'Keep the retirement audit');
same($notice, AcquisitionRetirement::notice($audit), 'Read the saved notice');
$management = ['input'=>['requested'=>1]];
same($management['input'], ManagementSequence::replayInput($management), 'Replay uses input when intent is missing');
same($management['input'], ManagementSequence::replayInput($management + ['intent'=>null]), 'Replay also falls back on null intent');
$plan = ['steps'=>[['key'=>'last']]];
$last = ManagementSequence::step($management, ['delta'=>2], 1, 'last', $plan);
same(['input'=>['delta'=>2],'sequence_index'=>1,'sequence'=>$plan,'intent'=>$management['input']], $last, 'Only the final delta carries the plan');
same($plan, ManagementSequence::plan($last), 'Read the frozen plan');
same($management['input'], ManagementSequence::intent($last), 'Read the original input');
$first = ManagementSequence::step($management, ['delta'=>1], 0, 'last', null);
same(['input'=>['delta'=>1],'sequence_index'=>0,'sequence_parent'=>'last'], $first, 'Child keeps only the parent link');
same([0,'last'], [ManagementSequence::index($first), ManagementSequence::parentKey($first)], 'Index zero is a real step');
$prerequisite = ['key'=>'stage','action'=>'contact_profile','input'=>[]];
$linked = ManagementSequence::withPrerequisite($management, $prerequisite);
same($management + ['prerequisite'=>$prerequisite], $linked, 'Retain the contact input beside its prerequisite');
same($prerequisite, ManagementSequence::prerequisite($linked), 'Read the approved prerequisite');
$input = ManagementProfiles::withProfileKey($prior, 'stage');
same($prior + ['profile_operation'=>'stage'], $input, 'Keep the frozen profile operation with the input');
same('stage', ManagementProfiles::profileKey($input), 'Read the frozen profile operation');
same($prior, ManagementProfiles::withoutProfileKey($input), 'Profile evidence covers the original input');
echo "settings, policy and alert ownership checked\n";
