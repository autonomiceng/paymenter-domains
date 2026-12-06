<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/OfferFixture.php';
require __DIR__.'/native-app.php';
(new Paymenter\Extensions\Servers\Domains\Services\Installation)->install();
$earlier = []; for ($i = 0; $i < 8; $i++) { $earlier[] = \App\Models\Server::withoutEvents(fn () => \App\Models\Server::create(['name'=>'Synthetic','type'=>'server','extension'=>'Domains','enabled'=>true]))->id; }
$installedFixture = true;
require __DIR__.'/Support/management.php';
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{FactsObserved, OfferScheduler, PricedFeed, Projection, CatalogueActivation, Writer};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Data\RequestContext;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Services\{AccountReadBudget, DomainObservation, HoldingObservationWork, ObservationWork};
[$d,,$original] = $holding(placeholderComFixtureName('shared-holder-placeholder.com'));
$b = \Paymenter\Extensions\Servers\Domains\Services\AccountBindings::binding(Account::where('server_id', $d->server_id)->sole());
foreach (Account::orderBy('server_id')->get() as $a) { (new \Paymenter\Extensions\Servers\Domains\Tests\OfferFixture)->batch(\Paymenter\Extensions\Servers\Domains\Services\AccountBindings::binding($a)); }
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
$scheduler->enroll($b->serverId); $scheduler->enroll($b->serverId);
same([1,null], [DB::table('domains_observation_queues')->where('server_id',$b->serverId)->count(),DB::table('domains_accounts')->where('server_id',$b->serverId)->value('offer_work')], 'Idempotent holding enrollment creates no offer work');
foreach ($earlier as $id) {
    $bad = Account::withVerifiedBindingWrite(fn () => Account::create(['server_id'=>$id,'registrar_key'=>'enom','environment'=>'test','stable_identity'=>'synthetic-'.$id]));
    DB::table('domains_accounts')->where('id',$bad->id)->update(['stable_identity'=>'unreadable']);
}
DB::table('domains_observation_queues')->where('server_id',$b->serverId)->delete();
$scheduler->sync($b); $scheduler->sync($b);
$scheduler->tick(8); $out = $scheduler->tick(32);
same('refreshed', $out[$b->serverId]['holding'] ?? null, 'Holder reads continue despite eight earlier unreadable accounts and processing paused');
same(1, $feed->accounts[$b->serverId] ?? 0, 'Coalesced sync starts one failing feed');
same('retrying', $scheduler->status($b)['state'], 'Feed failure is durable and honest');
same($frozen, serialize($original->fresh()->getAttributes()), 'Shared scheduler preserves financial authority bytes');
$reads = count($observation->calls); $scheduler->tick(32);
same($reads, count($observation->calls), 'Durable due times prevent a duplicate holder read');
same(1, $feed->accounts[$b->serverId], 'Backoff survives repeated scheduler starts while other accounts get turns');
$q = DB::table('domains_observation_work')->where('domain_id', $d->id);
$q->update(['due_at' => $clock->now()->getTimestamp()]);
$before = $d->fresh()->observation;
$physical = count($observation->calls); $observation->during = static fn () => advanceOfferGeneration();
$scheduler->tick(32);
same($physical + 1, count($observation->calls), 'Generation change stops the remaining physical holding reads');
same($before, $d->fresh()->observation, 'Generation change between read and commit cannot save a holding projection');
same(null, $q->value('claim'), 'Superseded holding releases its own claim');
$nativeSuccessful = true;
echo "Shared holding/offer scheduler checks passed.\n";
