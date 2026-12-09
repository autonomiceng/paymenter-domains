<?php
// Staff request and domain filters over lookalike rows. Rows whose status comes from money, the worker or the registrar
// are real orders: an unpaid order, a paid order no worker picked up, a registration the registrar accepted, a transfer
// the old registrar must approve (a real read), a sent transfer the registrar took as pending, a sent transfer whose reply
// was lost and a transfer whose worker holds its sealed send with no reply. Each real row has a fixed request and domain status group.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
require __DIR__.'/Support/staff-filter-lookalikes.php';
require_once __DIR__.'/Support/transfer-reads.php';
require_once __DIR__.'/Support/stored-waits.php';
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
use Paymenter\Extensions\Servers\Domains\Data\{Disposition, DriverResult, Evidence, HistoryAcceptance, RegistrationEvidence, ResultReason, SendState, TransferStatus};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, HistoryAcceptances};

$viewer = staffUser([Staff::VIEW]); Auth::setUser($viewer);
$account = Account::where('server_id', $tlds[0]->server_id)->sole();
$orders = static fn (bool $on) => DB::table('domains_accounts')->where('id', $account->id)->update(['processing_enabled' => $on]);
$orders(true);
$name = static fn (string $key): string => placeholderComFixtureName('filter-'.str_replace('_', '-', $key).'-placeholder.com');
$pair = static fn (Operation $op): array => ['domain' => $op->domain()->firstOrFail(), 'operation' => $op->fresh()];
$reply = static fn (Operation $op): ?array => OperationAttempts::evidence((int) $op->id, $op->fresh()->acquisitionAttemptFacts()?->token->attemptId, 'reply');
// One worker run sends once; the wire sees the full token of the attempt that keeps the reply, once.
$send = static function (Operation $op, ?Closure $during, string $label) use ($engine, $writer): void {
    $atWire = []; $wires = $writer->calls;
    $writer->during = static function (Operation $saved) use ($during, &$atWire): mixed {
        $atWire[] = get_object_vars($saved->acquisitionAttemptFacts()->token);
        return $during ? $during($saved) : null;
    };
    try { checkedAttempt([1], fn () => $engine->execute($op->id), fn () => [$writer->calls - $wires], $label.': one wire'); }
    finally { $writer->during = null; }
    same([get_object_vars($op->fresh()->acquisitionAttemptFacts()->token)], $atWire, $label.': the wire saw the attempt that keeps the reply');
};
// Stored lookalikes copy a real paid order's holding and request.
$seed = $new(placeholderComFixtureName('lookalike-seed-placeholder.com'))->domain()->firstOrFail();

// The sent transfer's reply was lost; the old registrar's real read then says it must approve the transfer there.
$binding = AccountBindings::binding($account->fresh());
HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 0, 86400, 'enom_transfer_v1'));
$needs = needsActionTransfer($engine, $writer, $claims, $clock, $binding, $new($name('held'), action: 'transfer'));
same(['pending', 'transfer_needs_action', 'needs_action', 'unknown'], [$needs->state, $needs->safe_code, $needs->policy['reconciliation']['transfer_status'] ?? null, $reply($needs)['outcome'] ?? null],
    'Fixture: a sent transfer whose real read says the old registrar must approve it');

// The registrar accepted the worker's sealed registration.
$accepted = $new($name('pending'));
$send($accepted, static fn (Operation $saved) => new DriverResult($writer->last->binding, Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged,
    new Evidence(registration: new RegistrationEvidence($writer->last->query, '9001', null, null, []))), 'Fixture: the registration');
same(['reply', 'accepted'], [$reply($accepted)['source'] ?? null, $reply($accepted)['outcome'] ?? null], 'Fixture: the registrar accepted the sealed registration');

// The registrar took this sealed transfer as pending: it waits on its read schedule, not on staff.
$replied = $new($name('replied'), action: 'transfer');
$send($replied, static fn (Operation $saved) => new DriverResult($writer->last->binding, Disposition::Pending, SendState::Sent, ResultReason::Processing,
    new Evidence(transfer: TransferStatus::Pending)), 'Fixture: the pending transfer');
same(['pending', 'pending'], [$replied->fresh()->state, $reply($replied)['outcome'] ?? null], 'Fixture: a sent transfer the registrar took as pending');

// The worker sent this transfer and lost the reply, so the send is unresolved on its sealed attempt.
$lost = $new($name('uncertain'), action: 'transfer'); $writer->fail = true;
try { $send($lost, null, 'Fixture: the lost transfer'); } finally { $writer->fail = false; }
same(['uncertain', 'unknown'], [$lost->fresh()->state, $reply($lost)['outcome'] ?? null], 'Fixture: a sent transfer whose reply was lost');

// Controls: an order nobody paid, and a paid order a worker found with Orders off, released back to the queue when Orders
// came back on, that no worker has picked up since.
$unpaid = $new($name('unpaid'), false, action: 'transfer');
StoredWait::unpaid($unpaid, 'pending')->check('Fixture: the customer has not paid this order');
$waiting = $new($name('queued'), action: 'transfer'); $wires = $writer->calls; $orders(false);
checkedAttempt([['state' => 'held', 'safe_code' => 'processing'], [], 0], fn () => $engine->execute($waiting->id),
    fn () => [$waiting->fresh()->only(['state', 'safe_code']), retainedLedger((int) $waiting->id)['attempts'], $writer->calls - $wires],
    'Fixture: a worker finds the paid order with Orders off and makes no attempt');
$orders(true); $released = $claims->readmitOrdersOff($waiting->id); $waiting = $waiting->fresh();
same([true, 'queued', 'paid', []], [$released, $waiting->state, $waiting->invoice->status, retainedLedger((int) $waiting->id)['attempts']],
    'Fixture: the paid order is released back to the queue with no attempt row on any step');

// The filters run while the last transfer's worker holds its sealed send with no reply, with Orders paused on the account.
$sending = $new($name('running'), action: 'transfer'); $seen = null; $failed = null;
$send($sending, static function (Operation $saved) use ($viewer, $seed, $orders, $pair, $needs, $accepted, $replied, $lost, $unpaid, $waiting, &$seen, &$failed): void {
    $facts = $saved->acquisitionAttemptFacts();
    $seen = [$facts?->sealed(), OperationAttempts::evidence((int) $saved->id, $facts?->token->attemptId, 'reply')];
    $real = ['held' => $pair($needs), 'pending' => $pair($accepted), 'replied' => $pair($replied), 'uncertain' => $pair($lost), 'running' => $pair($saved), 'queued' => $pair($waiting), 'unpaid' => $pair($unpaid)];
    $orders(false);
    try {
        staffOperationFilterLookalikes($viewer, $seed, $real);
        staffDomainFilterLookalikes($viewer, $seed, $real);
    } catch (Throwable $error) { $failed = $error; } // The worker would record a failed check as a lost reply.
    finally { $orders(true); }
}, 'Fixture: the filters ran inside the sealed transfer\'s send');
if ($failed) { throw $failed; }
same([true, null], $seen, 'Fixture: the filters ran while the transfer was sealed with no reply');
$nativeSuccessful = true; echo "Staff lookalike filters over real orders passed.\n";
