<?php
// Synthetic entry-budget regressions; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/management.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;

// Exercise the real monotonic branch and cleanup independently of the synthetic wait clock. The test sets wall time
// through the framework clock and elapsed time through the clock's source, so a wall step during entry is visible.
$elapsed = 0; $systemClock = new \Paymenter\Extensions\Servers\Domains\Support\SystemClock(static function () use (&$elapsed): int { return $elapsed; });
$entryDeadline = \Paymenter\Extensions\Servers\Domains\Operations\Work\EntryDeadline::class;
$framework = Carbon\CarbonImmutable::getTestNow(); $entry = new DateTimeImmutable('2026-10-18T12:00:00Z'); $utc = new DateTimeZone('UTC');
try {
    foreach ([270, 250] as $seconds) {
        Carbon\CarbonImmutable::setTestNow($entry); $elapsed = 0;
        $deadline = $entryDeadline::run($systemClock, static function ($deadline) use ($systemClock, $entry, $utc, &$elapsed) {
            try { $systemClock->withinExecution(static fn () => null); expect(false, 'Entry work must run in monotonic scope'); }
            catch (LogicException $error) { same('Nested execution clock scope.', $error->getMessage(), 'Real execution scope active'); }
            same('UTC', $deadline->getTimezone()->getName(), 'Absolute deadline is UTC');
            // The wall clock steps back an hour while 1.5 seconds pass: the execution clock counts only elapsed time.
            Carbon\CarbonImmutable::setTestNow($entry->modify('-1 hour')); $elapsed = 1500000000;
            same($entry->modify('+1500 milliseconds')->format('Y-m-d\\TH:i:s.u'), $systemClock->now()->setTimezone($utc)->format('Y-m-d\\TH:i:s.u'),
                'Execution clock follows elapsed time across a wall step');
            return $deadline;
        }, $seconds);
        same($entry->modify('+'.$seconds.' seconds')->format('Y-m-d\\TH:i:s.u'), $deadline->format('Y-m-d\\TH:i:s.u'), 'Deadline is the entry instant plus the explicit budget');
        same($entry->modify('-1 hour')->format(DATE_ATOM), $systemClock->now()->setTimezone($utc)->format(DATE_ATOM), 'Clock returns to wall time after entry');
    }
} finally { Carbon\CarbonImmutable::setTestNow($framework); }
try { $entryDeadline::run($systemClock, static fn () => throw new RuntimeException('synthetic scope failure')); }
catch (RuntimeException $error) { same('synthetic scope failure', $error->getMessage(), 'Entry exception propagates'); }
same('released', $entryDeadline::run($systemClock, static fn () => 'released'), 'Exception releases execution scope');
// With no FakeClock bound, the after-boot framework clock is wall time, and its UTC instant stays wall time under a
// non-UTC site zone, so the execution origin is not shifted by the zone offset.
$clockContract = \Paymenter\Extensions\Servers\Domains\Contracts\Clock::class; $priorClock = app($clockContract);
$priorZone = date_default_timezone_get(); $priorNow = Carbon\CarbonImmutable::getTestNow(); $elapsed = 0;
try {
    app()->instance($clockContract, $systemClock); date_default_timezone_set('America/Los_Angeles'); nativeFixtureClockFollow();
    $before = time(); $origin = $systemClock->withinExecution(static fn () => $systemClock->now()); $after = time();
    expect($before <= $origin->getTimestamp() && $origin->getTimestamp() <= $after, 'Wall fallback keeps the UTC execution origin: '.json_encode([$before, $origin->format(DATE_ATOM), $after]));
} finally { date_default_timezone_set($priorZone); app()->instance($clockContract, $priorClock); Carbon\CarbonImmutable::setTestNow($priorNow); }

$waiting = false; $wait = 0;
DB::listen(static function ($query) use (&$waiting, &$wait, $clock): void {
    if ($waiting && str_contains($query->sql, '"users"')) {
        $waiting = false; $clock->instant = $clock->now()->modify('+'.$wait.' seconds');
    }
});
$noSend = static function ($op, array $money) use ($nativeMoney, $state): void {
    $op->refresh(); same('held', $op->state, 'Deadline refusal holds claimed management');
    same(false,$op->managementAttempt()->sealed(), 'Deadline refusal precedes seal');
    same('definitely_unsent',$op->managementAttempt()->sendState()?->value, 'Deadline refusal preserves unsent proof');
    same(null, $op->provider_order_id, 'No order proof on refusal');
    expect(($op->managementAttempt()?->ack ?? []) === [], 'No execution acknowledgement on refusal');
    same([], array_values(array_filter(array_column($state->calls, 0), fn ($c) => !str_starts_with($c, 'Get'))), 'No physical write');
    same($money, $nativeMoney(), 'Native finance unchanged on refusal');
};
[$deadlineDomain, $deadlineDriver] = $holding(placeholderComFixtureName('management-boundary-placeholder.com'));
$cases = [];
foreach ([245, 246] as $elapsed) {
    $cases['background-'.$elapsed] = static function () use ($deadlineDomain, $deadlineDriver, $submit, $nativeMoney, $state, $clock, $management, $noSend, $elapsed): void {
        $op = $submit($deadlineDomain, $deadlineDriver, 'lock', ['locked'=>false]); $money = $nativeMoney();
        $state->during = static fn () => $clock->instant = $clock->now()->modify('+'.$elapsed.' seconds');
        $result = $management->run($op->id, $deadlineDriver, RequestOrigin::Background);
        if ($elapsed === 245) { same('succeeded', $result->state, 'Exactly 25 seconds before finish cap admits one write'); }
        else { $noSend($result, $money); }
    };
}
foreach ([44, 46] as $waitSeconds) {
    $cases['claim-wait-'.$waitSeconds] = static function () use ($deadlineDomain, $deadlineDriver, $submit, $nativeMoney, $state, $clock, $management, $noSend, $waitSeconds, &$waiting, &$wait): void {
        $op = $submit($deadlineDomain, $deadlineDriver, 'lock', ['locked'=>false]); $entry = $clock->now(); $money = $nativeMoney();
        $wait = $waitSeconds; $waiting = true;
        $state->during = static fn () => $clock->instant = $clock->now()->modify('+200 seconds');
        try { $result = $management->run($op->id, $deadlineDriver, RequestOrigin::Background); }
        finally { $waiting = false; }
        same($entry->modify('+'.$waitSeconds.' seconds')->format(DATE_ATOM), $result->managementAttemptFacts()->claimedAt->format(DATE_ATOM), 'Claim wait precedes durable start');
        if ($waitSeconds === 44) { same('succeeded', $result->state, 'Claim wait plus slow preflight fits'); }
        else { $noSend($result, $money); }
    };
}
foreach ([225000000, 225000001] as $micros) {
    $cases['interactive-'.$micros] = static function () use ($deadlineDomain, $deadlineDriver, $submit, $nativeMoney, $state, $clock, $management, $noSend, $micros): void {
        $op = $submit($deadlineDomain, $deadlineDriver, 'lock', ['locked'=>false]); $money = $nativeMoney();
        $state->during = static fn () => $clock->instant = $clock->now()->modify('+'.$micros.' microseconds');
        $result = $management->run($op->id, $deadlineDriver);
        if ($micros === 225000000) { same('succeeded', $result->state, 'Interactive full-request boundary admitted'); }
        else { $noSend($result, $money); }
    };
}
nativeFixtureCases($cases, compact('clock', 'state', 'deadlineDomain', 'deadlineDriver', 'management'));
// A second physical preparation read cannot acquire a new window.
[$d, $driver] = $holding(placeholderComFixtureName('management-late-preflight-placeholder.com')); $state->privacy = true;
$op = $submit($d, $driver, 'privacy_enable'); $money = $nativeMoney();
$state->during = static fn () => $clock->instant = $clock->now()->modify('+271 seconds');
$noSend($management->run($op->id, $driver, RequestOrigin::Background), $money);
same(['GetDomainInfo'], array_column($state->calls, 0), 'Second preparation wire is stopped by shared cap');

// A management write waits for capacity without a false seal, and sends once when capacity returns.
require_once __DIR__.'/Support/WireLimit.php';
[$d,$driver]=$holding(placeholderComFixtureName('capacity-management-placeholder.com'));$op=$submit($d,$driver,'lock',['locked'=>false]);$state->calls=[];$state->during=null;
app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class,new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime);$limit=new WireLimit(0);app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,$limit);
$result=$management->run($op->id,$driver);same([],$state->calls,'Preparation capacity refusal has no exchanges');same('queued',$result->state,'Preparation read defers');
$limit->allowed=2;$result=$management->run($op->id,$driver);same(['GetDomainInfo'],array_column($state->calls,0),'Only preparation read; no management write');same(false,$result->managementAttempt()->sealed(),'No false management seal');
$limit->allowed=100;$delay=false;$limit->onAcquire=function()use(&$delay){$delay=true;};DB::listen(function()use(&$delay,$clock){if($delay){$delay=false;$clock->instant=$clock->now()->modify('+31 seconds');}});
$result=$management->run($op->id,$driver);same(false,$result->managementAttempt()->sealed(),'Expired reservation cannot seal');same(0,count(array_filter($state->calls,fn($c)=>$c[0]==='SetRegLock')),'No exchange after lease expiry');$limit->onAcquire=null;
Illuminate\Support\Facades\Cache::flush();$result=$management->run($op->id,$driver);same('succeeded',$result->state,'Management recovers after capacity returns');same(1,count(array_filter($state->calls,fn($c)=>$c[0]==='SetRegLock')),'One recovered management write');

$nativeSuccessful = true;
echo "Management entry deadlines passed\n";
