<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
require __DIR__.'/Support/storefront.php';
require_once __DIR__.'/Support/staff-tlds.php';
require_once __DIR__.'/Support/default-rule.php';
use App\Models\{NotificationTemplate, Server};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Cost, Edit, FeedObserved, Intent, OfferState, Query};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRule, PricingRules, RestoreCost};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Data\CostUnit;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderTemplates;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{StaffSettingsReview as Review, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Storefront\AfterExpiry;

extract($fixture = offerCommerceFixture());
[$secondBinding] = offerCommerceSecond($fixture);
require dirname(__DIR__).'/Domains/routes/web.php'; require dirname(__DIR__).'/Domains/routes/owned.php';
tldPanel(); pinStaffClock($now);
app()->instance(StaffSettingsWrites::class, new StaffSettingsWrites($bindings));
[$first, $second] = [$binding->serverId, $secondBinding->serverId];
fixtureClearBusinessChoice(PricingRules::KEY); fixtureClearBusinessChoice(CardFee::KEY);

// The default rule counts the card fee, adds 8% and ends in .99, once and not per year.
same('279.99', RestoreCost::fee('250.00', (new PricingRules)->defaultRule()), 'Default pricing turns the cost into the fee');
same('325.00', RestoreCost::fee('250.00', PricingRule::DEFAULT), 'The fee follows the saved rule');

$rights = [Staff::VIEW, Staff::POLICY, Review::permission('restore_cost')];
$staff = staffUser([...$rights, Staff::COSTS]); $noCosts = staffUser($rights);
$page = static fn ($user, int $server) => Livewire::actingAs($user)->test(RegistrarAccount::class, ['account' => $server])->assertSuccessful();
$enter = static fn (int $server, string $cost) => $page($staff, $server)->mountAction($name = setupAction('restore_cost', $server))->assertActionMounted($name)
    ->setActionData(['cost' => $cost, 'reason' => 'Synthetic restore cost'])->callMountedAction();
$fees = static fn (): array => AfterExpiry::read(['com', 'net'])['fees'];
$rendered = static function () use ($storefront): DOMXPath {
    Auth::forgetUser(); storefrontViews(); app('view')->getFinder()->flush();
    return storefrontDom((new StorefrontController($storefront))->pricing(Request::create('/domains/pricing'))->render());
};
$shown = static fn (DOMXPath $dom, string $tld, string $fee) => $dom->query('//tbody/tr[contains(., ".'.$tld.'")]/td[normalize-space(.)="'.$fee.'"]')->length;

// Every TLD has a fee: with nothing saved, the account's default cost through Default pricing, with one year of renewal.
// Enom charges the renewal on top, so its fee adds the TLD's own renewal price. NameSilo's cost includes the year.
$renews = static fn (string $tld, ?string $price) => DB::table('domains_tlds')->where('tld', $tld)->update(['catalogue_retained_annual_retail' => $price]);
$enomTotal = static fn (string $cost, array $rule): string => '$'.bcadd(RestoreCost::fee($cost, $rule),
    OfferState::money(OfferState::query('domains_tlds')->where(['server_id' => $first, 'tld' => 'com'])->sole()->catalogue_retained_annual_retail, 2), 2);
$nameSilo = (int) DB::table('domains_accounts')->where('registrar_key', 'namesilo')->value('server_id');
$renews('com', '20.00'); $renews('net', '20.00');
same(['com' => '$299.99', 'net' => '$299.99'], $fees(), 'The default cost applies until the registrar or staff give another');
$dom = $rendered();
foreach (['com', 'net'] as $tld) { same(1, $shown($dom, $tld, '$299.99'), 'Each TLD names its fee, also when all are the same: .'.$tld); }
$renews('net', '23.50');
same(['com' => '$299.99', 'net' => '$303.49'], $fees(), "Each TLD's fee includes its own renewal price");
$renews('net', null);
same(['com' => '$299.99'], $fees(), 'No renewal price, no fee');
same(['com' => '83.99', 'net' => '83.99', 'ai' => '134.99', 'co' => '178.99'],
    RestoreCost::totals(collect(['com' => $nameSilo, 'net' => $nameSilo, 'ai' => $nameSilo, 'co' => $nameSilo])), "NameSilo's own costs already include the year, so no renewal price is needed");
$renews('net', '20.00');
$sellCom = static fn (int $server) => DB::table('domains_sales_policies')->where('tld', 'com')->update(['server_id' => $server]);
$sellCom($nameSilo); same(['com' => '$83.99', 'net' => '$299.99'], $fees(), 'The price list shows the registrar we sell from'); $sellCom($first);
same(['250.00', '75.00'], [RestoreCost::read($first), RestoreCost::read($nameSilo)], "Each account starts at its registrar's default");

// The account's own cost.
$enter($first, '321')->assertHasNoActionErrors();
same(['321.00', '250.00'], [RestoreCost::read($first), RestoreCost::read($second)], 'Each account keeps its own cost');
$saved = Review::historyRows(Server::findOrFail($first)); $saved = end($saved);
same(['250.00', '321.00'], [$saved['before']['restore_cost'], $saved['after']['restore_cost']], 'The change is audited');
foreach (['0', '-1', '10.001', '10000.01', 'abc'] as $bad) { $enter($first, $bad)->assertHasActionErrors(['cost']); }
same('321.00', RestoreCost::read($first), 'A refused amount changes nothing');
$own = $fees(); expect($own['com'] !== $own['net'], 'Accounts with different costs have different fees');
$dom = $rendered();
foreach ($own as $tld => $fee) { same(1, $shown($dom, $tld, $fee), 'Each TLD shows its own fee: .'.$tld); }
expect(!str_contains($dom->document->textContent, '321.00'), 'Customers never see our cost');

// Only staff who can see costs see the amount and its history, and change it.
foreach ([$first, $nameSilo] as $server) {
    $page($staff, $server)->assertActionVisible(setupAction('restore_cost', $server));
}
$page($staff, $first)->assertSee('$321.00'); $page($noCosts, $first)->assertDontSee('$321.00')->assertDontSeeHtml('restore_cost_'.$first);
$history = static function ($user) use ($first): array { Auth::login($user); return TldFacts::accountHistory($first); };
expect(str_contains(json_encode($history($staff)), '$321.00'), 'History shows the change to staff who can see costs');
same(count($history($staff)) - 1, count($history($noCosts)), 'History leaves the change out for other staff');
// An entry that does not decrypt, one in a shape we no longer write and one with only an amount are a line each. The rest stay readable.
$events = static fn () => DB::table('domains_events')->where('subject_type', 'server')->where('subject_id', $first)->where('kind', 'staff_settings');
$kept = (array) $events()->orderByDesc('id')->first(); unset($kept['id']);
$shape = [...$saved, 'before' => ['restore_cost' => null]];
$unreadable = static fn (): int => count(array_filter($history($staff), static fn (array $row): bool => !str_contains($row['reason'], '$')));
[$lines, $before] = [count($history($staff)), $unreadable()];
foreach (['not encrypted', ...array_map(static fn (array $entry): string => Illuminate\Support\Facades\Crypt::encryptString(json_encode($entry)), [$shape, ['cost' => '1.00']])] as $i => $details) {
    DB::table('domains_events')->insert([...$kept, 'details' => $details, 'notice_key' => str_repeat((string) $i, 64)]);
}
same([$lines + 3, $before + 3, 1], [count($history($staff)), $unreadable(), count(array_filter($history($staff), static fn (array $row): bool => str_contains($row['reason'], '$321.00')))],
    'Unreadable entries hide no others');
$events()->whereIn('notice_key', [str_repeat('0', 64), str_repeat('1', 64), str_repeat('2', 64)])->delete();
Auth::login($noCosts);
commerceReject(static fn () => app(StaffSettingsWrites::class)->run(new Review($noCosts->id, $first, null, 'restore_cost',
    Review::ticket($noCosts->id, $first, null, 'restore_cost', Review::stamp($first, null)), 'Synthetic restore cost'), ['cost' => '5']));
same('321.00', RestoreCost::read($first), 'A save without the costs permission is refused');
config(['audit.console' => true]); $enter($first, '322')->assertHasNoActionErrors(); config(['audit.console' => false]);
same(0, DB::table('audits')->where('new_values', 'like', '%domains_restore_cost%')->count(), "Paymenter's audit log doesn't show the amount");

// The registrar's own price for a TLD wins over the account's cost, and never touches what the TLD sells for.
$revision = static fn () => offerCommerceAsStaff(static fn () => $ports->readOffers(new Query($binding, ['com'], 'register'), Context::Staff)[0]->revision);
$feed = static fn (?string $cost, int $minutes) => $ports->apply(new FeedObserved($binding, 'com', [new Cost('restore', 1, $cost !== null, $cost,
    CostUnit::Annual, 'enom_bulk_bucket_1', $now->modify('-'.$minutes.' minutes'), $now->modify('+1 day'))]), $revision());
$sells = static fn () => [$revision(), array_column($storefront->endings(), null, 'tld')['com'],
    OfferState::prices()->where(['server_id' => $first, 'tld' => 'com'])->orderBy('id')->get()->all()];
$feed('150.00', 3); // The first one also publishes under the Default pricing cleared above.
$before = $sells(); $feed('160.00', 2);
same($enomTotal('160.00', (new PricingRules)->defaultRule()), $fees()['com'], "setting.restore-quote: The registrar's own price sets the TLD's fee");
expect($before == $sells(), 'A restore cost changes no register, renew or transfer cost, price or revision');
$fixed = PricingRule::validate([...PricingRule::DEFAULT, 'mode' => 'fixed', 'fixed' => ['register' => '20.00', 'renew' => '21.00', 'transfer' => '22.00']]);
$ports->apply(Edit::override($binding, 'com', new Intent(sell: true, longest: 3, transfers: true), $fixed), $revision());
$row = array_column($storefront->endings(), null, 'tld')['com'];
same(['$20.00', '$21.00', '$22.00'], [$row['register'], $row['renew'], $row['transfer']], 'A TLD with its own prices publishes beside a restore cost');
$feed(null, 1);
same($enomTotal('322.00', (new PricingRules)->defaultRule()), $fees()['com'], 'setting.restore-cost: A price the registrar withdraws falls back to the account');
$rules = new PricingRules; $markup = $rules->defaultRule();
saveDefaultRule($fixed);
same($enomTotal('322.00', $markup), $fees()['com'], 'Fixed default prices leave the restore fee on the new account markup');
fixtureClearBusinessChoice(PricingRules::KEY);
$enter($first, '')->assertHasNoActionErrors();
same('250.00', RestoreCost::read($first), 'An empty cost returns to the default');

// Expiry emails: the site's days, and only while every customer gets them.
ReminderTemplates::ensure(); config(['mail.from.address' => 'store@example.test', 'settings.mail_disable' => false]);
$days = static fn (): ?array => AfterExpiry::read(['com', 'net'])['emails'];
$set = static fn (array $values) => fixtureReminders(changes: $values);
same([[1, 3, 7, 30, 60], [3]], $days(), 'The default schedule');
$set(['before_days' => '[7,45]']); same([[7, 45], [3]], $days(), 'The saved days');
$set(['before_days' => '[7]', 'after_days' => '[0]']); same([[7], [0]], $days(), 'Day 0 is kept: the schedule says it is the expiry date');
$set(['after_days' => '[3]']);
$emails = static fn (): int => $rendered()->query('//*[@data-expiry-emails]')->length;
same(1, $emails(), 'The price list says when expiry emails go out');
config(['settings.mail_disable' => true]); same([null, 0], [$days(), $emails()], 'No promise while the site sends no mail'); config(['settings.mail_disable' => false]);
$template = NotificationTemplate::where('key', 'domains_domain_expired')->sole();
$template->update(['mail_enabled' => 'choice_on']); same(null, $days(), 'No promise while customers can turn an expiry email off');
ReminderTemplates::ensure(); same([[7], [3]], $days(), 'An upgrade makes both expiry emails required again');
$set(['enabled' => false]); same(null, $days(), 'No promise while reminder emails are off');
// Staff set the account's call limits in its form, and the registrar guard reads them.
$limiter = staffUser([Staff::VIEW, Staff::POLICY, Review::permission('call_limits')]); Auth::setUser($limiter);
Livewire::actingAs($limiter)->test(RegistrarAccount::class, ['account' => $first])->assertSuccessful()
    ->mountAction(Filament\Actions\Testing\TestAction::make('call_limits_'.$first)->schemaComponent(true, 'content'))
    ->setActionData(['day' => '2000', 'minute' => '61', 'reason' => 'Adjust synthetic call limits'])->callMountedAction()->assertHasNoActionErrors();
same(['day' => 2000, 'minute' => 61], Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\ApiCallLimits::forAccount(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $first)->sole()), 'registrar.call-limit: Set how many calls we make to a registrar in a minute and a day.');
// After a full minute made visitors wait, the button of the minute's row opens the same form at Calls per minute.
$page = static fn () => Livewire::actingAs($limiter)->test(RegistrarAccount::class, ['account' => $first])->assertSuccessful();
$account = Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $first)->sole();
DB::table('domains_read_budgets')->updateOrInsert(['server_id' => $first], ['account_fingerprint' => $account->account_fingerprint, 'window_at' => 0, 'used' => 0,
    'leases' => json_encode(['minute_reached' => ['route' => 'minute_reached', 'until' => (now()->getTimestamp() + 3600) * 1000000, 'limit' => 61]])]);
expect(Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::minute($account)['waited'] !== null, 'The account page knows that visitors waited');
$raised = $page()->mountAction(Filament\Actions\Testing\TestAction::make('call_limits_'.$first)->schemaComponent('sheet.api.row-calls-this-minute.row-calls-this-minute-actions', 'content'));
$field = $raised->instance()->getSchema($raised->instance()->getMountedActionSchemaName())->getComponentByStatePath('minute');
expect($field->isAutofocused(), 'The minute row opens the form at its own field');
$nativeSuccessful = true; echo "Restore fees follow the registrar's price, the account's cost and Default pricing.\n";
