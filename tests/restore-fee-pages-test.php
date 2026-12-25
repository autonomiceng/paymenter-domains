<?php
// One price per state on the customer's and the staff domain page: the renewal price, then only the restore fee in redemption,
// with no renewal to order, each from the registrar that holds the domain. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/reminders.php';
require __DIR__.'/Support/owner-pages.php';
use App\Models\{Server, TaxRate};
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRules};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, StaffTime};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;

[$d] = $make(placeholderComFixtureName('restore-fee-placeholder.com'), false);
$customer = $d->service->user; app()->instance(Clock::class, $clock);
staffPanel(); storefrontViews();
app('view')->share('keys', array_fill_keys(['setup', 'recovery', 'code', 'renew', 'auto-renew', ...OwnerActionController::ACTIONS], str_repeat('a', 64)));
app('view')->share('errors', new Illuminate\Support\ViewErrorBag);
DB::table('domains_tlds')->where('tld', 'com')->update(['catalogue_retained_annual_retail' => '20.00']);
fixtureClearBusinessChoice(PricingRules::KEY); fixtureClearBusinessChoice(CardFee::KEY); // Default pricing, as a new install has it.

/** The prices and renewal controls a page shows: each slot's amounts, its expiry, and which controls are there. */
$read = static function (string $html, string $button): array {
    $page = domainPage($html); $out = [];
    foreach (['renewal_price', 'restore_fee'] as $slot) { if (isset($page[$slot])) { $out[$slot] = preg_match_all('/\$[\d,]+\.\d\d/', $page[$slot]['text'], $found) ? $found[0] : []; } }
    $out['expires'] = $page['expires']['dates'] ?? null;
    if (isset($page['auto_renew'])) { $out['auto_renew'] = 'shown'; }
    if (isset($page['renew']) || storefrontDom($html)->query($button)->length) { $out['renew'] = 'offered'; }
    return $out;
};
// The staff button renews at our cost, so it needs staff who may fund it and see costs.
$staff = staffUser([Staff::VIEW, Staff::COSTS, 'admin.domains.manage', 'admin.domains.fund']);
$pages = static function () use (&$d, $owners, $customer, $clock, $staff, $read): array {
    $summary = (new DomainSummaries)->one($customer, (int) $d->id, $clock->now()->getTimestamp());
    $own = view('domains::show', ['domain' => $owners->present($d->fresh()), 'summary' => $summary])->render();
    $all = Livewire::actingAs($staff)->test(ViewDomain::class, ['record' => $d->id])->assertSuccessful()->html();
    return [$read($own, '//form[contains(@action,"/renew")]'), $read($all, '//button[contains(@*[name()="wire:click"],"complimentary_renewal")]')];
};
$hold = static function (string $registrar) use (&$d): void {
    $account = Account::where('registrar_key', $registrar)->firstOrFail();
    fixtureRules($account->server_id, ['early_renewal'=>true]);
    DB::table('domains_domains')->where('id', $d->id)->update(['server_id' => $account->server_id, 'registrar_key' => $registrar, 'account_fingerprint' => $account->account_fingerprint]);
    $d = $d->fresh();
};
// The clock moves, not the expiry: a renewal is offered only from the confirmed expiry the domain was registered with.
$at = static function (string $now, bool $redemption) use (&$d, $clock): void {
    $clock->instant = new DateTimeImmutable($now.'T12:00:00Z');
    DB::table('domains_prices')->update(['observed_at' => $now, 'fresh_until' => $clock->instant->modify('+1 day')->format('Y-m-d H:i:s')]);
    $d = $d->fresh(); $seen = $d->observation ?? []; unset($seen['redemption']);
    if ($redemption) { $seen['redemption'] = ['identity' => ObservationRecords::identity($d), 'expiry' => $d->provider_expires_at->format('Y-m-d'), 'at' => $now]; }
    $d::withoutEvents(static fn () => $d->forceFill(['observation' => $seen])->save());
    $d = $d->fresh();
};

// Late renewal on at Enom, so an expired domain there still offers Renew now.
config(['domains.enom_identity.environment' => 'test', 'domains.enom_catalogue.enabled' => true, 'domains.enom_writes.renewal' => true]);
$enom = AccountBindings::binding(Account::where('registrar_key', 'enom')->firstOrFail());
Server::findOrFail($enom->serverId)->settings()->updateOrCreate(['key' => EnomTestRenewal::KEY], ['type' => 'string', 'encrypted' => true, 'value' => json_encode(['fingerprint' => $enom->fingerprint, ...EnomTestRenewal::protocol($enom)])]);
fixtureRules($enom->serverId, ['late_renewal' => true]);
// The price list promises late renewal only while the switch is on and an account that sells there accepts it.
$lateTld = DB::table('domains_sales_policies')->where('server_id', $enom->serverId)->value('tld');
$late = static fn (): bool => \Paymenter\Extensions\Servers\Domains\Storefront\AfterExpiry::read([(string) $lateTld])['late'];
expect($lateTld !== null && $late(), 'Late renewal is listed while it is on for a selling account');
fixtureRules($enom->serverId, ['late_renewal' => false]); expect(!$late(), 'Late renewal Off leaves the row out'); fixtureRules($enom->serverId, ['late_renewal' => true]);

// Enom's cost leaves out the year, so its fee adds the $20.00 renewal. NameSilo's cost includes it.
$states = ['Active' => ['2027-06-01', false], 'Expired' => ['2027-10-25', false], 'Redemption' => ['2027-11-25', true]];
$expected = $actual = [];
foreach (['enom' => '$299.99', 'namesilo' => '$83.99'] as $registrar => $fee) {
    $hold($registrar);
    foreach ($states as $state => $dates) {
        $at(...$dates);
        $day = ['expires' => [$d->provider_expires_at->format('Y-m-d')]]; $restore = ['restore_fee' => [$fee], ...$day];
        // Moving the domain to NameSilo leaves its order at Enom, so only Enom's rows can offer a renewal. Redemption never does.
        // After the last day a renewal needs a late quote on the customer's invoice, so staff get no free one.
        $renew = $registrar === 'enom' ? ['renew' => 'offered'] : [];
        $shown = ['renewal_price' => ['$20.00'], ...$day, 'auto_renew' => 'shown'];
        $expected["$registrar $state"] = match ($state) {
            'Redemption' => [$restore, $restore],
            // The owner only sees a late price when renewal is offered. Staff keep the annual price and preference.
            'Expired' => [$renew ? ['renewal_price' => ['$20.00'], ...$day, ...$renew] : $day, $shown],
            'Active' => [[...$shown, ...$renew], [...$shown, ...$renew]],
        };
        $actual["$registrar $state"] = $pages();
    }
}
expect($owners->present($d->fresh())->autoRenew === [], 'Redemption offers no Auto-renew change');
commerceReject(fn () => (new Paymenter\Extensions\Servers\Domains\Renewal\Cycle\OwnerAutoRenew($clock))->set($customer, $d->id, false));
same($expected, $actual, 'The customer and staff see the applicable price and actions for each registrar and state');

// Tax applies to each price.
$tax = TaxRate::create(['name' => 'Synthetic tax', 'country' => 'all', 'rate' => 10]);
$hold('enom');
foreach (['Active' => ['renewal_price', '$22.00'], 'Redemption' => ['restore_fee', '$329.99']] as $state => [$label, $amount]) {
    config(['settings.tax_enabled' => true, 'settings.tax_type' => 'exclusive']); // The staff page reloads the settings.
    $at(...$states[$state]); same([[$amount], [$amount]], array_column($pages(), $label), $label.' includes tax');
}
$tax->delete(); config(['settings.tax_enabled' => false]);

// No fee to show: a complimentary domain, and an Enom TLD without a renewal price to add.
DB::table('domains_domains')->where('id', $d->id)->update(['price_mode' => 'complimentary']);
$at(...$states['Redemption']); $ended = ['expires' => [$d->provider_expires_at->format('Y-m-d')]]; same([$ended, $ended], $pages(), 'A complimentary domain has no restore fee');
DB::table('domains_domains')->where('id', $d->id)->update(['price_mode' => 'standard']);
DB::table('domains_tlds')->where('tld', 'com')->update(['catalogue_retained_annual_retail' => null]);
same([$ended, $ended], $pages(), 'A fee that can\'t be worked out is left out');
// Staff read the customer's help on Redemption, from the control named for the state beside its word, and no help on another state.
$help = static function () use (&$d, $staff): array {
    $dom = new DOMDocument; @$dom->loadHTML('<?xml encoding="utf-8" ?>'.Livewire::actingAs($staff)->test(ViewDomain::class, ['record' => $d->id])->html()); $said = [];
    foreach ((new DOMXPath($dom))->query('//*[@data-piece="head-line"]//*[@data-domains-key="status"]/parent::*//*[starts-with(@aria-label,"About ")]') as $control) {
        $said[$control->getAttribute('aria-label')] = str_contains(implode(' ', array_map(static fn ($a) => $a->value, iterator_to_array($control->attributes))), strtok(Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus::REDEMPTION_HELP, '.'));
    }
    return $said;
};
$at(...$states['Redemption']); same(['About '.Paymenter\Extensions\Servers\Domains\Presentation\State::Redemption->label() => true], $help(), 'Staff read the help on Redemption');
// Redemption's step is text alone, so it stands under the slots as the expired step does.
$step = Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::statusLine(Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::status($d->fresh()));
$dom = new DOMDocument; @$dom->loadHTML('<?xml encoding="utf-8" ?>'.Livewire::actingAs($staff)->test(ViewDomain::class, ['record' => $d->id])->html());
same([true, $step], [$step !== null, trim((string) (new DOMXPath($dom))->query('//*[@data-piece="head-detail"]')->item(0)?->textContent)], 'In redemption the staff step stands under the slots');
$at(...$states['Active']); same([], $help(), 'An active domain has no help beside its state');
$nativeSuccessful = true; echo "Each domain page shows one price per state, from the registrar that holds the domain.\n";
