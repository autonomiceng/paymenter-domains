<?php
// Enom 444f31c reservation/provider-disposition safety; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureEnding = 'example.com';
require __DIR__.'/Support/operation-fixture.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, OperationSchema};
use Paymenter\Extensions\Servers\Domains\Services\{DomainReservations, Refunds};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
// The synthetic catalogue explicitly supports the reserved compound ending example.com.
$op = $new(reservedFixtureName('unsent.example.com')); [$claimed] = $claims->claim($op->id); $held = $claims->finish($claimed);
same('held', $held->state, 'Completed unsealed worker held');
same('pre_send_interrupted', $held->safe_code, 'Completed unsealed worker retains the expected refusal');
$result = OperationTerminalProof::encode($claims, $op->id); same('rejected', $result->state, 'Normalized definitely-unsent terminal proof');
$terminal = OperationAttempts::evidence((int)$result->id, null, 'terminal');
same('definitely_unsent', $terminal['outcome'] ?? null, 'Terminal proof belongs to the operation ledger');
same($result->operation_key, $terminal['evidence']['operation_key'], 'Terminal proof identifies the retained operation');
commerceReject(fn()=>DomainReservations::releaseTerminal($result->domain->domain));
$audit = DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $result->id, 'kind' => 'terminal'])->whereNull('attempt_id');
$audit->update(['source' => 'reply']);
try { commerceReject(fn () => (new Refunds($clock))->creditRejected($result->id)); }
finally { $audit->update(['source' => 'local']); }
expect((new Refunds($clock))->creditRejected($result->id)!==null,'Exact unsent account credit commits through engine');
DomainReservations::releaseTerminal($result->domain->domain); same(null, $result->domain->fresh()->reservation_name, 'Reservation service releases proven unsent only after credit');
foreach (['sealed', 'expired'] as $mode) {
    $op = $new(reservedFixtureName($mode.'.example.com'));
    if ($mode === 'sealed') { $op = $engine->execute($op->id); }
    else { [$claimed] = $claims->claim($op->id); $clock->instant = $clock->now()->modify('+361 seconds'); $op = $claims->finish($claimed); }
    $expected = $mode === 'sealed' ? ['uncertain', 'reconciliation_required', 'sealed'] : ['running', null, 'absent'];
    same($expected, [$op->state, $op->safe_code, ($op->acquisitionAttempt()?->attempt() ?? [])['seal']], $mode.' worker is still awaiting the next job');
    commerceReject(fn () => OperationTerminalProof::encode($claims, $op->id));
    commerceReject(fn () => DomainReservations::releaseTerminal($op->domain->domain));
    same($op->domain->domain, $op->domain->fresh()->reservation_name, 'An unresolved or expired worker cannot release the reservation');
    $clock->instant = $now;
}
// Projecting a terminal envelope alone cannot replace the persisted audit.
$forged = new \Paymenter\Extensions\Servers\Domains\Models\Operation([
    ...$result->only(['action', 'registrar_key', 'state', 'safe_code', 'authority_generation', 'operation_key',
        'service_id', 'server_id', 'account_fingerprint', 'domain_id']),
    'attempt' => [...$result->fresh()->acquisitionAttempt()->attempt(), 'terminal' => $terminal['evidence']],
]);
expect(!OperationTerminalProof::safe($forged, $result->domain), 'Terminal send proof requires the actual purchase ledger');
echo "Terminal proof retains paid reservations until exact unsent credit commits\n"; $nativeSuccessful = true;
