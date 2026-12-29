<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';

use App\Models\{Credit, Invoice};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, DomainChanges};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;

app()->instance(Clock::class,$clock);
app()->instance(DomainBilling::class,$billing);
[$op,$d,,$invoice] = $makeRenewal(placeholderComFixtureName('checked-return-placeholder.com'));
$clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
$preference->set($user, $d->id, false);
$kind = DomainChanges::AutoRenew;
$preview = static fn() => $kind->preview($user, $user->id, $d->id, ['enabled'=>true]);
$reference = bin2hex(random_bytes(32));
$on = static fn($p) => $kind->submit($user, $user->id, $d->id, $reference, $p['token']);
$paid = $preview();
same(false, $paid['change']['bill_on_next_scan'], 'The paid renewal owns this term');
DB::transaction(fn() => Operations::apply($op->fresh(), OperationEvent::Hold, ['safe_code'=>'renewal_funding_or_authority']));
$staff = staffUser(['admin.domains.manage','admin.invoices.update']);
(new Refunds($clock))->refundHeld($staff, $op->id, 'service_cancelled');
config(['settings.credits_auto_use'=>true]);
$credit = static fn() => PricingRule::minor(Credit::where('user_id',$user->id)->where('currency_code','USD')->sole()->amount);
$before = Invoice::count();
$amount = PricingRule::minor($op->amount);
same(['paid',false,$amount], [$invoice->fresh()->status,RenewalReplacements::recorded($op->fresh()->policy),$credit()], 'Returned funding keeps its paid invoice until recovery');
$blocked = $preview();
same(['refused','invoice_review','domain_page'], [$blocked['state'],$blocked['reason'],$blocked['next']], 'A replacement still needs a decision');
$stale = $on($paid);
same(['refused','billing_changed','preview_again'], [$stale['state'],$stale['reason'],$stale['next']], 'The return changed the approved forecast');
same([false,false,$before,$amount], [RenewalReplacements::recorded($op->fresh()->policy),$d->fresh()->renewal_policy['owner_auto_renew'],Invoice::count(),$credit()],
    'Refusal leaves recovery to the scan and does not spend returned credit');
RenewalReplacements::recoverDomain($d->fresh(),$clock);
$ready = $preview();
same([true,$amount], [$ready['change']['bill_on_next_scan'],$ready['change']['next_invoice']['credit_minor']], 'The resolved replacement and returned credit now appear');
same('billing_changed', $on($paid)['reason'], 'An approved replacement still needs a new forecast');
same('confirmed', $on($ready)['state'], 'The owner approves the replacement bill');
$replacement = $billing->invoice($d->id);
same([$before+1,'paid',0], [Invoice::count(),$replacement->status,$credit()], 'The ordinary scan actually pays the new invoice');
$nativeSuccessful = true;
