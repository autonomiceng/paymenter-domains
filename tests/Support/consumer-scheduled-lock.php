<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Tests;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Registration, Transfer};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimeComposition, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;

trait ConsumerScheduledLock
{
    /** Start from an established registration. The consumer runs the native scheduler and database queue. */
    public static function scheduledLock(): array
    {
        self::requireSyntheticRun();
        $installedFixture = true;
        require __DIR__.'/management.php';
        [$domain, $driver] = $holding(\placeholderComFixtureName('scheduled-lock-placeholder.com'));
        $binding = self::binding($domain->server_id);
        app()->instance(Clock::class, $clock);
        app()->instance(AccountBindings::class, $readBindings);
        $domain->update(['observation'=>[]]);
        DB::table('domains_observation_work')->where('domain_id', $domain->id)->delete();
        $observation->calls = [];
        app()->instance(RuntimePorts::class, new RuntimePorts);
        Runtime::register();
        app(Runtime::class)->boot();
        foreach (Installation::SCHEMAS as $schema) { $schema::install(); }

        $offline = static fn()=>throw new \LogicException('No acquisition transport in a lock fixture.');
        $composition = RuntimeComposition::make($binding, $bindings, $clock, new WriteFeatures(management:true),
            new WriteAcceptance($binding), new RenewalAcceptance($binding),
            new TransferPrecheck(new Rdap($offline)), new Registration($binding, $offline),
            new Transfer($binding, $offline), $offline, $driver, true);
        app(RuntimePorts::class)->register($binding->fingerprint, static fn()=>$composition);
        // Commerce resolved these before the fixture installed the observation readers.
        app()->forgetInstance(HoldingObservationWork::class);
        CallerRouting::reset();
        $op = $composition['management']->request($user, $domain->id, 'lock', ['locked'=>false], hash('sha256', 'scheduled-lock'), $driver);
        app()->instance('domains.fixture.lock', compact('clock', 'op', 'observation', 'state'));
        return self::scheduledLockFacts();
    }

    public static function scheduledLockFacts(bool $nextMinute = false): array
    {
        self::requireSyntheticRun();
        ['clock'=>$clock, 'op'=>$op, 'observation'=>$observation, 'state'=>$state] = app('domains.fixture.lock');
        if ($nextMinute) { $clock->instant = $clock->now()->modify('+1 minute'); }
        $work = DB::table('domains_observation_work')->where('domain_id', $op->domain_id)->get();
        return ['now'=>$clock->now()->getTimestamp(), 'state'=>$op->fresh()->state, 'locked'=>$state->locked,
            'due'=>$work->isEmpty() ? null : (int)$work->sole()->due_at,
            'reads'=>array_column($observation->calls, 'value'), 'management'=>array_column($state->calls, 0)];
    }
}
