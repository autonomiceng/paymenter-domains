<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use App\Models\{Property, Service, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures as Fixtures;

require_once __DIR__.'/acquisition-evidence-fixture.php';
require_once __DIR__.'/stored-waits.php';

function checkConsumerCleanup(Service $service, User $other): void
{
    $target = Domain::where('service_id', $service->id)->sole();
    $scope = ['users'=>[$target->user_id], 'names'=>[$target->domain]];
    // The request points at a native service. The holding owner alone cannot authorize deletion.
    DB::beginTransaction();
    try {
        DB::table('services')->where('id', $service->id)->update(['user_id'=>$other->id]);
        commerceReject(fn()=>Fixtures::cleanup($scope));
        expect($target->operations()->exists(), 'A foreign service prevents cleanup before any request is removed');
    } finally { DB::rollBack(); }

    $control = Service::withoutEvents(fn()=>Service::create($service->only(
        'user_id','order_id','product_id','plan_id','quantity','price','currency_code','status')));
    Property::withoutEvents(fn()=>$control->properties()->create(['key'=>'domain', 'value'=>'control-placeholder.com']));
    $retained = Fixtures::seedHolding($control->id, 'active');
    Fixtures::seedRequest($retained['holding'], 'held');
    $sibling = Domain::where('service_id', $control->id)->sole();
    // A holding whose requests name only the scope's services still names its own native service.
    DB::beginTransaction();
    try {
        DB::table('services')->where('id', $service->id)->update(['user_id'=>$other->id]);
        DB::table('domains_operations')->where('domain_id', $target->id)->update(['service_id'=>$control->id]);
        commerceReject(fn()=>Fixtures::cleanup($scope));
        expect(Domain::whereKey($target->id)->exists(), 'A foreign service named by the holding alone prevents cleanup');
    } finally { DB::rollBack(); }

    $children = static function (Domain $domain): Closure {
        $op = $domain->operations()->sole();
        $now = app(Clock::class)->now();
        fixturePurchaseAttempt($op, $now, seal:false);
        $events = DB::transaction(static function () use ($domain, $op, $now) {
            HoldingObservationWork::queueInitial($domain, $now);
            ObligationAlerts::record($domain, 'unknown_price', $now->getTimestamp());
            ObligationAlerts::record($domain, 'unknown_cost', $now->getTimestamp(), $op->id);
            return [Audit::append($domain->id, 'fixture', [], type:'domain', owner:$domain->user_id),
                Audit::append($op->id, 'fixture', [], type:'operation')];
        });
        return static fn()=>[
            DB::table(Audit::TABLE)->whereIn('id', $events)->orderBy('id')->get()->toJson(),
            DB::table('domains_obligation_alerts')->where('domain_id', $domain->id)->orderBy('id')->get()->toJson(),
            DB::table('domains_observation_work')->where('domain_id', $domain->id)->get()->toJson(),
            ...array_values(array_map('json_encode', retainedLedger($op->id))),
        ];
    };
    $removedRows = $children($target);
    $keptRows = $children($sibling);
    $before = $keptRows();
    foreach ([$removedRows(), $before] as $rows) {
        [$events, $alerts, $work, $steps, $attempts, $evidence] = array_map('json_decode', $rows);
        same([2,1,1,1,1], [count($events),count($work),count($steps),count($attempts),count($evidence)], 'Both complete fixture trees exist');
        expect(count($alerts) >= 2, 'Holding and request alerts exist');
    }
    $removed = DB::transaction(fn()=>Fixtures::cleanup($scope));
    same([1,1,[]], [$removed['holdings'], $removed['requests'], Fixtures::inspect($scope)['holdings']], 'Only the chosen holding and request are removed');
    same(array_fill(0, 6, '[]'), $removedRows(), 'Cleanup removes both audit subjects, alerts, observation, step, attempt and evidence');
    same([], DB::select('PRAGMA foreign_key_check'), 'No orphan attempt after deleting its step');
    same($before, $keptRows(), 'Other holding retains its complete history');
    expect($sibling->fresh() && $sibling->operations()->exists() && $service->fresh(), 'Cleanup preserves sibling and native services');
}
