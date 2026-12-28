<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/adopted-renewal.php';
use Paymenter\Extensions\Servers\Domains\Data\Environment;
extract(adoptedRenewalFixture(Environment::Test));
holdingRefused(fn () => $billing->invoice($domain->id, $owner), 'A test registrar alone does not make payments safe');
same(0, $domain->operations()->count(), 'TEST adoption has no financial obligation');
same([], $state->calls, 'TEST adoption refusal is local');
// A shop can switch to live billing after a rehearsal. Check again before creating the invoice.
config(['domains.test_payments' => true]);
$other = \Paymenter\Extensions\Servers\Domains\Models\Account::where('registrar_key', 'namesilo');
$other->update(['environment' => 'live']);
holdingRefused(fn () => $billing->invoice($domain->id, $owner), 'Mixed registrar shop cannot bill an imported test domain');
$other->update(['environment' => 'test']);
$invoice = $billing->invoice($domain->id, $owner);
same($owner->id, $invoice->user_id, 'Test shop can rehearse a renewal invoice for its test domain');
echo "Test imports require test payments and exclusively test registrar accounts at renewal.\n";
$nativeSuccessful = true;
