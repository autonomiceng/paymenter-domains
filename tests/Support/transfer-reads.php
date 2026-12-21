<?php
// Transfer status reads through production reconciliation; only the registrar's answer is synthetic.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/FakeRegistrar.php';
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Capabilities, Disposition, DriverResult, Environment, Evidence, ResultReason, SendState, TransferStatus};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations;
use Paymenter\Extensions\Servers\Domains\Tests\{FakeClock, FakeRegistrar};

/**
 * Reads the transfer's status at the clock's time. 'deferred' is a read our own pacing put off after it took the read.
 * The registrar is read once, while the read claim is open on the attempt the worker sealed. Afterwards that attempt is
 * still the transfer's sealed attempt and no read is open on it. A completed read saves its status at the clock's time;
 * a deferred one leaves the saved status and read time as they were.
 */
function readTransferStatus(OperationClaims $claims, FakeClock $clock, AccountBinding $binding, Operation $op, TransferStatus|string $status): Operation
{
    $sent = $op->fresh()->acquisitionAttemptFacts();
    expect($sent?->sealed() === true, 'Fixture: the transfer was sent on a sealed attempt');
    $atRead = []; $readers = [];
    $observation = static function () use ($op): array {
        $saved = array_intersect_key($op->fresh()->policy['reconciliation'] ?? [], ['read_at' => true, 'transfer_status' => true]); ksort($saved); return $saved;
    };
    $saved = $observation();
    $result = new DriverResult($binding, Disposition::Pending, SendState::Sent, ResultReason::Processing,
        new Evidence(transfer: $status instanceof TransferStatus ? $status : TransferStatus::Unknown));
    $registry = new RegistrarRegistry;
    $registry->register('enom', ['token'], new class implements AccountVerifier {
        public function verify(Environment $e, array $c): string { return $c['token']; }
    }, static function () use ($binding, $result, $status, $op, $clock, &$atRead, &$readers): FakeRegistrar {
        $reader = $readers[] = new FakeRegistrar($binding, new Capabilities($binding, []), $result);
        $reader->beforeRead = static function () use ($status, $op, $clock, &$atRead): void {
            $facts = $op->fresh()->acquisitionAttemptFacts();
            $atRead[] = [$facts ? get_object_vars($facts->token) : null, $facts?->reading($clock->now())];
            if ($status === 'deferred') { throw new ReadDeferred('Synthetic pacing'); }
        };
        return $reader;
    });
    $read = (new OperationReconciliation($claims, new AccountBindings($registry), $clock))->run($op->id);
    $after = $op->fresh()->acquisitionAttemptFacts();
    $deferred = $status === 'deferred';
    same([[[get_object_vars($sent->token), true]], $deferred ? [] : ['reconcile'], get_object_vars($sent->token), false,
        $deferred ? $saved : ['read_at' => $clock->now()->getTimestamp(), 'transfer_status' => $status->value]],
        [$atRead, array_merge(...array_map(static fn (FakeRegistrar $r): array => $r->calls, $readers)), $after ? get_object_vars($after->token) : null,
            $after?->reading($clock->now()), $observation()],
        'The registrar is read once with the read open on the sealed attempt, which keeps no open read and saves exactly what was read');
    return $read;
}

/** The worker sends the paid transfer and loses the reply; six minutes later the old registrar's read says it must approve.
 * Needs the binding's transfer history acceptance. */
function needsActionTransfer(DomainOperations $engine, object $writer, OperationClaims $claims, FakeClock $clock, AccountBinding $binding, Operation $op): Operation
{
    $writer->fail = true;
    try { $engine->execute($op->id); } finally { $writer->fail = false; }
    $clock->instant = $clock->now()->modify('+6 minutes');
    $op = readTransferStatus($claims, $clock, $binding, $op, TransferStatus::NeedsAction);
    same(['pending', 'transfer_needs_action'], [$op->state, $op->safe_code], 'Fixture: the old registrar must approve the sent transfer');
    return $op;
}
