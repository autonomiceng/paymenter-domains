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
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Tld, SalesPolicy};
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

// The mixed case measures both queues to completion. Small isolated runs check that each can use all 40 reads.
DB::table('domains_accounts')->whereIn('server_id',$earlier)->delete();
enomTestSite();
$observation->followRequest = true;
[$scheduler,$listWire,$minute] = OfferFixture::scheduled($b,$clock,$ports->writer(),$readBindings);
$account = DB::table('domains_accounts')->where('server_id', $b->serverId);
$seed = Service::findOrFail($d->service_id);
$serviceRow = $seed->getRawOriginal();
$property = $seed->properties()->where('key','domain')->sole()->getRawOriginal();
unset($serviceRow['id'],$property['id']);
$jobs = DB::table('domains_observation_work')->where('server_id',$b->serverId);
$domains = Domain::where('server_id',$b->serverId);
foreach (['holdings','sold facts','both'] as $task) {
    [$today,$tenfold,$turns,$calls] = OfferFixture::BUDGETS[$task];
    foreach ([$today,$tenfold] as $scale => $size) {
        if ($size === null) continue;
        $clock->instant = $clock->now()->modify('+1 minute');
        $observation->calls = $listWire->calls = [];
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
            $endings = ['com', ...OfferFixture::endings($size-1)];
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
        $tick = static function (int $turn) use ($minute,$task,$observation,$listWire,$clock,$b): void {
            $minute();
            if ($task === 'both' && $turn === 1) {
                same([25,14], [count($observation->calls),count($listWire->calls)], 'Five holdings use 25 reads and seven pairs fit the remaining 15');
            }
            if ($turn === 1) {
                same(0, AccountReadBudget::minute($b->serverId)['used'], 'Enom background reads use none of the shopper minute');
                $other = new AccountReadBudget($clock, 48);
                $token = $other->reserve($b, RequestOrigin::Background, 8);
                $other->release($b, RequestOrigin::Background, $token);
                $search = (new AccountReadBudget($clock))->forSearch();
                $token = $search->reserve($b,RequestOrigin::Interactive,8);
                $search->release($b,RequestOrigin::Interactive,$token);
                $checkout = new AccountReadBudget($clock);
                $token = $checkout->reserve($b,RequestOrigin::Interactive,12);
                $checkout->release($b,RequestOrigin::Interactive,$token);
            }
        };
        OfferFixture::checkTurns($task,$size,$turns[$scale],$tick,$remaining);
        same($size * $calls,count($observation->calls) + count($listWire->calls),"$task ($size) physical reads");
    }
}
$ids = (clone $jobs)->orderBy('id')->limit(3)->pluck('domain_id');
$names = (clone $domains)->whereIn('id',$ids)->pluck('domain','id');
FairDueScan::save('holding',$b->serverId,['due_at'=>0]);
// Five successful five-second calls leave too little time for another domain or the other queue.
$seconds = 5;
$observation->during = $slow = static function () use (&$slow,$observation,$clock,&$seconds): void {
    $observation->during = $slow;
    $clock->instant = $clock->now()->modify("+$seconds seconds");
};
$waiting = (clone $jobs)->whereIn('domain_id',$ids->slice(1));
$waiting->update(['due_at'=>$clock->now()->getTimestamp()]);
$account->update(['offer_work'=>OfferState::json(['facts'=>['com'=>['due_at'=>0]]])]);
$observation->calls = $listWire->calls = [];
FairDueScan::save('runtime',0,['after_id'=>0]);
$minute();
same([5,0], [count($observation->calls),count($listWire->calls)], 'One slow success uses this sweep across both queues');
$observation->during = null;
$minute();
same([10,2], [count($observation->calls),count($listWire->calls)], 'Next minute the waiting domain and facts both run');

$seconds = 6;
$observation->during = $slow;
$waiting->update(['due_at'=>$clock->now()->getTimestamp()]);
$minute();
same(15, count($observation->calls), 'Five six-second reads reach the deadline');
same([$clock->now()->getTimestamp()+60,0], [(int) (clone $waiting)->max('lease_until'),(int) (clone $waiting)->sum('tries')],
    'The deadline defers the domain for one minute without spending a failure attempt');

// One domain never answers. Its retry must not take the next minute away from the other two.
(clone $jobs)->whereIn('domain_id',$ids)->update(['due_at'=>$clock->now()->getTimestamp()]);
FairDueScan::save('holding',$b->serverId,['due_at'=>0]);
$asked = [];
$observation->during = $answer = static function () use (&$answer,&$asked,$observation,$names,$ids): void {
    $observation->during = $answer;
    if (end($observation->calls) !== \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Info) return;
    $asked[] = $observation->name;
    if ($observation->name === $names[$ids[0]]) throw new RuntimeException('Synthetic transport unavailable');
};
$minute();
same([$names[$ids[0]]],$asked,'A failed read ends this holding sweep');
same('read_failed',(clone $jobs)->where('domain_id',$ids[0])->value('safe_code'),'The first domain will retry');
$asked = [];
$minute();
same([$names[$ids[1]],$names[$ids[2]]],array_slice($asked,0,2),'The next minute starts with the waiting domains');
same(2,(clone $jobs)->whereIn('domain_id',$ids->slice(1))->where('safe_code','refreshed')->where('due_at','>',$clock->now()->getTimestamp())->count(),'Both waiting domains finish');
$bad = (clone $jobs)->where('domain_id',$ids[0]);
same(2, (int) (clone $bad)->value('tries'), 'The failed name retries after the healthy ones');
$minute();
same(2, (int) (clone $bad)->value('tries'), 'The second failure waits two minutes');
$waiting->update(['due_at'=>$clock->now()->getTimestamp()]);
$asked = [];
$minute();
same([$names[$ids[1]],$names[$ids[2]],$names[$ids[0]]],$asked,'Later retries also wait behind healthy domains');

$nativeSuccessful = true;
echo "Shared holding/offer scheduler checks passed.\n";
