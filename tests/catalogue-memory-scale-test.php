<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Whole-catalogue reads (price check, storefront list) must fit a 128 MB PHP process at reseller scale:
// on a 507-ending catalogue both ran out of memory reading every ending's offers and native products at once.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/offer-commerce.php';
use App\Models\{Plan, Product};
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Cost, Edit, FactsObserved, Facts, FeedObserved, Intent, Query};
use Paymenter\Extensions\Servers\Domains\Data\CostUnit;
use Paymenter\Extensions\Servers\Domains\Models\{Account, SalesPolicy, Tld};
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, EnomTestTransfer, NativeCatalogue, PricingRule, Storefront};

extract(commerceFixture(true, ending: 'net', registrars: ['enom']));
$b = AccountBindings::binding(Account::where('server_id', $tlds[0]->server_id)->sole());
config(['domains.enom_identity.environment' => 'test', 'domains.enom_catalogue.enabled' => true,
    'domains.enom_writes.registration' => true, 'domains.enom_writes.renewal' => true, 'domains.enom_writes.transfer' => true]);
App\Models\Server::findOrFail($b->serverId)->settings()->updateOrCreate(['key' => EnomTestTransfer::KEY],
    ['type' => 'string', 'encrypted' => true, 'value' => json_encode(['fingerprint' => $b->fingerprint, ...EnomTestTransfer::protocol($b)])]);
// The demo sells every term from 1 to 10 years plus a transfer; publish that shape once through the real writer.
$terms = range(1, 10); $q = new Query($b, ['net'], 'register');
$rev = fn () => $ports->readOffers($q, Context::Staff)[0]->revision;
$now = $now->modify('+1 minute'); $clock->instant = $now; $costs = [];
foreach ([['renew', 1, '8.0000'], ['transfer', 1, '7.0000'], ...array_map(static fn ($n) => ['register', $n, '6.0000'], $terms)] as [$a, $n, $cost]) {
    $costs[] = new Cost($a, $n, true, PricingRule::decimal(PricingRule::units($cost) * $n, 4), CostUnit::TermTotal, 'synthetic', $now, $now->modify('+1 day'));
}
$ports->apply(new FeedObserved($b, 'net', $costs), $rev());
$ports->apply(new FactsObserved($b, 'net', new Facts(['register' => $terms, 'renew' => [1], 'transfer' => [1]], [], true, false, false, 'synthetic', $now, $now->modify('+1 day'))), $rev());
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
DB::transaction(function () use ($names, $base, $native): void {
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
});
same($count + 1, Tld::count(), 'Scale catalogue holds every ending');

// The read's own peak, above what the process already holds; the PHP default limit stays in force.
$ceiling = 64 * 1024 * 1024;
$measure = static function (callable $read): array {
    gc_collect_cycles(); $before = memory_get_usage(); memory_reset_peak_usage();
    $start = hrtime(true); $result = $read();
    return [$result, memory_get_peak_usage() - $before, intdiv(hrtime(true) - $start, 1000000)];
};
[$rows, $peak, $ms] = $measure(static fn () => $offers->priceMatches());
echo 'Price check at '.($count + 1).' endings: peak '.$peak.' bytes, '.$ms." ms\n";
expect($peak < $ceiling, 'Price check stays under 64 MB at '.($count + 1).' endings; peak '.$peak);
$shape = static fn (array $rows): array => array_map(static fn ($r) => [$r['action'], $r['term'], $r['catalogue'], $r['plan'] !== null, $r['mismatch']], $rows);
$byEnding = [];
foreach ($rows as $row) { $byEnding[$row['tld']][] = $row; }
same($count + 1, count($byEnding), 'Price check lists every ending');
same([], array_keys(array_filter($byEnding, static fn ($r) => $shape($r) !== $shape($seedMatches))), 'Every ending checks the same terms and prices as the seed');
unset($rows, $byEnding);

Cache::flush();
[$rows, $peak, $ms] = $measure(static fn () => $store->catalogueEndings());
echo 'Cold storefront list at '.($count + 1).' endings: peak '.$peak.' bytes, '.$ms." ms\n";
expect($peak < $ceiling, 'Cold storefront list stays under 64 MB at '.($count + 1).' endings; peak '.$peak);
same($count + 1, count($rows), 'Storefront lists every ending');
same([], array_column(array_filter($rows, static fn ($row) => [...$row, 'tld' => 'net'] !== $seed[0]), 'tld'), 'Every ending shows the same terms and prices as the seed');
$nativeSuccessful = true;
