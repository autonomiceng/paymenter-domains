<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';

use App\Helpers\ExtensionHelper;
use App\Models\{Credit, Invoice, Service};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Cost, FeedObserved, Query};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, DomainChanges};
use Paymenter\Extensions\Servers\Domains\Data\CostUnit;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;

app()->instance(Clock::class, $clock);
app()->instance(DomainBilling::class, $billing);
$kind = DomainChanges::RenewNow;
$key = static fn() => (string)Str::uuid();
$preview = static fn($d, $years = 1, $actor = null) => $kind->preview($actor ?? $user, $user->id, $d->id, ['years'=>$years]);
$submit = static fn($d, $ref, $review, $actor = null) => $kind->submit($actor ?? $user, $user->id, $d->id, $ref, $review['token']);
$status = static fn($d, $ref, $reader = null) => $kind->status($reader ?? $user, $user->id, $d->id, $ref);
$holding = static fn($case) => $holder(placeholderComFixtureName('checked-order-'.$case.'-placeholder.com'));
$requests = static fn($d) => $d->operations()->where('action','renew');
$money = static fn() => [Invoice::count(),DB::table('invoice_transactions')->count(),DB::table(Audit::TABLE)->where('kind', 'checked_renewal')->count()];
[$d,$binding] = $holding('price');
[$otherDomain] = $holding('other');
[$daily] = $holding('scheduled');
[$staffDomain] = $holding('staff');
[$rollback] = $holding('rollback');
[$inclusive] = $holding('inclusive');
[$exclusive] = $holding('exclusive');
$clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
activeCommerceFacts($clock->now(), $clock->now()->modify('+30 days'), $fixturePorts);
$observeRenewalCost($binding);
$state->calls = [];
foreach ([0, 11, '1', true] as $invalid) {
    same('invalid_term', $preview($d, $invalid)['reason'], 'Only a supported integer term can be requested');
}
same('invalid_term', $kind->preview($user, $user->id, $d->id, ['years'=>1, 'charge'=>true])['reason'], 'Collection is never an input');
same('permission_required', $preview($d, 1, $other)['reason'], 'Another customer cannot see the quote');
$ref = $key();
same('no_request', $status($d, $ref)['reason'], 'No matching admission');
$ledger = $money();
$projected = 0;
Service::updating(static function ($service) use ($d, &$projected): void { if ($service->id === $d->service_id) { $projected++; } });
$cost = static function (string $amount) use ($fixturePorts, $clock, $binding): void {
    $q = new Query($binding, ['com'], 'renew');
    $fixturePorts->apply(new FeedObserved($binding, 'com', [new Cost('renew', 2, true, $amount, CostUnit::TermTotal,
        'enom_bulk_bucket_2', $clock->now(), $clock->now()->modify('+30 days'))]), $fixturePorts->readOffers($q, Context::Staff)[0]->revision);
};
$cost('14.0000');
$old = $preview($d, 2);
same('preview', $old['state'], 'There is a two-year offer');
$view = $old['change'];
same([false,null,2,'2027-10-18','2029-10-18','2027-10-11','USD',1820,1820,0,false,0],
    [$view['reused'],$view['invoice_id'],$view['years'],$view['expiry'],$view['expected_expiry'],$view['due'],$view['currency'],
        $view['total_minor'],$view['due_minor'],$view['tax_minor'],$view['charge_now'],$view['credit_applied_minor']], 'A new unpaid invoice is quoted with term, dates and money');
same('target_changed', $submit($otherDomain, $ref, $old)['reason'], 'Approvals cannot move between holdings');
same('invalid_preview', $submit($d, $ref, ['token'=>substr($old['token'], 2)])['reason'], 'A damaged token is refused');
$clock->instant = $clock->now()->modify('+1 minute');
$cost('16.0000');
same('price_changed', $submit($d, $ref, $old)['reason'], 'domain.checked-renew-price: The exact selected bracket changed');
$review = $preview($d, 2);
same(2080, $review['change']['total_minor'], 'The revised price is visible');
fixtureRules($server, ['due_days'=>6]);
same('billing_changed', $submit($d, $ref, $review)['reason'], 'A different due day needs a new approval');
fixtureRules($server, ['due_days'=>7]);
same([0,0,$ledger], [$projected,$requests($d)->count(),$money()], 'No projection, debt, receipt or payment before approval');

config(['settings.credits_auto_use'=>true]);
$cash = Credit::updateOrCreate(['user_id'=>$user->id,'currency_code'=>'USD'],['amount'=>'100.00']);
$before = $money();
$submit($d, $ref, $review); // Lose the reply before the host can store an invoice ID.
$done = $status($d, $ref);
same('confirmed', $done['state'], 'A committed reference survives the caller');
$op = $requests($d)->sole();
$bill = Invoice::findOrFail($done['invoice_id']);
same([false,$op->id,$op->invoice_id,2,'pending',2080,0,10000,null],
    [$done['reused'],$done['operation_id'],$bill->id,(int)$op->term,$bill->status,PricingRule::minor($bill->remaining),
        $bill->transactions()->count(),PricingRule::minor($cash->fresh()->amount),$op->policy['renewal_auto_pay']],
    'domain.checked-renew: Approval issues the quoted invoice without spending available credit or granting collection');
same([$before[0]+1,$before[1],$before[2]+1], $money(), 'Exactly one invoice and one receipt');
same($done, $submit($d, hash('sha256', $ref), $review), 'Replay returns the exact order');
same('reference_conflict', $submit($d, $ref, $old)['reason'], 'A different quote cannot claim this result');
config(['settings.credits_auto_use'=>false]);
$cash->update(['amount'=>'0.00']);
$reuse = $preview($d);
$line = $reuse['change'];
same([true,$bill->id,1,2,2080], [$line['reused'],$line['invoice_id'],$line['requested_years'],$line['years'],$line['total_minor']],
    'The existing two-year invoice wins even for a new one-year enquiry');
$clock->instant = $clock->now()->modify('+1 minute');
$cost('18.0000');
same(2080, $preview($d, 2)['change']['total_minor'], 'Later catalogue changes cannot reprice issued debt');
$otherRef = $key();
same('no_request', $status($d, $otherRef)['reason'], 'An invoice in the cycle is not a receipt for this caller');
$joined = $submit($d, $otherRef, $reuse);
same([true,$bill->id,$op->id,1], [$joined['reused'],$joined['invoice_id'],$joined['operation_id'],$requests($d)->count()],
    'domain.checked-renew-reuse: Reuse records the precise prior invoice without making another');
same($joined, $status($d, $otherRef), 'Reuse has its own durable receipt');
$batch = DomainChanges::statuses($user, [
    ['kind'=>'renew_now','domain_id'=>$d->id,'reference'=>$ref],
    ['kind'=>'renew_now','domain_id'=>$d->id,'reference'=>$otherRef],
]);
same([$ref=>$done,$otherRef=>$joined], $batch, 'The invoice and its reuse stay separate in one lookup');
same('no_request', $status($otherDomain,$ref)['reason'], 'A different owned domain cannot recover the invoice');
expect($done['event_id'] !== $joined['event_id'], 'Separate references do not share a receipt');
same($done, $status($d, $ref), 'An additional caller cannot change who created the invoice');
$auto = DomainChanges::AutoRenew;
$off = $auto->preview($user, $user->id, $d->id, ['enabled'=>false]);
same('reference_conflict', $auto->submit($user, $user->id, $d->id, $ref, $off['token'])['reason'], 'A different change cannot spend the invoice reference');
$offRef = $key();
same('confirmed', $auto->submit($user, $user->id, $d->id, $offRef, $off['token'])['state'], 'The unpaid invoice can be closed normally');
$replace = $preview($d);
same([false,$bill->id,'cancelled'], [$replace['change']['reused'],$replace['change']['earlier_invoices'][0]['invoice_id'],
    $replace['change']['earlier_invoices'][0]['status']], 'An eligible replacement identifies the closed debt');
same('reference_conflict', $submit($d, $offRef, $replace)['reason'], 'The owner namespace also covers the other direction');
$replaced = $submit($d, $key(), $replace);
expect(!$replaced['reused'] && $replaced['invoice_id'] !== $bill->id, 'A fresh approval makes the replacement');
same($done, $submit($d, $ref, $review), 'Replay after replacement still points to the original invoice');
same($joined, $status($d, $otherRef), 'The old reuse receipt never follows a new cycle owner');

$manual = $preview($daily);
$prior = $billing->invoice($daily->id);
$raceRef = $key();
same('billing_changed', $submit($daily, $raceRef, $manual)['reason'], 'An invoice arrived after approval');
same(['no_request',1], [$status($daily, $raceRef)['reason'],$requests($daily)->count()], 'Daily issuance does not prove this request acted');
$current = $preview($daily);
same($prior->id, $current['change']['invoice_id'], 'The next preview points to the scheduled invoice');
ExtensionHelper::addProcessingPayment($prior, null, $prior->total, '0.00', 'checked-order-processing');
same('billing_changed', $submit($daily, $raceRef, $current)['reason'], 'A new payment changes reuse');
$processing = $preview($daily);
same(PricingRule::minor($prior->total), $processing['change']['processing'][0]['amount_minor'], 'Any in-flight payment is disclosed');
$balance = $money();
same(true, $submit($daily, $raceRef, $processing)['reused'], 'Looking up the invoice leaves collection alone');
same([$balance[0],$balance[1],$balance[2]+1], $money(), 'Reuse appends one receipt only');

$view = ['admin.domains.view','admin.invoices.view'];
$rights = [...$view, 'admin.domains.manage', 'admin.invoices.create'];
$staff = staffUser($rights);
$viewer = staffUser($view);
same('permission_required', $preview($staffDomain, 1, $viewer)['reason'], 'A viewer cannot create debt');
$staffOrder = $preview($staffDomain, 1, $staff);
$staffRef = $key();
same('target_changed', $submit($staffDomain, $staffRef, $staffOrder)['reason'], 'The owner cannot use a staff token');
$role = $staff->role;
$role->newQuery()->whereKey($role->id)->update(['permissions'=>json_encode(array_slice($rights,0,3))]);
same('permission_required', $submit($staffDomain, $staffRef, $staffOrder, $staff)['reason'], 'The writer rechecks invoice creation rights');
same(0, $requests($staffDomain)->count(), 'An old loaded role grants nothing');
$role->newQuery()->whereKey($role->id)->update(['permissions'=>json_encode($rights)]);
$issued = $submit($staffDomain, $staffRef, $staffOrder, $staff);
$event = DB::table(Audit::TABLE)->find($issued['event_id']);
$data = Audit::details($event)['data'];
same([$staff->id,$user->id,$issued['invoice_id'],$issued['operation_id'],false],
    [(int)$event->actor_id,(int)$event->owner_id,$data['invoice_id'],$data['operation_id'],$data['reused']],
    'staff.checked-renew: The event names the staff actor, customer and exact invoice decision');
$staffInvoice = Invoice::findOrFail($issued['invoice_id']);
ExtensionHelper::addPayment($staffInvoice, null, $staffInvoice->total);
$paid = $preview($staffDomain)['change'];
same([$staffInvoice->id,'paid',0,true], [$paid['invoice_id'],$paid['status'],$paid['due_minor'],$paid['reused']], 'A paid invoice waiting for pickup is still the existing invoice');
// History begins when the paid order leaves the waiting state.
DB::transaction(fn()=>Operations::apply($requests($staffDomain)->lockForUpdate()->sole(), OperationEvent::Release));
$staffRow = domainHistory($staffDomain, Reader::Staff, 'renew')[0];
same([$staff->first_name.' '.$staff->last_name,hash('sha256',$staffRef),$user->id,$staffDomain->id],
    [$staffRow['who'],$staffRow['reference'],$staffRow['owner_id'],$staffRow['domain_id']], 'History credits the staff member who ordered');
same($staffRow['reference'], domainHistory($staffDomain, Reader::Customer, 'renew')[0]['reference'], 'The customer can match the original invoice request');
same($issued, $status($staffDomain, $staffRef), 'The owner recovers a staff receipt');
same('permission_required', $status($staffDomain, $staffRef, staffUser(['admin.domains.view']))['reason'], 'Staff need permission to see invoices');
DB::table('domains_domains')->where('id', $staffDomain->id)->update(['user_id'=>$other->id]);
same('not_owner', $status($staffDomain, $staffRef)['reason'], 'A former owner loses receipt access');
same($issued, $status($staffDomain, $staffRef, $viewer), 'Authorized readers can still find the prior receipt');

// The invoice extracts tax from the full line, including when the catalogue already includes it.
config(['settings.tax_enabled'=>true,'settings.tax_type'=>'inclusive','settings.invoice_snapshot'=>true]);
$rate = App\Models\TaxRate::create(['name'=>'Tax','country'=>'all','rate'=>20]);
Illuminate\Support\Once::flush();
$quote = $preview($inclusive);
same([1040,173], [$quote['change']['total_minor'],$quote['change']['tax_minor']], 'An inclusive renewal discloses the tax in the full price');
$rate->update(['rate'=>25]);
Illuminate\Support\Once::flush();
same('price_changed', $submit($inclusive, $key(), $quote)['reason'], 'A change in tax alone needs new approval');
$quote = $preview($inclusive);
$alter = true;
Operation::created(static function ($row) use (&$alter, $inclusive): void {
    if ($alter && $row->domain_id === $inclusive->id && $row->action === 'renew') {
        $alter = false;
        Invoice::findOrFail($row->invoice_id)->snapshot()->update(['tax_rate'=>20]);
    }
});
$before = $money();
same('price_changed', $submit($inclusive, $key(), $quote)['reason'], 'An altered invoice snapshot cannot commit');
same([false,$before], [$alter,$money()], 'The mismatched invoice and receipt are rolled back');
$issued = $submit($inclusive, $key(), $quote);
same('confirmed', $issued['state'], 'The inclusive order succeeds');
$bill = Invoice::findOrFail($issued['invoice_id']);
same(PricingRule::minor($bill->formattedItemsTotal->tax), $quote['change']['tax_minor'], 'The approved tax matches the new invoice');
$rate->update(['rate'=>8.25]);
Illuminate\Support\Once::flush();
config(['settings.tax_type'=>'exclusive']);
same($quote['change']['tax_minor'], $preview($inclusive)['change']['tax_minor'], 'Reuse keeps the issued tax snapshot');
$quote = $preview($exclusive, 2);
$issued = $submit($exclusive, $key(), $quote);
same('confirmed', $issued['state'], 'The exclusive order succeeds');
$bill = Invoice::findOrFail($issued['invoice_id']);
same(PricingRule::minor($bill->formattedItemsTotal->tax), $quote['change']['tax_minor'], 'Two years round as one invoice line');
$rate->delete();
Illuminate\Support\Once::flush();
config(['settings.tax_enabled'=>false]);

// Fail after the debt exists but before the receipt. A database error cannot leave an orphan invoice.
$plan = $preview($rollback);
$rollbackRef = $key();
$priorMoney = $money();
$servicePrice = $rollback->service->fresh()->price;
$moveDue = true;
Invoice::creating(static function ($row) use (&$moveDue): void {
    if ($moveDue) { $row->due_at = '2027-10-12'; $moveDue = false; }
});
same('refused', $submit($rollback, $rollbackRef, $plan)['state'], 'An invoice listener changed the approved date');
same([false,$priorMoney,0], [$moveDue,$money(),$requests($rollback)->count()], 'The wrong invoice cannot survive the decision');
$deny = true;
Operation::created(static function ($row) use ($rollback, &$deny) {
    if ($deny && $row->domain_id === $rollback->id && $row->action === 'renew') {
        $deny = false;
        throw new DomainException('Hold');
    }
});
same('refused', $submit($rollback, $rollbackRef, $plan)['state'], 'A failed issue refuses the request');
same([false,$priorMoney,$servicePrice,0,'no_request'], [$deny,$money(),$rollback->service->fresh()->price,$requests($rollback)->count(),
    $status($rollback, $rollbackRef)['reason']], 'The projection, invoice, request and event roll back together');
Operation::created(static function ($row) use ($rollback): void {
    if ($row->domain_id === $rollback->id && $row->action === 'renew') {
        DB::afterCommit(static fn()=>throw new DomainException('Late failure'));
    }
});
$lost = $submit($rollback, $rollbackRef, $plan);
same(['unknown','check_status'], [$lost['state'],$lost['next']], 'A callback after commit does not prove refusal');
$stored = $status($rollback, $rollbackRef);
same($requests($rollback)->sole()->invoice_id, $stored['invoice_id'], 'Lookup resolves the failure after commit');
same($stored, $submit($rollback, $rollbackRef, $plan), 'The failed callback never causes another issue');
$entry = DB::table(Audit::TABLE)->where('id', $stored['event_id']);
$entry->update(Audit::remnant());
same('no_request', $status($rollback, $rollbackRef)['reason'], 'Erasure leaves no visible invoice receipt');
same('reference_conflict', $submit($rollback, $rollbackRef, $plan)['reason'], 'An erased receipt still prevents a repeat');

$clock->instant = new DateTimeImmutable('2027-10-18T02:00:00Z');
fixtureRules($server, ['late_renewal'=>true]);
same('domain_page', $preview($otherDomain)['next'], 'Late renewal needs the page');
same([], $state->calls, 'No registrar access, even for a late order');
$nativeSuccessful = true;
echo "Checked Renew now passed.\n";
