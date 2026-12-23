<?php
// One price per state on the customer's and the staff domain page: the renewal price with the restore fee in its "?", then only
// the restore fee in redemption, with no renewal to order, each from the registrar that holds the domain. MIT, Copyright (c) 2026 Autonomic Engineering.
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

/** The renewal rows a page shows: label => the amounts in its value, then those in its "?". */
const RENEWAL_ROWS = ['Auto-renew', 'Auto Pay', 'Renewal price', 'Restore fee', 'Next invoice'];
$rows = static function (string $html, string $row, string $label, string $value): array {
    $dom = storefrontDom($html); $out = [];
    $text = static fn (DOMNode $in) => trim(preg_replace('/\s+/', ' ', implode(' ', array_map(static fn ($t) => $t->nodeValue, iterator_to_array($dom->query('.//text()', $in))))));
    $amounts = static fn (string $in): array => preg_match_all('/\$[\d,]+\.\d\d/', $in, $found) ? $found[0] : [];
    foreach ($dom->query($row) as $node) {
        $head = $dom->query($label, $node)->item(0);
        foreach (RENEWAL_ROWS as $name) {
            if (!str_starts_with($text($head), $name)) { continue; }
            // The customer's "?" holds its text; the staff one keeps it in the tooltip's attribute.
            $out[$name] = in_array($name, ['Renewal price', 'Restore fee'], true)
                ? [$amounts($text($dom->query($value, $node)->item(0))), $amounts($head->ownerDocument->saveHTML($head))] : 'shown';
        }
    }
    return $out;
};
// The staff button renews at our cost, so it needs staff who may fund it and see costs.
$staff = staffUser([Staff::VIEW, Staff::COSTS, 'admin.domains.manage', 'admin.domains.fund']);
$pages = static function () use (&$d, $owners, $customer, $clock, $staff, $rows): array {
    $summary = (new DomainSummaries)->one($customer, (int) $d->id, $clock->now()->getTimestamp());
    $own = view('domains::show', ['domain' => $owners->present($d->fresh()), 'summary' => $summary])->render();
    $all = Livewire::actingAs($staff)->test(ViewDomain::class, ['record' => $d->id])->assertSuccessful()->html();
    $button = static fn (string $html, string $label): array => preg_match('/>\s*'.$label.'\s*</', $html) ? ['Renew' => 'offered'] : [];
    return [$rows($own, '//section[@id="renewal"]//div[@data-piece][dt]', './dt', './dd') + $button($own, 'Renew now'),
        $rows($all, '//div[@data-domains-row][div[contains(@class,"domains-panel-row-k")]]',
            './div[contains(@class,"domains-panel-row-k")]', './div[contains(@class,"domains-panel-row-v")]') + $button($all, 'Complimentary renewal')];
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
$price = static fn (string $annual, string $fee): array => [[$annual], [$fee]];
$states = ['Active' => ['2027-06-01', false], 'Expired' => ['2027-10-25', false], 'Redemption' => ['2027-11-25', true]];
$customerRows = ['Auto-renew' => 'shown', 'Auto Pay' => 'shown', 'Renewal price' => null, 'Next invoice' => 'shown'];
$staffRows = ['Active' => ['Auto-renew' => 'shown', 'Renewal price' => null, 'Next invoice' => 'shown'], 'Expired' => ['Auto-renew' => 'shown', 'Renewal price' => null]];
$expected = $actual = [];
foreach (['enom' => '$299.99', 'namesilo' => '$83.99'] as $registrar => $fee) {
    $hold($registrar);
    foreach ($states as $state => $dates) {
        $at(...$dates);
        $restore = ['Restore fee' => [[$fee], []]]; $shown = ['Renewal price' => $price('$20.00', $fee)];
        // Moving the domain to NameSilo leaves its order at Enom, so only Enom's rows can offer a renewal. Redemption never does.
        // After the last day a renewal needs a late quote on the customer's invoice, so staff get no free one.
        $renew = $registrar === 'enom' ? ['Renew' => 'offered'] : [];
        $expected["$registrar $state"] = $state === 'Redemption' ? [$restore, $restore] : [[...$customerRows, ...$shown, ...$renew], [...$staffRows[$state], ...$shown, ...($state === 'Active' ? $renew : [])]];
        $actual["$registrar $state"] = $pages();
    }
}
expect($owners->present($d->fresh())->autoRenew === [], 'Redemption offers no Auto-renew change');
same($expected, $actual, 'Each state shows one price, the same to the customer and to staff, from the registrar that holds the domain');

// Tax applies to both prices on the page.
$tax = TaxRate::create(['name' => 'Synthetic tax', 'country' => 'all', 'rate' => 10]);
config(['settings.tax_enabled' => true, 'settings.tax_type' => 'exclusive']);
$hold('enom'); $at(...$states['Active']);
same([$price('$22.00', '$329.99'), $price('$22.00', '$329.99')], array_column($pages(), 'Renewal price'), 'Both prices include tax');
$tax->delete(); config(['settings.tax_enabled' => false]);

$feeless = static fn (array $pages): bool => !array_filter($pages, static fn ($page) => isset($page['Restore fee']) || ($page['Renewal price'][1] ?? []) !== []);
// No fee to show: a complimentary domain, and an Enom TLD without a renewal price to add.
DB::table('domains_domains')->where('id', $d->id)->update(['price_mode' => 'complimentary']);
expect($feeless($pages()), 'A complimentary domain has no restore fee');
$at(...$states['Redemption']); same([[], []], $pages(), 'Nor in redemption, where nothing can be renewed');
DB::table('domains_domains')->where('id', $d->id)->update(['price_mode' => 'standard']);
DB::table('domains_tlds')->where('tld', 'com')->update(['catalogue_retained_annual_retail' => null]);
same([[], []], $pages(), 'A fee that can\'t be worked out is left out');
$at(...$states['Active']); expect($feeless($pages()), 'And its renewal price has no "?"');
$nativeSuccessful = true; echo "Each domain page shows one price per state, from the registrar that holds the domain.\n";
