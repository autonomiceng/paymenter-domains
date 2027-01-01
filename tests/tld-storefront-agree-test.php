<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Native fixture: staff For sale and the storefront agree. A TLD whose account has Renewals off is not offered to
// customers, so staff see Not for sale with the reason.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/staff-tlds.php';
require __DIR__.'/Support/offer-commerce.php';
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{SettingsCatalogue, TldFacts};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts,CallerRouting,Projection,StaffCatalogue};
use Paymenter\Extensions\Servers\Domains\Models\Tld;
$fixture = offerCommerceFixture(); extract($fixture); tldPanel(); pinStaffClock($now);
Auth::setUser(staffUser(array_keys(Staff::permissions())));
$com = Tld::where('server_id', $binding->serverId)->where('tld', 'com')->sole();
// One read of both sides: the staff row, the For sale filter and what the storefront offers.
$read = static function (CallerPorts $p) use ($com, $clock, $bindings, $native): array {
    $staff = new StaffCatalogue($p, $clock);
    return ['staff' => TldFacts::snapshot($com->fresh(), null, $staff), 'filter' => $staff->saleIds(collect([$com->fresh()])),
        'store' => array_keys((new AcquisitionOffers($p, $bindings, $native))->display(['com'])['com'] ?? [])];
};
$start = $read($ports);
same('For sale', $start['staff']['sales']['label'], 'Start: staff see .com for sale');
same([(int) $com->id], $start['filter'], 'Start: the For sale filter keeps .com');
expect(in_array('register:1', $start['store'], true), 'Start: the storefront offers .com');

// The account sends registrations but no renewals, as the site's setup can leave it.
$noRenewals = new CallerPorts(new Projection($native), $clock, $bindings, offerCommerceAuthorize(),
    static fn ($b, ?string $action): bool => $action !== 'renew');
$off = $read($noRenewals);
same([], $off['store'], 'Renewals off: the storefront does not offer .com');
same(['Not for sale', 'Check registrar account'], [$off['staff']['sales']['label'], $off['staff']['sales']['reason']],
    'Renewals off: staff see Not for sale and why, as the storefront does');
same(['register' => false, 'transfer' => false], $off['staff']['acquisition'], 'Renewals off: the account counts no sales for .com');
same([], $off['filter'], 'Renewals off: the For sale filter leaves .com out');

// An account lists 150 more endings with prices. Both sales summaries load at most 100 endings' offers at once and answer for all of them.
$copy = static fn (string $table, int $i): array => array_map(static fn (object $row) => ['tld' => 'x'.strtr((string) $i, '0123456789', 'abcdefghij')] + array_diff_key((array) $row, ['id' => 1]),
    DB::table($table)->where('server_id', $binding->serverId)->where('tld', 'com')->get()->all());
foreach (['domains_tlds', 'domains_prices'] as $table) { foreach (array_chunk(array_merge(...array_map(static fn (int $i) => $copy($table, $i), range(1, 150))), 200) as $rows) { DB::table($table)->insert($rows); } }
$most = 0;
DB::listen(static function ($query) use (&$most): void {
    if (str_contains($query->sql, 'domains_prices')) { $most = max($most, count(array_unique(array_filter($query->bindings, static fn ($b) => is_string($b) && preg_match('/^(com|x[a-j]+)$/D', $b))))); }
});
$staff = new StaffCatalogue($ports, $clock); $listed = Tld::where('server_id', $binding->serverId)->orderByDesc('id')->get();
same([(int) $com->id], $staff->saleIds($listed), 'The For sale filter finds the one ending for sale'); $most = 0;
$installed = new ReflectionProperty(CallerRouting::class, 'probe'); $installed->setValue(null, [StaffCatalogue::class => $staff]);
try { same(1, SettingsCatalogue::followers(), 'Default pricing counts the one ending for sale'); } finally { $installed->setValue(null, null); }
expect($most > 1 && $most <= 100, 'The Default pricing count loads at most 100 endings at once, actual: '.$most); $most = 0;
$sales = $staff->saleSnapshots($binding);
same($listed->pluck('id')->sort()->values()->all(), collect($sales)->keys()->sort()->values()->all(), 'The account summary covers every ending');
same([(int) $com->id], array_keys(array_filter($sales, static fn (array $s) => in_array(true, $s['acquisition'], true))), 'The account summary sells the same ending');
expect($most > 1 && $most <= 100, 'The account summary loads at most 100 endings at once, actual: '.$most);

$nativeSuccessful = true;
