<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';

use App\Models\{Credit, Invoice};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, DomainChanges};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;

app()->instance(Clock::class, $clock);
app()->instance(DomainBilling::class, $billing);
[$d,$binding] = $holder(placeholderComFixtureName('checked-window-placeholder.com'));
$clock->instant = new DateTimeImmutable('2027-09-26T23:59:59Z');
activeCommerceFacts($clock->now(), $clock->now()->modify('+30 days'), $fixturePorts);
$observeRenewalCost($binding);
$preference->set($user, $d->id, false);
$kind = DomainChanges::AutoRenew;
$preview = static fn() => $kind->preview($user, $user->id, $d->id, ['enabled'=>true]);
$ref = bin2hex(random_bytes(32));
$send = static fn($p) => $kind->submit($user, $user->id, $d->id, $ref, $p['token']);
$ledger = static fn() => [$d->fresh()->renewal_policy['owner_auto_renew'], $d->service->fresh()->price, Invoice::count(),
    DB::table(Audit::TABLE)->where('kind','owner_auto_renew')->count(), DB::table('invoice_transactions')->count()];
$config = 'settings.credits_auto_use';
config([$config=>true]);
$credit = Credit::updateOrCreate(['user_id'=>$user->id,'currency_code'=>'USD'],['amount'=>'100.00']);
$cash = static fn() => PricingRule::minor($credit->fresh()->amount);
$before = $ledger();
$early = $preview();
$clock->instant = $clock->now()->modify('+1 second');
same('billing_changed', $send($early)['reason'], 'The issue window opened while approval was pending');
same([false,null], [$early['change']['bill_on_next_scan'],$early['change']['next_invoice']], 'Before issue day there is no immediate bill');
$on = $preview();
$bill = $on['change']['next_invoice'];
same([true,1,'2027-10-18','2028-10-18','2027-10-11','USD',1040,1040,0], [$on['change']['bill_on_next_scan'],
    $bill['years'],$bill['expiry'],$bill['expected_expiry'],$bill['due'],$bill['currency'],$bill['total_minor'],$bill['credit_minor'],$bill['due_minor']],
    'domain.checked-renew-window: On discloses the current annual invoice and automatic credit payment');
same([$before,10000], [$ledger(),$cash()], 'Preview and refusal spend no credit, create no debt and leave the switch alone');
$credit->update(['amount'=>'10.39']);
same('billing_changed', $send($on)['reason'], 'Insufficient credit changes who must pay');
$short = $preview();
same([0,1040], [$short['change']['next_invoice']['credit_minor'],$short['change']['next_invoice']['due_minor']], 'The full amount is due when credit falls short');
$credit->update(['amount'=>'100.00']);
same('billing_changed', $send($short)['reason'], 'A credit payment cannot be added silently');
config([$config=>false]);
same('billing_changed', $send($on)['reason'], 'The credit setting is checked at submission');
config([$config=>true]);
$clock->instant = $clock->now()->modify('+1 minute');
$observeRenewalCost($binding, '10.0000');
$updated = $preview();
same(1300, $updated['change']['next_invoice']['total_minor'], 'A new retail price reaches the approved invoice');
same('billing_changed', $send($on)['reason'], 'A price change stops On');
same([$before,10000], [$ledger(),$cash()], 'No refusal projected a new service price, saved On or spent money');

$busy = true;
Domain::retrieved(static function () use (&$busy): void {
    if ($busy && DB::transactionLevel() > 0) { $busy = false; throw new Illuminate\Database\DeadlockException('Contention'); }
});
same('wait', $preview()['next'], 'A deadlock in a checked preview gives a temporary refusal');
$busy = true;
same('billing_busy', $send($updated)['reason'], 'A contention rollback never retries the decision');
same($before, $ledger(), 'The busy writer committed nothing');

same('confirmed', $send($updated)['state'], 'An unchanged forecast permits On');
same([true,10000,$before[2]], [$d->fresh()->renewal_policy['owner_auto_renew'],$cash(),Invoice::count()], 'Saving On itself issues and charges nothing');
$issued = $billing->invoice($d->id);
same(['paid',1300,8700], [$issued->status,PricingRule::minor($issued->total),$cash()], 'Native scheduled billing follows the forecast');
$nativeSuccessful = true;
echo "Checked invoice window passed.\n";
