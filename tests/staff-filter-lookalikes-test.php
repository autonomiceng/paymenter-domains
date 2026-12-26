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
require_once __DIR__.'/Support/attempt-phase.php';
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, HistoryAcceptances};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{OperationQueries, RequestFacts, StaffReviewHistory, TransferChecks};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Data\{
    Disposition, DriverResult, Evidence, RegistrationEvidence, ResultReason, SendState, TransferStatus,
};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, OperationAttempts, Operations};
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainStatus, RequestStatus};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries;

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

// A worker has claimed this registration and is still preparing it, before its seal, when staff pause Orders. The page's
// claim rule (Operations::worker) says it is with its worker, so it reads In progress and Pending registration, on the page
// and in exactly those request and domain Status filter groups.
$preparing = $new(placeholderComFixtureName('claimed-preparing-placeholder.com')); $prepared = null;
$atClaim = AttemptPhase::arm((int) $preparing->id, AcquisitionAttempt::key('register'), 'claim', static function () use ($preparing, $orders, &$prepared): void {
    $orders(false);
    try {
        $op = $preparing->fresh(); $d = $op->domain()->firstOrFail(); $claimed = Operations::worker($op) !== null;
        $requestGroups = array_values(array_filter(array_keys(RequestStatus::SET), static fn (string $key): bool => OperationQueries::status(Operation::query()->whereKey($op->id), [$key])->exists()));
        $domainGroups = array_values(array_filter(array_keys(DomainStatus::SET), static fn (string $key): bool => DomainQueries::status(Domain::query()->whereKey($d->id), [$key])->exists()));
        $prepared = [[$op->state, $op->acquisitionAttemptFacts()?->sealed(), $claimed],
            [RequestFacts::status($op)['label'], $requestGroups, DomainDecisions::status($d)['key'], $domainGroups],
            [$claimed ? 'In progress' : 'Under review', [$claimed ? 'in_progress' : 'under_review'], $claimed ? 'pending_registration' : 'on_hold', [$claimed ? 'pending_registration' : 'under_review']]];
    } finally { $orders(true); }
});
$send($preparing, null, 'Fixture: the registration being prepared');
$atClaim->fired('Fixture: the registration claim before its seal');
same(['queued', false, true], $prepared[0], 'Fixture: a worker holds the unsealed registration claim');
same($prepared[2], $prepared[1], 'A registration a worker is preparing reads In progress when Orders pause, on the page and in exactly its filter groups');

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
$sentWord = null; $sentRows = null;
$send($sending, static function (Operation $saved) use ($viewer, $seed, $orders, $pair, $needs, $accepted, $replied, $lost, $unpaid, $waiting, &$seen, &$failed, &$sentWord, &$sentRows): void {
    $facts = $saved->acquisitionAttemptFacts();
    $seen = [$facts?->sealed(), OperationAttempts::evidence((int) $saved->id, $facts?->token->attemptId, 'reply')];
    // Sealed and pending, with no reply: staff history must not say it was sent.
    $sentWord = StaffReviewHistory::sendEvent($saved->fresh());
    $sentRows = array_values(array_filter(StaffReviewHistory::timeline($saved->fresh(), []), static fn (array $row): bool => $row['event'] === StaffReviewHistory::SENT));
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
same([RequestStatus::UNCONFIRMED, []], [$sentWord, $sentRows], 'A sealed request still with its worker reads unconfirmed in staff history, with no Sent row');
same(StaffReviewHistory::SENT, StaffReviewHistory::sendEvent($accepted->fresh()), 'The registration the registrar accepted reads Sent');

// The old registrar approves a transfer that waited on it: its next Pending read puts it back on its read schedule.
$clearing = needsActionTransfer($engine, $writer, $claims, $clock, $binding, $new($name('cleared'), action: 'transfer'));
$staffView = static function (Operation $op): array {
    $op = $op->fresh(); $status = DomainDecisions::status($op->domain()->firstOrFail());
    return [$op->state, $op->safe_code, $op->policy['reconciliation']['reason'] ?? null, RequestFacts::status($op)['label'], $status['label'], $status['step'], $status['act']];
};
$waitingOn = $staffView($clearing);
$clock->instant = $clock->now()->modify('+12 hours');
$still = readTransferStatus($claims, $clock, $binding, $clearing, TransferStatus::NeedsAction);
same($waitingOn, $staffView($still), 'A transfer the old registrar still has to approve ends its next read exactly as before');
$clock->instant = $clock->now()->modify('+12 hours');
$cleared = readTransferStatus($claims, $clock, $binding, $still, TransferStatus::Pending);
same(['pending', 'reconciliation_required', 'transfer_pending', 'In progress', 'Pending transfer', TransferChecks::AUTO_TRANSFER, false],
    $staffView($cleared),
    'A needs-action transfer whose next read is Pending stays pending and reads In progress, with no staff step');

// One pending transfer's saved data can't be read: the staff Domains list still loads and names the check on that request.
DB::table('domains_operations')->where('id', $replied->id)->update(['policy' => 'not-encrypted']);
$unreadable = DomainDecisions::status($replied->domain()->firstOrFail());
same([DomainDecisions::UNREADABLE.' Check request #'.$replied->id.'.', true], [$unreadable['step'] ?? null, $unreadable['act'] ?? null],
    'A pending transfer whose saved data cannot be read names the check in the staff Domains list');
$nativeSuccessful = true; echo "Staff lookalike filters over real orders passed.\n";
