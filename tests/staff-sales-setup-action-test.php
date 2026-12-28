<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-tlds.php';

use App\Models\Server;
use Illuminate\Support\Facades\{Auth, DB};
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\{SetUpSales,ViewTld};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{SalesSetupReview, TldFacts};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts, Context, Edit, OfferState, Query, StaffCatalogue};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;

extract(commerceFixture(true));
staffSalesFixture();
tldPanel();
pinStaffClock($now);
[$target, $other] = $tlds;
$staff = staffUser(array_keys(Staff::permissions()));
$viewer = staffUser([Staff::VIEW]);
$action = 'set_up_sales';
$custom = ['pricing' => 'custom', 'mode' => 'markup_amount', 'markup' => '1.20', 'round_up' => 'half'];
$reason = ['reason' => 'Set the reviewed domain prices.'];
$reviewCount = static fn() => count(Review::historyRows(Server::findOrFail($target->server_id)));

$detail = Livewire::actingAs($viewer)->test(ViewTld::class, ['record' => $target->id]);
$detail->assertActionHidden($action);
$detailUrl = TldResource::getUrl('index').'/set-up-sales?record='.$target->id;
$detail = Livewire::actingAs($staff)->test(ViewTld::class, ['record' => $target->id]);
expect(str_contains($detail->html(), $detailUrl), 'The numeric TLD links to the dedicated setup page');
Livewire::actingAs($viewer)->withQueryParams(['record' => $target->id])->test(SetUpSales::class)->assertForbidden();
$singlePage = static fn() => Livewire::actingAs($staff)->withQueryParams(['record' => $target->id])->test(SetUpSales::class);
Server::whereKey($target->server_id)->update(['enabled'=>false]);
$disabled = $singlePage();
same((int) $other->server_id, (int) $disabled->get('draft.server'), 'Setup starts with an enabled registrar');
$accountDom = new DOMDocument();
$accountDom->loadHTML($disabled->html(), LIBXML_NOERROR | LIBXML_NOWARNING);
same(1, (new DOMXPath($accountDom))->query('//option[@disabled and @value="'.$target->server_id.'"]')->length,
    'The disabled registrar cannot be selected');
Server::whereKey($target->server_id)->update(['enabled'=>true]);
$detail = $singlePage()->call('mountAction', 'cancel')
    ->assertRedirect(TldResource::getUrl('view', ['record' => $target->id]).'#set-up-sales');
$detail = $singlePage()->assertSeeHtml('wire:model.live="draft.server"')
    ->assertSeeHtml('wire:model.live="draft.register"')->assertSeeHtml('wire:model.live="draft.pricing"');
$initialKeys = $reviewCount();
$detail->set('draft', [...$detail->get('draft'), ...$custom])->call('reviewChanges')->assertHasNoErrors();
$single = $detail->get('review.rows');
same(['com'], array_keys($single), 'The numeric entry reviews its own suffix');
same('26.50', $single['com']['prices']['register:3']['after'], 'Review shows the calculated three-year amount');
$detail->assertSee('$26.50');
same($initialKeys, $reviewCount(), 'Opening and reviewing the detail writes nothing');

$detail->set('draft.markup', '2.00')->set('confirmation', $reason)->call('save');
same([], $detail->get('review'), 'A changed pricing field invalidates the review');
same($initialKeys, $reviewCount(), 'The changed draft writes nothing');
$detail->call('reviewChanges')->call('mountAction', 'cancel')->assertActionMounted('cancel');
$detail->unmountAction()->assertSet('draft.markup', '2.00');
$detail->callAction('cancel')->assertRedirect(TldResource::getUrl('view', ['record' => $target->id]).'#set-up-sales');
same([], $detail->get('review'), 'Discarding clears the review');
same($initialKeys, $reviewCount(), 'Discarding never consumes a review');


$absent = $other->replicate();
$absent->tld = 'net';
$absent->save();
$catalogueParams = ['search' => 'e']; // A later launch uses an unfiltered list.
$invalid = Livewire::actingAs($staff)->withQueryParams($catalogueParams)->test(WhatYouSell::class)
    ->selectTableRecords([$target->id, $absent->id])->callAction(TestAction::make($action)->table()->bulk());
expect(!isset($invalid->effects['redirect']), 'A substituted key outside the filtered catalogue cannot launch setup');

$bulk = TestAction::make($action)->table()->bulk();
$catalogue = Livewire::actingAs($staff)->withQueryParams([])->test(WhatYouSell::class)
    ->selectTableRecords([$target->id, $absent->id])->callAction($bulk);
$destination = $catalogue->effects['redirect'] ?? null;
expect(is_string($destination), 'The bulk action opens the dedicated setup page');
parse_str(parse_url($destination, PHP_URL_QUERY), $query);
expect(isset($query['selection']), 'The exact catalogue selection travels in the handoff');

$anotherStaff = staffUser(array_keys(Staff::permissions()));
Livewire::actingAs($anotherStaff)->withQueryParams($query)->test(SetUpSales::class)->assertForbidden();
$setup = Livewire::actingAs($staff)->withQueryParams($query)->test(SetUpSales::class);
$setup->set('draft', [...$setup->get('draft'), 'server' => $target->server_id, ...$custom])->call('reviewChanges')->assertHasNoErrors();
same(['com' => 'ready', 'net' => 'blocked'], array_map(static fn($row) => $row['status'], $setup->get('review.rows')),
    'The full selection is reviewed, including a suffix missing from the target account');
same([], $setup->get('review.rows.net.prices'), 'Missing prices do not produce a draft amount');
$setup->assertSeeHtml('aria-label="Draft prices for .net"');

DB::table('domains_tlds')->where('id', $absent->id)->update(['tld' => 'org']);
$setup->set('confirmation', $reason)->call('save');
same([], $setup->get('review'), 'A changed source record invalidates the review');
same($initialKeys, $reviewCount(), 'Selection substitution writes nothing');
DB::table('domains_tlds')->where('id', $absent->id)->update(['tld' => 'net']);

$setup->call('reviewChanges')->assertHasNoErrors();
$firstKey = $setup->get('review.review_key');
DB::table('domains_prices')->where('server_id', $target->server_id)->where('tld', 'com')->where('action', 'transfer')
    ->increment('revision', 1, ['wholesale' => '9.0000']);
$setup->call('save')->assertHasNoErrors();
$setup->assertSet('outcome', null);
expect($setup->get('review.review_key') !== $firstKey && $setup->get('review.review_key') !== null,
    'A stale save issues a fresh confirmation');
expect(array_key_exists('loss', $setup->get('previousReview.com.prices.transfer:1')) && array_key_exists('loss', $setup->get('review.rows.com.prices.transfer:1')), 'Costs access shows a loss');
same('8.50', $setup->get('previousReview.com.prices.transfer:1.after'), 'The previous proposal remains visible');
same('10.50', $setup->get('review.rows.com.prices.transfer:1.after'), 'The updated proposal reflects the new cost');
$setup->assertSee('$8.50')->assertSee('$10.50');
$setup->assertSet('draft.markup', '1.20')->assertSet('confirmation.reason', $reason['reason']);
same($initialKeys, $reviewCount(), 'A stale review writes nothing');
$rights = array_keys(Staff::permissions());
$staff->role->update(['permissions' => array_values(array_diff($rights, [Staff::COSTS]))]);
$setup->call('$refresh');
foreach ([$setup->get('previousReview'), $setup->get('review.rows')] as $snapshot) {
    same(['before', 'after', 'available', 'reason'], array_keys($snapshot['com']['prices']['transfer:1']), 'Revoked Costs access leaves nothing derived from costs in the review state');
}
$setup->assertSee('$8.50')->assertSee('$10.50');
$staff->role->update(['permissions' => $rights]);
$setup->call('save')->assertHasNoErrors();
same(['com'], $setup->get('outcome.rows'), 'Confirmation saves exactly the reviewed ready suffix');
same(['net'], array_keys($setup->get('outcome.failures')), 'The blocked suffix is in the actual outcome');
same('26.50', $setup->get('outcome.outcomes.com.prices.register:3.after'), 'The saved result uses the writer amount');
same('10.50', $setup->get('outcome.outcomes.com.prices.transfer:1.after'), 'Confirmation publishes the refreshed amount');
same([], $setup->get('previousReview'), 'Confirmation clears the comparison');
same($initialKeys + 1, $reviewCount(), 'The confirmed review is used once');
$change = TldFacts::history($target->server_id)[0]['change'];
expect(str_contains($change, '.com') && !str_contains($change, '.net'), 'Account history identifies the saved ending and excludes the refused one');
$setup->assertDontSeeHtml('wire:click="reviewChanges"')->assertDontSeeHtml('wire:click="save"');
// Use a real Enom terms refusal and keep the other account's working sale.
Auth::setUser($staff);
$otherBinding = AccountBindings::binding(Account::where('server_id', $other->server_id)->sole());
$ports = CallerPorts::routed();
$otherOffer = new Query($otherBinding, ['com'], 'register');
$ports->apply(Edit::seller($otherBinding, 'com', ['register', 'transfer']), $ports->readOffers($otherOffer, Context::Staff)[0]->revision);
expect($ports->readOffers($otherOffer, Context::Staff)[0]->available, 'The alternate registrar has a working registration offer');
$draft = [...$custom, 'server' => $target->server_id, 'markup' => '3.20'];
$allowed = $singlePage();
$allowed->set('draft', [...$allowed->get('draft'), ...$draft])->call('reviewChanges')->assertHasNoErrors();
$planned = $allowed->get('review.rows.com');
same((int) $other->server_id, $planned['seller_before'], 'The alternate registrar takes new orders');
same('ready', $planned['status'], 'The same pricing proposal is initially eligible');

// A saved checkout plan survives a pause or a shorter maximum registration term.
$retail = $planned['previous_retail'] + ['register:3' => '26.50'];
$currentPrices = static fn(array $sales) => array_column(SalesSetupReview::priceRows(
    [...$planned, 'previous_retail' => $retail, 'previous_sales' => $sales],
    ['register:1', 'register:3', 'transfer:1', 'renew:1'], [], false, true, false
), 'now', 'key');
same(['register:1' => '$'.$retail['register:1'], 'register:3' => null, 'transfer:1' => null, 'renew:1' => '$'.$retail['renew:1']],
    $currentPrices(['register:1' => $planned['previous_sales']['register:1']]), 'Only the live term and the existing annual renewal have current prices');
same(['register:1' => null, 'register:3' => null, 'transfer:1' => null, 'renew:1' => '$'.$retail['renew:1']],
    $currentPrices([]), 'Pausing new sales leaves the current renewal for existing domains');

// A small markup covers the cost and still loses money to the card fee.
$losses = static function (string $markup) use ($singlePage, $draft): array {
    $page = $singlePage();
    $page->set('draft', [...$page->get('draft'), ...$draft, 'markup' => $markup, 'round_up' => 'none'])->call('reviewChanges')->assertHasNoErrors();
    $row = $page->get('review.rows.com');
    $marked = static fn(bool $costs) => SalesSetupReview::priceRows($row, ['register:1'], [], false, $costs, false)[0]['loss'];
    return [$row['prices']['register:1']['reason'], $marked(true), $marked(false)];
};
same([[null, true, false], [null, false, false]], [$losses('0.10'), $losses('5.00')], 'The review marks a loss after the card fee, only for staff who see costs');

$facts = OfferState::decode($target->fresh()->catalogue_facts);
$facts['autoRenewOnly'] = true;
DB::table('domains_tlds')->where('id', $target->id)->update(['catalogue_facts' => OfferState::json($facts)]);
$refusal = $singlePage();
$refusal->set('draft', [...$refusal->get('draft'), ...$draft])->call('reviewChanges')->assertHasNoErrors();
$refused = $refusal->get('review.rows.com');
same('blocked', $refused['status'], 'Automatic-only renewals refuse sales setup');
$term = $refused['prices']['register:1'];
same($planned['prices']['register:1']['after'], $term['after'], 'Refusal does not hide the calculated draft');
same(false, $term['available'], 'The blocked draft price cannot be purchased');
same($planned['previous_sales'], $refused['previous_sales'], 'The current account keeps its live offers');
$refusal->assertSeeHtml('aria-label="Draft prices for .com"')
    ->assertSee('$'.$term['before'])->assertSee('$'.$term['after'])
    ->assertSee('$'.$refused['previous_sales']['register:1'])->assertDontSeeHtml('wire:click="save"');
$refusal->set('confirmation', $reason)->call('save')->assertSet('outcome', null);
same($initialKeys + 1, $reviewCount(), 'The refused draft cannot be confirmed');

DB::table('domains_tlds')->where('id', $target->id)->update(['catalogue_facts' => null]);
$refusal->assertSeeHtml('wire:click="reviewChanges"')->call('reviewChanges')->assertHasNoErrors();
same('ready', $refusal->get('review.rows.com.status'), 'The same refused draft can be reviewed after the account is fixed');
expect($refusal->get('review.review_key') !== null, 'Recovery gives the draft a new confirmation');
// One row holds both registrars, and the one that doesn't sell .com is cheaper only while its cost is current.
$list = static fn() => Livewire::actingAs($staff)->withQueryParams([])->test(WhatYouSell::class);
$costs = ($page = $list()->instance())->getTable()->getColumn('register_cost')->record($page->getTableRecords()->firstWhere('tld', 'com'))->getState();
same([true, true], array_map(static fn($cost) => str_contains((string) $cost, '$'), $costs), 'sale.compare: Each registrar shows its own cost in the row');
$cheaper = static fn(): int => $list()->filterTable('cheaper', 'register')->instance()->getTableRecords()->total();
$cost = DB::table('domains_prices')->where(['server_id' => $target->server_id, 'tld' => 'com', 'action' => 'register', 'term' => 1]);
$saved = (array) $cost->first();
$cost->update(['wholesale' => '1.0000']);
same(1, $cheaper(), 'sale.cheaper: A current lower cost is cheaper elsewhere');
$cost->update(['observed_at' => $now->modify('-20 days'), 'fresh_until' => $now->modify('-13 days')]);
same(0, $cheaper(), 'An old cost is never the cheaper one');
$cost->update($saved);
// Sell here on the TLD list: the other registrar takes new orders, and customers keep paying the same.
$paid = static fn($tld) => array_map(static fn($sale) => $sale['price'] === null ? null : round((float) $sale['price'], 2),
    array_intersect_key(StaffCatalogue::routed()->matrix(collect([$tld->fresh()]), 1)['rows'][0]['prices'], ['renew' => 1, 'transfer' => 1]));
$seller = static fn() => (int) DB::table('domains_sales_policies')->where('tld', 'com')->value('server_id');
$sellerNow = AccountBindings::binding(Account::where('server_id', $target->server_id)->sole());
$ports->apply(Edit::seller($sellerNow, 'com', ['register', 'transfer']), $ports->readOffers(new Query($sellerNow, ['com'], 'register'), Context::Staff)[0]->revision);
$today = $paid($target);
expect(!in_array(null, $today, true) && $today !== $paid($other), 'The two registrars start with different prices');
// Three years: today a single yearly rate, at the other registrar the first year and two renewals.
foreach ([1, 3] as $term) {
    DB::table('domains_prices')->where(['server_id' => $target->server_id, 'tld' => 'com', 'action' => 'register', 'term' => $term])->update(['source' => 'enom_bulk_bucket_'.($term === 1 ? 1 : 2)]);
}
$year = DB::table('domains_prices')->where(['server_id' => $other->server_id, 'tld' => 'com', 'action' => 'register', 'term' => 1])->first();
DB::table('domains_prices')->insert([...array_diff_key((array) $year, ['id' => 1]), 'term' => 3, 'wholesale' => '18.0000']);
DB::table('domains_tlds')->where('tld', 'com')->update(['catalogue_facts' => str_replace('"register":[1]', '"register":[1,3]', $other->fresh()->catalogue_facts)]);
DB::table('domains_sales_policies')->where('tld', 'com')->update(['register_enabled' => true]);
(new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue)->publish($target->id, $now);
$three = static fn($tld) => StaffCatalogue::routed()->matrix(collect([$tld->fresh()]), 3)['rows'][0]['prices']['register']['price'];
$todayThree = $three($target);
$open = static fn() => Livewire::actingAs($staff)->withQueryParams([])->test(WhatYouSell::class)
    ->mountAction('sellHere', ['tld' => 'com', 'server' => (int) $other->server_id]);
$first = DB::table('domains_prices')->where(['server_id' => $other->server_id, 'tld' => 'com', 'action' => 'register', 'term' => 1]);
$first->update(['wholesale' => '9.0000']);
same(1, count($open()->get('move.choices.keep.warnings')), 'Losing the 1-year registration is a warning');
$first->update(['wholesale' => '6.0000']);
// A transfer over the account's cost limit isn't sold there, whether or not the registrar's terms are read.
$limited = DB::table('domains_accounts')->where('server_id', $other->server_id);
$defaults = $limited->value('catalogue_defaults');
$limited->update(['catalogue_defaults' => OfferState::json([...OfferState::decode($defaults), 'maxAnnualCost' => '8.00'])]);
DB::table('domains_prices')->where(['server_id' => $other->server_id, 'tld' => 'com', 'action' => 'transfer'])->update(['wholesale' => '8.5000']);
foreach ([null, $other->fresh()->catalogue_facts] as $facts) {
    DB::table('domains_tlds')->where('id', $other->id)->update(['catalogue_facts' => $facts]);
    $refused = $open()->get('move.choices.keep');
    same(1, count($refused['warnings']), 'A refused transfer is a warning');
    same([null, State::NotForSale->label()], [$refused['prices']['transfer']['to'], $refused['prices']['transfer']['refused']], 'A refused transfer earns nothing');
}
$limited->update(['catalogue_defaults' => $defaults]);
$move = $open();
DB::table('domains_prices')->where('server_id', $other->server_id)->where('tld', 'com')->where('action', 'transfer')
    ->increment('revision', 1, ['wholesale' => '7.7500']);
$keep = $move->get('move.choices.keep');
$names = static fn(array $notes) => str_contains(implode(' ', $notes), '3 years');
expect($names($keep['notes']), 'sale.move: The dialog names the longer registration that costs another amount: '.json_encode($keep));
expect(!$names($move->get('move.choices.default.notes')), 'A new 1-year price in the table already says that prices change');
$move->callMountedAction()->assertSet('move.changed', true);
same((int) $target->server_id, $seller(), 'A cost that changed behind the dialog moves nothing');
$move->callMountedAction();
same((int) $other->server_id, $seller(), 'The second click moves new orders');
same($today, $paid($other), 'Keep prices leaves what customers pay as it was');
expect($three($other) !== null && $three($other) !== $todayThree, 'Three years sell at the price the dialog spoke of');
same(0, $reads->calls, 'Staff setup uses saved prices and terms');
// Staff who lose the right to see costs while the dialog is open lose its amounts with it.
$move = Livewire::actingAs($staff)->withQueryParams([])->test(WhatYouSell::class)
    ->mountAction('sellHere', ['tld' => 'com', 'server' => (int) $target->server_id]);
expect($move->get('move') !== [], 'The dialog opens on its amounts');
$staff->role->update(['permissions' => array_values(array_diff($staff->role->permissions, [Staff::COSTS]))]);
$move->call('$refresh')->assertSet('move', []);
$nativeSuccessful = true;
echo "Single and bulk sales setup pages require a matching review.\n";
