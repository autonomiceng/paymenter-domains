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
[$near] = $holder(placeholderComFixtureName('checked-too-late-placeholder.com'));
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

$preference->set($user, $near->id, false);
$offer = static fn() => $kind->preview($user, $user->id, $near->id, ['enabled'=>true]);
$nearRef = bin2hex(random_bytes(32));
$approve = static fn($p) => $kind->submit($user, $user->id, $near->id, $nearRef, $p['token']);
$timely = $offer();
same(true, $timely['change']['bill_on_next_scan'], 'The renewal is still in time for a scheduled invoice');
$clock->instant = new DateTimeImmutable('2027-10-15T12:00:00Z');
$late = $offer();
same('preview', $late['state'], 'The owner can still turn On after the last scheduled issue day');
same([false,null,'2027-10-17',true], [$late['change']['bill_on_next_scan'],$late['change']['next_invoice'],
    $late['change']['renew_now_by'],$late['change']['renew_now_available']],
    'With no time for notice the current term needs a manual order before expiry');
same('billing_changed', $approve($timely)['reason'], 'The old offer to issue a bill cannot silently become a manual renewal');
fixtureRules($server, ['early_renewal'=>false]);
$disabled = $offer()['change'];
same([false,'2027-10-17',false], [$disabled['bill_on_next_scan'],$disabled['renew_now_by'],$disabled['renew_now_available']],
    'When ordering is off the user still needs to act but the host cannot offer a manual order');
same('billing_changed', $approve($late)['reason'], 'Manual order availability is part of the approval');
fixtureRules($server, ['early_renewal'=>true]);
$standing = [Invoice::count(),$cash()];
same('confirmed', $approve($late)['state'], 'Future renewals are enabled');
$later = DomainChanges::statuses($user, [['kind'=>'auto_renew','domain_id'=>$near->id,'reference'=>$nearRef]])[$nearRef];
same([true,'renew_now'], [$later['enabled'],$later['renewal_step']], 'A recovered switch still says that this term needs its own order');
try { $billing->invoice($near->id); throw new RuntimeException('Scheduled billing should be outside its calendar'); }
catch (\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $error) {
    same(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::OutsideCalendar, $error->reason, 'The ordinary scan cannot invoice this term');
}
same($standing, [Invoice::count(),$cash()], 'No new invoice or credit payment');
same('2027-10-17', $billing->renewalChoices($near->fresh())['order_by'], 'The ordinary manual order uses the displayed last day');
$nativeSuccessful = true;
echo "Checked invoice window passed.\n";
