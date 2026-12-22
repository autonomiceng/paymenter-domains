<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/stored-waits.php';
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
require_once __DIR__.'/reserved-fixtures.php';

\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();
$queueRoot = Illuminate\Support\Facades\Queue::getFacadeRoot();
try {
    foreach (['queued', 'checkout'] as $case) {
        Illuminate\Support\Facades\Queue::fake([Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class]);
        $op = $new(reservedFixtureName('rate-'.$case.'.example.com'));
        // A paid checkout waits for its worker in the payment wait; the queued case is released work.
        if ($case === 'queued') { $op->update(['state' => 'queued']); }
        else { StoredWait::paidUnclaimed($op)->check('Paid checkout waits for its worker'); }
        $entry = $clock->now(); $writer->blockedUntil = $entry->modify('+60 seconds');
        $before = $writer->calls; $reads = $preflight->calls; $money = $nativeMoney();
        $runtime = new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch($clock);
        $runtime->enqueue($op->id);
        same(1, Illuminate\Support\Facades\Queue::pushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class)->count(), 'Initial work is queued');
        // The first paid wake records the new account decision; the rate refusals below change nothing.
        $op = $op->fresh(); expect(isset($op->policy['new_account_review']), 'First wake records the order decision');
        $original = $op->getRawOriginal(); $evidence = MoneyFacts::stored($op);
        if ($case === 'queued') { $engine->execute($op->id); same('queued', $op->fresh()->state, 'Preclaim rate refusal keeps released work queued'); }
        else { checkedWait(StoredWait::paidUnclaimed($op), fn () => $engine->execute($op->id), fn () => $writer->calls, 'Preclaim rate refusal retains the unclaimed wait'); }
        $result = $op->fresh();
        foreach (['safe_code'] as $field) {
            same($original[$field], $result->getRawOriginal($field), 'Preclaim rate refusal preserves '.$field);
        }
        same($evidence, MoneyFacts::stored($result), 'Preclaim rate refusal preserves money evidence');
        same($reads, $preflight->calls, 'Rate refusal occurs before preflight');
        same($before, $writer->calls, 'Rate refusal sends nothing');
        same($money, $nativeMoney(), 'Rate refusal leaves native funding intact');
        (new Illuminate\Bus\UniqueLock(Illuminate\Support\Facades\Cache::store()))->release(new Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($op->id));
        $clock->instant = $entry->modify('+59 seconds'); $runtime->enqueue($op->id);
        // A repeated wake must still wait for the account's rate slot, even if a job is delivered.
        same($original, $engine->execute($op->id)->getRawOriginal(), 'Early rate retry preserves unclaimed work');
        same([$reads, $before, $money], [$preflight->calls, $writer->calls, $nativeMoney()], 'Rate retry before 60 seconds does no preflight, send or money work');
        $clock->instant = $entry->modify('+60 seconds');
        (new Illuminate\Bus\UniqueLock(Illuminate\Support\Facades\Cache::store()))->release(new Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($op->id));
        $queued = Illuminate\Support\Facades\Queue::pushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class)->count();
        $runtime->enqueue($op->id);
        same($queued + 1, Illuminate\Support\Facades\Queue::pushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class)->count(), 'Retry is queued when the rate interval expires');
        same('uncertain', $engine->execute($op->id)->state, 'Expired rate slot allows ordinary dispatch');
        expect($op->fresh()->acquisitionStart() !== null, 'Retry claims after the rate interval');
        $engine->execute($op->id);
        same($before + 1, $writer->calls, 'Rate retry and replay send exactly once');
        $clock->instant = $entry; $writer->blockedUntil = null;
    }
    $op = $new(reservedFixtureName('write-disabled-release.example.com')); $writer->disabled = true; $before = $writer->calls;
    $held = $engine->execute($op->id);
    same('held', $held->state, 'Disabled writes still require a hold');
    same('write_disabled', $held->safe_code, 'Disabled write hold retains its reason');
    same(null, $held->acquisitionStart(), 'Disabled write remains unclaimed');
    same($before, $writer->calls, 'Disabled write sends nothing');
    $writer->disabled = false;
    DB::transaction(function () use ($op, $clock): void {
        $locks = Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($op->domain);
        HeldRelease::release($locks['operations']->firstWhere('id', $op->id), $locks, $clock)->requireApplied();
    });
    same('queued', $op->fresh()->state, 'Staff release restores an ordinary disabled-write hold');
    same(null, $op->fresh()->safe_code, 'Staff release clears the disabled-write hold reason');
} finally {
    $writer->disabled = false; $writer->blockedUntil = null;
    $clock->instant = $now;
    Illuminate\Support\Facades\Queue::swap($queueRoot);
}
