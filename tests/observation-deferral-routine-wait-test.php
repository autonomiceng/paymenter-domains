<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. An overdue routine refresh keeps its place while it waits.
declare(strict_types=1);
require __DIR__.'/Support/demo-c-c1-observation.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ObservationReader;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    DomainObservation, HoldingObservationWork, HoldingReadRetry, ObservationProjection,
};

$wired = new DomainObservation($readBindings, $clock, $budget, $ports, null, static fn ($binding) => new ObservationReader($binding, $exchange));
$worker = new HoldingObservationWork($wired, $clock);
$row = static fn (int $id) => DB::table('domains_observation_work')->where('id', $id)->sole();
$prepareWait = static function (string $retryLabel, int $retryOffset) use ($clock, $d, $row): array {
$queue = (object)['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint];
    $clock->instant = $clock->now()->modify('+1 day +2 hours');
    $start = $clock->now()->getTimestamp();
    expect(ObservationProjection::recordStatus($d->fresh(), $clock->now())['stale'], 'Fixture: the routine holding has stale records');
    HoldingObservationWork::queueInitial($d->fresh(), $clock->now());
    $overdue = $start - 7200;
    HoldingObservationWork::current($d->fresh())->update(['safe_code' => 'refreshed', 'tries' => 0, 'due_at' => $overdue]);
    $routine = (int) HoldingObservationWork::current($d->fresh())->value('id');

    // A second active holding on the same account has a transient retry competing for the turn.
    $other = Domain::withoutEvents(static fn () => Domain::create([
        ...$d->only(['server_id', 'registrar_key', 'account_fingerprint', 'authority_generation', 'user_id']),
        'domain' => $retryLabel.'.com', 'sld' => $retryLabel, 'tld' => 'com', 'service_id' => $d->service_id + 1000,
        'status' => 'active', 'observation' => [],
    ]));
    HoldingObservationWork::queueInitial($other, $clock->now());
    $retryDue = $start + $retryOffset;
    HoldingObservationWork::current($other)->update(['safe_code' => 'read_failed', 'tries' => 1, 'due_at' => $retryDue]);
    $retry = $row((int) HoldingObservationWork::current($other)->value('id'));
    same([1, $retryDue, null], [(int) $retry->tries, (int) $retry->due_at, $retry->claim], 'Fixture: the competing retry is waiting');
    return [$queue, $routine, $retry, $start, $overdue];
};

$cases = [
    'deferral-routine-wait' => static function () use ($prepareWait, $row, $worker, $d, $driver, $budget, $clock, $state): void {
        // The transient retry falls due while the routine read waits for the interactive slot.
        [$queue, $routine, $retry, $start, $overdue] = $prepareWait('deferred-retry-placeholder', 30);
        $guard = static fn () => null;
        $binding = $driver->capabilities()->binding;
        $slot = $budget->acquire($binding, RequestOrigin::Interactive);
        $state->calls = [];
        same('read_deferred', $worker->turn($queue, $guard), 'The busy account slot defers the routine read');
        same([], $state->calls, 'The deferred attempt sends nothing to the registrar');
        $held = $row($routine);
        same([0, 'refreshed', null, $overdue, $start + 60], [(int) $held->tries, $held->safe_code, $held->claim, (int) $held->due_at, (int) $held->lease_until],
            'Deferral spends no try and keeps the overdue due time, retrying after a minute');
        $clock->instant = $clock->now()->setTimestamp($start + 20);
        same('idle', $worker->turn($queue, $guard), 'The routine read waits out its retry delay');
        same($overdue, (int) $row($routine)->due_at, 'Waiting keeps the overdue due time');

        // The retry delay is not a running read: staff can still start Sync now.
        $status = ObservationProjection::recordStatus($d->fresh(), $clock->now());
        same([true, false], [HoldingReadRetry::status($d->fresh(), $clock->now())['read_overdue'], $status['read_checking']],
            'The retry delay still reads as overdue, not checking');
        expect(!SyncDomainRecords::pending($d->fresh()), 'Sync now is enabled during the retry delay');
        $manual = HoldingObservationWork::claimManual($d->fresh(), $clock->now(), 300);
        same($routine, $manual[0] ?? null, 'Sync now takes the read lease during the retry delay');
        expect(HoldingObservationWork::ownsManual($manual[0], $manual[1], $clock->now()), 'Sync now owns the live read lease');
        HoldingObservationWork::releaseManual(...$manual);
        $released = $row($routine);
        same([null, 0, $overdue], [$released->claim, (int) $released->lease_until, (int) $released->due_at],
            'An unfinished Sync now releases the lease and keeps the overdue due time');

        $budget->release($binding, RequestOrigin::Interactive, $slot);
        $clock->instant = $clock->now()->setTimestamp($start + 61);
        same('refreshed', $worker->turn($queue, $guard), 'The routine read, still over an hour overdue, wins the next turn');
        same((array) $retry, (array) $row((int) $retry->id), 'The competing retry row stays unchanged for the next turn');
        expect((int) $row($routine)->due_at > $clock->now()->getTimestamp(), 'The finished routine read is scheduled again later');
    },
    'discovery-routine-wait' => static function () use ($prepareWait, $row, $worker, $clock): void {
        [$queue, $routine, $retry, , $overdue] = $prepareWait('retry-read-placeholder', -60);
        // The guard runs at the start of turn, discovery and claim. Its third call sees the due time discovery left.
        $seen = [];
        $guard = static function () use (&$seen, $routine): void {
            $seen[] = (int) DB::table('domains_observation_work')->where('id', $routine)->value('due_at');
        };
        same('refreshed', $worker->turn($queue, $guard), 'The scheduled turn reads the overdue routine holding');
        same($overdue, $seen[2] ?? null, 'Discovery keeps the overdue routine due time');
        same((array) $retry, (array) $row((int) $retry->id), 'The competing retry row stays unchanged for the next turn');
        expect((int) $row($routine)->due_at > $clock->now()->getTimestamp(), 'The finished routine read is scheduled again later');
    },
    'discovery-unreadable' => static function () use ($prepareWait, $worker): void {
        [$queue, , $retry] = $prepareWait('unreadable-discovery-placeholder', 30);
        DB::table('domains_domains')->where('id', $retry->domain_id)->update(['observation' => 'unreadable-fixture']);
        try { $result = $worker->turn($queue, static fn () => null); }
        catch (Illuminate\Contracts\Encryption\DecryptException) { $result = 'stopped'; }
        same('refreshed', $result, 'An unreadable domain on the account does not stop the turn that reads the others');
    },
];

nativeFixtureCases($cases, compact('clock', 'state', 'observation'));
$nativeSuccessful = true;
