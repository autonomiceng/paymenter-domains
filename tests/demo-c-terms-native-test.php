<?php
// NS17 renewal terms over stored catalogue rows, paired Enom/NameSilo; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Capabilities, CallerPorts, CatalogueFreshness, Cost, Facts, OfferState, Pricing, Retail, TermSupport};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PriceWriter;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferMutation;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, CostUnit, Environment};
use Paymenter\Extensions\Servers\Domains\Models\{Price, Tld};
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
(new Installation)->install();
$now = new DateTimeImmutable('2026-11-06T12:00:00+00:00');
$clock = new \Paymenter\Extensions\Servers\Domains\Tests\FakeClock($now);
$facts = new Facts(['register' => [1], 'renew' => [1, 2], 'transfer' => [1]], [], true, false, false, 'synthetic',
    new DateTimeImmutable('2026-11-01T00:00:00+00:00'), new DateTimeImmutable('2026-12-01T00:00:00+00:00'));
$observe = static fn (string $action, int $term, string $total) => OfferState::json(OfferState::encodeCost(new Cost($action, $term, true, $total,
    CostUnit::TermTotal, 'synthetic_quote', new DateTimeImmutable('2026-11-06T11:00:00+00:00'), new DateTimeImmutable('2026-11-06T13:00:00+00:00'))));
$ports = (new ReflectionClass(CallerPorts::class))->newInstanceWithoutConstructor();
$caps = new Capabilities($ports, $clock, static fn () => null);
foreach ([Environment::Test, Environment::Live] as $environment) {
foreach (['enom', 'namesilo'] as $registrar) {
    $server = App\Models\Server::create(['name' => 'Synthetic '.$registrar, 'type' => 'server', 'extension' => 'Domains', 'enabled' => true]);
    $binding = new AccountBinding($registrar, $server->id, $environment, str_repeat($registrar === 'enom' ? 'e' : 'n', 64));
    $row = ['server_id' => $server->id, 'registrar_key' => $registrar, 'account_fingerprint' => $binding->fingerprint];
    DB::table('domains_tlds')->insert($row + ['tld' => 'com', 'catalogue_revision' => 1,
        'catalogue_intent' => OfferState::json(['sell' => false]), 'catalogue_facts' => OfferState::encodeFacts($facts), 'created_at' => $now, 'updated_at' => $now]);
    foreach ([['renew', 1, '14.0000'], ['renew', 2, '24.0000'], ['register', 2, '21.0000']] as [$action, $term, $total]) {
        DB::table('domains_prices')->insert($row + ['tld' => 'com', 'action' => $action, 'term' => $term, 'currency' => 'USD', 'unit' => 'term_total',
            'source' => 'synthetic_quote', 'observed_at' => '2026-11-06 11:00:00', ...costColumns($observe($action, $term, $total)), 'created_at' => $now, 'updated_at' => $now]);
    }
    $tld = Tld::where('server_id', $server->id)->where('tld', 'com')->sole();
    $prices = Price::where(['server_id' => $server->id, 'tld' => 'com', 'action' => 'renew'])->orderBy('id')->get();
    expect(OfferState::facts($tld->catalogue_facts) == $facts, $registrar.': stored evidence round-trips through domains_tlds');
    $terms = $caps->renewalTerms($binding, $tld, $prices, new DateTimeImmutable('2027-11-20T00:00:00+00:00'));
    same(range(1, 8), array_keys($terms), $registrar.': stored holding years stay inside the horizon');
    same([true, '24.0000', null], [$terms[2]['available'], $terms[2]['cost'], $terms[2]['reason']], $registrar.'/'.$environment->value.': stored two-year renewal uses exact cost');
    same([true, '14.0000'], [$terms[1]['available'], $terms[1]['cost']], $registrar.': annual path unchanged');
    // Staff Off (sell false) is sales intent; holder renewal terms and the retained annual path do not depend on it.
    same($terms, $caps->renewalTerms($binding, $tld, $prices, new DateTimeImmutable('2027-11-20T00:00:00+00:00')), $registrar.': reads are repeatable');
    $ready = $caps->termReadiness($binding, 'com');
    same([range(1, 10), null], [array_keys($ready['renew']), $ready['renew'][2]['reason']], $registrar.': staff readiness');
    // A row from another account or a changed TLD binding refuses instead of mixing evidence.
    $foreign = clone $prices->first(); $foreign->account_fingerprint = str_repeat('f', 64);
    try { $caps->renewalTerms($binding, $tld, [$foreign], new DateTimeImmutable('2027-11-20T00:00:00+00:00')); expect(false, $registrar.': foreign price refused'); }
    catch (DomainException) {}
    $other = new AccountBinding($registrar, $server->id, $environment, str_repeat('0', 64));
    try { $caps->renewalTerms($other, $tld, $prices, new DateTimeImmutable('2027-11-20T00:00:00+00:00')); expect(false, $registrar.': changed binding refused'); }
    catch (DomainException) {}
    // Account policy can shorten the age of an already stored bulk observation. Native settings/rows
    // are required to exercise the same owner-cap and staff readers used after a settings edit.
    $annualPrice = $prices->firstWhere('term', 1); $original = costEvidence($annualPrice);
    $bulk = new Cost('renew', 1, true, '14.0000', CostUnit::TermTotal,
        $registrar === 'enom' ? 'enom_bulk_bucket_1' : 'namesilo_account_annual', $now->modify('-25 hours'), $now->modify('+23 hours'));
    DB::table('domains_prices')->where('id', $annualPrice->id)->update([...costColumns(OfferState::json(OfferState::encodeCost($bulk)))]);
    fixtureRules($server, ['price_hours'=>24]);
    $policyPrices = Price::where(['server_id' => $server->id, 'tld' => 'com', 'action' => 'renew'])->get();
    $policyTerms = $caps->renewalTerms($binding, $tld, $policyPrices, new DateTimeImmutable('2027-11-20T00:00:00+00:00'));
    $policyReady = $caps->termReadiness($binding, 'com');
    same([null, null], [$policyTerms[1]['cost'], $policyReady['renew'][1]['cost']], $registrar.': shortened account age removes stale annual caps and readiness costs');
    // A derived two-year total shares its annual source's account age policy after a settings change.
    if ($registrar === 'enom' && $environment === Environment::Test) {
        $twoYear = $prices->firstWhere('term', 2); $savedTwoYear = costEvidence($twoYear);
        $derived = new Cost('renew', 2, true, '24.0000', CostUnit::TermTotal,
            'enom_bulk_bucket_2', $now->modify('-25 hours'), $now->modify('+23 hours'));
        DB::table('domains_prices')->where('id', $twoYear->id)->update([...costColumns(OfferState::json(OfferState::encodeCost($derived)))]);
        $checkDerived = static fn () => $caps->renewalTerms($binding, $tld, Price::where(['server_id' => $server->id, 'tld' => 'com', 'action' => 'renew'])->get(), new DateTimeImmutable('2027-11-20T00:00:00+00:00'));
        same('stale_price', $checkDerived()[2]['reason'], 'Shortened account age removes a derived two-year quote');
        fixtureRules($server, ['price_hours'=>48]);
        same('24.0000', $checkDerived()[2]['cost'], 'Current account age restores the same derived observation without redating it');
        DB::table('domains_prices')->where('id', $twoYear->id)->update([...costColumns($savedTwoYear)]);
    }
    fixtureRules($server, ['price_hours'=>48]);
    $policyTerms = $caps->renewalTerms($binding, $tld, $policyPrices, new DateTimeImmutable('2027-11-20T00:00:00+00:00'));
    same('14.0000', $policyTerms[1]['cost'], $registrar.': current account age restores the same observation without redating it');
    DB::table('domains_prices')->where('id', $annualPrice->id)->update([...costColumns($original)]);
    // Empty inventory: no stored prices leaves only the annual path, with no known cost.
    $empty = $caps->renewalTerms($binding, $tld, [], new DateTimeImmutable('2027-11-20T00:00:00+00:00'));
    same([true, null, 'unknown_price'], [$empty[1]['available'], $empty[1]['cost'], $empty[2]['reason']], $registrar.': empty inventory');
    // Publishing a renew:2 observation after renew:1 never replaces the stored annual retail.
    (new PriceWriter)->quote($tld, OfferState::query('domains_prices')->where('server_id', $tld->server_id)->where('tld', $tld->tld)->orderBy('id')->get(), CatalogueFreshness::current(), $now);
    $annual = Retail::quote(OfferState::cost(OfferState::decode($observe('renew', 1, '14.0000'))), Pricing::rule($tld));
    $longer = Retail::quote(OfferState::cost(OfferState::decode($observe('renew', 2, '24.0000'))), Pricing::rule($tld));
    expect($annual !== $longer, $registrar.': fixture separates annual and two-year retail');
    same($annual, $tld->catalogue_retained_annual_retail, $registrar.': retained annual retail comes from renew:1 only');
    // Native writer mutations reconstruct and store facts on both metadata and bulk-price refreshes.
    // Real SQLite rows are needed to exercise the second path's independent stored-price read.
    $mutation = new OfferMutation(new PriceWriter);
    $target = clone $tld; $target->catalogue_facts = null;
    $command = new \Paymenter\Extensions\Servers\Domains\Catalogue\FactsObserved($binding, 'com', $facts);
    same(true, $mutation->apply($command, $target, $prices, $now), $registrar.': metadata refresh changes facts');
    DB::table('domains_tlds')->where('id', $target->id)->update(['catalogue_facts' => $target->catalogue_facts]);
    same([1, 2], OfferState::facts($target->fresh()->catalogue_facts)->terms['renew'], $registrar.': metadata writer preserves supported terms');
    $bulk = new \Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding, 'com', [
        new Cost('renew', 1, true, '15.0000', CostUnit::TermTotal,
            $registrar === 'enom' ? 'enom_bulk_bucket_1' : 'namesilo_account_annual', $now, $now->modify('+48 hours'))]);
    same(true, $mutation->apply($bulk, $target, $prices, $now), $registrar.': bulk refresh changes cost');
    DB::table('domains_tlds')->where('id', $target->id)->update(['catalogue_facts' => $target->catalogue_facts]);
    $saved = OfferState::facts($target->fresh()->catalogue_facts);
    same([[1, 2], $facts->observedAt->format(DATE_ATOM)], [$saved->terms['renew'], $saved->observedAt->format(DATE_ATOM)],
        $registrar.': bulk writer preserves terms and metadata age while deriving annual support');
}
}
// The owner renewal form shows each term's own total.
require_once __DIR__.'/Support/storefront.php';storefrontViews();require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';app('router')->getRoutes()->refreshNameLookups();
$domain=new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(name:'orbit-placeholder.com',status:'Active',tone:'ok',expiry:'2027-11-20',renewal:'On',renewalPrice:'$14.00',actions:['show'=>'/domains/1'],setup:[],transfer:[],management:[],testEnvironment:false,renewNow:['url'=>'/domains/1/renew','terms'=>[1,2]]);
$choices=['lines'=>[1=>['years'=>1,'first_year'=>'14.00','renewal'=>'14.00','total'=>'14.00','expiry'=>'2028-11-20'],2=>['years'=>2,'first_year'=>'14.00','renewal'=>'14.00','total'=>'28.00','expiry'=>'2029-11-20']]];
$html=view('domains::management.owner-renew',['domain'=>$domain,'summary'=>null,'support'=>null,'keys'=>['renew'=>str_repeat('a',64)],'renewalChoices'=>$choices])->render();
$dom = storefrontDom($html);
$terms = $dom->query('//select[@name="years"]/option');
same(['$14.00','$28.00'],array_map(fn ($term) => preg_match('/\$[0-9.]+/',$term->textContent,$m)?$m[0]:null,iterator_to_array($terms)),'The form keeps the quoted total for each term');
$nativeSuccessful = true;
echo "demo-c terms native: ok\n";
