<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/OfferFixture.php';
require __DIR__.'/native-app.php';
(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
$earlier = []; for ($i = 0; $i < 8; $i++) { $earlier[] = \App\Models\Server::withoutEvents(fn () => \App\Models\Server::create(['name'=>'Synthetic','type'=>'server','extension'=>'Domains','enabled'=>true]))->id; }
$installedFixture = true;
require __DIR__.'/Support/management.php';
use App\Models\{Server, Service};
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Jobs\RunRuntime;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Tld, SalesPolicy};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Driver, ReadAdapter, OfferFeed};
use Paymenter\Extensions\Servers\Domains\Tests\OfferFixture;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{FactsObserved, OfferScheduler, PricedFeed, Projection, CatalogueActivation, Writer};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Data\{RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    DomainObservation, HoldingObservationWork,
};
[$d,,$original] = $holding(placeholderComFixtureName('shared-holder-placeholder.com'));
$b = \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id', $d->server_id)->sole());
foreach (Account::orderBy('server_id')->get() as $a) { (new \Paymenter\Extensions\Servers\Domains\Tests\OfferFixture)->batch(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($a)); }
$bindings->setProcessing($d->server_id, false);
$frozen = serialize($original->fresh()->getAttributes());
$generation = CatalogueActivation::generation();
$guard = static function (?int $server = null) use ($generation): void {
    if (DB::transactionLevel() > 0) {
        Server::where('extension', 'Domains')->when($server !== null, fn ($q) => $q->whereKey($server))->orderBy('id')->lockForUpdate()->get();
        Account::when($server !== null, fn ($q) => $q->where('server_id', $server))->orderBy('server_id')->lockForUpdate()->get();
        CatalogueActivation::active($generation);
    } elseif (CatalogueActivation::generation() !== $generation) { throw new DomainException('Synthetic generation changed.'); }
};
$feed = new class($observation) implements PricedFeed {
    public array $accounts = [];
    public function __construct(private object $observation) {}
    public function priceReads(): int { return 1; }
    public function factsReads(): int { return 0; }
    public function prices(RequestContext $c): iterable {
        same(0, DB::transactionLevel(), 'Feed runs outside locks');
        expect(count($this->observation->calls) > 0, 'Due holder read precedes a failing feed');
        $id = $c->binding->serverId; $this->accounts[$id] = ($this->accounts[$id] ?? 0) + 1;
        throw new RuntimeException('Synthetic feed unavailable'); yield;
    }
    public function facts(string $tld, RequestContext $c): FactsObserved { throw new DomainException('No facts'); }
};
$budget = new AccountReadBudget($clock, 25, 25);
$worker = new OfferWork(new Writer(new Projection($native), $clock, static fn () => null, static fn () => false, current: $guard),
    $clock, $budget, static fn () => $feed, static fn () => 25, null, $generation, $guard);
$observer = new DomainObservation($readBindings, $clock, $budget);
$scheduler = new OfferScheduler($worker, new HoldingObservationWork($observer, $clock), $clock, $guard);
expect(OfferScheduler::routed() instanceof OfferScheduler,'Fresh lifecycle selects the installed shared consumer');
same(null, DB::table('domains_accounts')->where('server_id',$b->serverId)->value('offer_work'), 'Binding creates no offer work');
foreach ($earlier as $id) {
    $bad = Account::withVerifiedBindingWrite(fn () => Account::create(['server_id'=>$id,'registrar_key'=>'enom','environment'=>'test','stable_identity'=>'synthetic-'.$id]));
    DB::table('domains_accounts')->where('id',$bad->id)->update(['stable_identity'=>'unreadable']);
}
$scheduler->sync($b); $scheduler->sync($b);
$scheduler->tick(8); $out = $scheduler->tick(32);
same('refreshed', $out[$b->serverId]['holding'] ?? null, 'Holder reads continue despite eight earlier unreadable accounts and processing paused');
same(1, $feed->accounts[$b->serverId] ?? 0, 'Coalesced sync starts one failing feed');
same('retrying', $scheduler->status($b)['state'], 'Feed failure is durable and honest');
same($frozen, serialize($original->fresh()->getAttributes()), 'Shared scheduler preserves financial authority bytes');
$reads = count($observation->calls); $scheduler->tick(32);
same($reads, count($observation->calls), 'Durable due times prevent a duplicate holder read');
same(1, $feed->accounts[$b->serverId], 'Backoff survives repeated scheduler starts while other accounts get turns');

// Count scheduled minutes to the last saved result. One registrar, all work due together.
//                   today, 10x, allowed turns, physical reads per item
$budgets = [
    'holdings'   => [19, null, [3], 5],
    'sold facts' => [19, null, [1], 2],
    'both'       => [19, 190, [4,35], 7],
];
DB::table('domains_accounts')->whereIn('server_id',$earlier)->delete();
enomTestSite();
app(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class)->boot();
$event = collect(app(Schedule::class)->events())->sole(fn ($e) => $e->description === 'domains-runtime');
$account = DB::table('domains_accounts')->where('server_id', $b->serverId);
$listWire = OfferFixture::enomWire();
$worker = new OfferWork($ports->writer(), $clock, new AccountReadBudget($clock),
    fn () => new OfferFeed(new Driver(new ReadAdapter($b, 'account-enom', 'fixture', $listWire), [])), fn () => 25);
$observation->followRequest = true;
$scheduler = new OfferScheduler($worker, new HoldingObservationWork(
    new DomainObservation($readBindings,$clock,new AccountReadBudget($clock,48)), $clock), $clock, static fn () => null);
$runtimePorts = new RuntimePorts;
$runtimePorts->registerInitialManagedRecordObservations(fn ($kind) => $scheduler->tick(producer:$kind));
$runtime = new RuntimeWork($clock,$runtimePorts);
$minute = static function () use ($event,$runtime,$clock): void {
    $clock->instant = $clock->now()->modify('+1 minute');
    nativeFixtureClock($clock->instant);
    expect($event->isDue(app()),'The runtime is due each minute');
    Queue::fake();
    $event->run(app());
    $job = Queue::pushed(RunRuntime::class)->sole();
    $job->handle($runtime);
    app(\Illuminate\Bus\UniqueLock::class)->release($job);
};
// Each scenario starts with just one queue due. Avoid billing and notifying the same fixtures every minute.
foreach (['domain','reminder','price_sync','offer'] as $producer) {
    FairDueScan::save($producer,$b->serverId,['due_at'=>$clock->now()->getTimestamp()+86400]);
}
$seed = Service::findOrFail($d->service_id);
$serviceRow = $seed->getRawOriginal();
$property = $seed->properties()->where('key','domain')->sole()->getRawOriginal();
unset($serviceRow['id'],$property['id']);
$jobs = DB::table('domains_observation_work')->where('server_id',$b->serverId);
$domains = Domain::where('server_id',$b->serverId);
$names = array_map(static fn ($i) => 'syn'.chr(97+intdiv($i,676)).chr(97+intdiv($i,26)%26).chr(97+$i%26),range(0,189));
foreach ($budgets as $task => [$today,$tenfold,$turns,$calls]) {
    foreach ([$today,$tenfold] as $scale => $size) {
        if ($size === null) continue;
        $clock->instant = $clock->now()->modify('+1 minute');
        $observation->calls = $listWire->calls = [];
        $start = hrtime(true);
        $holdings = $task === 'holdings' || $task === 'both';
        $facts = $task === 'sold facts' || $task === 'both';
        FairDueScan::save('holding',$b->serverId,['due_at'=>$holdings ? 0 : 1]);
        FairDueScan::save('offer',$b->serverId,['due_at'=>$task === 'holdings' ? 1 : 0]);
        $account->update(['offer_work'=>OfferState::json(['feed_due'=>$clock->now()->getTimestamp()+86400])]);
        if ($holdings) {
            for ($i = $domains->count(); $i < $size; $i++) {
                $name = placeholderComFixtureName("refresh-placeholder-$i.com");
                $service = DB::table('services')->insertGetId($serviceRow);
                DB::table('properties')->insert([...$property,'model_id'=>$service,'value'=>$name]);
                $copy = $d->replicate();
                $copy->service_id = $service;
                $copy->domain = $name;
                $copy->sld = substr($name,0,-4);
                $copy->snapshot = ['checkout'=>array_replace($d->snapshot['checkout'],['name'=>$name,'service_id'=>$service])];
                $copy->observation = [];
                $copy->save();
            }
            $jobs->delete();
            if ($task === 'both') {
                foreach ((clone $domains)->get() as $domain) HoldingObservationWork::queueInitial($domain,$clock->now());
            }
        }
        if ($facts) {
            $endings = ['com', ...array_slice($names,0,$size-1)];
            $prototype = Tld::where('server_id',$b->serverId)->where('tld','com')->sole();
            $policy = SalesPolicy::where('tld','com')->sole();
            foreach ($endings as $name) {
                if (Tld::where('server_id',$b->serverId)->where('tld',$name)->exists()) continue;
                $row = $prototype->replicate();
                $row->tld = $name;
                $row->catalogue_intent = OfferState::json(['sell'=>true]);
                $row->save();
                $seller = $policy->replicate();
                $seller->tld = $name;
                $seller->server_id = $b->serverId;
                $seller->account_fingerprint = $b->fingerprint;
                $seller->registrar_key = 'enom';
                $seller->register_enabled = true;
                $seller->saveQuietly();
            }
            $sold = DB::table('domains_tlds')->where('server_id',$b->serverId)->whereIn('tld',$endings);
            $sold->update(['catalogue_facts'=>null]);
            foreach ($endings as $name) $scheduler->requestFacts($b,$name);
        }
        $remaining = fn () => ($holdings ? $size - (clone $jobs)->where('safe_code','refreshed')->count() : 0)
            + ($facts ? (clone $sold)->whereNull('catalogue_facts')->count() : 0);
        $expected = $size * $calls;
        gc_collect_cycles(); gc_mem_caches(); memory_reset_peak_usage();
        for ($turn = 1; $turn <= $turns[$scale]; $turn++) {
            $minute();
            if ($task === 'both' && $turn === 1) {
                expect(count($observation->calls) >= 5 && count($listWire->calls) >= 2, 'Both due queues make progress in the first minute');
            }
            if ($turn === 1) {
                $search = (new AccountReadBudget($clock))->forSearch();
                $token = $search->reserve($b,RequestOrigin::Interactive,8);
                $search->release($b,RequestOrigin::Interactive,$token);
            }
            if (!$remaining()) break;
        }
        printf("%s %d, %d minutes, peak %.1f MiB, %.2fs\n",$task,$size,$turn,memory_get_peak_usage(true)/1048576,(hrtime(true)-$start)/1e9);
        expect(memory_get_peak_usage(true) < 128*1048576,"$task ($size) fits a 128 MiB worker");
        same(0,$remaining(),"$task ($size) unfinished after {$turns[$scale]} minutes");
        same($expected,count($observation->calls) + count($listWire->calls),"$task ($size) physical reads");
    }
}
$nativeSuccessful = true;
echo "Shared holding/offer scheduler checks passed.\n";
