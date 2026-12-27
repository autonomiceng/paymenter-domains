<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
// New sales off stops registrations and transfers in for one account, and the dialog moves its TLDs to the other one.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-tlds.php';

use App\Models\Server;
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{RegistrarAccount, WhatYouSell};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource, TldResource};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting, SalesSetup, StaffCatalogue, Writer};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{TldFacts, TldRegistrar};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts, StaffSettingsReview as Review, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;

extract(commerceFixture(true));
staffSalesFixture();
tldPanel();
pinStaffClock($now);
$staff = staffUser(array_keys(Staff::permissions()));
Auth::setUser($staff);
[$tld, $otherTld] = $tlds;
$here = (int) $tld->server_id;
$there = (int) $otherTld->server_id;
Server::whereKey($here)->update(['name' => 'First registrar']);
Server::whereKey($there)->update(['name' => 'Second registrar']);
$copy = static function (Tld $source, string $name, ?string $register = null): Tld {
    $row = $source->replicate(); $row->tld = $name; $row->save();
    foreach (DB::table('domains_prices')->where('server_id', $source->server_id)->where('tld', $source->tld)->get() as $price) {
        $new = (array) $price; unset($new['id']);
        DB::table('domains_prices')->insert([...$new, 'tld' => $name]);
    }
    return $row;
};
// Both accounts can sell com and net. Only the first has org and info.
$copy($tld, 'net'); $copy($otherTld, 'net'); $org = $copy($tld, 'org'); $copy($tld, 'info');
$setup = SalesSetup::routed();
$sell = static function (int $server, array $names, bool $transfer = true) use ($setup): void {
    $keep = ['register' => true, 'transfer' => $transfer, 'pricing' => 'keep'];
    $key = $setup->preview($server, $names, $keep)['review_key'];
    if ($key !== null) { $setup->save($server, $names, $keep, $key, 'Choose the registrar for the test.'); }
};
$sell($here, ['com', 'org', 'info']); $sell($here, ['net'], false);
$account = static fn (int $server): Account => Account::where('server_id', $server)->sole();
$write = static function (string $action, int $server, array $data): void {
    app(StaffSettingsWrites::class)->run(new Review((int) Auth::id(), $server, null, $action,
        Review::ticket((int) Auth::id(), $server, null, $action, Review::stamp($server, null)), ''), ['confirmed' => true, ...$data]);
};
$sales = static fn (bool $on, ?int $to = null) => $write('sales', $here, ['enabled' => $on, 'seller' => $to]);
$sellers = static fn (): array => DB::table('domains_sales_policies')->orderBy('tld')->get()
    ->mapWithKeys(static fn ($p) => [$p->tld => [(int) $p->server_id, (bool) $p->register_enabled, (bool) $p->transfer_enabled]])->all();
$sold = static function (string $name, string $action = 'register') use ($offers): bool {
    try { return $offers->offer($name, $action, 1) !== []; } catch (\DomainException) { return false; }
};
$reason = static fn (Tld $t): ?string => StaffCatalogue::routed()->page(collect([$t->fresh()]))[$t->id]['sales']['reason'];
$history = static fn (int $server): array => TldFacts::accountHistory($server)[0];

// The gate: off stops both ways in and nothing else.
$pointed = $sellers();
same([true, true], [$sold('org'), $sold('org', 'transfer')], 'The account sells while the switch is on');
$sales(false);
same([RuntimeReason::SalesOff, false, true], [Accounts::salesStop($account($here)), $account($here)->sales_enabled, $account($here)->processing_enabled], 'Only the New sales switch goes off');
same([false, false], [$sold('org'), $sold('org', 'transfer')], 'registrar.new-sales: Off stops registrations and transfers in');
same($pointed, $sellers(), 'Turning it off alone moves nothing and deletes no terms');
$server = Server::findOrFail($here); $binding = $bindings::binding($account($here));
same(['renew'], $bindings->requireOfferAccount($binding, $server, $account($here)), 'Renewals keep their price');
$bindings->requireProcessing($binding);
same(TldFacts::SALES_OFF, $reason($org), 'A TLD that still points here says why it is not for sale');
$hint = static function (string $action) use ($org, $here): string {
    $waits = [$here.':org' => ['offers' => [$action.':1' => (object) ['decision' => (object) ['reason' => 'account_unavailable']]]]];
    return json_encode(StaffCatalogue::routed()->nextSteps(collect([$org->fresh()]), $waits, $action, 1), JSON_THROW_ON_ERROR);
};
same([true, true, false], array_map(static fn (string $action): bool => str_contains($hint($action), TldFacts::SALES_OFF), ['register', 'transfer', 'renew']),
    'The switch explains what it stops. A renewal that waits for the account does not blame it');
$choice = TldRegistrar::choices((int) $tld->id, true, true);
same([true, false], [$choice[$here]['disabled'], $choice[$there]['disabled']], 'An account that takes no new sales cannot be chosen');
same(State::NotSelling, RegistrarFacts::state(RegistrarFacts::status($server, $account($here))), 'The account head says it is not selling');
$log = $history($here);
expect(str_contains($log['reason'], '.com') && $log['by'] !== 'System', 'History names who turned it off and what stopped: '.json_encode($log));
$sales(true);
same([true, null, $pointed], [$sold('org'), Accounts::salesStop($account($here)), $sellers()], 'On brings back what still points here');
// Requests off stops renewals too, whatever New sales says.
DB::table('domains_accounts')->where('server_id', $here)->update(['processing_enabled' => false]);
same(RuntimeReason::ProcessingOff, Accounts::salesStop($account($here)), 'Requests off is the reason before New sales');
commerceReject(static fn () => $bindings->requireOfferAccount($binding, $server, $account($here)));
DB::table('domains_accounts')->where('server_id', $here)->update(['processing_enabled' => true]);

// The plan: what the other registrar can take, and at which price.
DB::table('domains_prices')->where(['server_id' => $there, 'tld' => 'net', 'action' => 'register', 'term' => 1])->update(['wholesale' => '99.0000']);
$plan = $setup->salesOff($here);
same([$there, ['com', 'net'], ['info', 'org']], [$plan['to'], collect($plan['moved'])->sort()->values()->all(), collect($plan['stopped'])->sort()->values()->all()], 'TLDs with a ready price and terms move and the rest stop');
$rows = $setup->preview($there, ['com', 'net'], ['register' => true, 'transfer' => true, 'pricing' => 'keep'])['rows'];
same(count(array_filter($rows, static fn (array $r): bool => $r['prices']['register:1']['after'] !== $r['previous_sales']['register:1'])), $plan['repriced'], 'The dialog counts the TLDs whose price changes');
expect($plan['repriced'] > 0, 'A dearer registrar changes a price');
// Three years cost less there. That is a new price only while three years are on sale here.
$dearer = $plan['repriced'];
DB::beginTransaction();
$com = static fn (int $server) => DB::table('domains_tlds')->where(['server_id' => $server, 'tld' => 'com']);
$price = static fn (int $server, int $term): array => (array) DB::table('domains_prices')->where(['server_id' => $server, 'tld' => 'com', 'action' => 'register', 'term' => $term])->sole();
DB::table('domains_prices')->insert(['id' => null, 'term' => 3, 'wholesale' => '18.0000'] + $price($there, 1));
$com($there)->update(['catalogue_intent->longest' => 3, 'catalogue_facts->terms->register' => [1, 2, 3]]);
app(NativeCatalogue::class)->product($tld->fresh(), 'register')->plans()->get()->sole(static fn ($p) => (int) $p->billing_period === 3)->prices()->update(['price' => '31.00']);
$com($here)->update(['catalogue_intent->longest' => 1]);
same($dearer, $setup->salesOff($here)['repriced'], 'A term nobody could buy here is not a new price');
$com($here)->update(['catalogue_intent->longest' => 3]);
same($dearer + 1, $setup->salesOff($here)['repriced'], 'The same term on sale here is one');
DB::rollBack();
// Nobody is offered whose own switches or login stop it.
foreach (['processing_enabled', 'sales_enabled'] as $switch) {
    DB::table('domains_accounts')->where('server_id', $there)->update([$switch => false]);
    same([null, []], [$setup->salesOff($here)['to'], $setup->salesOff($here)['moved']], $switch.' off at the other registrar leaves nothing to move to');
    commerceReject(static fn () => $sales(false, $there));
    DB::table('domains_accounts')->where('server_id', $there)->update([$switch => true]);
}
same([true, $pointed], [$account($here)->sales_enabled, $sellers()], 'A refused move writes nothing');
$limited = staffUser([Staff::VIEW, Staff::POLICY, Review::permission('processing')]);
Auth::setUser($limited);
same(null, $setup->salesOff($here)['to'], 'Staff who may not change registrars are offered no move');
commerceReject(static fn () => $sales(false, $there));
Auth::setUser($staff);

// The page: one confirmation for all of it.
$page = static function () use ($staff, $here) { AccountPageReads::end(); return Livewire::actingAs($staff)->test(RegistrarAccount::class, ['account' => $here]); };
// Even an account with no domains needs an import route. Preview stays separate from permission to confirm.
$import=DomainResource::getUrl('adopt',['account'=>$here]);
foreach ([false,true] as $allowed) {
    AccountPageReads::end();
    $viewer=staffUser($allowed?[Staff::VIEW,Staff::ADOPT_PREVIEW]:[Staff::VIEW]);
    $html=Livewire::actingAs($viewer)->test(RegistrarAccount::class,['account'=>$here])->assertSuccessful()->html();
    same($allowed,str_contains($html,'href="'.e($import).'"'),'Only a previewer can open this account’s import');
}
Auth::setUser($staff);
$switch = setupAction('sales', $here);
$page()->mountAction($switch)->assertActionMounted($switch)->callMountedAction(['stay' => true]);
same([false, $pointed], [$account($here)->sales_enabled, $sellers()], 'Turn off alone leaves the TLDs here');
$page()->mountAction($switch)->assertActionMounted($switch)->callMountedAction();
same([true, $pointed], [$account($here)->sales_enabled, $sellers()], 'Turning it on asks first when TLDs sell here again');
$page()->mountAction($switch)->callMountedAction();
$after = $sellers();
same([false, [$there, true, true], [$there, true, false], $pointed['org'], $pointed['info']],
    [$account($here)->sales_enabled, $after['com'], $after['net'], $after['org'], $after['info']], 'registrar.new-sales-move: One confirmation moves what the other registrar can sell, each with what it sold, and stops the rest');
same([true, true, false], [$sold('com'), $sold('net'), $sold('org')], 'Moved TLDs sell at the other registrar');
[$from, $to] = [$history($here), $history($there)];
expect(str_contains($from['reason'], 'Second registrar') && str_contains($from['reason'], '.com') && str_contains($from['reason'], '.org'), 'History here names what moved, where, and what stopped: '.$from['reason']);
expect(str_contains($to['reason'], '.com') && !str_contains($to['reason'], '.org'), 'History there names only what arrived: '.$to['reason']);
expect(TldFacts::history($here, (int) $org->id)[0]['change'] === $from['change'], 'The TLD that stopped has the change in its own History');
// The count of what stopped opens the account's own list, where those TLDs are and say why.
same(2, substr_count($page()->html(), 'href="'.e(TldResource::getUrl('index', ['account' => $here])).'"'), 'The count and its button open the same list');
Livewire::actingAs($staff)->withQueryParams(['account' => $here])->test(WhatYouSell::class)->assertSee('.org')->assertSee('.info');
// While requests are off nothing sells here, so with nowhere to move there is nothing to ask either.
DB::table('domains_accounts')->where('server_id', $here)->update(['sales_enabled' => true, 'processing_enabled' => false]);
DB::table('domains_accounts')->where('server_id', $there)->update(['sales_enabled' => false]);
$page()->mountAction($switch);
same([false, $after], [$account($here)->sales_enabled, $sellers()], 'Off while requests are off takes one click');
DB::table('domains_accounts')->where('server_id', $here)->update(['processing_enabled' => true]);
// With nothing pointing here there is nothing to ask.
DB::table('domains_sales_policies')->where('server_id', $here)->delete();
$page()->mountAction($switch);
same(true, $account($here)->sales_enabled, 'On with no TLD here takes one click');
$page()->mountAction($switch);
same(false, $account($here)->sales_enabled, 'Off with no TLD here takes one click');
// Transfers the other account can't take yet hold back no registration. The TLD moves, and they sell there as soon as it takes them.
DB::table('domains_accounts')->whereIn('server_id', [$here, $there])->update(['sales_enabled' => true]);
$sell($here, ['com']); $sell($here, ['net'], false);
$closed = new SalesSetup(CallerRouting::resolve(Writer::class), app(Clock::class), $bindings,
    static fn (AccountBinding $b, ?string $action): bool => $action !== 'transfer' || $b->serverId !== $there, static fn () => null);
$plan = $closed->salesOff($here);
same([['com', 'net'], 1], [collect($plan['moved'])->sort()->values()->all(), $plan['paused']], 'Both move, one without transfers for now');
expect(str_contains((string) TldRegistrar::salesSwitch($plan), (string) TldRegistrar::transfersPause(1, 2, 'Second registrar')), 'The dialog says so');
$closed->sales(new Review((int) $staff->id, $here, null, 'sales', Review::ticket((int) $staff->id, $here, null, 'sales', Review::stamp($here, null)), ''), false, $there);
expect(str_contains($history($here)['reason'].'.', (string) TldRegistrar::transfersPause(1, 2, 'Second registrar', 'paused')), 'History says so: '.$history($here)['reason']);
same([true, true], [$sold('com'), $sold('com', 'transfer')], 'They need no other save once the account takes transfers');
// The same for a TLD the other registrar lists no transfers for, and for one sold here for transfers alone: being able to register it is all a move asks.
DB::table('domains_accounts')->whereIn('server_id', [$here, $there])->update(['sales_enabled' => true]);
$sell($here, ['com']);
$only = ['register' => false, 'transfer' => true, 'pricing' => 'keep'];
$setup->save($here, ['net'], $only, $setup->preview($here, ['net'], $only)['review_key'], 'Choose the registrar for the test.');
DB::table('domains_tlds')->where(['server_id' => $there, 'tld' => 'com'])->update(['catalogue_facts->terms->transfer' => []]);
$plan = $setup->salesOff($here);
same([['com', 'net'], 1], [collect($plan['moved'])->sort()->values()->all(), $plan['paused']], 'Both move, and only the one with no transfer term waits');
$sales(false, $there); $after = $sellers();
same([[$there, true, true], [$there, false, true]], [$after['com'], $after['net']], 'Each keeps the choice it came with');
same([true, false, false, true], [$sold('com'), $sold('com', 'transfer'), $sold('net'), $sold('net', 'transfer')], 'What the registrar lists sells, and nothing more');
$nativeSuccessful = true;
echo "New sales checks passed.\n";
