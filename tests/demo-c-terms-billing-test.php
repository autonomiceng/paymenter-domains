<?php
// Native invoice refusal and annual continuity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/reconciliation-fixture.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Facts, OfferState};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
[$original] = $prepare(placeholderComFixtureName('terms-billing-placeholder.com'));
same('succeeded', $reconcile->run($original->id)->state, 'Real completed holding anchors billing');
$d = $original->domain()->firstOrFail();
$server = $product->server;
foreach (['domains_billing_enabled', 'domains_manual_renewals_enabled'] as $key) {
    $server->settings()->updateOrCreate(['key'=>$key], ['value'=>true, 'type'=>'boolean']);
}
$clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
$guard = new NativeDomainGuard(new HolderPricing(), $clock); $guard->boot();
$billing = new DomainBilling($bindings, $guard, $clock, catalogue: $GLOBALS['caps']??null);
$debt = static fn () => serialize([DB::table('invoices')->get(), DB::table('invoice_items')->get(), DB::table('domains_operations')->get()]);
$before = $debt();
$ending = DB::table('domains_tlds')->where(['server_id' => $server->id, 'tld' => $d->tld]);
$saved = $ending->sole()->catalogue_facts;
$minimum = new Facts(['renew' => [2]], [], true, false, false, 'synthetic', $clock->now(), $clock->now()->modify('+1 day'));
$ending->update(['catalogue_facts' => OfferState::encodeFacts($minimum)]);
same([], $billing->requestOptions($d)['terms'], 'A two-year minimum blocks the retained annual option');
same(null, $billing->invoice($d->id), 'The annual scheduler skips a two-year minimum');
commerceReject(fn () => $billing->invoice($d->id, $user, 1));
same($before, $debt(), 'Neither path issues a one-year invoice');
$ending->update(['catalogue_facts' => $saved]);
$annual = DB::table('domains_prices')->where(['server_id' => $server->id, 'tld' => $d->tld, 'action' => 'renew', 'term' => 1]);
$old = $annual->sole();
$annual->update(['cost_enabled' => false, 'wholesale' => null]);
same(null, $billing->invoice($d->id), 'A withdrawn annual price stops new scheduled debt');
same($before, $debt(), 'A withdrawal leaves existing invoices alone');
$annual->update(['cost_enabled' => $old->cost_enabled, 'wholesale' => $old->wholesale]);
same([1], $billing->requestOptions($d)['terms'], 'No exact quote offers annual renewal only');
foreach ([$user, null] as $actor) {
    commerceReject(fn () => $billing->invoice($d->id, $actor, 2));
    same($before, $debt(), 'Longer owner or scheduled request creates no debt');
}
$invoice = $billing->invoice($d->id, $user, 1);
$op = Operation::where('invoice_id', $invoice->id)->sole();
same([1, '10.40', '2028-10-18'], [(int)$op->term, $op->amount, $op->expected_expires_at->format('Y-m-d')], 'Annual retained amount and expiry stay exact');
same(null, $op->policy['renewal']['cost_cap'], 'Stale annual cost never becomes a guessed cap');
same($invoice->id, $billing->invoice($d->id)->id, 'Scheduled billing reuses the issued annual debt');
same(null, $d->service->fresh()->expires_at, 'Annual billing leaves native expiry unchanged');
$nativeSuccessful = true;
echo "Native annual billing and longer-term no-debt refusal passed\n";
