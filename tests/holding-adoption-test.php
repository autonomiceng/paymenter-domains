<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/adoption-holding.php';
use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingIdentityLock;
$f = adoptionHoldingFixture(); $d = $f['domain']; $a = $f['adoption'];
$guard = new \Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard(new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing(), $f['clock']); $guard->boot();
foreach (['PROVENANCE' => 'adopted', 'SNAPSHOT' => encrypt(json_encode(['holding' => ['version' => 1]]), false)] as $key => $value) {
    holdingRefused(fn () => \Paymenter\Extensions\Servers\Domains\Models\Domain::create(['domain' => 'uppercase-placeholder.com', 'sld' => 'uppercase-placeholder', 'tld' => 'com',
        'server_id' => $d->server_id, 'registrar_key' => $d->registrar_key, 'account_fingerprint' => $d->account_fingerprint,
        'user_id' => $d->user_id, 'service_id' => $d->service_id, $key => $value]), 'Alternate-case proof attribute refused: '.$key);
}
// This second historical service is arranged before the event-enabled attachment tests.
$newService = App\Models\Service::withoutEvents(fn () => App\Models\Service::create(['user_id' => $f['owner']->id, 'order_id' => $f['order']->id, 'product_id' => $f['product']->id,
    'plan_id' => $f['plan']->id, 'quantity' => 1, 'price' => '10.00', 'currency_code' => 'USD', 'status' => 'pending']));
$lateCreate = true;
\Paymenter\Extensions\Servers\Domains\Models\Domain::creating(static function ($row) use (&$lateCreate, $a): void {
    if ($lateCreate) { $lateCreate = false; $row->provenance = 'adopted'; $row->snapshot = [...($row->snapshot ?? []), 'holding' => ['version' => 1]]; }
});
holdingRefused(fn () => \Paymenter\Extensions\Servers\Domains\Models\Domain::create(['domain' => 'late-create-placeholder.com', 'sld' => 'late-create-placeholder', 'tld' => 'com',
    'server_id' => $d->server_id, 'registrar_key' => $d->registrar_key, 'account_fingerprint' => $d->account_fingerprint,
    'user_id' => $d->user_id, 'service_id' => $newService->id, 'status' => 'registration_pending', 'snapshot' => ['checkout' => ['name' => 'late-create-placeholder.com']]]), 'Late creation callback cannot insert adoption proof');
same(0, \Paymenter\Extensions\Servers\Domains\Models\Domain::where('service_id', $newService->id)->count(), 'Caught insert refusal rolls back the entire row');
$lock = DB::transaction(fn () => HoldingIdentityLock::lockForAdoption($f['order']->id, $f['service']->id));
holdingRefused(fn () => DB::transaction(fn () => $d->attachAdoption($lock, $a->evidence, \Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionReader::digest($a->evidence), null)), 'Expired identity lock refuses attachment');
foreach (['domain_id' => $d->id + 1, 'refusal' => 'state_unconfirmed'] as $key => $value) {
    $bad = [...$a->evidence, $key => $value];
    holdingRefused(fn () => DB::transaction(fn () => $d->attachAdoption(HoldingIdentityLock::lockForAdoption($f['order']->id, $f['service']->id), $bad, \Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionReader::digest($bad), null)), 'Attachment refuses '.$key);
}
$marker = $f['product']->settings()->where('key', 'domains_tld_id')->sole();
DB::table('settings')->where('id',$marker->id)->update(['value'=>'999999']);
holdingRefused(fn () => attachHolding($f), 'Wrong TLD marker refuses attachment');
DB::table('settings')->where('id',$marker->id)->update(['value'=>(string)$f['tld']->id]);
DB::table('domains_domains')->where('id', $d->id)->update(['confirmed_revision' => 1]);
holdingRefused(fn () => attachHolding($f), 'Stale prior revision refuses attachment');
DB::table('domains_domains')->where('id', $d->id)->update(['confirmed_revision' => 0,
    'snapshot' => encrypt(json_encode(['checkout' => ['name' => $d->domain]]), false)]);
holdingRefused(fn () => attachHolding($f), 'Checkout proof cannot become an adoption');
DB::table('domains_domains')->where('id', $d->id)->update(['snapshot' => null]);
$latePrice = true;
\Paymenter\Extensions\Servers\Domains\Models\Domain::updating(static function ($row) use (&$latePrice): void {
    if ($latePrice) { $latePrice = false; $row->price_mode = 'complimentary'; }
});
holdingRefused(fn () => attachHolding($f), 'Late callback cannot change attachment pricing authority');
same(null, $d->fresh()->snapshot['holding'] ?? null, 'Caught pricing refusal rolls back attachment');
same('standard', $d->fresh()->price_mode, 'Attachment retains original pricing mode');
$stale = $d->fresh();
attachHolding($f); $d->refresh();
same('adopted', $d->provenance, 'Pending provenance promoted');
same(2, $d->authority_generation, 'Promotion advances exactly the committed generation');
$holding = $d->snapshot['holding'];
$late = false;
\Paymenter\Extensions\Servers\Domains\Models\Domain::updating(static function ($row) use (&$late): void { if ($late) { $late = false; $row->snapshot = ['holding' => ['do_not_renew' => true]]; } });
$late = true;
holdingRefused(fn () => $d->update(['observation' => ['ordinary' => true]]), 'Late callback cannot replace original stop'); $d->refresh();
same($holding, $d->snapshot['holding'], 'Caught callback refusal rolls back proof');
holdingRefused(fn () => $stale->update(['snapshot' => ['ordinary_metadata' => true]]), 'Stale save cannot erase newly attached proof');
same($holding, $d->fresh()->snapshot['holding'], 'Stale refusal retains original proof');
foreach ($holding as $key => $value) {
    holdingRefused(fn () => $d->update(['snapshot' => ['holding' => [...$holding, $key => $value === null ? false : null]]]), 'Holding identity is frozen: '.$key); $d->refresh();
}
holdingRefused(fn () => $d->update(['snapshot' => []]), 'Cannot remove original holding'); $d->refresh();
holdingRefused(fn () => $d->update(['snapshot' => ['holding' => $holding, 'checkout' => ['name' => $d->domain]]]), 'Cannot add checkout to adoption'); $d->refresh();
holdingRefused(fn () => $d->increment('authority_generation'), 'Numeric update cannot bypass generation freeze');
$changed = [...$a->evidence, 'do_not_renew' => true];
holdingRefused(fn () => DB::transaction(fn () => $d->attachAdoption(HoldingIdentityLock::lockForAdoption($f['order']->id, $f['service']->id), $changed, \Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionReader::digest($changed), 999)), 'Cannot reattach with another renewal stop');
$d->update(['confirmed_revision' => 3, 'provider_expires_at' => '2028-10-20', 'observation' => ['healthy' => true],
    'renewal_policy' => [...$d->renewal_policy, 'billing_anchor' => ['operation_key' => 'renew:synthetic', 'expiry' => '2028-10-20']]]);
same($holding, $d->fresh()->snapshot['holding'], 'Evolution retains original holding identity');
 \Paymenter\Extensions\Servers\Domains\Installation\FoundationSchema::verify();
(new Domains([]))->uninstalled();
same($holding, $d->fresh()->snapshot['holding'], 'Uninstall preserves original proof');
Schema::table('domains_domains', fn ($t) => $t->dropColumn('snapshot'));
$failed = false; try { \Paymenter\Extensions\Servers\Domains\Installation\FoundationSchema::verify(); } catch (RuntimeException) { $failed = true; }
expect($failed, 'Recorded missing proof refuses verification');
echo "Holding adoption attachment, immutable proof and ordinary evolution passed.\n";
$nativeSuccessful = true;
