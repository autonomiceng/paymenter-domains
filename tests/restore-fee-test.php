<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
require __DIR__.'/Support/storefront.php';
require_once __DIR__.'/Support/staff-tlds.php';
use App\Models\Server;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRule, PricingRules, RestoreCost};
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{StaffSettingsReview as Review, StaffSettingsWrites};

extract($fixture = offerCommerceFixture());
[$secondBinding] = offerCommerceSecond($fixture);
require dirname(__DIR__).'/Domains/routes/web.php'; require dirname(__DIR__).'/Domains/routes/owned.php';
tldPanel(); pinStaffClock($now);
app()->instance(StaffSettingsWrites::class, new StaffSettingsWrites($bindings));
[$first, $second] = [$binding->serverId, $secondBinding->serverId];
fixtureClearBusinessChoice(PricingRules::KEY); fixtureClearBusinessChoice(CardFee::KEY);

// The default rule counts the card fee, adds 8% and ends in .99, once and not per year.
$rule = (new PricingRules)->defaultRule();
same('279.99', RestoreCost::fee('250.00', $rule), 'Default pricing turns the cost into the fee');
same('325.00', RestoreCost::fee('250.00', PricingRule::DEFAULT), 'The fee follows the saved rule');
same(null, RestoreCost::fee(null, $rule), 'No cost, no fee');

$staff = staffUser([Staff::VIEW, Staff::POLICY, Review::permission('restore_cost')]);
$viewer = staffUser([Staff::VIEW]);
$page = static fn ($user, int $server) => Livewire::actingAs($user)->test(RegistrarAccount::class, ['account' => $server])->assertSuccessful();
$enter = static fn (int $server, string $cost) => $page($staff, $server)->mountAction($name = setupAction('restore_cost', $server))->assertActionMounted($name)
    ->setActionData(['cost' => $cost, 'reason' => 'Synthetic restore cost'])->callMountedAction();
foreach ([$first, (int) DB::table('domains_accounts')->where('registrar_key', 'namesilo')->value('server_id')] as $server) {
    $page($staff, $server)->assertActionVisible(setupAction('restore_cost', $server))->assertSeeHtml('restore_cost_'.$server);
    $page($viewer, $server)->assertDontSeeHtml('restore_cost_'.$server);
}
$prices = static function () use ($storefront): DOMXPath {
    Auth::forgetUser(); storefrontViews(); app('view')->getFinder()->flush();
    return storefrontDom((new StorefrontController($storefront))->pricing(Request::create('/domains/pricing'))->render());
};
$cells = static fn (DOMXPath $dom) => array_map(static fn ($cell) => trim($cell->textContent), iterator_to_array($dom->query('//tbody//td[@data-label="Restore fee"]')));
$block = static fn (DOMXPath $dom) => $dom->query('//section[@aria-labelledby="domains-after-expiry"]')->item(0)->textContent;

$dom = $prices();
expect($cells($dom) === [] && !str_contains($block($dom), '$'), 'With no fee set there is no column and no amount');
$enter($first, '250')->assertHasNoActionErrors();
same(['250.00', null], [RestoreCost::read($first), RestoreCost::read($second)], 'Each account keeps its own cost');
$saved = Review::historyRows(Server::findOrFail($first)); $saved = end($saved);
same([null, '250.00'], [$saved['before']['restore_cost'], $saved['after']['restore_cost']], 'The change is audited');
foreach (['0', '-1', '10.001', '10000.01', 'abc'] as $bad) { $enter($first, $bad)->assertHasActionErrors(['cost']); }
same('250.00', RestoreCost::read($first), 'A refused amount changes nothing');

[$com, $net] = $cells($dom = $prices());
expect($com === '$279.99' && $net !== '' && !str_contains($net, '$'), 'Customers see the set fee, and no amount for the account without one');
expect(!str_contains($dom->document->textContent, '250.00'), 'Customers never see our cost');
$enter($second, '100')->assertHasNoActionErrors();
same(['$279.99', '$111.99'], $cells($prices()), 'Each TLD shows the fee of the account that sells it');
$enter($second, '250.00')->assertHasNoActionErrors();
same([], $cells($dom = $prices()), 'One fee for every TLD needs no column');
expect(str_contains($block($dom), '$279.99'), 'The block states the one fee');

// Expiry emails come from the saved schedules, and only days both accounts send on.
foreach ([$first, $second] as $server) { ReminderSchedules::enroll($server); }
expect(str_contains($block($prices()), '60, 30, 7 and 1 days before, 3 days after'), 'The saved schedule shows');
DB::table('domains_accounts')->where('server_id', $second)->update(['reminder_before_days' => '[7,45]']);
expect(str_contains($block($prices()), '7 days before, 3 days after') && !str_contains($block($prices()), '45'), 'Only shared days show');
$emails = static fn (DOMXPath $dom) => $dom->query('//section[@aria-labelledby="domains-after-expiry"]//dt[.="Expiry emails"]')->length;
DB::table('domains_accounts')->where('server_id', $second)->update(['reminder_before_days' => '[45]']);
expect($emails($dom = $prices()) === 1 && !preg_match('/\d+ days?/', $block($dom)), 'Accounts that share no days before expiry name no days');
DB::table('domains_accounts')->where('server_id', $second)->update(['reminders_enabled' => false]);
same(0, $emails($prices()), 'No schedule is promised while an account sends none');

$enter($first, '')->assertHasNoActionErrors();
same(null, RestoreCost::read($first), 'An empty cost clears the setting');
$nativeSuccessful = true; echo "Restore fee follows each account's cost and Default pricing.\n";
