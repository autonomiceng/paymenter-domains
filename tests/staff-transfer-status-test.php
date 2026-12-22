<?php
// Staff domain status and alerts for real sent transfers: what the worker sealed, the registrar replied and later reads
// found. Waits the system retries on its own raise nothing; anything abnormal alerts at once.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
require_once __DIR__.'/Support/transfer-reads.php';
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains, ViewDomain};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Data\{
    Disposition, DriverResult, Evidence, ResultReason, SendState, TransferStatus,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, HistoryAcceptances};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts;
use Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries;

$viewer = staffUser([Staff::VIEW]); Auth::setUser($viewer);
$account = Account::where('server_id', $tlds[0]->server_id)->sole();
DB::table('domains_accounts')->where('id', $account->id)->update(['processing_enabled' => true]);
$binding = AccountBindings::binding($account->fresh());
HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 0, 86400, 'enom_transfer_v1'));
$start = $clock->now(); $n = 0;
$transfer = static function () use ($new, $clock, $start, &$n): Operation {
    $clock->instant = $start; $n++;
    return $new(placeholderComFixtureName('staff-transfer-'.$n.'-placeholder.com'), action: 'transfer');
};
// The registrar's reply to the sealed send: pending, or none at all.
$pendingReply = static fn () => new DriverResult($writer->last->binding, Disposition::Pending, SendState::Sent, ResultReason::Processing,
    new Evidence(transfer: TransferStatus::Pending, transferReference: '7001'));
$send = static function (Operation $op, bool $lost = false) use ($engine, $writer, $pendingReply): Operation {
    $writer->during = $lost ? null : static fn () => $pendingReply(); $writer->fail = $lost;
    try { return $engine->execute($op->id); } finally { $writer->during = null; $writer->fail = false; }
};
// A later status read, $days after the send; 'deferred' is a read our own pacing put off.
$readAs = static function (Operation $op, TransferStatus|string $status, int $days) use ($claims, $clock, $binding, $start): Operation {
    $clock->instant = $start->modify('+'.$days.' days +6 minutes');
    return readTransferStatus($claims, $clock, $binding, $op, $status);
};
$reply = static fn (Operation $op): ?string => OperationAttempts::evidence((int) $op->id, $op->fresh()->acquisitionAttemptFacts()?->token->attemptId, 'reply')['outcome'] ?? null;
$inspect = static function (Operation $op) use ($clock): void {
    $d = $op->domain()->firstOrFail(); $now = $clock->now()->getTimestamp();
    ObligationAlerts::finish($d, ObligationAlerts::retained(['domain' => $d, 'operations' => $d->operations()->get()], $now), $now);
};
$open = static fn (Operation $op, string $code = 'operation_review') => DB::table('domains_obligation_alerts')
    ->where('domain_id', $op->domain_id)->where('code', $code)->where('operation_id', $op->id)->whereNull('resolved_at')->exists();
// The domain list's Status and Note cells, and every status group whose filter query holds the domain.
$listed = static function (Operation $op) use ($viewer): array {
    $d = $op->domain()->firstOrFail();
    $page = Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable($d->domain);
    $columns = $page->instance()->getTable()->getColumns(); $record = $page->instance()->getTableRecords()->firstWhere('id', $d->id);
    $groups = array_values(array_filter(array_keys(DomainStatus::SET), static fn (string $g): bool => DomainQueries::status(Domain::query()->whereKey($d->id), [$g])->exists()));
    return [$record ? $columns['status']->record($record)->getState() : null, $record ? $columns['note']->record($record)->getState() : null, $groups];
};
$wrong = [];
$check = static function (string $name, mixed $want, mixed $got) use (&$wrong): void { if ($want !== $got) { $wrong[] = $name.': got '.json_encode($got).', want '.json_encode($want); } };

// The domain list and page while a worker holds its sealed transfer with no reply: in progress, nothing to do.
$sending = $transfer(); $inFlight = null;
$writer->during = static function (Operation $saved) use ($listed, &$inFlight): DriverResult {
    $facts = $saved->acquisitionAttemptFacts(); $status = DomainDecisions::status(Domain::findOrFail($saved->domain_id));
    $inFlight = [$facts?->sealed(), OperationAttempts::evidence((int) $saved->id, $facts?->token->attemptId, 'reply'), $status['key'], $status['label'], DomainDecisions::statusLine($status), $listed($saved)];
    throw new RuntimeException('Synthetic lost reply');
};
try { $engine->execute($sending->id); } finally { $writer->during = null; }
$check('Sealed transfer with no reply', [true, null, 'pending_transfer', 'Pending transfer', 'Transfer in progress.',
    ['Pending transfer', 'Transfer in progress.', ['pending_transfer']]], $inFlight);

foreach ([
    'accepted transfer not read yet' => [false, 'deferred', 0, false],
    'pending transfer' => [false, TransferStatus::Pending, 1, false],
    'transfer past its seven days' => [true, TransferStatus::Pending, 8, false],
    'transfer send not confirmed' => [true, null, 0, true],
    'transfer read conflicts' => [true, TransferStatus::Rejected, 1, false],
    'transfer needs old registrar' => [true, TransferStatus::NeedsAction, 1, false],
] as $name => [$want, $status, $days, $lost]) {
    $op = $send($transfer(), $lost);
    $check('Reply: '.$name, $lost ? 'unknown' : 'pending', $reply($op));
    if ($status) { $op = $readAs($op, $status, $days); }
    if ($status === 'deferred') { $check('Deferred first read', 'transfer_read_deferred', $op->policy['reconciliation']['reason'] ?? null); }
    $inspect($op);
    $check('Alert: '.$name, $want, $open($op));
    if ($status === TransferStatus::NeedsAction) {
        $facts = DomainDecisions::status($op->domain()->firstOrFail());
        // A sent transfer the old registrar must approve is a staff job, so staff read it in amber.
        $line = 'Old registrar needs approval. Check request #'.$op->id.'.';
        $check('Needs action: request, domain and list', ['pending', 'transfer_needs_action', 'under_review', 'Under review', $line, 'warning', ['Under review', $line, ['under_review']]],
            [$op->state, $op->safe_code, $facts['key'], $facts['label'], DomainDecisions::statusLine($facts), $facts['tone'], $listed($op)]);
    }
}

// A worker whose claim ran out while its send was sealed, found by the next delivery: the transfer is quarantined and alerts.
$lostWorker = $transfer(); $quarantine = null;
$writer->during = static function (Operation $saved) use ($engine, $clock, $pendingReply, &$quarantine): DriverResult {
    $clock->instant = $clock->now()->modify('+400 seconds');
    $quarantine = $engine->execute((int) $saved->id)->only(['state', 'safe_code']);
    return $pendingReply();
};
try { $engine->execute($lostWorker->id); } finally { $writer->during = null; }
$lostWorker = $readAs($lostWorker->fresh(), TransferStatus::Pending, 1); $inspect($lostWorker);
$check('Lost worker found by the next delivery', [['state' => 'uncertain', 'safe_code' => 'stale_claim'], 'stale_claim', true],
    [$quarantine, $lostWorker->safe_code, $open($lostWorker)]);

// A dropped alert keeps its row, and the same alert comes back when the wait runs out.
$quiet = $readAs($send($transfer()), TransferStatus::Pending, 1);
$quietKey = ObligationAlerts::record($quiet->domain()->firstOrFail(), 'operation_review', $clock->now()->getTimestamp() - 60, (int) $quiet->id); $inspect($quiet);
$check('Wait closes an older alert', false, $open($quiet));
$check('Closed alert keeps its record', 1, DB::table('domains_obligation_alerts')->where('alert_key', $quietKey)->count());
$clock->instant = $start->modify('+8 days'); $inspect($quiet->fresh());
$check('Same alert returns when the wait runs out', [true, 1], [$open($quiet), DB::table('domains_obligation_alerts')->where('alert_key', $quietKey)->count()]);

// A pending transfer with no successful read for more than a day, as when the runtime stops, is a staff check: its alert
// stays open, the staff step names the request and the domain is in Open alerts.
$stale = $readAs($send($transfer()), TransferStatus::Pending, 1);
$clock->instant = $start->modify('+2 days +7 minutes'); $inspect($stale->fresh());
$staleFacts = DomainDecisions::status($stale->domain()->firstOrFail());
$check('Stale pending transfer stays a staff check', ['pending', true, true, $stale->id, true],
    [$stale->fresh()->state, $open($stale), $staleFacts['act'], $staleFacts['request'], DomainQueries::alerting(Domain::query()->whereKey($stale->domain_id))->exists()]);

// An old sweep failure must not hide the old registrar's step on the domain page or the list.
$stuck = needsActionTransfer($engine, $writer, $claims, $clock, $binding, $transfer()); $d = $stuck->domain()->firstOrFail();
DB::table('domains_observation_work')->insert(['server_id' => $d->server_id, 'account_fingerprint' => $d->account_fingerprint,
    'domain_id' => $d->id, 'generation' => $d->authority_generation, 'due_at' => 0, 'safe_code' => 'read_failed', 'tries' => 1]);
Livewire::actingAs($viewer)->test(ViewDomain::class, ['record' => $d->id])->assertSee('Transfer sent: old registrar needs approval. Ask the customer to check approval, the domain lock and the auth code with their old registrar.')
    ->assertDontSee('Sync stopped')->assertDontSee('Sync failed')->assertDontSee('Resume sync');
Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable($d->domain)->assertDontSee('Sync failed');

if ($wrong) { fwrite(STDERR, implode("\n", $wrong)."\n"); }
same([], $wrong, 'Every real transfer has one status and its alert');
$nativeSuccessful = true; echo "Staff status and alerts for real sent transfers passed.\n";
