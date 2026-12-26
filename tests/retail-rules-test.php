<?php
// Retail rules: registration prices, upgrade isolation and unpublished own rules; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\InvoiceItem;
use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Domains\Catalogue\Context;
use Paymenter\Extensions\Servers\Domains\Catalogue\Cost;
use Paymenter\Extensions\Servers\Domains\Catalogue\Edit;
use Paymenter\Extensions\Servers\Domains\Catalogue\Facts;
use Paymenter\Extensions\Servers\Domains\Catalogue\FactsObserved;
use Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved;
use Paymenter\Extensions\Servers\Domains\Catalogue\Intent;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Catalogue\Query;
use Paymenter\Extensions\Servers\Domains\Catalogue\Retail;
use Paymenter\Extensions\Servers\Domains\Data\CostUnit;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\NativeServerGuard;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding;
use Paymenter\Extensions\Servers\Domains\Storefront\StorefrontCatalogueCache;
$cases = [];
// Native search, Livewire cart, invoice events and frozen obligations need the real SQLite fixture. All registrar replies are synthetic; no provider transport or purchase is dispatched.
$cases['registration'] = static function () use (&$binding, &$tlds, &$query, &$revision, &$ports, &$clock, &$now, &$costs, &$years, &$eligibility, &$bindings, &$offers, &$admission, &$native, &$binder, &$store, &$fixed, &$issued, &$mode, &$expected, &$label, &$rule, &$oldTotals, &$product, &$total, &$nativeTotals, &$totals, &$plan, &$nativeIds, &$priceIds, &$published, &$evidence, &$p, &$readsBefore, &$reads, &$deployment, &$priceRows, &$row, &$nativeRows, &$installedOffers, &$installedStore, &$installedSearch, &$v, &$upgradeUser, &$upgradeCart, &$upgradeItem, &$upgradePage, &$search, &$user, &$cart, &$offer, &$item, &$first, &$annual, &$caps, &$breakdown, &$page, &$op, &$q, &$wire, &$calls, &$environment, &$command, &$parameters, &$uid, &$token, &$timeoutMs, &$price, &$registry, &$credentials, &$b, &$quoted, &$expire, &$keys, &$raw, &$orders, &$notice, &$refreshed, &$selection, &$changed, &$inputs, &$cost): void {
    extract(commerceFixture(true, ending: 'example.net', registrars: ['enom']));
    $binding = AccountBindings::binding(Account::where('server_id', $tlds[0]->server_id)->sole());
    $query = new Query($binding, ['example.net'], 'register');
    $revision = fn () => $ports->readOffers($query, Context::Staff)[0]->revision;
    $clock->instant = $now->modify('+1 minute');
    $costs = [new Cost('renew', 1, true, '10.9900', CostUnit::TermTotal, 'synthetic', $clock->now(), $now->modify('+1 day'))];
    foreach ([1, 2, 5, 10] as $years) {
        // The longer Enom registration bucket deliberately differs from both annual inputs.
        $costs[] = new Cost('register', $years, true, $years === 1 ? '17.9900' : PricingRule::decimal(100000 * $years, 4),
            CostUnit::TermTotal, 'enom_bulk_bucket_'.$years, $clock->now(), $now->modify('+1 day'));
    }
    $ports->apply(new FeedObserved($binding, 'example.net', $costs), $revision());
    $ports->apply(new FactsObserved($binding, 'example.net', new Facts(['register' => [1, 2, 5, 10], 'renew' => [1], 'transfer' => [1]],
        [], true, false, false, 'synthetic', $clock->now(), $now->modify('+1 day'))), $revision());
    $eligibility = activeFixtureEligibility($bindings, $clock, $offers);
    $admission = activeFixtureAdmission($native, $offers, $eligibility); $admission->boot();
    $binder = new InvoiceBinding($admission, $native, $clock); $binder->boot(); app()->instance(InvoiceBinding::class, $binder);
    $store = activeFixtureStorefront($offers, $native, $bindings, $eligibility, $clock);
    $fixed = [1 => '17.99', 2 => '28.98', 5 => '61.95', 10 => '116.90'];
    $issued = [];
    foreach (['markup_percent', 'fixed'] as $mode) {
        $expected = $mode === 'fixed' ? $fixed : [1 => '17.99', 2 => '20.00', 5 => '50.00', 10 => '100.00'];
        $label = str_replace('_', '-', $mode);
        $rule = [...PricingRule::DEFAULT, 'mode' => $mode, 'markup' => '0.00',
            'fixed' => ['register' => '17.99', 'renew' => '10.99', 'transfer' => '12.00']];
        $ports->apply(Edit::override($binding, 'example.net', new Intent(sell: true, longest: 10, transfers: true), $rule), $revision());
        if ($mode === 'markup_percent') {
            // Replay a fresh old-rule publication: upgrading must use the saved costs, without a feed read.
            $oldTotals = [1 => '17.99', 2 => '21.98', 5 => '54.95', 10 => '109.90'];
            $product = $native->product($tlds[0], 'register');
            foreach ($oldTotals as $years => $total) {
                $product->plans()->where('billing_period', $years)->sole()->prices()->where('currency_code', 'USD')->update(['price' => $total]);
            }
            $nativeTotals = static function () use ($product, $expected): array {
                $totals = [];
                foreach ($expected as $years => $total) {
                    $plan = $product->plans()->where('billing_period', $years)->sole();
                    $totals[$years] = number_format((float) $plan->price('USD')->total, 2, '.', '');
                }
                return $totals;
            };
            same($oldTotals, $nativeTotals(), 'Upgrade starts with actual old native plan amounts');
            $nativeIds = $product->plans()->orderBy('id')->pluck('id')->all();
            $priceIds = DB::table('prices')->whereIn('plan_id', $nativeIds)->orderBy('id')->pluck('id')->all();
            $published = OfferState::decode($tlds[0]->fresh()->catalogue_published_revision);
            $published['retailRule'] = 1; // Published under an earlier retail rule.
            DB::table('domains_tlds')->where('id', $tlds[0]->id)->update(['catalogue_published_revision' => OfferState::json($published)]);
            $evidence = DB::table('domains_prices')->orderBy('id')->get()->mapWithKeys(fn($p)=>[$p->id=>costEvidence($p)])->all();
            $readsBefore = $reads->calls;
            // Installation may run while deployment sends are off. Publishing retail must still project
            // retained plans; sale admission remains independently closed until acceptance returns.
            $deployment = config('domains');
            config(['domains.enom_identity.environment' => null]);
            (new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
            // Check before synthetic fixture ports or a later edit can repair the installed publication.
            Illuminate\Support\Once::flush();
            same($expected, $nativeTotals(), 'Upgrade republishes the native amounts the storefront compares: '.json_encode($nativeTotals()));
            same($nativeIds, $product->plans()->orderBy('id')->pluck('id')->all(), 'Upgrade preserves native plan identities');
            same($priceIds, DB::table('prices')->whereIn('plan_id', $nativeIds)->orderBy('id')->pluck('id')->all(), 'Upgrade preserves native price identities');
            same($evidence, DB::table('domains_prices')->orderBy('id')->get()->mapWithKeys(fn($p)=>[$p->id=>costEvidence($p)])->all(), 'Upgrade preserves saved cost evidence and its age');
            same($readsBefore, $reads->calls, 'Upgrade republication never resolves a provider');
            $priceRows = DB::table('domains_prices')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
            $nativeRows = DB::table('prices')->orderBy('id')->get()->toJson();
            (new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
            same($priceRows, DB::table('domains_prices')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), 'Already-current installation does not republish');
            same($nativeRows, DB::table('prices')->orderBy('id')->get()->toJson(), 'Already-current installation leaves native prices untouched');
            $installedOffers = \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::resolve(AcquisitionOffers::class);
            commerceReject(fn () => $installedOffers->offer('example.net', 'register', 2));
            enomTestSite();
            $installedStore = new \Paymenter\Extensions\Servers\Domains\Storefront\Storefront($native, $bindings, $eligibility, $clock);
            Cache::flush();
            // This native component fixture installs Domains without booting the extension's runtime.
            Illuminate\Support\Facades\Artisan::registerCommand(new Paymenter\Extensions\Servers\Domains\Console\PriceMatch);
            same(0, Illuminate\Support\Facades\Artisan::call('domains:price-match'), 'Sends-off upgrade then sends-on passes the read-only native price check');
            $installedSearch = $installedStore->check('installed-upgrade.example.net');
            same('available', $installedSearch['status'], 'Installed search reopens through normal admission');
            same(array_map(fn ($v) => '$'.$v, $expected), $installedSearch['terms'], 'Installed search offers all upgraded terms');
            $upgradeUser = commerceUser(); $upgradeCart = commerceCart($upgradeUser);
            $upgradeItem = commerceAdd($upgradeCart, $installedOffers->offer('example.net', 'register', 2)['product'], 'upgrade-cart.example.net', 2);
            $upgradePage = Livewire\Livewire::actingAs($upgradeUser)->withCookies(['cart' => $upgradeCart->ulid])
                ->test(App\Livewire\Cart::class)->set('use_credits', false);
            same('20.00', number_format((float) $upgradeItem->fresh()->price->total, 2, '.', ''), 'Upgraded two-year cart line');
            same('20.00', number_format((float) $upgradePage->get('total')->total, 2, '.', ''), 'Upgraded two-year native cart total matches its line');
            config(['domains' => $deployment]);
        }
        Cache::flush();
        $search = $store->check('search-'.$label.'.example.net');
        same('available', $search['status'], $mode.': searchable');
        same(array_map(fn ($v) => '$'.$v, $expected), $search['terms'], $mode.': search includes the first registration year: '.json_encode($search['terms']));
        $user = commerceUser(); $cart = commerceCart($user);
        foreach ($expected as $years => $total) {
            $offer = $offers->offer('example.net', 'register', $years);
            $item = commerceAdd($cart, $offer['product'], $label.'-'.$years.'.example.net', $years);
            same($total, number_format((float) $item->price->total, 2, '.', ''), $mode.': cart total '.$years);
            if ($mode !== 'fixed') { continue; }
            // Landing's breakdown reads this native annual plan and this same-account holder renewal.
            $first = $item->product->availablePlans()->first(fn ($plan) => $plan->billing_unit === 'year' && $plan->billing_period === 1)->price('USD');
            $annual = (new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing($caps))->renewal(
                new \Paymenter\Extensions\Servers\Domains\Models\Domain(['server_id' => $binding->serverId, 'registrar_key' => $binding->registrarKey,
                    'account_fingerprint' => $binding->fingerprint, 'tld' => 'example.net']), 'USD', $clock->now());
            $breakdown = \Paymenter\Extensions\Servers\Domains\Catalogue\TermSupport::lines(number_format((float) $first->total, 2, '.', ''), $annual->retail, $years);
            same($total, $breakdown['total'], $mode.': Landing breakdown agrees with native line total '.$years);
        }
        $page = commerceCheckout($user, $cart); $page->assertHasNoErrors();
        same(count($issued) + 1, Order::count(), $mode.': one native order');
        foreach ($expected as $years => $total) {
            $op = Operation::whereHas('domain', fn ($q) => $q->where('domain', $label.'-'.$years.'.example.net'))->sole();
            $item = InvoiceItem::findOrFail($op->invoice_item_id);
            same([$years, $total, $total, $total], [(int) $op->term, $op->amount, $item->price, $op->policy['price']['retail']], $mode.': invoice and registrar order term '.$years);
            same($years === 1 ? '17.9900' : PricingRule::decimal(100000 * $years, 4), $op->cost['estimated'], $mode.': selected-term wholesale retained');
            same('10.99', number_format((float) $op->domain->service->price, 2, '.', ''), $mode.': future annual renewal');
        }
        $issued[] = DB::table('invoice_items')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }
    // A feed write cannot move an old marker forward while a paused plan keeps an old amount. A failed upgrade keeps the
    // marker, and the retry repairs the plan first. Issued invoices stay as they are.
    $held = $native->product($tlds[0], 'register')->plans()->where('billing_period', 2)->sole()->prices()->where('currency_code', 'USD')->sole();
    $ports->apply(Edit::override($binding, 'example.net', new Intent(sell: false, longest: 10, transfers: false), $rule), $revision());
    $marker = OfferState::decode($tlds[0]->fresh()->catalogue_published_revision); $marker['retailRule'] = 1;
    DB::table('domains_tlds')->where('id', $tlds[0]->id)->update(['catalogue_published_revision' => OfferState::json($marker)]);
    DB::table('prices')->where('id', $held->id)->update(['price' => '0.01']);
    $money = DB::table('invoice_items')->orderBy('id')->get()->toJson(); $retained = $tlds[0]->fresh()->catalogue_published_revision;
    $clock->instant = $clock->now()->modify('+1 minute');
    $repairCosts = array_map(fn (Cost $c) => new Cost($c->action, $c->term, $c->enabled, $c->total, $c->sourceUnit, $c->source, $clock->now(), $clock->now()->modify('+1 day'), normalized: true), $costs);
    DB::statement('CREATE TRIGGER refuse_feed_upgrade BEFORE UPDATE ON prices WHEN OLD.id = '.$held->id." BEGIN SELECT RAISE(ABORT, 'synthetic paused feed upgrade failure'); END");
    $failed = false; try { $ports->apply(new FeedObserved($binding, 'example.net', $repairCosts), $revision()); } catch (Throwable) { $failed = true; }
    DB::statement('DROP TRIGGER refuse_feed_upgrade');
    expect($failed, 'Ordinary feed upgrade projects paused native plans in its transaction');
    same($retained, $tlds[0]->fresh()->catalogue_published_revision, 'Failed ordinary feed upgrade retains old marker for retry');
    $ports->apply(new FeedObserved($binding, 'example.net', $repairCosts), $revision());
    same('28.98', number_format((float) $held->fresh()->price, 2, '.', ''), 'Feed retry repairs retained paused plan before advancing the marker');
    same(Retail::VERSION, OfferState::decode($tlds[0]->fresh()->catalogue_published_revision)['retailRule'], 'Feed repair advances marker atomically');
    same($money, DB::table('invoice_items')->orderBy('id')->get()->toJson(), 'Paused retail repair leaves issued invoices unchanged');
    commerceReject(fn () => $offers->offer('example.net', 'register', 2));
    // A later pricing save must not change either issued invoice or its frozen operation amount.
    $ports->apply(Edit::override($binding, 'example.net', new Intent(sell: true, longest: 10, transfers: true),
        [...PricingRule::DEFAULT, 'mode' => 'fixed', 'fixed' => ['register' => '19.99', 'renew' => '12.99', 'transfer' => '12.00']]), $revision());
    same($issued[1], DB::table('invoice_items')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), 'Issued invoices never reprice');
    same('28.98', Operation::whereHas('domain', fn ($q) => $q->where('domain', 'fixed-2.example.net'))->sole()->amount, 'Issued operation amount remains frozen');
    // The order path must refresh annual pricing inputs even while the selected-term cost is current.
    $ports->apply(Edit::override($binding, 'example.net', new Intent(sell: true, longest: 10, transfers: true),
        [...PricingRule::DEFAULT, 'markup' => '0.00']), $revision());
    $user = commerceUser(); $cart = commerceCart($user);
    commerceAdd($cart, $native->product($tlds[0], 'register'), 'refresh-price.example.net', 2);
    $page = Livewire\Livewire::actingAs($user)->withCookies(['cart' => $cart->ulid])
        ->test(App\Livewire\Cart::class)->set('use_credits', false);
    same('20.00', number_format((float) $page->get('total')->total, 2, '.', ''), 'Customer initially sees the published total');
    $wire = new class implements \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Transport {
        public array $calls = [];
        public function send($environment, $command, array $parameters, string $uid, string $token, int $timeoutMs): string
        {
            same(0, DB::transactionLevel(), 'Price reads remain outside native locks');
            $this->calls[] = [$parameters['ProductType'], $parameters['Years']];
            $price = $parameters['ProductType'] === 16 ? '12.99' : ($parameters['Years'] === 1 ? '19.99' : '9.00');
            return '<interface-response><Command>'.$command->value.'</Command><ErrCount>0</ErrCount><Done>true</Done><ProductPrice><ProductEnabled>true</ProductEnabled><Price>'.$price.'</Price></ProductPrice></interface-response>';
        }
    };
    $registry = new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
    $registry->register('enom', ['token'], new class implements \Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier {
        public function verify($environment, array $credentials): string { return $credentials['token']; }
    }, fn ($b, $credentials) => new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver(
        new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter($b, $credentials['token'], 'synthetic', $wire), ['example.net']));
    $quoted = new AcquisitionOffers($ports, new AccountBindings($registry), $native);
    $admission->fixtureOffers = $eligibility->fixtureOffers = $quoted;
    $expire = static function (array $keys) use ($clock, $binding): void {
        foreach (DB::table('domains_prices')->where('server_id', $binding->serverId)->where('tld', 'example.net')->get() as $row) {
            if (!in_array($row->action.':'.$row->term, $keys, true)) { continue; }
            $raw = OfferState::decode(costEvidence($row)); $raw['observed_at'] = $clock->now()->modify('-8 days')->format(DATE_ATOM); $raw['fresh_until'] = $clock->now()->format(DATE_ATOM);
            DB::table('domains_prices')->where('id', $row->id)->update([...costColumns(OfferState::json($raw))]);
        }
    };
    $clock->instant = $clock->now()->modify('+1 second');
    $expire(['register:1']); app('request')->cookies->set('cart', $cart->ulid);
    Illuminate\Support\Once::flush(); $admission->refresh();
    same([[10, 1]], $wire->calls, 'Only the stale first registration year is read');
    same('20.00', number_format((float) App\Classes\Cart::get()->items->sole()->price->total, 2, '.', ''), 'Refreshing the one-year price cannot change the selected bracket');
    $clock->instant = $clock->now()->modify('+6 minutes');
    $expire(['register:2', 'renew:1']); Cache::flush();
    Illuminate\Support\Once::flush(); $admission->refresh();
    same([[10, 1], [10, 2], [16, 1], [10, 1]], $wire->calls, 'Full refresh quotes selected cost and both annual inputs');
    same('18.00', number_format((float) App\Classes\Cart::get()->items->sole()->price->total, 2, '.', ''), 'Cart applies the refreshed selected bracket');
    // An already mounted customer page must review repricing before the refreshed charge.
    $orders = Order::count();
    $page->call('checkout', ['contact' => commerceOrderContact($user), 'save_account' => false]); $page->assertHasNoErrors();
    same($orders, Order::count(), 'A changed native total must stop checkout before creating an invoice');
    $notice = collect($page->effects['dispatches'] ?? [])->firstWhere('name', 'notify')['params'][0]['message'] ?? '';
    expect(str_contains($notice, 'Review the total'), 'Refreshed invoice requires the visible new total: '.$notice);
    Illuminate\Support\Once::flush(); $page->call('checkout', ['contact' => commerceOrderContact($user), 'save_account' => false]);
    $page->assertHasNoErrors();
    $refreshed = Operation::whereHas('domain', fn ($q) => $q->where('domain', 'refresh-price.example.net'))->sole();
    same([2, '18.00', '18.0000', '18.00', '18.00'], [(int) $refreshed->term, $refreshed->amount, $refreshed->cost['estimated'],
        InvoiceItem::findOrFail($refreshed->invoice_item_id)->price, $refreshed->policy['price']['retail']], 'Refreshed cart/invoice agree while selected wholesale and term stay separate: '.json_encode([$refreshed->term, $refreshed->amount, $refreshed->cost, InvoiceItem::findOrFail($refreshed->invoice_item_id)->price]));
    // Dependency observation drift must invalidate the saved longer-term quote.
    $selection = new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\SaleSelection(...$refreshed->domain->snapshot['checkout']['catalogue']);
    $annual = DB::table('domains_prices')->where('server_id', $binding->serverId)->where('tld', 'example.net')->where('action', 'register')->where('term', 1)->sole();
    $changed = OfferState::decode(costEvidence($annual)); $changed['total'] = '25.9900';
    DB::table('domains_prices')->where('id', $annual->id)->update([...costColumns(OfferState::json($changed))]);
    commerceReject(fn () => $quoted->validate($selection));
    DB::table('domains_prices')->where('id', $annual->id)->update([...costColumns(costEvidence($annual))]);
    // Fixed retail must still cover the selected bracket.
    $ports->apply(Edit::override($binding, 'example.net', new Intent(sell: true, longest: 10, transfers: true),
        [...PricingRule::DEFAULT, 'mode' => 'fixed', 'fixed' => ['register' => '19.99', 'renew' => '12.99', 'transfer' => '12.00']]), $revision());
    $clock->instant = $clock->now()->modify('+1 minute');
    $ports->apply(new FeedObserved($binding, 'example.net', [new Cost('register', 10, true, '200.0000', CostUnit::TermTotal,
        'synthetic', $clock->now(), $now->modify('+1 day'))]), $revision());
    same('below_cost', $ports->readOffers(new Query($binding, ['example.net'], 'register', 10), Context::Staff)[0]->reason, 'Selected-term below-cost guard remains authoritative');
    // Round the bracket rate before multiplying by years.
    $inputs = []; foreach ($costs as $cost) { $inputs[$cost->key()] = $cost; }
    foreach ([
        ['23.98', [...PricingRule::DEFAULT, 'markup' => '10.00', 'round_up' => 'ending_99']],
        ['24.00', [...PricingRule::DEFAULT, 'mode' => 'markup_amount', 'markup' => '2.00', 'round_up' => 'half']],
        ['23.98', [...PricingRule::DEFAULT, 'mode' => 'markup_fee_percent', 'markup' => '8.00', 'round_up' => 'ending_99',
            'card_fee' => ['percent' => '2.90', 'fixed' => '0.30']]],
    ] as [$total, $rule]) {
        same($total, Retail::quote($inputs['register:2'], $rule, $inputs), 'Annual rounding precedes the registration total: '.$rule['mode']);
    }
    same('26.00', Retail::quote($inputs['register:2'], PricingRule::DEFAULT), 'The selected bracket supplies its own rate');

    echo "Registration retail search/cart/invoice and exact wholesale checks passed.\n";
};
// Native install-only retail recovery.
$cases['upgrade-isolation'] = static function () use (&$tlds, &$t, &$p, &$unpublished, &$intent, &$nullBefore, &$price, &$native, &$rows, &$id, &$before, &$logs, &$throwLog, &$event, &$healthy, &$paused, &$pausedPrice, &$good, &$invoices, &$after, &$complete, &$case, &$marker): void {
    extract(commerceFixture(true));
    foreach($tlds as$t){$p=OfferState::decode($t->fresh()->catalogue_published_revision);unset($p['retailRule']);DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_published_revision'=>OfferState::json($p)]);}
    $unpublished=$tlds[1]->fresh()->replicate();$unpublished->tld='unpublished';$unpublished->catalogue_published_revision=null;$intent=OfferState::decode($unpublished->catalogue_intent);$intent['pricing_rule']=['mode'=>'unreadable'];$unpublished->catalogue_intent=OfferState::json($intent);$unpublished->save();
    $nullBefore=$unpublished->fresh()->getRawOriginal();$price=$native->product($tlds[0],'register')->plans()->where('billing_period',1)->sole()->prices()->sole();
    $rows=static fn($id)=>[DB::table('domains_tlds')->where('id',$id)->first(),DB::table('domains_prices')->where('server_id',$tlds[0]->server_id)->orderBy('id')->get()->toJson(),DB::table('prices')->where('id',$price->id)->first()];
    DB::table('prices')->where('id',$price->id)->update(['price'=>'0.01']);
    $before=serialize($rows($tlds[0]->id));$logs=[];$throwLog=false;
    Log::listen(static function($event)use(&$logs,&$throwLog):void{if($event->message==='Domains retail upgrade deferred.'){$logs[]=$event->context;if($throwLog){throw new RuntimeException('Synthetic logging failure');}}});
    DB::statement('CREATE TRIGGER isolate_retail BEFORE UPDATE ON prices WHEN OLD.id = '.$price->id." BEGIN SELECT RAISE(ABORT, 'synthetic isolated TLD failure'); END");
    (new Installation)->install();
    same(Retail::VERSION,OfferState::decode($tlds[1]->fresh()->catalogue_published_revision)['retailRule']??null,'Healthy sibling upgrades despite earlier native failure and failing logger');
    same($before,serialize($rows($tlds[0]->id)),'Failed TLD rolls back publication, costs and native amount atomically');
    same([['server_id'=>(int)$tlds[0]->server_id,'tld_id'=>(int)$tlds[0]->id]],$logs,'Exactly one deferral names the failed server and TLD');
    $throwLog=true;$logs=[];(new Installation)->install();same($before,serialize($rows($tlds[0]->id)),'Failing logger retains failed-row atomicity');same([['server_id'=>(int)$tlds[0]->server_id,'tld_id'=>(int)$tlds[0]->id]],$logs,'Failing logger still attempts one bounded diagnostic');same($nullBefore,$unpublished->fresh()->getRawOriginal(),'Unpublished row does not churn revision or cache publication');
    $healthy=$tlds[1]->fresh()->getRawOriginal();(new NativeServerGuard)->boot();
    App\Models\Server::create(['name'=>'New Domains account','type'=>'server','extension'=>'Domains','enabled'=>true]);
    same($healthy,$tlds[1]->fresh()->getRawOriginal(),'Current sibling stays unchanged during new-server install');
    same($nullBefore,$unpublished->fresh()->getRawOriginal(),'Repeated install leaves unpublished own rule untouched');
    DB::statement('DROP TRIGGER isolate_retail');(new Installation)->install();
    same(Retail::VERSION,OfferState::decode($tlds[0]->fresh()->catalogue_published_revision)['retailRule']??null,'Ordinary guarded retry recovers the deferred TLD');
    // A marker that names only the current version is incomplete: install repairs a paused TLD's kept native price.
    $paused=$tlds[1]->fresh();$pausedPrice=$native->product($paused,'register')->plans()->where('billing_period',1)->sole()->prices()->sole();$good=$pausedPrice->getRawOriginal('price');
    DB::table('domains_tlds')->where('id',$paused->id)->update(['catalogue_intent'=>OfferState::json([...OfferState::decode($paused->catalogue_intent),'salesPaused'=>true]),'catalogue_published_revision'=>OfferState::json(['retailRule'=>Retail::VERSION])]);
    DB::table('prices')->where('id',$pausedPrice->id)->update(['price'=>'0.01']);$invoices=DB::table('invoice_items')->orderBy('id')->get()->toJson();
    (new Installation)->install();
    same((string)$good,(string)DB::table('prices')->where('id',$pausedPrice->id)->value('price'),'Install repairs the paused kept native price');
    expect(isset(OfferState::decode($tlds[1]->fresh()->catalogue_published_revision)['offer']),'Install replaces the incomplete marker');
    same(true,OfferState::decode($tlds[1]->fresh()->catalogue_intent)['salesPaused']??null,'Install keeps sales paused');
    $after=$tlds[1]->fresh()->getRawOriginal();(new Installation)->install();same($after,$tlds[1]->fresh()->getRawOriginal(),'Repeated install leaves the repaired TLD alone');
    same((string)$good,(string)DB::table('prices')->where('id',$pausedPrice->id)->value('price'),'Repeated install keeps the repaired native price');
    // A marker with every current key is still malformed with an extra key or a revision that is not an integer: install repairs it the same way.
    $complete=OfferState::decode($tlds[1]->fresh()->catalogue_published_revision);
    foreach(['extra key'=>[...$complete,'extra'=>1],'text revision'=>[...$complete,'offer'=>(string)$complete['offer']],'fractional revision'=>[...$complete,'defaults'=>$complete['defaults']+0.5]] as $case=>$marker){
        DB::table('domains_tlds')->where('id',$paused->id)->update(['catalogue_published_revision'=>OfferState::json($marker)]);
        DB::table('prices')->where('id',$pausedPrice->id)->update(['price'=>'0.01']);
        (new Installation)->install();
        same((string)$good,(string)DB::table('prices')->where('id',$pausedPrice->id)->value('price'),'Install repairs the paused kept native price: '.$case);
        expect(OfferState::currentPublication($tlds[1]->fresh()->catalogue_published_revision),'Install replaces the malformed marker with a complete current one: '.$case);
        same(true,OfferState::decode($tlds[1]->fresh()->catalogue_intent)['salesPaused']??null,'Install keeps sales paused: '.$case);
    }
    same($invoices,DB::table('invoice_items')->orderBy('id')->get()->toJson(),'Install leaves invoices unchanged');
    echo "Native install isolates failed retail publications and preserves unopened rows\n";
};
// Unpublished own rules stay closed during install.
$cases['unpublished-upgrade'] = static function () use (&$t, &$tlds, &$intent, &$before, &$cache, &$clock, &$fills, &$render): void {
    extract(commerceFixture(true,registrars:['enom']));$t=$tlds[0]->fresh();$intent=OfferState::decode($t->catalogue_intent);$intent['pricing_rule']=['mode'=>'unreadable'];
    DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_published_revision'=>null,'catalogue_intent'=>OfferState::json($intent)]);
    $before=$t->fresh()->getRawOriginal();$cache=new StorefrontCatalogueCache($clock);$fills=0;$render=static function()use(&$fills):array{$fills++;return [['tld'=>'com']];};$cache->remember($render);
    (new Installation)->install();(new Installation)->install();$cache->remember($render);
    same($before,$t->fresh()->getRawOriginal(),'Repeated install never republishes an unreadable unpublished own rule');same(1,$fills,'Skipped own rule never churns the warm display cache');
    echo "Native unpublished retail upgrade remains a no-op\n";
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
