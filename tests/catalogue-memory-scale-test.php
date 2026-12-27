<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Whole-catalogue reads (price check, storefront list) must fit a 128 MB PHP process at reseller scale:
// on a 507-ending catalogue both ran out of memory reading every ending's offers and native products at once.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require_once __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/offer-commerce.php';
use App\Models\{Plan, Product};
use Illuminate\Support\Facades\{Auth, Cache, DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\{SalesSetup,StaffCommands};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{StaffSettingsReview as Review, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Cost, Edit, FactsObserved, Facts, FeedObserved, Intent, PricedFeed, Query};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Data\RequestContext;
use Paymenter\Extensions\Servers\Domains\Data\CostUnit;
use Paymenter\Extensions\Servers\Domains\Models\{Account, SalesPolicy, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PricingRule};

extract(commerceFixture(true, ending: 'net', registrars: ['enom']));
$b = AccountBindings::binding(Account::where('server_id', $tlds[0]->server_id)->sole());
enomTestSite();
// The demo sells every term from 1 to 10 years plus a transfer; publish that shape once through the real writer.
$terms = range(1, 10); $q = new Query($b, ['net'], 'register');
$rev = fn () => $ports->readOffers($q, Context::Staff)[0]->revision;
$now = $now->modify('+1 minute'); $clock->instant = $now; $costs = [];
foreach ([['transfer', 1, '7.0000'], ...array_map(static fn ($n) => ['renew', $n, '8.0000'], $terms),
    ...array_map(static fn ($n) => ['register', $n, '6.0000'], $terms)] as [$a, $n, $cost]) {
    $costs[] = new Cost($a, $n, true, PricingRule::decimal(PricingRule::units($cost) * $n, 4), CostUnit::TermTotal, 'synthetic', $now, $now->modify('+1 day'));
}
$ports->apply(new FeedObserved($b, 'net', $costs), $rev());
$ports->apply(new FactsObserved($b, 'net', new Facts(['register' => $terms, 'renew' => $terms, 'transfer' => [1]], [], true, false, false, 'synthetic', $now, $now->modify('+1 day'))), $rev());
$ports->apply(Edit::override($b, 'net', new Intent(sell: true, longest: 10, transfers: true)), $rev());
$seedMatches = $offers->priceMatches();
same(11, count($seedMatches), 'One ending lists ten registration terms and a transfer');
$store = new class($native, $bindings, activeFixtureEligibility($bindings, $clock, $offers), $clock) extends Storefront { use OfferCommerceRoute; };
$store->fixtureOffers = $offers;
$seed = $store->catalogueEndings();
same([$terms, true], [$seed[0]['terms'] ?? null, $seed[0]['transfersOn'] ?? null], 'The seed ending sells every term and transfers');

$count = 500; $base = $tlds[0]->fresh(); $names = [];
foreach (range('a', 'z') as $x) { foreach (range('a', 'z') as $y) { if (count($names) < $count) { $names[] = 'mem'.$x.$y; } } }
// Clone the published seed in bounded inserts: same endings, native products, settings, plans and prices.
$cloneEndings = static function (array $names) use ($base, $native): void {
    $rows = ['domains_tlds' => [], 'domains_prices' => [], 'products' => [], 'settings' => [], 'plans' => [], 'prices' => [], 'domains_sales_policies' => []];
    $tldId = (int) Tld::max('id'); $productId = (int) Product::max('id'); $planId = (int) Plan::max('id');
    $policy = SalesPolicy::where('tld', 'net')->sole()->getRawOriginal(); unset($policy['id']);
    $priceRows = DB::table('domains_prices')->where('server_id', $base->server_id)->where('tld', 'net')->get();
    $products = [];
    foreach (['register', 'transfer'] as $action) {
        $product = $native->product($base, $action);
        $products[$action] = [$product, $product->settings()->get(), $product->plans()->get()->map(fn ($p) => [$p, $p->prices()->get()])];
    }
    foreach ($names as $name) {
        $tld = $base->replicate(); $tld->id = ++$tldId; $tld->tld = $name; $rows['domains_tlds'][] = $tld->getAttributes();
        foreach ($priceRows as $row) { $copy = (array) $row; unset($copy['id']); $copy['tld'] = $name; $rows['domains_prices'][] = $copy; }
        foreach ($products as $action => [$template, $settings, $plans]) {
            $product = $template->replicate(); $product->id = ++$productId; $product->slug = NativeCatalogue::slug($tld, $action);
            $product->name = ucfirst($action).' .'.$name; $rows['products'][] = $product->getAttributes();
            foreach ($settings as $templateSetting) {
                $setting = $templateSetting->replicate(); $setting->settingable_id = $product->id;
                if ($setting->key === 'domains_tld_id') { $setting->value = (string) $tld->id; }
                $rows['settings'][] = $setting->getAttributes();
            }
            foreach ($plans as [$plan, $prices]) {
                $copy = $plan->replicate(); $copy->id = ++$planId; $copy->priceable_id = $product->id; $rows['plans'][] = $copy->getAttributes();
                foreach ($prices as $price) { $p = $price->replicate(); $p->plan_id = $copy->id; $rows['prices'][] = $p->getAttributes(); }
            }
        }
        $rows['domains_sales_policies'][] = [...$policy, 'tld' => $name];
    }
    foreach ($rows as $table => $batch) { foreach (array_chunk($batch, 100) as $chunk) { DB::table($table)->insert($chunk); } }
};
DB::transaction(fn () => $cloneEndings($names));
same($count + 1, Tld::count(), 'Scale catalogue holds every ending');

// Each path's own peak above what the process already holds, used and allocated: the PHP limit counts allocated memory,
// which a fragmented heap keeps above used. The PHP default limit stays in force. Free chunks go back first, so fragments
// left by an earlier path do not count against the next one.
$measure = static function (callable $run): array {
    gc_collect_cycles(); gc_mem_caches(); $used = memory_get_usage(); $real = memory_get_usage(true); memory_reset_peak_usage();
    $start = hrtime(true); $result = $run();
    return [$result, memory_get_peak_usage() - $used, memory_get_peak_usage(true) - $real, intdiv(hrtime(true) - $start, 1000000)];
};
$mb = static fn (int $bytes): string => round($bytes / 1048576, 1).' MB';

// domains:test-refresh and the runtime tick publish a price feed in account turns: the first buffers every ending's
// costs, then each turn publishes 25 of them. Turns that held copies of the whole buffer ran out of 128 MB on the demo.
// The feed observes the seed's costs again, so every ending must still publish exactly what the seed does.
$observe = static fn (string $source): array => array_map(static fn (Cost $c) => new Cost($c->action, $c->term, $c->enabled, $c->total, $c->sourceUnit, $source, $clock->instant, $clock->instant->modify('+1 day')), $costs);
$feed = new class($b, ['net', ...$names]) implements PricedFeed {
    public array $costs = [];
    public function __construct(private readonly object $b, private readonly array $endings) {}
    public function priceReads(): int { return 1; }
    public function factsReads(): int { return 0; }
    public function prices(RequestContext $context): iterable { foreach ($this->endings as $e) { yield new FeedObserved($this->b, $e, $this->costs); } }
    public function facts(string $tld, RequestContext $context): FactsObserved { throw new LogicException('No facts reads.'); }
};
$worker = new OfferWork($ports->writer(), $clock, new AccountReadBudget($clock, 25), static fn () => $feed, static fn () => 100);
$turnCeiling = 16 * 1024 * 1024;
// A daily read that repeats every price is one turn: only the ages of the costs move.
$kept = static fn (): array => [DB::table('domains_events')->count(), DB::table('domains_prices')->orderBy('id')->pluck('revision')->all(),
    DB::table('domains_tlds')->orderBy('id')->get(['catalogue_revision', 'catalogue_published_revision', 'catalogue_retained_annual_retail'])->toJson()];
$before = $kept(); $queries = 0; DB::listen(static function () use (&$queries): void { $queries++; });
$clock->instant = $now = $now->modify('+1 minute'); $feed->costs = $observe('synthetic'); $worker->sync($b); $queries = 0;
[$result, $peak, $real, $ms] = $measure(static fn () => $worker->accountTurn($b->serverId)); $each = $queries / ($count + 1);
echo 'Unchanged feed turn at '.($count + 1).' endings: '.round($each, 2).' queries an ending, peak '.$mb($peak).', allocated '.$mb($real).', '.$ms." ms\n";
same(['worked', 0], [$result, $worker->status($b)['remaining']], 'One turn settles every ending whose prices repeat');
expect($each <= 40, 'An ending whose prices repeat takes at most 40 queries; '.$each);
expect($peak < $turnCeiling && $real < $turnCeiling, 'An unchanged feed turn stays under 16 MB; peak '.$peak.', allocated '.$real);
same($before, $kept(), 'Repeated prices write no revision, publication or history');
same([$now->modify('+1 day')->format('Y-m-d H:i:s')], DB::table('domains_prices')->where('server_id', $b->serverId)->distinct()->pluck('fresh_until')->all(), 'Repeated prices stay current for another day');
// A new cost source changes every row without changing its price, so these turns publish.
$clock->instant = $now = $now->modify('+2 minutes'); $feed->costs = $observe('synthetic_two'); $worker->sync($b);
foreach (['Feed read turn', 'Publication turn'] as $label) {
    $queries = 0; [$result, $peak, $real, $ms] = $measure(static fn () => $worker->accountTurn($b->serverId)); $each = $queries / OfferWork::BATCH;
    echo $label.' at '.($count + 1).' endings: '.round($each).' queries a published ending, peak '.$mb($peak).', allocated '.$mb($real).', '.$ms." ms\n";
    expect($each < 120, $label.' publishes an ending of 21 changed costs in under 120 queries; '.$each);
    same('worked', $result, $label.' works');
    expect($peak < $turnCeiling && $real < $turnCeiling, $label.' stays under 16 MB at '.($count + 1).' endings; peak '.$peak.', allocated '.$real);
}
same($count + 1 - 2 * OfferWork::BATCH, $worker->status($b)['remaining'], 'Each turn publishes one batch of the buffered feed');
// Later turns repeat the same work on the next batch; the two published batches stand for them, and the checks below
// compare those endings and every untouched clone with the seed.
$observedAt = DB::table('domains_prices')->where('server_id', $b->serverId)->where('action', 'register')->where('term', 10)->pluck('observed_at');
$published = array_filter($observedAt->all(), static fn ($at) => (new DateTimeImmutable($at))->getTimestamp() === $now->getTimestamp());
same([$count + 1, 2 * OfferWork::BATCH], [count($observedAt), count($published)], 'Two turns published two batches of the feed');

[$rows, $peak, $real, $ms] = $measure(static fn () => $offers->priceMatches());
echo 'Price check at '.($count + 1).' endings: peak '.$mb($peak).', allocated '.$mb($real).', '.$ms." ms\n";
expect($peak < 64 * 1024 * 1024, 'Price check stays under 64 MB at '.($count + 1).' endings; peak '.$peak);
$shape = static fn (array $rows): array => array_map(static fn ($r) => [$r['action'], $r['term'], $r['catalogue'], $r['plan'] !== null, $r['mismatch']], $rows);
$byEnding = [];
foreach ($rows as $row) { $byEnding[$row['tld']][] = $row; }
same($count + 1, count($byEnding), 'Price check lists every ending');
same([], array_keys(array_filter($byEnding, static fn ($r) => $shape($r) !== $shape($seedMatches))), 'Every ending checks the same terms and prices as the seed');
unset($rows, $byEnding);

Cache::flush();
[$rows, $peak, $real, $ms] = $measure(static fn () => $store->catalogueEndings());
echo 'Cold storefront list at '.($count + 1).' endings: peak '.$mb($peak).', allocated '.$mb($real).', '.$ms." ms\n";
expect($peak < 64 * 1024 * 1024, 'Cold storefront list stays under 64 MB at '.($count + 1).' endings; peak '.$peak);
same($count + 1, count($rows), 'Storefront lists every ending');
same([], array_column(array_filter($rows, static fn ($row) => [...$row, 'tld' => 'net'] !== $seed[0]), 'tld'), 'Every ending shows the same terms and prices as the seed');
unset($rows);

// A single price review and save for 14 endings after a full sync must fit the shop's PHP limit.
DB::transaction(fn () => $cloneEndings(array_map(fn ($name) => 'extra'.$name, array_slice($names, 0, 98))));
same(599, Tld::count(), 'Group save starts with 599 synced endings');
$restores = DB::table('domains_prices')->where('action','transfer')->get()->map(static function ($row) {
    unset($row->id);
    return ['action'=>'restore'] + (array) $row;
});
foreach ($restores->chunk(100) as $chunk) DB::table('domains_prices')->insert($chunk->all());
unset($restores);
same(13178, DB::table('domains_prices')->count(), 'Ten years of prices, transfer and restore for each ending');
Auth::setUser(staffUser(array_keys(Staff::permissions())));
$setup = SalesSetup::routed();
$group = array_slice($names, 0, 14);
$options = ['register'=>true, 'transfer'=>false, 'pricing'=>'default', 'longest'=>10];
[$saved] = $measure(static function () use ($setup, $b, $group, $options): array {
    foreach ($group as $name) {
        $row = $setup->preview($b->serverId, [$name], $options)['rows'][$name];
        expect($row['status'] !== 'blocked', 'Each ending has ten years to price');
        printf("%s %.1f MiB used %.1f MiB reserved\n", $name, memory_get_usage()/1048576, memory_get_usage(true)/1048576);
    }
    $id = $b->serverId;
    $key = Review::ticket((int) Auth::id(), $id, null, 'acceptance', StaffCommands::stamp($id));
    $review = new Review((int) Auth::id(), $id, null, 'acceptance', $key, 'Sell only the selected endings.');
    app(StaffSettingsWrites::class)->run($review, ['sell' => ['rule' => ['mode'=>'only','max_cost'=>null,'years'=>1,'transfers'=>false]]]);
    printf("Defaults %.1f MiB used %.1f MiB reserved\n", memory_get_usage()/1048576, memory_get_usage(true)/1048576);
    $preview = $setup->preview($b->serverId, $group, $options);
    return $setup->save($b->serverId, $group, $options, $preview['review_key'], 'Set retail for the reviewed group.');
});
same($group, $saved['rows'], 'One review saves all 14 prices in the 599-ending catalogue');
echo 'Group save, 14 of 599 endings, peak '.$mb(memory_get_peak_usage(true))."\n";
expect(memory_get_peak_usage(true) < 128 * 1048576, 'Review and group save fit a 128 MiB worker');
$nativeSuccessful = true;
