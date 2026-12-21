<?php
// Synthetic Enom 444f31c claim/seal regressions; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureEnding = 'example.com';
require __DIR__.'/Support/reconciliation-fixture.php';
require __DIR__.'/Support/WireLimit.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
use App\Models\{Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{AdmittedRegistrarDriver, OperationPreflight, ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\{
    Capabilities, Capability, Disposition, DriverResult, Evidence, Money, RequestContext, ResultReason, SendState,
    Support,
};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Operations\{AdmittedOperation, DispatchReadiness};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{CheckoutEligibility, InvoiceBinding};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionAttempt, AttemptToken, OperationAttempts, OperationClaims, OperationWriter, Transition, WireOutcome,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCallLimit;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;

// Recovery needs the real claim/seal/financial wiring, but checkout is identical in every row.
$fixtureOperation = $new(reservedFixtureName('recovery.example.com'));
$restore = nativeFixtureCheckpoint();
$recover = static function () use ($restore, $fixtureOperation, $user, $clock): Operation {
    $restore();
    Illuminate\Support\Facades\Auth::setUser($user);
    Carbon\Carbon::setTestNow($clock->now()); Carbon\CarbonImmutable::setTestNow($clock->now());
    $op = $fixtureOperation->fresh();
    same($fixtureOperation->getRawOriginal(), $op->getRawOriginal(), 'Recovery starts from the exact paid checkout');
    return $op;
};

// Active duplicates cannot claim. An expired unsealed worker is fenced before readmission.
$recoveryCases = ['unsealed', 'sealed'];
foreach ($recoveryCases as $phase) {
    $seal = $phase === 'sealed';
    $op = $recover(); [$claimed, $domain, $binding] = $claims->claim($op->id);
    $nativeBeforeDuplicate = nativeFinancialSnapshot($op);
    $duplicate = $assertNoSend($op, $claimed->fresh()->state);
    $live = $duplicate->acquisitionAttemptFacts();
    same([$claimed->acquisitionWorker->attemptId, true, false], [$live?->token->attemptId, $live?->claiming($clock->now()), $live?->sealed()], 'The duplicate leaves the original claim live and unsealed');
    same($nativeBeforeDuplicate, nativeFinancialSnapshot($op), 'Active duplicate worker preserves native/financial state');
    if ($seal) { $ready = $preflight->inspect($claimed, $domain, new RequestContext($binding, Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background, $now->modify('+300 seconds'), new Paymenter\Extensions\Servers\Domains\Data\RequestBudget(10), $clock)); $claims->seal($claimed, $ready, $clock->now()); }
    $clock->instant = $clock->instant->modify('+361 seconds');
    if ($seal) {
        $result = $assertNoSend($op, 'uncertain');
        same('stale_claim', $result->safe_code, 'Expired sealed worker requires reconciliation');
    } else {
        $calls = $writer->calls;
        $result = $engine->execute($op->id);
        same($calls + 1, $writer->calls, 'Readmission gives the fresh worker one send');
        same('sealed', ($result->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Only the replacement can seal');
        $original = $claimed->acquisitionAttempt();
        $resumed = $result->acquisitionAttempt();
        $admission = OperationAttempts::evidence((int) $result->id, $resumed->facts->token->attemptId, 'admission')['evidence'];
        same($original->originId(), $admission['funding_reference']['origin_attempt_id'] ?? null, 'The replacement seal names the original claim');
        expect(!array_key_exists('funding', $admission), 'The seal does not duplicate original funding');
        same($original->claimFunding(), $resumed->claimFunding(), 'Readmission preserves frozen funding');
        same($original->claimFunding(), $resumed->sealFunding(), 'A fresh read resolves the seal to original funding');
        expect(OperationAttempts::attempt($claimed->acquisitionWorker)->released, 'Readmission retires the original worker');
    }
    $clock->instant = $clock->instant->modify('-361 seconds');
}
// An expired original worker must leave the unsealed claim for the next admission.
foreach ([false, true] as $fail) {
    $op = $recover(); $preflight->fail = $fail;
    $preflight->during = static fn () => $clock->instant = $clock->instant->modify('+361 seconds');
    $before = $writer->calls; $result = $engine->execute($op->id); same($before, $writer->calls, 'Expired worker sends nothing');
    same(null, $result->safe_code, 'An expired unsealed worker cannot leave a purchase reconciliation hold');
    same('absent', ($result->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Expired worker cannot seal');
    $left = $result->acquisitionAttemptFacts();
    same([false, false], [$left?->sealed(), $left?->released], 'The expired claim is left unreleased for the next admission');
    $clock->instant = $clock->instant->modify('-361 seconds'); $preflight->during = null; $preflight->fail = false;
}
$op = $recover(); $preflight->during = static fn () => $clock->instant = $clock->instant->modify('+276 seconds');
$assertNoSend($op); $clock->instant = $clock->instant->modify('-276 seconds'); $preflight->during = null;
// Frozen source dispatch-CAS scenarios: changed claim identity/state must defeat the old worker.
foreach (['held', 'replacement'] as $change) {
    $op = $recover(); $before = $writer->calls; $old = null;
    $preflight->during = static function ($claimed) use ($change, $clock, &$old): void {
        $old = $claimed->acquisitionWorker->attemptId;
        if ($change === 'held') { $claimed->fresh()->update(['state' => 'held']); }
        else {
            DB::transaction(static function () use ($claimed, $clock): void {
                Operation::whereKey($claimed->id)->lockForUpdate()->firstOrFail();
                $writer = OperationWriter::at($clock->now());
                $prior = $claimed->acquisitionWorker;
                same(Transition::Applied, $writer->releasePreSeal($prior), 'Retire the old unsealed worker');
                $successor = $writer->claim((int) $claimed->id, AcquisitionAttempt::key($claimed->action),
                    $clock->now()->modify('+300 seconds'), ['digest' => $claimed->acquisitionAttempt()->digest(), 'origin_attempt_id' => $prior->attemptId]);
                expect($successor instanceof AttemptToken, 'A different worker now owns the claim');
            });
        }
    };
    $result = $engine->execute($op->id); same($before, $writer->calls, 'Old claim cannot dispatch after concurrent replacement');
    if ($change === 'held') { same('held', $result->state, 'Concurrent hold preserved'); }
    else {
        $successor = $result->acquisitionAttemptFacts();
        expect($successor !== null && $successor->token->attemptId !== $old && $successor->claiming($clock->now()) && !$successor->sealed() && !$successor->released,
            'The successor keeps its live unsealed claim');
    }
    $preflight->during = null;
}
// A failed seal write rolls back the marker and permits no send.
$op = $recover(); $failSeal = true;
Operation::updating(static function ($current) use ($op, &$failSeal): void {
    if ($failSeal && $current->id === $op->id && (($current->acquisitionAttempt()?->attempt() ?? [])['seal'] ?? null) === 'sealed') {
        $failSeal = false; throw new RuntimeException('Synthetic seal persistence failure');
    }
});
$result = $assertNoSend($op); expect(!$failSeal, 'Seal persistence fault injected'); same('absent', ($result->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Rolled-back seal remains absent');
$op = $recover();
Operation::create(['domain_id' => $op->domain_id, 'service_id' => $op->service_id, 'server_id' => $op->server_id,
    'registrar_key' => $op->registrar_key, 'account_fingerprint' => $op->account_fingerprint, 'authority_generation' => 1,
    'operation_key' => 'prior-uncertain', 'action' => 'renew', 'term' => 1, 'state' => 'uncertain']);
$assertNoSend($op);
// Leave a complete request plus 30 seconds for evidence persistence before the worker alarm.
foreach ([175, 244, 245] as $elapsed) {
    $op = $recover(); $before = $writer->calls;
    $preflight->during = static fn () => $clock->instant = $clock->instant->modify('+'.$elapsed.' seconds');
    same('uncertain', $engine->execute($op->id)->state, 'Bounded slow preflight retains dispatch lease');
    same($before + 1, $writer->calls, 'Full request boundary permits one send: '.$elapsed);
    same($now->modify('+'.(RunOperation::EXECUTION_SECONDS-RunOperation::FINISH_SECONDS).' seconds')->format(DATE_ATOM), $writer->context->deadline->format(DATE_ATOM), 'Dispatch deadline leaves the finish margin');
    $clock->instant = $clock->instant->modify('-'.$elapsed.' seconds'); $preflight->during = null;
}
// Refusing the last request leaves an unsealed, recoverable operation with its funding intact.
foreach ([246, 275] as $elapsed) {
    $op = $recover(); $money = $nativeMoney();
    $preflight->during = static fn () => $clock->instant = $clock->instant->modify('+'.$elapsed.' seconds');
    $result = $assertNoSend($op);
    same('pre_send_interrupted', $result->safe_code, 'Finish headroom refusal uses the current pre-send hold');
    same('absent', ($result->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Deadline refusal cannot seal');
    same('definitely_unsent', ($result->acquisitionAttempt()?->attempt() ?? [])['send_state'], 'Deadline refusal is recoverable without send evidence');
    expect(!array_key_exists('execution', $result->acquisitionAttempt()?->attempt()), 'Unsent deadline refusal records no execution');
    same($money, $nativeMoney(), 'Deadline refusal preserves native funding');
    $clock->instant = $clock->instant->modify('-'.$elapsed.' seconds'); $preflight->during = null;
}
// A second physical preflight read after entry +270 must be stopped by the shared context.
$op = $recover(); $entry = $clock->now(); $before = $writer->calls; $readStopped = false;
$preflight->during = static function ($op, $domain, $context) use ($clock, $entry, &$readStopped): void {
    $clock->instant = $entry->modify('+271 seconds');
    try { $context->claimRead($context->binding); }
    catch (RuntimeException) { $readStopped = true; throw new RuntimeException('Synthetic preflight deadline'); }
};
$engine->execute($op->id);
same(true, $readStopped, 'Preflight requests share the worker finish cap');
same($before, $writer->calls, 'Exhausted preflight cannot dispatch');
same('absent', ($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Exhausted preflight stays unsealed');
$clock->instant = $entry; $preflight->during = null;
// Simulate waiting on the claim's first locking read, before the claim time is sampled.
$waiting = false; $wait = 0;
DB::listen(static function ($query) use (&$waiting, $clock, &$wait): void {
        if ($waiting && str_contains($query->sql, '"users"')) {
            $waiting = false; $clock->instant = $clock->instant->modify('+'.$wait.' seconds');
        }
});
foreach ([44, 46] as $wait) {
    $op = $recover(); $entry = $clock->now(); $before = $writer->calls; $waiting = true;
    $preflight->during = static fn () => $clock->instant = $clock->instant->modify('+200 seconds');
    $result = $engine->execute($op->id); $waiting = false;
    same($entry->modify('+'.$wait.' seconds')->format(DATE_ATOM), $result->acquisitionStart()->format(DATE_ATOM), 'Claim wait precedes durable start');
    same($before + ($wait === 44 ? 1 : 0), $writer->calls, 'Claim lock wait consumes the worker window');
    same($wait === 44 ? 'uncertain' : 'held', $result->state, 'Claim wait keeps the ordinary safe outcome');
    if ($wait === 46) { same('absent', ($result->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Claim wait refuses before seal'); }
    $clock->instant = $entry; $preflight->during = null;
}
// Late same-worker facts survive expiry or another worker's stale classification without reopening authority.
foreach (['expired', 'swept', 'read cap'] as $late) {
    $op = $recover(); $before = $writer->calls;
    $writer->during = static function ($saved) use ($clock, $engine, $late, $claims, $reconcile): void {
        $clock->instant = $clock->instant->modify('+361 seconds');
        if ($late !== 'expired') {
            if ($late === 'read cap') {
                app()->instance(Runtime::class, new stdClass);
                $limiter = new WireLimit(1);
                $limiter->onAcquire = static function (): void { throw new EnomTestCallLimit('over_limit'); };
                app()->instance(ReadLimiter::class, $limiter);
                try {
                    $checked = $reconcile->run($saved->id);
                    same(['uncertain', 'enom_test_reconciliation_call_cap'], [$checked->state, $checked->safe_code], 'Read cap changes diagnostic after expiry');
                } finally {
                    app()->offsetUnset(Runtime::class); app()->offsetUnset(ReadLimiter::class);
                }
            } else {
                same('uncertain', $engine->execute($saved->id)->state, 'Concurrent worker quarantines stale claim');
            }
            $token = $saved->acquisitionAttemptFacts()->token;
            $stale = new AttemptToken($token->operationId, $token->stepId, $token->attemptId, $token->ordinal, str_repeat('e', 32));
            $foreign = clone $saved; $foreign->acquisitionWorker = $stale;
            $claims->finish($foreign);
            DB::transaction(static function () use ($saved, $clock, $stale): void {
                Operation::whereKey($saved->id)->lockForUpdate()->firstOrFail();
                same(Transition::Stale, OperationWriter::at($clock->now())->recordReply($stale, WireOutcome::unknown()), 'Foreign worker cannot record a late reply');
                same(null, OperationAttempts::evidence($stale->operationId, $stale->attemptId, 'reply'), 'Only the original worker can retain the response');
            });
        }
    };
    $result = $engine->execute($op->id); same($before + 1, $writer->calls, 'Late response never resends');
    same('uncertain', $result->state, 'Late response remains uncertain');
    same('unknown', $result->acquisitionAttempt()?->reply()['evidence']['execution']['disposition'] ?? null, 'The matching late worker retains its normalized result');
    same($late === 'read cap' ? 'enom_test_reconciliation_call_cap' : 'stale_claim', $result->safe_code, 'Late facts preserve quarantine');
    $clock->instant = $clock->instant->modify('-361 seconds'); $writer->during = null; $assertNoSend($result, 'uncertain');
}
foreach (['consume', 'binding'] as $failure) {
    $op = $recover(); $writer->consume = $failure !== 'consume'; $writer->wrongBinding = $failure === 'binding';
    $result = $engine->execute($op->id); same('uncertain', $result->state, 'Invalid bridge result cannot complete');
    expect(array_key_exists('execution', $result->acquisitionAttempt()?->attempt()) && ($result->acquisitionAttempt()?->attempt() ?? [])['execution'] === null, 'Rejected bridge result stays recorded-null');
    $writer->consume = true; $writer->wrongBinding = false;
}
commerceReject(fn () => clone $engine); commerceReject(fn () => serialize($engine));
// Old bindings survive future seller changes and flags; seller policy is not dispatch authority.
$op = $recover(); activeFixtureSeller($fixturePorts,'example.com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','example.com')->value('revision'), $tlds[1]->server_id, true, true);
$tlds[0]->update(tldColumns(['enabled' => false, 'register_enabled' => false],$tlds[0]));
same('uncertain', $engine->execute($op->id)->state, 'Paid prior seller dispatches after switch and sale withdrawal');
echo "Operation expiry, late evidence and one-attempt recovery checks passed\n";
$nativeSuccessful = true;
