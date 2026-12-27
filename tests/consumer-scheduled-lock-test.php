<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/ConsumerFixtures.php';

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\{Artisan, DB, Queue};
use Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures as Fixtures;

$start = Fixtures::scheduledLock();
same(['queued', true, null, []], [$start['state'], $start['locked'], $start['due'], $start['reads']], 'Established holding with one queued unlock');
Queue::swap(Queue::getFacadeRoot()->queue);
config(['queue.default'=>'database', 'queue.connections.database.retry_after'=>900]);
foreach (app(Schedule::class)->events() as $event) {
    if ($event->command) { $event->skip(static fn()=>true); }
}
$money = static fn()=>array_map(static fn($table)=>DB::table($table)->orderBy('id')->get()->toJson(),
    ['invoices', 'invoice_items', 'invoice_transactions', 'services', 'credits']);
$before = $money();
$tick = static function () use ($before, $money): array {
    same(0, Artisan::call('schedule:run'), 'Native scheduler runs');
    same(1, DB::table('jobs')->count(), 'One full runtime job');
    same(0, Artisan::call('queue:work', ['--stop-when-empty'=>true, '--tries'=>1, '--sleep'=>0]), 'Database worker drains the queue');
    same(0, DB::table('failed_jobs')->count(), 'No failed jobs');
    same($before, $money(), 'Management and observation leave billing and services alone');
    return Fixtures::scheduledLockFacts();
};
$done = $tick();
same(['succeeded', false, $start['now']+86400], [$done['state'], $done['locked'], $done['due']], 'Unlock confirmed and observation due tomorrow');
// The balance and holding scans run independently. Each read must happen exactly once.
$reads = $done['reads'];
sort($reads);
same(['GetBalance','GetDNS','GetDomainInfo','GetRegLock','GetRenew','GetWPPSInfo'], $reads, 'Holding and account reads for one unlock');
same(['GetHosts','GetDomainSRVHosts','GetDnsSec','GetDomainInfo','SetRegLock','GetDomainInfo','GetRegLock'],
    $done['management'], 'Discover managed records and confirm one lock write');
Fixtures::scheduledLockFacts(nextMinute:true);
same([...$done, 'now'=>$done['now']+60], $tick(), 'No additional reads or writes before the next observation');
// A killed worker leaves its job reserved. The next worker finishes that job instead of failing it.
Fixtures::scheduledLockFacts(nextMinute:true);
same(0, Artisan::call('schedule:run'), 'Native scheduler runs');
Queue::connection('database')->pop();
DB::table('jobs')->update(['reserved_at'=>now()->getTimestamp()-901]);
same(0, Artisan::call('queue:work', ['--stop-when-empty'=>true, '--tries'=>1, '--sleep'=>0]), 'The next worker takes over');
same([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()], 'A killed job leaves nothing for staff');
echo "Consumer scheduled lock passed.\n";
$nativeSuccessful = true;
