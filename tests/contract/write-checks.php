<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Data\{Action, AttemptEvidence, Query, SendState};
use Paymenter\Extensions\Servers\Domains\Operations\ExecutionRecord;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\RegistrarRequest;

$correlate = static function (string $label) use ($wire, $get): void {
    if ($wire->remaining() < 6) { $wire->check($label.'_charge_correlation', 'skipped_budget'); return; }
    $get(RegistrarRequest::listOrders(gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() + 86400)));
    $orders = $wire->latest('listOrders')['order'] ?? [];
    if (is_array($orders) && !array_is_list($orders)) { $orders = [$orders]; }
    $orders = is_array($orders) ? $orders : [];
    // Newest five headers only; broad date range avoids assuming the provider timezone.
    usort($orders, static fn ($a, $b) => strcmp((string) ($b['order_date'] ?? ''), (string) ($a['order_date'] ?? ''))
        ?: (strlen((string) ($b['order_number'] ?? '')) <=> strlen((string) ($a['order_number'] ?? '')))
        ?: strcmp((string) ($b['order_number'] ?? ''), (string) ($a['order_number'] ?? '')));
    $matches = 0; $chargeShape = false; $timeShape = false;
    foreach (array_slice($orders, 0, 5) as $row) {
        $id = $row['order_number'] ?? null;
        if (!is_string($id) && !is_int($id)) { continue; }
        try { $detail = $get(RegistrarRequest::orderDetails((string) $id)); } catch (Throwable) { continue; }
        $items = $detail?->value('order_details', []) ?? [];
        if (is_array($items) && !array_is_list($items)) { $items = [$items]; }
        foreach ($items as $item) {
            if (preg_match('/^'.preg_quote($wire->domain, '/').' - (?i:'.preg_quote($label, '/').')$/D', $item['description'] ?? '') !== 1) { continue; }
            $matches++;
            $chargeShape = ($item['years_qty'] ?? null) === '1' && ($item['status'] ?? null) === 'Processed'
                && is_string($item['subtotal'] ?? null) && !array_key_exists('credited_amount', $item) && !array_key_exists('credited_date', $item);
            $timeShape = is_string($detail?->value('order_date'))
                && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $detail->value('order_date')) === 1;
        }
    }
    $wire->check('unique_'.$label.'_history_row', $matches === 1);
    $wire->check($label === 'registration' ? 'charge_evidence_shape_matches' : 'renewal_charge_evidence_shape_matches', $matches === 1 && $chargeShape && $timeShape);
    if ($matches !== 1 || !$chargeShape || !$timeShape) { $wire->mismatch('orderDetails', $label.'_charge_correlation'); }
};
$correlate('registration');
// Real reconciliation deliberately keeps timezone/lag/retention acceptance unset: a single
// observation cannot establish all-pages history or justify production financial completion.
$driver = new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Driver($reader, ['renew'], $clock);
$attempt = new AttemptEvidence($binding, new Query($wire->domain, Action::Register, 1), 'contract-registration', 1,
    ExecutionRecord::Recorded, SendState::Sent, $started, new DateTimeImmutable('now', new DateTimeZone('UTC')));
$historyContext = new \Paymenter\Extensions\Servers\Domains\Data\RequestContext($binding,
    \Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background, $clock->now()->modify('+240 seconds'),
    new \Paymenter\Extensions\Servers\Domains\Data\RequestBudget(8), $clock);
$evidence = $driver->reconcile($attempt, $historyContext)->result()->evidence();
$wire->check('production_history_complete_without_acceptance', $evidence->historyComplete);
$wire->check('production_charge_candidate_count', count($evidence->candidates));

if ($wire->remaining() >= 2) {
$raw('changeNameServers', ['domain' => $wire->domain, 'ns1' => 'NS1.NAMESILO.COM', 'ns2' => 'NS2.NAMESILO.COM']);
$get(RegistrarRequest::domainInfo($wire->domain));
$ns = $wire->latest('getDomainInfo')['nameservers'] ?? [];
if (is_array($ns) && !array_is_list($ns)) { $ns = [$ns]; }
$hosts = array_map(static fn ($r) => strtolower($r['nameserver'] ?? ''), is_array($ns) ? $ns : []); sort($hosts);
$wire->check('nameservers_readback', $hosts === ['ns1.namesilo.com', 'ns2.namesilo.com']);
} else { $wire->check('nameservers_readback', 'skipped_budget'); }
foreach (['domainUnlock' => 'No', 'domainLock' => 'Yes'] as $command => $flag) {
    if ($wire->remaining() < 2) { $wire->check($command.'_readback', 'skipped_budget'); continue; }
    $raw($command, ['domain' => $wire->domain]); $info = $get(RegistrarRequest::domainInfo($wire->domain));
    $wire->check($command.'_readback', $info?->value('locked') === $flag);
}
if ($wire->remaining() >= 3) {
foreach ([1, 2] as $i) {
    $raw('removeAutoRenewal', ['domain' => $wire->domain]);
    $code = (int) ($wire->latest('removeAutoRenewal')['code'] ?? 0);
    $wire->check('remove_auto_renew_code_'.$i, $code);
    $wire->check('remove_auto_renew_code_expected_'.$i, in_array($code, [250, 251, 300], true));
}
$info = $get(RegistrarRequest::domainInfo($wire->domain)); $wire->check('remove_auto_renew_readback', $info?->value('auto_renew') === 'No');
} else { $wire->check('remove_auto_renew_readback', 'skipped_budget'); }
if ($wire->remaining() >= 4) {
$raw('dnsAddRecord', ['domain' => $wire->domain, 'rrtype' => 'TXT', 'rrhost' => '_contract', 'rrvalue' => 'synthetic-contract', 'rrttl' => 3600]);
$id = $wire->latest('dnsAddRecord')['record_id'] ?? null;
$raw('dnsListRecords', ['domain' => $wire->domain]);
$records = $wire->latest('dnsListRecords')['resource_record'] ?? [];
if (is_array($records) && !array_is_list($records)) { $records = [$records]; }
$found = array_filter(is_array($records) ? $records : [], static fn ($r) => (string) ($r['record_id'] ?? '') === (string) $id
    && ($r['type'] ?? '') === 'TXT' && ($r['value'] ?? '') === 'synthetic-contract');
$wire->check('txt_readback', $id !== null && count($found) === 1);
if ($id !== null) {
    $raw('dnsDeleteRecord', ['domain' => $wire->domain, 'rrid' => (string) $id]);
    $raw('dnsListRecords', ['domain' => $wire->domain]);
    $reply = $wire->latest('dnsListRecords'); $records = $reply['resource_record'] ?? null;
    if (is_array($records) && !array_is_list($records)) { $records = [$records]; }
    $wire->check('txt_deleted', in_array($reply['code'] ?? null, [300, '300'], true) && is_array($records)
        && !array_filter($records, static fn ($r) => (string) ($r['record_id'] ?? '') === (string) $id));
}
} else { $wire->check('txt_sequence', 'skipped_budget'); }
// Diagnostic purchase routing is confined to this runner, with same-invocation Unknown reconciliation.
\OteContract\RenewalProbe::run($wire, $reader, $binding, $clock);
if ($wire->attempted('renewDomain')) { $correlate('renewal'); }
