<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-tlds.php';

use App\Models\{Invoice, InvoiceItem, Order, Product, Server, Service};
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Data\CatalogueFreshness;
use Paymenter\Extensions\Servers\Domains\Catalogue\{OfferState, Pricing, SalesSetup, StaffCatalogue};
use Paymenter\Extensions\Servers\Domains\Services\RetailLine;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;

extract(commerceFixture(true));
staffSalesFixture();
$actor = staffUser(array_keys(Staff::permissions()));
Auth::setUser($actor);
[$target, $other] = $tlds;
$id = (int) $target->server_id;
$reason = 'Set retail and sales for the reviewed TLDs.';
expect(class_exists(SalesSetup::class), 'One staff review must support pricing and seller selection.');
$setup = SalesSetup::routed();
$keep = ['register'=>true, 'transfer'=>true, 'pricing'=>'keep'];
$custom = [...$keep, 'pricing'=>'custom', 'rule'=>['mode'=>'markup_amount','markup'=>'1.20','round_up'=>'half']];
// A second writable suffix exercises whole-batch rollback after the first publication.
$net = $target->replicate();
$net->tld = 'net';
$net->save();
foreach (DB::table('domains_prices')->where('server_id', $id)->where('tld', 'com')->get() as $price) {
    $copy = (array) $price;
    unset($copy['id']);
    DB::table('domains_prices')->insert([...$copy, 'tld' => 'net']);
}
// A term that is priced but not sold still publishes its price. Each case reports its own failure.
$unsold = [];
$offer = static function (string $name, ?array $registerTerms = null) use ($target, $id): \Paymenter\Extensions\Servers\Domains\Models\Tld {
    $offer = $target->replicate();
    $offer->tld = $name;
    if ($registerTerms !== null) {
        $facts = OfferState::decode($target->getRawOriginal('catalogue_facts'));
        $facts['terms']['register'] = $registerTerms;
        $offer->catalogue_facts = OfferState::json($facts);
    }
    $offer->save();
    foreach (DB::table('domains_prices')->where('server_id', $id)->where('tld', 'com')->get() as $price) {
        $copy = (array) $price;
        unset($copy['id']);
        DB::table('domains_prices')->insert([...$copy, 'tld' => $name]);
    }
    return $offer;
};
$offer('com.de');
$prices = $setup->preview($id, ['com.de'], $keep)['rows']['com.de']['prices'];
same([true, false], [$prices['register:1']['available'], $prices['transfer:1']['available']],
    'The review allows registration but excludes .com.de transfers just like checkout');
$published = static fn ($offer, string $term) => \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::retail([$offer->fresh()])[$offer->id][$term] ?? null;
foreach ([
    // A seller that sells registrations only keeps the price of the transfer it does not sell.
    'registrations only' => ['org', null, [...$keep, 'transfer'=>false], 'transfer:1', 'register:1'],
    // Registrations that start at three years keep the annual price they are priced from.
    'three-year minimum' => ['info', [3], $keep, 'register:1', 'register:3'],
] as $case => [$name, $terms, $choice, $unsoldTerm, $soldTerm]) {
    try {
        $tld = $offer($name, $terms);
        $review = $setup->preview($id, [$name], $choice);
        $quote = $review['rows'][$name]['prices'];
        same([true, false, true], [$quote[$unsoldTerm]['after'] !== null, $quote[$unsoldTerm]['available'], $quote[$soldTerm]['available']], $case.': the review quotes the unsold term');
        $setup->save($id, [$name], $choice, $review['review_key'], $reason);
        same($quote[$unsoldTerm]['after'], $published($tld, $unsoldTerm), $case.': the saved setup publishes the unsold price');
    } catch (Throwable $e) { $unsold[] = $case.': '.$e->getMessage(); }
}
same([], $unsold, 'Priced terms that are not sold keep their published prices: '.implode('; ', $unsold));
$missing = array_map(static fn ($letter) => $letter.$letter.'.test', range('a','v'));
$names = ['com','net','co.test', ...$missing];
$state = static fn () => array_map(static fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(),
    ['domains_tlds','domains_prices','domains_sales_policies','products','plans','prices']);
// Only the alternate registrar has this suffix. Its unreadable settings cannot prevent a .net review.
$absent = $other->replicate();
$absent->tld = 'co.test';
$absent->save();
$alternate = Server::findOrFail($other->server_id);
$freshness = $alternate->settings()->create(['key'=>CatalogueFreshness::KEY, 'type'=>'integer', 'value'=>48, 'encrypted'=>false]);
DB::table('settings')->where('id', $freshness->id)->update(['value'=>'48broken']);
$catalogue = StaffCatalogue::routed()->page(collect([$absent, $net]));
same([], $catalogue[$absent->id]['offers'], 'An unreadable age policy suppresses that account’s offers');
expect(isset($catalogue[$net->id]['offers']['register:1']), 'The other account retains its registration offer');
$isolated = $setup->preview($id, ['co.test','net'], $custom);
same(['blocked','ready'], array_column($isolated['rows'], 'status'), 'Invalid freshness is isolated to the unused account');
same(null, $setup->preview($other->server_id, ['com'], $custom)['review_key'], 'Unreadable freshness cannot publish a target');
$freshness->delete();
$alternateAccount = DB::table('domains_accounts')->where('server_id', $other->server_id);
$identity = $alternateAccount->value('stable_identity');
$alternateAccount->update(['stable_identity'=>'different-test-identity']);
$isolated = $setup->preview($id, ['co.test','net'], $custom);
same(['blocked','ready'], array_column($isolated['rows'], 'status'), 'Unbound account cannot abort a healthy suffix');
same(null, $setup->preview($other->server_id, ['com'], $custom)['review_key'], 'Unbound seller cannot be chosen');
$alternateAccount->update(['stable_identity'=>$identity]);
$before = $state();
$draft = $setup->preview($id, $names, $custom);
same($before, $state(), 'Preview leaves financial and seller state unchanged');
same('blocked', $draft['rows']['co.test']['status'], 'Missing target is explicitly refused');
$row = $draft['rows']['com'];
same('ready', $row['status'], 'Custom price review can save');
foreach (['register:1'=>'7.50','register:3'=>'26.50','renew:1'=>'9.50','transfer:1'=>'8.50'] as $key=>$amount) {
    same($amount,$row['prices'][$key]['after'],'Prospective retail for '.$key);
    same(true,$row['prices'][$key]['available'],'Eligible term for '.$key);
}
same(false,$row['prices']['register:2']['available'],'Missing register term cannot inherit a price');
$key = $draft['review_key'];
commerceReject(fn () => $setup->save($id, ['com'], $custom, $key, $reason));
commerceReject(fn () => $setup->save($id, $names, $keep, $key, $reason));
$role = $actor->role;
$rights = $role->permissions;
$role->update(['permissions' => array_values(array_diff($rights, [Review::permission('publish')]))]);
commerceReject(fn () => $setup->save($id, $names, $custom, $key, $reason));
$role->update(['permissions' => $rights]);
$costRow = DB::table('domains_prices')->where(['server_id'=>$id,'tld'=>'com','action'=>'renew','term'=>1]);
$costRevision = (clone $costRow)->value('revision');
$resumedAt = Server::findOrFail($id)->updated_at->addSecond()->toDateTimeString();
Server::whereKey($id)->update(['enabled'=>false]);
commerceReject(fn () => $setup->save($id, $names, $custom, $key, $reason));
// The pause and resume change the server's review stamp even after the enabled flag is restored.
Server::whereKey($id)->update(['enabled'=>true, 'updated_at'=>$resumedAt]);
commerceReject(fn () => $setup->save($id, $names, $custom, $key, $reason));
$key = $setup->preview($id, $names, $custom)['review_key'];
$costRow->increment('revision');
commerceReject(fn () => $setup->save($id, $names, $custom, $key, $reason));
$costRow->update(['revision'=>$costRevision]);
$clock->instant = $now->modify('+2 days');
commerceReject(fn () => $setup->save($id, $names, $custom, $key, $reason));
$clock->instant = $now;
same($before, $state(), 'Stale or substituted review saves no row');
$retained = $other->fresh()->catalogue_retained_annual_retail;
$keysBefore = DB::table('domains_events')->count();
DB::statement("CREATE TRIGGER reject_last_price BEFORE UPDATE ON domains_prices WHEN OLD.tld='net' BEGIN SELECT RAISE(ABORT,'fixture publication failure'); END");
try {
    $setup->save($id, $names, $custom, $key, $reason);
    expect(false, 'Last-row failure must roll back the earlier publication');
} catch (Illuminate\Database\QueryException $error) {
    expect(str_contains($error->getMessage(),'fixture publication failure'), 'Synthetic failure reached the second publication');
}
DB::statement('DROP TRIGGER reject_last_price');
same($before, $state(), 'Earlier native, price and policy mutations roll back');
same($keysBefore,DB::table('domains_events')->count(),'Failed batch releases its review key');
$result = $setup->save($id, $names, $custom, $key, $reason);
same(['com','net'], $result['rows'], 'Committed subset is exact');
$expectedRefusals = ['co.test', ...$missing];
sort($expectedRefusals, SORT_STRING);
same($expectedRefusals, array_keys($result['failures']), 'Receipt retains all 23 refusals in the 25-row review');
same('9.50', $target->fresh()->catalogue_retained_annual_retail, 'Target standard renewal uses published price');
same($retained, $other->fresh()->catalogue_retained_annual_retail, 'Sibling standard renewal preserved');
same('26.50', $result['outcomes']['com']['prices']['register:3']['after'], 'Confirmed multi-year price');
$published = $state();
commerceReject(fn () => $setup->save($id, $names, $custom, $key, $reason));
same($published, $state(), 'Replay leaves native and catalogue revisions intact');
same(null, $setup->preview($id, $names, $custom)['review_key'], 'No writable change needs no confirmation');
DB::table('domains_tlds')->where('id',$target->id)->update(['catalogue_published_revision'=>null]);
$pending = $setup->preview($id,['com'],$custom);
same('ready',$pending['rows']['com']['status'],'Explicit pricing republishes a pending matching rule');
$setup->save($id,['com'],$custom,$pending['review_key'],$reason);
expect($target->fresh()->catalogue_published_revision !== null,'Matching rule publication completes');
$fixed = [...$custom, 'rule'=>['mode'=>'fixed','fixed_register'=>'5.00','fixed_renew'=>'7.00','fixed_transfer'=>'9.00']];
$draft = $setup->preview($id, ['com'], $fixed);
$quoted = $draft['rows']['com']['prices'];
same('below_cost',$quoted['register:1']['reason'],'Below-cost registration stays held');
same('5.00',$quoted['register:1']['after'],'The held retail remains visible');
same(true,$quoted['transfer:1']['available'],'Above-cost transfer keeps its own eligible annual path');
$setup->save($id, ['com'], $fixed, $draft['review_key'], $reason);
$audit = collect(Review::historyRows(Server::findOrFail($id)))->where('action', Review::ACTIONS['sales_setup'])->last();
$auditedPrices = $audit['input']['rows']['com']['prices'] ?? [];
same(['before'=>'7.50','after'=>'5.00'], $auditedPrices['register:1'] ?? null, 'Custom price changes retain only the reviewed retail amounts');
same(false, array_key_exists('register:2', $auditedPrices), 'Unchanged terms are omitted from the price audit');
same('7.00',$target->fresh()->catalogue_retained_annual_retail,'Below-cost annual renewal uses the ordinary positive price');
$default = [...$keep, 'pricing'=>'default'];
$draft = $setup->preview($id, ['com'], $default);
$setup->save($id, ['com'], $default, $draft['review_key'], $reason);
same(null, Pricing::own($target->fresh()), 'Default removes the own rule');
same('7.80', $setup->preview($id, ['com'], $keep)['rows']['com']['prices']['register:1']['before'], 'Default retail published');

// Explicit publication repairs the USD rows on otherwise available plans.
$product = $native->product($target, 'register');
$annualPlan = $product->plans()->where('billing_period', 1)->sole();
$longPlan = $product->plans()->where('billing_period', 3)->sole();
$order = Order::withoutEvents(fn () => Order::create(['user_id'=>$actor->id, 'currency_code'=>'USD']));
$service = Service::withoutEvents(fn () => Service::create(['user_id'=>$actor->id, 'order_id'=>$order->id,
    'product_id'=>$product->id, 'plan_id'=>$annualPlan->id, 'currency_code'=>'USD', 'quantity'=>1, 'price'=>'12.00', 'status'=>'active']));
$invoice = Invoice::withoutEvents(fn () => Invoice::create(['user_id'=>$actor->id, 'currency_code'=>'USD', 'status'=>'pending', 'due_at'=>$now]));
$item = InvoiceItem::withoutEvents(fn () => $invoice->items()->create(['reference_type'=>$service->getMorphClass(), 'reference_id'=>$service->id,
    'price'=>'12.00', 'quantity'=>1, 'description'=>'Domain registration']));
$annualPlan->prices()->where('currency_code','USD')->update(['price'=>'12.00','setup_fee'=>'1.00']);
$longPlan->prices()->where('currency_code','USD')->delete();
$held = $setup->preview($id, ['com'], $keep);
same(null, $held['review_key'], 'Keep leaves native price repairs pending');
same('native_price_mismatch', $held['rows']['com']['prices']['register:1']['reason'], 'A native setup fee leaves the term unavailable');
// The native plan price is the published price, so a deleted one publishes nothing.
same('unpublished_price', $held['rows']['com']['prices']['register:3']['reason'], 'A deleted native price leaves the term unpublished');
$transferProduct = $native->product($target, 'transfer');
$transferProduct->plans()->where('billing_period', 1)->delete();
$repair = $setup->preview($id, ['com'], $default);
same(true, $repair['rows']['com']['prices']['transfer:1']['available'], 'Registration repair also publishes the missing eligible transfer plan');
$annualUsd = $annualPlan->prices()->where('currency_code', 'USD');
foreach (['price'=>'13.00','setup_fee'=>'2.00'] as $field => $drift) {
    $annualUsd->update([$field => $drift]);
    $before = $state();
    commerceReject(fn () => $setup->save($id, ['com'], $default, $repair['review_key'], $reason));
    same($before, $state(), 'A changed native '.$field.' invalidates the repair without writing');
    $repair = $setup->preview($id, ['com'], $default);
}
same('ready', $repair['rows']['com']['status'], 'Matching Default can republish native USD');
$result = $setup->save($id, ['com'], $default, $repair['review_key'], $reason);
foreach ([1=>$annualPlan, 3=>$longPlan] as $years=>$plan) {
    $usd = $plan->prices()->where('currency_code','USD')->sole();
    $quote = $result['outcomes']['com']['prices']['register:'.$years];
    same(true, $quote['available'], 'Repaired term is eligible');
    same([$quote['after'],'0.00'], [RetailLine::decimal($usd->price),RetailLine::decimal($usd->setup_fee)], 'Native charge matches publication');
}
$transferUsd = $transferProduct->plans()->where('billing_period', 1)->sole()->prices()->where('currency_code','USD')->sole();
same($result['outcomes']['com']['prices']['transfer:1']['after'], RetailLine::decimal($transferUsd->price), 'New transfer plan charges its reviewed amount');
same('pending', $invoice->fresh()->status, 'The existing unpaid invoice stays pending');
same('12.00', RetailLine::decimal($item->fresh()->price), 'Issued registration keeps the billed amount');

// A projected rule can repair one USD row but cannot choose between two charges on the same plan.
$draft = $setup->preview($id, ['com'], $custom);
$extra = $annualPlan->prices()->where('currency_code', 'USD')->sole()->replicate();
$extra->save();
$before = $state();
$duplicate = $setup->preview($id, ['com'], $custom);
same('blocked', $duplicate['rows']['com']['status'], 'Duplicate native charges refuse the pricing change');
same(false, $duplicate['rows']['com']['prices']['register:1']['available'], 'Conflicting charge cannot be offered for sale');
same(null, $duplicate['review_key'], 'No confirmation for an ambiguous charge');
commerceReject(fn () => $setup->save($id, ['com'], $custom, $draft['review_key'], $reason));
same($before, $state(), 'A native conflict appearing after review prevents the old confirmation');
$extra->delete();

// A retained plan without a quote receives no USD write during a rule upgrade.
$unused = $annualPlan->replicate();
$unused->billing_period = 2;
$unused->save();
foreach (['21.00','22.00'] as $amount) {
    $unused->prices()->create(['currency_code'=>'USD','price'=>$amount,'setup_fee'=>'0.00']);
}
$marker = OfferState::decode($target->fresh()->catalogue_published_revision);
unset($marker['retailRule']);
DB::table('domains_tlds')->where('id', $target->id)->update(['catalogue_published_revision'=>OfferState::json($marker)]);
$upgrade = $setup->preview($id, ['com'], $default);
same('ready', $upgrade['rows']['com']['status'], 'An unquoted retained term cannot block the rule upgrade');
$setup->save($id, ['com'], $default, $upgrade['review_key'], $reason);
same(2, $unused->prices()->count(), 'Both unused native rows are untouched');
// Changing registrar with Keep preserves the saved own rule and both holder prices.
$raw = OfferState::decode($other->fresh()->catalogue_intent);
$raw['pricing_rule'] = ['mode'=>'markup_amount','markup'=>'2.00','round_up'=>'none'];
DB::table('domains_tlds')->where('id', $other->id)->update(['catalogue_intent'=>OfferState::json($raw),'catalogue_retained_annual_retail'=>'35.00']);
$weak = staffUser([Staff::VIEW,Staff::POLICY,Review::permission('seller')]);
Auth::setUser($weak);
commerceReject(fn () => $setup->preview($id, ['com'], $default));
commerceReject(fn () => $setup->preview($id, ['com'], $custom));
commerceReject(fn () => $setup->preview($id, ['com'], [...$keep,'longest'=>2]));
$oldAnnual = $target->fresh()->catalogue_retained_annual_retail;
$rebind = $setup->preview($other->server_id, ['com'], $keep);
expect(!array_key_exists('cost',$rebind['rows']['com']['prices']['renew:1']), 'Seller-only preview omits costs');
expect(!empty($rebind['rows']['com']['previous_sales']), 'Review includes displaced public terms');
$oldAccount = DB::table('domains_accounts')->where('server_id', $id);
$defaults = $oldAccount->value('catalogue_defaults');
$oldAccount->update(['catalogue_defaults'=>OfferState::json([...OfferState::decode($defaults), 'defaultLongest'=>'invalid'])]);
$invalidOld = $setup->preview($other->server_id, ['com'], $keep);
same('blocked', $invalidOld['rows']['com']['status'], 'A real seller switch requires readable outgoing defaults');
same(null, $invalidOld['review_key'], 'The switch cannot confirm an unpublishable outgoing account');
$oldAccount->update(['catalogue_defaults'=>$defaults]);
// The outgoing registrar no longer sells this term, but its retained annual plan has a real upgrade quote.
$oldMarker = $target->fresh()->catalogue_published_revision;
DB::table('domains_tlds')->where('id', $target->id)->update(['catalogue_published_revision'=>OfferState::json($marker)]);
$extra = $annualUsd->sole()->replicate();
$extra->save();
$ambiguous = $setup->preview($other->server_id, ['com'], $keep);
same('blocked', $ambiguous['rows']['com']['status'], 'Outgoing rule upgrade cannot choose between two annual USD charges');
$extra->delete();
DB::table('domains_tlds')->where('id', $target->id)->update(['catalogue_published_revision'=>$oldMarker]);
$outgoing = DB::table('domains_prices')->where(['server_id'=>$id,'tld'=>'com','action'=>'register','term'=>3]);
$unit = $outgoing->value('cost_source_unit');
$outgoing->update(['cost_source_unit'=>'invalid']);
$rebind = $setup->preview($other->server_id, ['com','net'], $keep);
same([], $rebind['rows']['com']['previous_sales'], 'Unreadable outgoing offer has no public terms to displace');
same('ready', $rebind['rows']['com']['status'], 'Healthy replacement can take over');
same('blocked', $rebind['rows']['net']['status'], 'Missing target for sibling remains refused');
expect(!empty($rebind['rows']['net']['previous_sales']), 'Healthy outgoing sibling keeps its public terms');
// The seller change would republish both .com offers. A binding mismatch on the outgoing price refuses .com.
$outgoing->update(['account_fingerprint'=>str_repeat('f', 64)]);
$rebound = $setup->preview($other->server_id, ['com'], $keep);
same('blocked', $rebound['rows']['com']['status'], 'The proposed seller cannot displace a mismatched account group');
same(null, $rebound['review_key'], 'The mismatched group has no confirmation');
$outgoing->update(['account_fingerprint'=>$target->account_fingerprint]);

// The missing target for .net leaves its reserved-slug collision outside the .com publication.
$netProduct = $native->product($net, 'register');
$collision = Product::withoutEvents(fn () => Product::create(['name'=>'Hosting', 'slug'=>$netProduct->slug,
    'category_id'=>$netProduct->category_id, 'hidden'=>false, 'allow_quantity'=>'combined', 'stock'=>7]));
$collisionBefore = $collision->fresh()->getAttributes();
$rebind = $setup->preview($other->server_id, ['com','net'], $keep);
$switchReason = 'Move new registrations and transfers to the alternate registrar.';
$result = $setup->save($other->server_id, ['com','net'], $keep, $rebind['review_key'], $switchReason);
same($collisionBefore, $collision->fresh()->getAttributes(), 'The refused sibling retains its native product');
DB::table('products')->where('id', $collision->id)->delete();
$outgoing->update(['cost_source_unit'=>$unit]);
same(['com'], $result['rows'], 'Seller-only actor switches the one reviewed suffix');
same($raw['pricing_rule'], Pricing::own($other->fresh()), 'Keep preserves the saved rule');
same('35.00', $other->fresh()->catalogue_retained_annual_retail, 'New seller retains holder annual');
same($oldAnnual, $target->fresh()->catalogue_retained_annual_retail, 'Outgoing seller retains holder annual');
$switch = collect(Review::historyRows(Server::findOrFail($id)))->where('reason', $switchReason)->sole();
same(['com'], $switch['outcome']['rows'], 'Outgoing history records only the switched suffix');
same([$id, (int) $other->server_id], [$switch['input']['rows']['com']['seller_before'], $switch['input']['rows']['com']['server_id']],
    'Outgoing history identifies both accounts in this seller switch');
Auth::setUser($actor);

$combined = $setup->preview($id,['com'],$custom);
$setup->save($id,['com'],$custom,$combined['review_key'],$reason);
same('9.50',$target->fresh()->catalogue_retained_annual_retail,'Combined seller and price change publishes the target renewal');
same('35.00',$other->fresh()->catalogue_retained_annual_retail,'Combined change preserves the outgoing standard renewal');

// A shared fee publication can leave an older fee embedded in a TLD's own rule.
$feeRule = [...$custom, 'rule'=>['mode'=>'markup_fee_percent','markup'=>'8','round_up'=>'whole']];
$draft = $setup->preview($id, ['com'], $feeRule);
$setup->save($id, ['com'], $feeRule, $draft['review_key'], $reason);
$intent = OfferState::decode($target->fresh()->catalogue_intent);
$intent['pricing_rule']['card_fee'] = ['percent'=>'1.00','fixed'=>'0.00'];
DB::table('domains_tlds')->where('id',$target->id)->update(['catalogue_intent'=>OfferState::json($intent),
    'catalogue_retained_annual_retail'=>'35.00']);
same(null, $setup->preview($id, ['com'], $feeRule)['review_key'], 'An obsolete embedded fee does not change the effective rule');
DB::table('domains_tlds')->where('id',$target->id)->update(['catalogue_published_revision'=>null]);
$draft = $setup->preview($id, ['com'], $feeRule);
same('35.00', $draft['rows']['com']['retained_after'], 'Same-rule publication previews the retained renewal');
$setup->save($id, ['com'], $feeRule, $draft['review_key'], $reason);
same('35.00', $target->fresh()->catalogue_retained_annual_retail, 'Same-rule publication preserves the holder price');

// The target is already the selected registrar here.
// A required nameserver blocks a whole row even when the existing intent already allows registration.
$facts = OfferState::decode($target->fresh()->catalogue_facts);
$facts['requiresNameservers'] = true;
DB::table('domains_tlds')->where('id',$target->id)->update(['catalogue_facts'=>OfferState::json($facts)]);
$blocked = $setup->preview($id,['com','co.test'],$custom);
same(['blocked','blocked'],array_column($blocked['rows'],'status'),'Known unsupported and missing offers are each refused');
same(null,$blocked['review_key'],'No review is issued for all-refused rows');
same([], $blocked['rows']['co.test']['prices'], 'Missing seller target supplies no draft prices');
$keptPrices = $setup->preview($id, ['com'], $keep)['rows']['com']['prices'];
same('8.00', $keptPrices['register:1']['after'] ?? null, 'Blocked Keep uses the saved fee and rounding rule');
$quoted = $blocked['rows']['com']['prices'];
foreach (['register:1'=>'7.50','renew:1'=>'9.50','transfer:1'=>'8.50','register:3'=>'26.50'] as $term => $amount) {
    same($amount, $quoted[$term]['after'], 'Blocked Custom draft for '.$term);
}
same(null, $quoted['register:2']['after'], 'A missing term has no calculated amount');
same('6.0000', $quoted['register:1']['cost'], 'The draft uses the bound cost');
same('0.9825', $quoted['register:1']['profit'], 'The draft profit includes the card fee');
same([false], array_values(array_unique(array_column($quoted, 'available'))), 'All terms of a refused setup are unavailable');
same('35.00', $blocked['rows']['com']['retained_after'], 'A refused rule change preserves holder retail');
// A compatible site default lifts the requirement: registrations send its nameservers.
$siteDns = DB::transaction(fn () => \Paymenter\Extensions\Servers\Domains\Models\DnsTemplate::create(['name'=>'Site DNS',
    'nameservers'=>['ns1.site.example.net','ns2.site.example.net'],'enabled'=>true,'edited_by'=>$actor->id,'reason'=>'Synthetic site default']));
fixtureBusinessChoice(\Paymenter\Extensions\Servers\Domains\Services\SiteDnsDefault::KEY, (string) $siteDns->id);
same('ready', $setup->preview($id, ['com'], $custom)['rows']['com']['status'], 'Required nameservers sell once the site default can be sent');
fixtureClearBusinessChoice(\Paymenter\Extensions\Servers\Domains\Services\SiteDnsDefault::KEY);

$mixedNames = ['com','net'];
$mixed = $setup->preview($id, $mixedNames, $default);
same('10.40', $mixed['rows']['com']['prices']['renew:1']['after'], 'Blocked Default uses the shared rule');
$costRow->update(['wholesale'=>'9.0000']);
$changed = $setup->preview($id, $mixedNames, $default);
same('11.70', $changed['rows']['com']['prices']['renew:1']['after'], 'Blocked draft follows the new cost');
$before = $state();
commerceReject(fn () => $setup->save($id, $mixedNames, $default, $mixed['review_key'], $reason));
same($before, $state(), 'Stale blocked price prevents the whole batch');
$blockedTld = $target->fresh()->getRawOriginal();
$blockedCosts = $costRow->first();
$result = $setup->save($id, $mixedNames, $default, $changed['review_key'], $reason);
same(['net'], $result['rows'], 'Only the eligible sibling is saved');
same($changed['rows']['com'], $result['outcomes']['com'], 'Receipt preserves the refused row and its draft amounts');
same($blockedTld, $target->fresh()->getRawOriginal(), 'Blocked seller settings and retained retail are untouched');
same((array) $blockedCosts, (array) $costRow->first(), 'Blocked renewal was not published');
$published = $state();
commerceReject(fn () => $setup->save($id, $mixedNames, $default, $changed['review_key'], $reason));
same($published, $state(), 'Replaying the mixed review changes nothing');

$costRow->update(['cost_source_unit'=>'invalid']);
same([], $setup->preview($id, ['com'], $custom)['rows']['com']['prices'], 'Unreadable target supplies no draft prices');
$costRow->update(['cost_source_unit'=>$blockedCosts->cost_source_unit]);
$facts['observedAt'] = $now->modify('-2 days')->format(DATE_ATOM);
$facts['freshUntil'] = $now->modify('-1 day')->format(DATE_ATOM);
DB::table('domains_tlds')->where('id',$target->id)->update(['catalogue_facts'=>OfferState::json($facts)]);
$clock->instant = $now->modify('+2 days');
$stale = $setup->preview($id, ['com'], $custom)['rows']['com'];
same('35.00', $stale['prices']['renew:1']['after'], 'Expired renewal cost uses the retained annual under the publication rule');
$clock->instant = $now;
$names25 = array_map(static fn ($letter) => $letter.$letter.'.test', range('a','y'));
same(25,count($setup->preview($id,$names25,$keep)['rows']),'All 25 requested dispositions returned');
foreach ([[],['com','com'],[...$names25,'zz.test']] as $invalid) {
    commerceReject(fn () => $setup->preview($id,$invalid,$keep));
}
same(0,$reads->calls,'No provider I/O');
$nativeSuccessful = true;
echo "Reviewed single and bulk TLD sales setup passed.\n";
