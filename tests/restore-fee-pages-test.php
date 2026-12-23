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
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLateRenewal, EnomTestRenewal};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;

[$d] = $make(placeholderComFixtureName('restore-fee-placeholder.com'), false);
$customer = $d->service->user; app()->instance(Clock::class, $clock);
staffPanel(); storefrontViews();
app('view')->share('keys', array_fill_keys(['setup', 'recovery', 'code', 'renew', 'auto-renew', ...OwnerActionController::ACTIONS], str_repeat('a', 64)));
app('view')->share('errors', new Illuminate\Support\ViewErrorBag);
DB::table('domains_tlds')->where('tld', 'com')->update(['catalogue_retained_annual_retail' => '20.00']);
fixtureClearBusinessChoice(PricingRules::KEY); fixtureClearBusinessChoice(CardFee::KEY); // Default pricing, as a new install has it.

/** The prices and renewal controls a page shows: label => the amounts in its slot, or that it is there. */
$read = static function (string $html, string $slot, string $row, string $button) use (&$d): array {
    $dom = storefrontDom($html); $out = [];
    foreach (['Renewal price', 'Restore fee'] as $label) {
        foreach ($dom->query(sprintf($slot, $label)) as $node) { $out[$label] = preg_match_all('/\$[\d,]+\.\d\d/', $node->textContent, $found) ? $found[0] : []; }
    }
    $ends = StaffTime::day($d->provider_expires_at); $named = $dom->query('//div[dd[contains(.,"'.$ends.'")]]/dt | //*[contains(@class,"domains-panel-head-fact")][contains(.,"'.$ends.'")]')->item(0);
    if ($named) { $out['Expiry'] = trim(str_replace($ends, '', $named->textContent)); }
    if ($dom->query($row)->length) { $out['Auto-renew'] = 'shown'; }
    if ($dom->query('//*[self::a or self::button][normalize-space()="'.$button.'"]')->length) { $out['Renew'] = 'offered'; }
    return $out;
};
// The staff button renews at our cost, so it needs staff who may fund it and see costs.
$staff = staffUser([Staff::VIEW, Staff::COSTS, 'admin.domains.manage', 'admin.domains.fund']);
$pages = static function () use (&$d, $owners, $customer, $clock, $staff, $read): array {
    $summary = (new DomainSummaries)->one($customer, (int) $d->id, $clock->now()->getTimestamp());
    $own = view('domains::show', ['domain' => $owners->present($d->fresh()), 'summary' => $summary])->render();
    $all = Livewire::actingAs($staff)->test(ViewDomain::class, ['record' => $d->id])->assertSuccessful()->html();
    return [$read($own, '//div[dt="%s"]/dd', '//li[@id="auto-renew"]', 'Renew now'),
        $read($all, '//*[contains(@class,"domains-panel-head-fact")][starts-with(normalize-space(.),"%s")]', '//div[@data-domains-row]/div[starts-with(normalize-space(.),"Auto-renew")]', 'Complimentary renewal')];
};
$hold = static function (string $registrar) use (&$d): void {
    $account = Account::where('registrar_key', $registrar)->firstOrFail();
    Server::findOrFail($account->server_id)->settings()->updateOrCreate(['key' => 'domains_manual_renewals_enabled'], ['value' => true, 'type' => 'boolean']);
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
foreach ([EnomTestRenewal::KEY => EnomTestRenewal::protocol($enom), EnomLateRenewal::KEY => ['contract' => EnomLateRenewal::CONTRACT]] as $key => $accepted) {
    Server::findOrFail($enom->serverId)->settings()->updateOrCreate(['key' => $key], ['type' => 'string', 'encrypted' => true, 'value' => json_encode(['fingerprint' => $enom->fingerprint, ...$accepted])]);
}

// Enom's cost leaves out the year, so its fee adds the $20.00 renewal. NameSilo's cost includes it.
$states = ['Active' => ['2027-06-01', false], 'Expired' => ['2027-10-25', false], 'Redemption' => ['2027-11-25', true]];
$expected = $actual = [];
foreach (['enom' => '$299.99', 'namesilo' => '$83.99'] as $registrar => $fee) {
    $hold($registrar);
    foreach ($states as $state => $dates) {
        $at(...$dates);
        $day = ['Expiry' => DomainPage::expiryLabel($state === 'Active' ? 1 : -1)]; $restore = ['Restore fee' => [$fee], ...$day];
        // Moving the domain to NameSilo leaves its order at Enom, so only Enom's rows can offer a renewal. Redemption never does.
        // After the last day a renewal needs a late quote on the customer's invoice, so staff get no free one.
        $renew = $registrar === 'enom' ? ['Renew' => 'offered'] : [];
        $shown = ['Renewal price' => ['$20.00'], ...$day, 'Auto-renew' => 'shown'];
        $expected["$registrar $state"] = $state === 'Redemption' ? [$restore, $restore] : [[...$shown, ...$renew], [...$shown, ...($state === 'Active' ? $renew : [])]];
        $actual["$registrar $state"] = $pages();
    }
}
expect($owners->present($d->fresh())->autoRenew === [], 'Redemption offers no Auto-renew change');
commerceReject(fn () => (new Paymenter\Extensions\Servers\Domains\Renewal\Cycle\OwnerAutoRenew($clock))->set($customer, $d->id, false));
same($expected, $actual, 'Each state shows one price, the same to the customer and to staff, from the registrar that holds the domain');

// Tax applies to each price.
$tax = TaxRate::create(['name' => 'Synthetic tax', 'country' => 'all', 'rate' => 10]);
$hold('enom');
foreach (['Active' => ['Renewal price', '$22.00'], 'Redemption' => ['Restore fee', '$329.99']] as $state => [$label, $amount]) {
    config(['settings.tax_enabled' => true, 'settings.tax_type' => 'exclusive']); // The staff page reloads the settings.
    $at(...$states[$state]); same([[$amount], [$amount]], array_column($pages(), $label), $label.' includes tax');
}
$tax->delete(); config(['settings.tax_enabled' => false]);

// No fee to show: a complimentary domain, and an Enom TLD without a renewal price to add.
DB::table('domains_domains')->where('id', $d->id)->update(['price_mode' => 'complimentary']);
$at(...$states['Redemption']); $ended = ['Expiry' => DomainPage::expiryLabel(-1)]; same([$ended, $ended], $pages(), 'A complimentary domain has no restore fee');
DB::table('domains_domains')->where('id', $d->id)->update(['price_mode' => 'standard']);
DB::table('domains_tlds')->where('tld', 'com')->update(['catalogue_retained_annual_retail' => null]);
same([$ended, $ended], $pages(), 'A fee that can\'t be worked out is left out');
$nativeSuccessful = true; echo "Each domain page shows one price per state, from the registrar that holds the domain.\n";
