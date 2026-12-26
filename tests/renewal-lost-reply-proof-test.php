<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// A sent renewal whose reply was lost: once a registrar read or accepted history proves the renewal, staff Not processed
// is refused and no money moves. Each case starts from the same renewal fixture.
require __DIR__.'/Support/renewal-execution.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Transport;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalCompletion;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
$cases = [];
$cases['observed'] = static function () use ($clock, $renewBindings, $bindings, $user, $makeRenewal, $compose, $state): void {
app()->instance(Clock::class, $clock);
$staff = commerceUser();
$staff->update(['role_id' => App\Models\Role::create(['name' => 'Renewal proof observed', 'permissions' => [
    'admin.domains.view', 'admin.domains.manage-policy', 'admin.domains.settings.enom_answer', 'admin.domains.manage', 'admin.invoices.update',
    'admin.domains.operations.resume_reads',
]])->id]);
$settings = new StaffSettingsWrites($renewBindings);
// Not processed through the staff answer, with its own fresh registrar read; true when it is refused.
$record = static function ($op) use ($staff, $settings, $clock, $renewBindings, $bindings): bool {
    $op = $op->fresh(); app()->instance(AccountBindings::class, $renewBindings);
    $review = new Review($staff->id, $op->server_id, null, 'enom_answer',
        Review::ticket($staff->id, $op->server_id, null, 'enom_answer', Review::stamp($op->server_id, null)), 'Record renewal answer');
    try {
        $settings->run($review, ['operation_id' => $op->id, 'attempt_hash' => RegistrarAnswers::identity($op),
            'outcome' => 'not_processed', 'order_reference' => '', 'case_reference' => '',
            'evidence' => 'Registrar support checked the exact account and renewal attempt.', 'confirmed' => true], $clock->now());
    } catch (DomainException) { return true; }
    finally { app()->instance(AccountBindings::class, $bindings); }
    return false;
};
$resume = static function ($op) use ($staff, $clock): void {
    $op = $op->fresh(); $d = $op->domain()->firstOrFail();
    (new StaffOperations($clock))->run($staff, (int) $d->id, (int) $op->id, 'resume_reads',
        StaffOperationReview::ticket((int) $staff->id, (int) $d->id, (int) $op->id, 'resume_reads', StaffOperationReview::stamp($op, $d), $clock), 'Check the registrar again.');
};
$credit = static fn () => PricingRule::minor((string) ($user->credits()->where('currency_code', 'USD')->value('amount') ?? '0.00'));
$polls = static fn ($op) => $op->fresh()->policy['renewal_polls'] ?? 0;
$check = static function ($op, $completion) use ($clock): void { Cache::flush(); $completion->run($op->id); $clock->instant = $clock->now()->modify('+10 minutes'); };
// Fixture: while armed, each money decision meets a lock wait timeout (MariaDB 1205), so a check's locked save retries once and defers.
$contend = 0;
DB::listen(static function ($query) use (&$contend): void {
    if ($contend > 0 && DB::transactionLevel() === 1 && str_contains($query->sql, 'from "users"')) {
        $contend--; $e = new PDOException('Lock wait timeout exceeded'); $e->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded']; throw $e;
    }
});
app()->instance(AccountBindings::class, $bindings);

[$op, $d, $b] = $makeRenewal(placeholderComFixtureName('proof-observed-placeholder.com'));
[$engine, $writer, $completion] = $compose($b);
same('pending', $engine->run($op->id, $writer)->state, 'The renewal was sent once');
$originalMoney = nativeFinancialSnapshot($op); $sentCount = $state->writes;
$state->after = '2027-10-18'; $state->fail = ReadCommand::Order; $clock->instant = $clock->now()->modify('+25 hours');
for ($i = 1; $i < OperationReconciliation::POLL_LIMIT; $i++) { $check($op, $completion); }
$before = $credit(); $priorState = $op->fresh()->state; $writes = $state->writes; $identity = RegistrarAnswers::identity($op->fresh());

// Deferral: the fifth check's Expiry reply shows the renewal. Its locked save then meets contention twice and defers until the next scan.
$state->after = '2028-10-18'; $state->duringCommand = ReadCommand::Order; $atReply = null;
$state->during = static function () use ($op, &$contend, &$atReply): void { $atReply = renewalObservation($op->fresh())['identity'] ?? null; $contend = 2; };
Cache::flush(); $completion->run($op->id); $fresh = $op->fresh();
$deferred = [$atReply, $contend, renewalRead($fresh) !== null,
    $polls($op), renewalObservation($fresh)['identity'] ?? null];

// The deferred check ended its claim once its read and proof were saved. The next check (a lagging read) counts the last poll.
$state->after = '2027-10-18'; $state->duringCommand = null; $clock->instant = $clock->now()->modify('+1 hour');
same('renewal_completion',\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates::handler($op->fresh(),$clock->now(),true,true),'The next operation scan selects the deferred check');
$calls = count($state->calls); $check($op, $completion); $fresh = $op->fresh();
$takeover = [count($state->calls) > $calls, $polls($op), renewalRead($fresh) !== null];
$taken = [$record($op), $credit() - $before, $op->fresh()->state, $state->writes - $writes];
same([true, 0, $priorState, 0], $taken, 'After deferral and a later check, lagging reads cannot record Not processed: '.json_encode($taken));
same([$identity, 0, false, OperationReconciliation::POLL_LIMIT - 1, $identity], $deferred,
    'Proof is saved as the reply returns, and stays when the locked save defers: '.json_encode($deferred));
same([true, OperationReconciliation::POLL_LIMIT, false], $takeover, 'The next check runs and counts the last poll');

// Resume: staff restart the reads; five more lagging checks reach the limit again, and the saved proof still refuses Not processed.
$resume($op);
same(0, $polls($op), 'Staff restarted the reads');
for ($i = 0; $i < OperationReconciliation::POLL_LIMIT; $i++) { $check($op, $completion); }
$fresh = $op->fresh();
$resumed = [$polls($op), renewalObservation($fresh)['identity'] ?? null, $record($op), $credit() - $before, $op->fresh()->state, $state->writes - $writes];
same([OperationReconciliation::POLL_LIMIT, $identity, true, 0, $priorState, 0], $resumed,
    'Proof survives a staff resume and later lagging checks: '.json_encode($resumed));
same([$sentCount, $originalMoney], [$state->writes, nativeFinancialSnapshot($op)], 'A refused answer preserves expiry, receipts and customer funds without another send');
echo "Renewal proof is saved as each read returns it and survives deferral, a later check and resume.\n";
};
$cases['unresolved'] = static function () use ($clock, $renewBindings, $bindings, $user, $makeRenewal, $compose, $state): void {
app()->instance(Clock::class, $clock);
$staff = commerceUser();
$staff->update(['role_id' => App\Models\Role::create(['name' => 'Renewal proof unresolved', 'permissions' => [
    'admin.domains.view', 'admin.domains.manage-policy', 'admin.domains.settings.enom_answer', 'admin.domains.manage', 'admin.invoices.update',
]])->id]);
$settings = new StaffSettingsWrites($renewBindings);
// Not processed through the staff answer, with its own fresh registrar read; true when it is refused.
$record = static function ($op) use ($staff, $settings, $clock, $renewBindings, $bindings): bool {
    $op = $op->fresh(); app()->instance(AccountBindings::class, $renewBindings);
    $review = new Review($staff->id, $op->server_id, null, 'enom_answer',
        Review::ticket($staff->id, $op->server_id, null, 'enom_answer', Review::stamp($op->server_id, null)), 'Record renewal answer');
    try {
        $settings->run($review, ['operation_id' => $op->id, 'attempt_hash' => RegistrarAnswers::identity($op),
            'outcome' => 'not_processed', 'order_reference' => '', 'case_reference' => '',
            'evidence' => 'Registrar support checked the exact account and renewal attempt.', 'confirmed' => true], $clock->now());
    } catch (DomainException) { return true; }
    finally { app()->instance(AccountBindings::class, $bindings); }
    return false;
};
$credit = static fn () => PricingRule::minor((string) ($user->credits()->where('currency_code', 'USD')->value('amount') ?? '0.00'));
$polls = static fn ($op) => $op->fresh()->policy['renewal_polls'] ?? 0;
$check = static function ($op, $completion) use ($clock): void { Cache::flush(); $completion->run($op->id); $clock->instant = $clock->now()->modify('+10 minutes'); };
// A sent renewal whose reply was lost, 25 hours later, after one lagging check: Not processed is open to staff.
$lost = static function (string $name) use ($makeRenewal, $compose, $state, $clock, $check, $bindings): array {
    app()->instance(AccountBindings::class, $bindings);
    [$op, $d, $b] = $makeRenewal(placeholderComFixtureName($name));
    [$engine, $writer, $completion] = $compose($b); $state->lost = true;
    same('uncertain', $engine->run($op->id, $writer)->state, 'The sent renewal loses its reply');
    $state->lost = false; $state->fail = null; $state->after = '2027-10-18'; $state->expiry = '10/18/2027 5:00:00 AM';
    $clock->instant = $clock->now()->modify('+25 hours'); $check($op, $completion);
    return [$op, $completion];
};

// Clean: a check that finds nothing leaves Not processed to credit normally.
[$op, $completion] = $lost('proof-unresolved-clean-placeholder.com');
$before = $credit();
$clean = [$record($op), $credit() - $before > 0, $op->fresh()->state];
same([false, true, 'rejected'], $clean, 'After a clean check that found nothing, Not processed credits the payment: '.json_encode($clean));

// Window 1: Not processed arrives while a live check still waits on the reply that shows the renewal.
[$op, $completion] = $lost('proof-unresolved-live-placeholder.com');
$originalMoney = nativeFinancialSnapshot($op);
$before = $credit(); $priorState = $op->fresh()->state; $writes = $state->writes; $inner = null;
$state->duringCommand = ReadCommand::Info;
$state->during = static function () use ($op, $record, $state, &$inner): void {
    $inner = $record($op); $state->expiry = '10/18/2028 5:00:00 AM';
};
Cache::flush(); $completion->run($op->id); $state->expiry = '10/18/2027 5:00:00 AM';
$live = [$inner, $credit() - $before, $op->fresh()->state, RegistrarAnswers::renewalProof($op->fresh(), $op->fresh()->domain()->firstOrFail()), $record($op), $credit() - $before, $state->writes - $writes];
same($originalMoney, nativeFinancialSnapshot($op), 'The unresolved check leaves the original receipts and expiry intact');
$liveExpected = [true, 0, $priorState, true, true, 0, 0];

// Window 2: the check's Expiry reply shows the renewal, and every save of that proof meets a lock wait timeout. The check stops,
// its claim stays, and the next lagging check takes it over and counts the last poll. Not processed stays refused.
$failing = 0;
DB::listen(static function ($q) use (&$failing): void {
    if ($failing > 0 && DB::transactionLevel() === 1 && str_contains($q->sql, 'where "domains_operations"."id" = ?')) {
        $failing--; $e = new PDOException('Lock wait timeout exceeded'); $e->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded']; throw $e;
    }
});
app()->instance(AccountBindings::class, $bindings);
[$op, $d, $b] = $makeRenewal(placeholderComFixtureName('proof-unresolved-failed-placeholder.com'));
[$engine, $writer, $completion] = $compose($b);
$originalMoney = nativeFinancialSnapshot($op);
$before = $credit(); $writes = $state->writes;
$failed = null;
$state->afterWrite = static function () use ($op, $completion, $state, $clock, $check, $polls, &$failing, &$failed): void {
    // The sender has reached the registrar, but its acknowledgement is still in flight.
    $state->after = '2027-10-18'; $state->fail = ReadCommand::Order; $clock->instant = $clock->now()->modify('+25 hours');
    for ($i = 1; $i < OperationReconciliation::POLL_LIMIT; $i++) { $check($op, $completion); }
    $state->after = '2028-10-18'; $state->duringCommand = ReadCommand::Expiry;
    $state->during = static function () use (&$failing): void { $failing = 6; };
    $stopped = false; try { Cache::flush(); $completion->run($op->id); } catch (RuntimeException) { $stopped = true; }
    $fresh = $op->fresh();
    $failed = [$stopped, $failing, renewalObservation($fresh) !== null, renewalRead($fresh) !== null, $polls($op), $fresh->policy['status_check']['next_at'] - $clock->now()->getTimestamp()];
};
$reply = $engine->run($op->id, $writer);
same(['uncertain', 'accepted', 1], [$reply->state, renewalReply($reply)['outcome'], $state->writes - $writes],
    'The late acknowledgement is recorded after the proof write failed');
$state->after = '2027-10-18'; $state->duringCommand = null; $clock->instant = $clock->now()->modify('+1 hour');
$check($op, $completion); $fresh = $op->fresh();
$taken = [$polls($op), renewalRead($fresh)['unresolved'] ?? null, isset(renewalRead($fresh)['token']),
    $record($op), $credit() - $before, $op->fresh()->state, $state->writes - $writes];
// Both windows are compared together, so a failure shows each one.
$windows = ['live' => $live, 'failed' => $failed, 'taken' => $taken];
same(['live' => $liveExpected, 'failed' => [true, 0, false, true, OperationReconciliation::POLL_LIMIT - 1, 1200],
    'taken' => [OperationReconciliation::POLL_LIMIT, true, false, true, 0, 'uncertain', 1]], $windows,
    'Not processed is refused while a check is live and after a failed proof save, even once the check is taken over: '.json_encode($windows));
same($originalMoney, nativeFinancialSnapshot($op), 'The unresolved check leaves the original receipts and expiry intact');
echo "Not processed waits for a live check and stays refused after a failed proof save.\n";
};
$cases['check-claim'] = static function () use ($clock, $renewBindings, $bindings, $user, $makeRenewal, $compose, $state): void {
app()->instance(Clock::class, $clock);
$staff = commerceUser();
$staff->update(['role_id' => App\Models\Role::create(['name' => 'Renewal check claim', 'permissions' => [
    'admin.domains.view', 'admin.domains.manage-policy', 'admin.domains.settings.enom_answer', 'admin.domains.manage', 'admin.invoices.update',
    'admin.domains.operations.resume_reads',
]])->id]);
$settings = new StaffSettingsWrites($renewBindings);
// Not processed through the staff answer, with its own fresh registrar read; true when it is refused.
$record = static function ($op) use ($staff, $settings, $clock, $renewBindings, $bindings): bool {
    $op = $op->fresh(); app()->instance(AccountBindings::class, $renewBindings);
    $review = new Review($staff->id, $op->server_id, null, 'enom_answer',
        Review::ticket($staff->id, $op->server_id, null, 'enom_answer', Review::stamp($op->server_id, null)), 'Record renewal answer');
    try {
        $settings->run($review, ['operation_id' => $op->id, 'attempt_hash' => RegistrarAnswers::identity($op),
            'outcome' => 'not_processed', 'order_reference' => '', 'case_reference' => '',
            'evidence' => 'Registrar support checked the exact account and renewal attempt.', 'confirmed' => true], $clock->now());
    } catch (DomainException) { return true; }
    finally { app()->instance(AccountBindings::class, $bindings); }
    return false;
};
$resume = static function ($op) use ($staff, $clock): void {
    $op = $op->fresh(); $d = $op->domain()->firstOrFail();
    (new StaffOperations($clock))->run($staff, (int) $d->id, (int) $op->id, 'resume_reads',
        StaffOperationReview::ticket((int) $staff->id, (int) $d->id, (int) $op->id, 'resume_reads', StaffOperationReview::stamp($op, $d), $clock), 'Check the registrar again.');
};
$staffCheck = static function ($op, $completion): bool { try { $completion->run($op->id, staff: true); } catch (StaffReviewRefused) { return true; } return false; };
$credit = static fn () => PricingRule::minor((string) ($user->credits()->where('currency_code', 'USD')->value('amount') ?? '0.00'));
$polls = static fn ($op) => $op->fresh()->policy['renewal_polls'] ?? 0;
$check = static function ($op, $completion) use ($clock): void { Cache::flush(); $completion->run($op->id); $clock->instant = $clock->now()->modify('+10 minutes'); };
app()->instance(AccountBindings::class, $bindings);

// Four lagging checks; the fifth sees the renewal in its Expiry reply. While its last read is on the way, a newer cron check, a
// staff check and Not processed all arrive with lagging reads. Neither check reads, the proof saved with that reply refuses Not
// processed, and the fifth check saves its poll.
[$op, $d, $b] = $makeRenewal(placeholderComFixtureName('check-claim-race-placeholder.com'));
[$engine, $writer, $completion] = $compose($b);
same('pending', $engine->run($op->id, $writer)->state, 'The renewal was sent once');
$originalMoney = nativeFinancialSnapshot($op); $sentCount = $state->writes;
$state->after = '2027-10-18'; $state->fail = ReadCommand::Order; $clock->instant = $clock->now()->modify('+25 hours');
for ($i = 1; $i < OperationReconciliation::POLL_LIMIT; $i++) { $check($op, $completion); }
same(OperationReconciliation::POLL_LIMIT - 1, $polls($op), 'Four lagging checks counted');
$before = $credit(); $priorState = $op->fresh()->state; $inner = [];
$state->after = '2028-10-18'; $state->duringCommand = ReadCommand::Order;
$state->during = static function () use ($op, $completion, $state, $record, $staffCheck, $polls, &$inner): void {
    $state->after = '2027-10-18'; $calls = count($state->calls);
    $completion->run($op->id); $inner['cron'] = [count($state->calls) - $calls, $polls($op)];
    $inner['staff'] = $staffCheck($op, $completion);
    $inner['not_processed_refused'] = $record($op);
    $state->after = '2028-10-18'; $state->duringCommand = null;
};
Cache::flush(); $completion->run($op->id); $fresh = $op->fresh();
$actual = [$inner, $polls($op), (renewalObservation($fresh)['identity'] ?? null) === RegistrarAnswers::identity($fresh), renewalRead($fresh) !== null,
    $credit() - $before, $fresh->state];
same([['cron' => [0, 4], 'staff' => true, 'not_processed_refused' => true], 5, true, false, 0, $priorState], $actual,
    'A running check keeps other checks and Not processed out, then saves its poll and proof: '.json_encode($actual));
$state->after = '2027-10-18';
same([true, 0], [$record($op), $credit() - $before], 'Later lagging reads cannot record Not processed for the observed renewal');

same([$sentCount, $originalMoney], [$state->writes, nativeFinancialSnapshot($op)], 'A refused answer preserves expiry, receipts and customer funds without another send');
// A check that died after its Expiry reply showed the renewal: other checks wait while its claim is live, the proof saved with
// that reply refuses Not processed once the claim expires, and the next check takes the claim over and counts its poll. The claim
// stays as an unresolved mark, so Not processed stays refused.
[$op, $d, $b] = $makeRenewal(placeholderComFixtureName('check-claim-stale-placeholder.com'));
[$engine, $writer, $completion] = $compose($b);
same('pending', $engine->run($op->id, $writer)->state, 'The second renewal was sent once');
$state->after = '2027-10-18'; $state->fail = ReadCommand::Order; $clock->instant = $clock->now()->modify('+25 hours');
for ($i = 1; $i < OperationReconciliation::POLL_LIMIT; $i++) { $check($op, $completion); }
// Fixture for a lost worker: the claim a real check took in its first locked step, restored after that check's save,
// as if the worker had died during its last read.
$lost = null; $state->after = '2028-10-18'; $state->duringCommand = ReadCommand::Order;
$state->during = static function () use ($op, &$lost) { $lost = renewalRead($op->fresh()); };
$check($op, $completion); $state->after = '2027-10-18';
$fresh = $op->fresh(); setRenewalRead($fresh, $lost); $fresh->update(['policy' => [...$fresh->policy, 'renewal_polls' => OperationReconciliation::POLL_LIMIT - 1]]);
$clock->instant = $clock->now()->modify('-10 minutes'); $calls = count($state->calls);
Cache::flush(); $completion->run($op->id); $live = [is_array($lost), count($state->calls) - $calls, $polls($op), $staffCheck($op, $completion)];
same([true, 0, OperationReconciliation::POLL_LIMIT - 1, true], $live, 'A live claim keeps the next checks from reading: '.json_encode($live));
$clock->instant = $clock->now()->modify('+'.(OperationReconciliation::POLL_LIMIT * 600).' seconds'); $before = $credit();
same([true, 0, 'pending'], [$record($op), $credit() - $before, $op->fresh()->state === 'rejected' ? 'rejected' : 'pending'], 'A lost check\'s saved proof refuses Not processed after its claim expires');
$calls = count($state->calls); $check($op, $completion); $fresh = $op->fresh();
same([true, OperationReconciliation::POLL_LIMIT, true, false, true], [count($state->calls) > $calls, $polls($op), renewalRead($fresh)['unresolved'] ?? null,
    isset(renewalRead($fresh)['token']), $record($op)],
    'The next check takes over the expired claim and counts its poll; the lost check stays unresolved and Not processed refused');
// Only the locked projection fails. The clean read must release its claim even though Check status reports a refusal.
[$op, $d, $b] = $makeRenewal(placeholderComFixtureName('check-claim-busy-placeholder.com'));
[$engine, $writer, $completion] = $compose($b);
same('pending', $engine->run($op->id, $writer)->state, 'The renewal was sent once');
$state->after = '2027-10-18'; $state->fail = ReadCommand::Order;
$clock->instant = $clock->now()->modify('+25 hours');
for ($i = 1; $i < OperationReconciliation::POLL_LIMIT; $i++) { $check($op, $completion); }
$remaining = 0; $conflicts = 0;
App\Models\User::retrieved(static function ($owner) use ($user, &$remaining, &$conflicts): void {
    if ($owner->id !== $user->id || DB::transactionLevel() !== 1 || $remaining === 0) { return; }
    $remaining--; $conflicts++;
    $error = new PDOException('Synthetic owner lock wait'); $error->errorInfo = ['HY000', 1205, 'Synthetic'];
    throw new QueryException('sqlite', 'synthetic owner lock', [], $error);
});
$state->duringCommand = ReadCommand::Expiry;
$state->during = static function () use (&$remaining): void { $remaining = 2; };
Cache::flush();
$busy = $staffCheck($op, $completion); $afterBusy = $op->fresh(); $claimAfterBusy = renewalRead($afterBusy);
$state->duringCommand = null; $clock->instant = $clock->now()->modify('+10 minutes');
$before = $credit(); $writes = $state->writes; $check($op, $completion);
$refused = $record($op); $replay = $record($op);
$actual = [$busy, $conflicts, $claimAfterBusy === null, $afterBusy->policy['renewal_polls'],
    $refused, $replay, $credit() - $before, $state->writes - $writes];
same([true, 2, true, OperationReconciliation::POLL_LIMIT - 1, false, true, PricingRule::minor($op->amount), 0], $actual,
    'A clean read followed by contention leaves the last poll available and permits a later credit once: '.json_encode($actual));
echo "One registrar check runs at a time per renewal attempt.\n";
};
$cases['fresh-expiry'] = static function () use ($clock, $renewBindings, $bindings, $user, $makeRenewal, $compose, $state): void {
app()->instance(Clock::class, $clock);
app()->instance(AccountBindings::class, $renewBindings);
$staff = commerceUser();
$staff->update(['role_id' => App\Models\Role::create(['name' => 'Renewal money review', 'permissions' => [
    'admin.domains.view', 'admin.domains.manage-policy', 'admin.domains.settings.enom_answer', 'admin.domains.manage', 'admin.invoices.update',
]])->id]);
$settings = new StaffSettingsWrites($renewBindings);
$record = static function ($op) use ($staff, $settings, $clock): bool {
    $op = $op->fresh();
    $review = new Review($staff->id, $op->server_id, null, 'enom_answer',
        Review::ticket($staff->id, $op->server_id, null, 'enom_answer', Review::stamp($op->server_id, null)), 'Record renewal answer');
    try {
        $settings->run($review, ['operation_id' => $op->id, 'attempt_hash' => RegistrarAnswers::identity($op),
            'outcome' => 'not_processed', 'order_reference' => '', 'case_reference' => '',
            'evidence' => 'Registrar support checked the exact account and renewal attempt.', 'confirmed' => true], $clock->now());
    } catch (DomainException) { return true; }
    return false;
};
$credit = static fn () => PricingRule::minor((string) ($user->credits()->where('currency_code', 'USD')->value('amount') ?? '0.00'));
$stop = static function ($op, $completion) use ($clock): void {
    for ($i = 0; $i < OperationReconciliation::POLL_LIMIT; $i++) {
        Cache::flush(); $completion->run($op->id); $clock->instant = $clock->now()->modify('+10 minutes');
    }
    expect(RegistrarAnswers::ready($op->fresh(), $clock->now()), 'The stopped renewal offers a staff answer');
};

// The fresh expiry reply must remain within its deadline through the final money decision.
$delayFinalLock = false; $delayed = 0;
DB::connection()->beforeExecuting(static function (string $sql) use ($clock, &$delayFinalLock, &$delayed): void {
    if (!$delayFinalLock || DB::transactionLevel() !== 1 || !str_starts_with($sql, 'select')
        || !str_contains($sql, 'from "domains_operations"')) { return; }
    $delayFinalLock = false; $delayed++;
    $clock->instant = $clock->now()->modify('+31 seconds');
});
$results = []; $expected = [];
foreach (['malformed', 'lock-wait'] as $fault) {
    app()->instance(AccountBindings::class, $bindings);
    [$op, $d, $b] = $makeRenewal(placeholderComFixtureName('fresh-expiry-'.$fault.'-placeholder.com'));
    [$engine, $writer, $completion] = $compose($b);
    same('pending', $engine->run($op->id, $writer)->state, 'The renewal was sent once');
    $state->after = '2027-10-18'; $state->fail = ReadCommand::Order;
    $clock->instant = $clock->now()->modify('+25 hours'); $stop($op, $completion);
    app()->instance(AccountBindings::class, $renewBindings);
    if ($fault === 'malformed') { $state->after = 'unreadable'; }
    if ($fault === 'lock-wait') {
        $state->duringCommand = ReadCommand::Expiry;
        $state->during = static function () use (&$delayFinalLock): void { $delayFinalLock = true; };
    }
    $before = $credit(); $priorState = $op->fresh()->state; $refused = $record($op); $fresh = $op->fresh();
    $results[$fault] = [$credit() - $before, $fresh->state, MoneyFacts::authorization($fresh), $fresh->policy['enom_answer'] ?? null, $refused];
    $expected[$fault] = [0, $priorState, null, null, true];
    $state->fail = null; $state->after = '2027-10-18'; $state->duringCommand = null; $state->during = null;
}
same(1, $delayed, 'The simulated lock wait begins after the successful expiry reply');
same($expected, $results, 'Unconfirmed fresh expiry must refuse credit and preserve the unresolved renewal: '.json_encode($results));
echo "Unconfirmed fresh expiry refuses renewal credit.\n";
};
$cases['history-deadline'] = static function () use ($clock, $renewBindings, $bindings, $user, $makeRenewal, $compose, $state, $verify, $transport): void {
app()->instance(Clock::class, $clock);
app()->instance(AccountBindings::class, $renewBindings);
$staff = commerceUser();
$staff->update(['role_id' => App\Models\Role::create(['name' => 'Renewal money review', 'permissions' => [
    'admin.domains.view', 'admin.domains.manage-policy', 'admin.domains.settings.enom_answer', 'admin.domains.manage', 'admin.invoices.update',
]])->id]);
$settings = new StaffSettingsWrites($renewBindings);
$record = static function ($op) use ($staff, $settings, $clock): bool {
    $op = $op->fresh();
    $review = new Review($staff->id, $op->server_id, null, 'enom_answer',
        Review::ticket($staff->id, $op->server_id, null, 'enom_answer', Review::stamp($op->server_id, null)), 'Record renewal answer');
    try {
        $settings->run($review, ['operation_id' => $op->id, 'attempt_hash' => RegistrarAnswers::identity($op),
            'outcome' => 'not_processed', 'order_reference' => '', 'case_reference' => '',
            'evidence' => 'Registrar support checked the exact account and renewal attempt.', 'confirmed' => true], $clock->now());
    } catch (DomainException) { return true; }
    return false;
};
$credit = static fn () => PricingRule::minor((string) ($user->credits()->where('currency_code', 'USD')->value('amount') ?? '0.00'));
$stop = static function ($op, $completion) use ($clock): void {
    for ($i = 0; $i < OperationReconciliation::POLL_LIMIT; $i++) {
        Cache::flush(); $completion->run($op->id); $clock->instant = $clock->now()->modify('+10 minutes');
    }
    expect(RegistrarAnswers::ready($op->fresh(), $clock->now()), 'The stopped renewal offers a staff answer');
};

app()->instance(AccountBindings::class, $bindings);
[$op, $d, $b] = $makeRenewal(placeholderComFixtureName('history-deadline-proof-placeholder.com'));
[$engine, $writer] = $compose($b); $state->lost = true;
same('uncertain', $engine->run($op->id, $writer)->state, 'The original sent renewal loses its reply');
$sent = renewalSentAt($op);
HistoryAcceptances::save(new HistoryAcceptance($b, 'America/Los_Angeles', 0, 2592000, 'enom_renewal_v1'));
$wire = new class($transport, $state, $clock, $sent) implements Transport {
    public bool $unavailable = false; public int $details = 0;
    public function __construct(private Transport $domain, private object $state, private Clock $clock, private DateTimeImmutable $sent) {}
    public function send($env, ReadCommand $command, array $parameters, string $uid, string $token, int $timeoutMs): string {
        if (!in_array($command, [ReadCommand::Orders, ReadCommand::Order], true)) {
            return $this->domain->send($env, $command, $parameters, $uid, $token, $timeoutMs);
        }
        if ($this->unavailable) { throw new RuntimeException('Synthetic unavailable order history'); }
        $placed = $this->sent->modify('+1 second')->setTimezone(new DateTimeZone('America/Denver'))->format('n/j/Y g:i:s A');
        if ($command === ReadCommand::Orders) { return enomHistoryEnvelope(enomHistoryList(['9002'], $placed)); }
        $this->details++;
        $reply = enomHistoryDetail('9002', $this->state->name, $placed, '2028-10-18', '8.00', 1, $placed);
        $this->clock->instant = $this->clock->now()->modify('+300 seconds');
        return $reply;
    }
};
$registry = new RegistrarRegistry;
$registry->register('enom', ['token'], $verify, fn ($binding, $credentials) => new Driver(new ReadAdapter($binding, 'account-enom', $credentials['token'], $wire), ['com']));
$historyBindings = new AccountBindings($registry); $completion = new RenewalCompletion($historyBindings, $clock);
$state->after = '2027-10-18'; $clock->instant = $sent->modify('+25 hours'); Cache::flush();
$before = $credit(); $writes = $state->writes;
$completion->run($op->id);
same([1, 'uncertain', null], [$wire->details, $op->fresh()->state, \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($op)->settlement()], 'A matching charge arrived too late to complete the renewal');
$proof = renewalObservation($op);
$wire->unavailable = true;
for ($i = 1; $i < OperationReconciliation::POLL_LIMIT; $i++) {
    $clock->instant = $clock->now()->modify('+10 minutes'); Cache::flush(); $completion->run($op->id);
}
expect(RegistrarAnswers::ready($op->fresh(), $clock->now()), 'Unavailable later history stops at the read limit');
app()->instance(AccountBindings::class, $historyBindings);
$refused = $record($op); $fresh = $op->fresh();
$actual = [$credit() - $before, $fresh->state, MoneyFacts::authorization($fresh),
    $fresh->policy['enom_answer'] ?? null, $refused, is_array($proof) && ($proof['identity'] ?? null) === RegistrarAnswers::identity($fresh), $state->writes - $writes];
same([0, 'uncertain', null, null, true, true, 0], $actual,
    'A matching history charge at the deadline remains proof and prevents returning its payment: '.json_encode($actual));
$saved = renewalObservation($fresh);
same([$proof, true], [$saved, is_array($saved) && is_string($saved['identity'] ?? null) && hash_equals(RegistrarAnswers::identity($fresh), $saved['identity'])],
    'After the refused answer, the saved proof is unchanged and still names the current attempt');
echo "Late matching history charge protects renewal money.\n";
};
$cases['retained-proof'] = static function () use ($clock, $renewBindings, $bindings, $user, $makeRenewal, $compose, $state): void {
app()->instance(Clock::class, $clock);
app()->instance(AccountBindings::class, $renewBindings);
$staff = commerceUser();
$answerPermissions = ['admin.domains.view', 'admin.domains.manage-policy', 'admin.domains.settings.enom_answer'];
$staff->update(['role_id' => App\Models\Role::create(['name' => 'Renewal money review',
    'permissions' => [...$answerPermissions, 'admin.domains.manage', 'admin.invoices.update']])->id]);
$answerOnly = commerceUser();
$answerOnly->update(['role_id' => App\Models\Role::create(['name' => 'Renewal answer only', 'permissions' => $answerPermissions])->id]);
$settings = new StaffSettingsWrites($renewBindings);
$reviewFor = static fn ($op, $actor) => new Review($actor->id, $op->server_id, null, 'enom_answer',
    Review::ticket($actor->id, $op->server_id, null, 'enom_answer', Review::stamp($op->server_id, null)), 'Record renewal answer');
$record = static function ($op, ?Review $review = null, ?string $identity = null, string $outcome = 'not_processed') use ($staff, $settings, $clock, $reviewFor): bool {
    $op = $op->fresh();
    $review ??= $reviewFor($op, $staff);
    try {
        $settings->run($review, ['operation_id' => $op->id, 'attempt_hash' => $identity ?? RegistrarAnswers::identity($op),
            'outcome' => $outcome, 'order_reference' => $outcome === 'accepted' ? $op->provider_order_id : '', 'case_reference' => '',
            'evidence' => 'Registrar support checked the exact account and renewal attempt.', 'confirmed' => true], $clock->now());
    } catch (DomainException) { return true; }
    return false;
};
$credit = static fn () => PricingRule::minor((string) ($user->credits()->where('currency_code', 'USD')->value('amount') ?? '0.00'));
$stoppedRenewal = static function (string $name) use ($bindings, $makeRenewal, $compose, $state, $clock, $renewBindings) {
    app()->instance(AccountBindings::class, $bindings);
    [$op, , $binding] = $makeRenewal(placeholderComFixtureName($name));
    [$engine, $writer, $completion] = $compose($binding);
    same('pending', $engine->run($op->id, $writer)->state, 'The renewal was sent once');
    $state->after = '2027-10-18'; $state->fail = ReadCommand::Order;
    $clock->instant = $clock->now()->modify('+25 hours');
    for ($i = 0; $i < OperationReconciliation::POLL_LIMIT; $i++) {
        Cache::flush(); $completion->run($op->id); $clock->instant = $clock->now()->modify('+10 minutes');
    }
    expect(RegistrarAnswers::ready($op->fresh(), $clock->now()), 'The stopped renewal offers a staff answer');
    app()->instance(AccountBindings::class, $renewBindings);
    $state->fail = null;
    return $op;
};

// A refused answer that just saw the new expiry must protect the same attempt when subsequent reads lag.
$op = $stoppedRenewal('answer-retained-proof-placeholder.com');
$before = $credit(); $writes = $state->writes; $priorState = $op->fresh()->state;
$calls = count($state->calls);
$unauthorized = $record($op, $reviewFor($op, $answerOnly));
$stale = $record($op, identity: str_repeat('0', 64));
$invalidSubmissions = [$unauthorized, $stale, count($state->calls) - $calls, renewalRead($op->fresh())];

$review = $reviewFor($op, $staff);
$state->fail = ReadCommand::Info;
expect($record($op, $review), 'A read failure without any positive proof refuses the answer');
$afterHarmlessFailure = renewalRead($op->fresh());
$state->fail = null; $state->after = '2028-10-18';
Cache::flush();
expect($record($op, $review), 'Retrying the same review now sees the advanced expiry and refuses the answer');
$proof = renewalObservation($op->fresh());
$state->after = '2027-10-18';
$refused = $record($op); $fresh = $op->fresh(); $kept = renewalObservation($fresh);
$afterSavedProof = renewalRead($fresh);
$actual = [$credit() - $before, $fresh->state, MoneyFacts::authorization($fresh),
    $fresh->policy['enom_answer'] ?? null, $refused, is_array($proof) && $kept === $proof && ($kept['identity'] ?? null) === RegistrarAnswers::identity($fresh), $state->writes - $writes];
same([0, $priorState, null, null, true, true, 0], $actual,
    'Fresh positive proof survives refusal and later lagging reads without returning the renewal payment: '.json_encode($actual));
echo "A fresh advanced expiry protects later renewal answers.\n";

// The staff read sees a later expiry, but every attempt to save that proof times out.
$op = $stoppedRenewal('answer-unsaved-proof-placeholder.com');
$before = $credit(); $writes = $state->writes; $priorState = $op->fresh()->state;
$remaining = 0; $conflicts = 0;
DB::connection()->beforeExecuting(static function (string $sql) use (&$remaining, &$conflicts): void {
    if ($remaining === 0 || DB::transactionLevel() !== 1 || !str_starts_with($sql, 'select')
        || !str_contains($sql, 'from "domains_operations"')) { return; }
    $remaining--; $conflicts++;
    $error = new PDOException('Synthetic operation lock wait');
    $error->errorInfo = ['HY000', 1205, 'Synthetic operation lock wait'];
    throw $error;
});
$state->after = '2028-10-18';
$state->duringCommand = ReadCommand::Expiry;
$state->during = static function () use (&$remaining): void { $remaining = 6; };
Cache::flush();
expect($record($op), 'The fresh advanced expiry refuses the answer even when its proof cannot be saved');
same([6, 0, null], [$conflicts, $remaining, renewalObservation($op->fresh())],
    'All six proof writes met operation-lock timeouts and no proof was saved');

$state->after = '2027-10-18';
$clock->instant = $clock->now()->modify('+10 minutes');
Cache::flush();
$refused = $record($op); $fresh = $op->fresh();
$actual = [$credit() - $before, $fresh->state, MoneyFacts::authorization($fresh),
    $fresh->policy['enom_answer']['outcome'] ?? null, $refused, $state->writes - $writes];
same([0, $priorState, null, null, true, 0], $actual,
    'Unsaved positive proof still prevents credit, refund authorization, a rejected renewal or another send: '.json_encode($actual));

same([true, true, 0, null], $invalidSubmissions, 'Missing refund permission or a stale attempt hash prevents the fresh read and claim');
same([null, null], [$afterHarmlessFailure, $afterSavedProof], 'The staff read releases its claim after a harmless failure or a saved proof');
expect(!$record($op, outcome: 'accepted'), 'Staff can still record Processed while unsaved proof blocks the refund');
same(['accepted', 0, 0], [$op->fresh()->policy['enom_answer']['outcome'] ?? null, $credit() - $before, $state->writes - $writes],
    'Processed moves no money and sends no renewal');
// A failed read with no positive evidence leaves the same staff review available for a fresh attempt.
$op = $stoppedRenewal('answer-retry-placeholder.com');
$review = $reviewFor($op, $staff); $before = $credit(); $writes = $state->writes;
$state->fail = ReadCommand::Expiry; Cache::flush();
expect($record($op, $review), 'The failed expiry read refuses credit');
same([null, null, 0], [renewalRead($op->fresh()), $op->fresh()->policy['enom_answer'] ?? null, $credit() - $before],
    'The failed read releases its claim and moves no money');
$state->fail = null; Cache::flush();
expect(!$record($op, $review), 'A healthy read permits staff to retry with the same review');
expect($record($op, $review), 'The completed review cannot be replayed');
same(['rejected', 'not_processed', PricingRule::minor($op->amount), 0],
    [$op->fresh()->state, $op->fresh()->policy['enom_answer']['outcome'] ?? null, $credit() - $before, $state->writes - $writes],
    'The successful retry credits once without another send');
// A reply authorized under an old token cannot clear a successor or move money.
$op = $stoppedRenewal('answer-superseded-placeholder.com');
$before = $credit(); $writes = $state->writes; $successor = null;
$state->duringCommand = ReadCommand::Expiry;
$state->during = static function () use ($op, &$successor): void {
    $current = $op->fresh(); $claim = renewalRead($current);
    if ($claim === null) { return; }
    $successor = [...$claim, 'token' => str_repeat('a', 32), 'unresolved' => true];
    setRenewalRead($current, $successor);
};
Cache::flush();
$refused = $record($op); $fresh = $op->fresh();
same([true, true, null, 0, 0], [$refused, $successor !== null && renewalRead($fresh) === $successor,
    $fresh->policy['enom_answer'] ?? null, $credit() - $before, $state->writes - $writes],
    'The stale worker cannot authorize credit or clear the replacement claim');
};
nativeFixtureCases($cases, compact('bindings', 'clock', 'state', 'renewBindings'));
echo "Renewal proof after a lost reply refuses Not processed and keeps the money.\n"; $nativeSuccessful = true;
