<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native send bounds with local provider responses.
declare(strict_types=1);
require __DIR__.'/Support/management-send-bound.php';
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
// A throwing second read consumes both wires, but never appends completed history.
[$d, $working, $op] = $uncertain('bound-throw');
$driver = new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management(
    $working->capabilities()->binding,
    static function ($origin, $command, $parameters, $timeout) use ($exchange): string {
        $reply = $exchange($origin, $command, $parameters, $timeout);
        if ($command === 'GetRegLock') { throw new RuntimeException('Offline transport failure.'); }
        return $reply;
    });
for ($i = 2; $i <= 20; $i++) {
    $before = count($state->calls);
    $management->reconcile($op->id, $driver);
    same($before + 2, count($state->calls), 'Throwing read reaches both provider fakes');
    same($i, $op->fresh()->managementAttempt()->observations, 'Throwing read consumes one durable observation');
    same(1, count($op->fresh()->managementAttempt()->reads), 'Throwing read adds no completed history');
}
$before = count($state->calls);
for ($i = 0; $i < 2; $i++) { $management->reconcile($op->id, $driver); $management->run($op->id, $driver); }
same($before, count($state->calls), 'Fast observation limit refuses repeated entries before I/O');
same(42, $before, 'Unhindered case uses 1 prepare + 1 write + 20 pairs');
// An outage that outlasts those reads still ends: six hours on, the registrar answers and shows the change, sent once.
$clock->instant = $clock->now()->modify('+6 hours'); $state->locked = false; Cache::flush();
same('succeeded', $management->reconcile($op->id, $working)->state, 'A change whose reply was lost in a long outage ends once the registrar answers');
same(1, count(array_filter($state->calls, static fn ($call) => $call[0] === 'SetRegLock')), 'It was sent once');

// Our own call limit and busy write slot use no try, so the change waits for as long as they last and then sends once.
[$d, $driver] = $holding(placeholderComFixtureName('bound-defer-placeholder.com'));
$state->apply = false;
$op = $submit($d, $driver, 'lock', ['locked' => false]);
for ($i = 1; $i <= 7; $i++) {
    $state->during = static function () use ($op, $i): void {
        if ($i % 2) { throw new ReadDeferred('Account read budget unavailable.'); }
        Cache::put('domains-write-slot:'.$op->account_fingerprint, true, 25);
    };
    same('queued', $management->run($op->id, $driver)->state, 'Preparation defers before seal');
    same([], $op->fresh()->managementAttempt()->deferrals, 'Our own limit uses no try');
    same(false, isset($op->fresh()->managementAttempt()->observations), 'Unsealed preparation has no readback');
    same($i, count($state->calls), 'Each deferred preparation used one ownership wire');
    Cache::flush();
}
same('uncertain', $management->run($op->id, $driver)->state, 'The change sends once the limit clears');
for ($i = 1; $i < 20; $i++) { $management->reconcile($op->id, $driver); }
same(49, count($state->calls), 'Seven deferred prepares + 1 prepare + 1 write + 20 pairs');
same(20, count($op->fresh()->managementAttempt()->reads), 'Completed history remains bounded at twenty');
$before = count($state->calls);
$management->reconcile($op->id, $driver);
same($before, count($state->calls), 'Full history refuses before I/O');

// The second observer enters while the first is outside locks at its last slot.
[$d, $driver, $op] = $uncertain('bound-concurrent');
for ($i = 1; $i < 19; $i++) { $management->reconcile($op->id, $driver); }
$other = new DomainManagement($bindings, $clock, new WriteFeatures(management: true), true);
$before = count($state->calls);
$state->during = static function () use ($other, $op, $driver, $state): void {
    same(20, $op->fresh()->managementAttempt()->observations, 'Last slot committed before provider callback');
    $before = count($state->calls); $other->reconcile($op->id, $driver);
    same($before, count($state->calls), 'Concurrent observer cannot spend the same last slot');
};
$management->reconcile($op->id, $driver);
same($before + 2, count($state->calls), 'Exactly one final observation reaches provider fakes');

$nativeSuccessful=true;echo "Management fast send bounds passed.\n";
