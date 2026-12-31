<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';

use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Contracts\{ChangeReason, Clock, DomainChanges};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;

app()->instance(Clock::class, $clock);
$kind = DomainChanges::AutoRenew;
$key = static fn() => (string)Str::uuid();
$preview = static fn($d, $enabled, $actor = null) => $kind->preview($actor ?? $user, $user->id, $d->id, ['enabled'=>$enabled]);
$submit = static fn($d, $ref, $review, $actor = null) => $kind->submit($actor ?? $user, $user->id, $d->id, $ref, $review['token']);
$lookup = static fn($d, $ref, $reader = null) => $kind->status($reader ?? $user, $user->id, $d->id, $ref);
$on = static fn($d) => $d->fresh()->renewal_policy['owner_auto_renew'] ?? true;
$events = static fn($d) => DB::table(Audit::TABLE)->where(['subject_id'=>$d->id, 'kind'=>'owner_auto_renew'])->count();
$holding = static fn($case) => $holder(placeholderComFixtureName('checked-'.$case.'-placeholder.com'))[0];
$d = $holding('auto-renew');
$ref = $key();
same('no_request', $lookup($d, $ref)['reason'], 'A missing event does not prove a refusal');
same('invalid_choice', $preview($d, 'false')['reason'], 'The writer requires a boolean');
same('already_set', $preview($d, true)['reason'], 'The host never offers a no-op');
same('permission_required', $preview($d, false, $other)['reason'], 'An unrelated user cannot preview');
$before = $preview($d, false);
same([true,false,[],false], array_map(fn($k) => $before['change'][$k], ['before','after','invoices','charge_now']), 'Off before issue has no immediate cost or invoice');
same('invalid_reference', $submit($d, '123', $before)['reason'], 'Only a UUID or a digest names a request');
same('invalid_preview', $submit($d, $ref, ['token'=>substr($before['token'], 2)])['reason'], 'No action without the intact token');

$clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
$invoice = $billing->invoice($d->id, $user);
$op = $d->operations()->where('invoice_id', $invoice->id)->sole();
same('billing_changed', $submit($d, $ref, $before)['reason'], 'A new invoice cannot be silently cancelled');
same([true,'pending',0], [$on($d), $invoice->fresh()->status, $events($d)], 'Changed billing leaves invoice, switch and history alone');
$off = $preview($d, false);
$line = $off['change']['invoices'][0];
same([$invoice->id, 'cancel', 'USD', PricingRule::minor($op->amount), 1, []],
    [$line['invoice_id'], $line['effect'], $line['currency'], $line['due_minor'], $line['years'], $line['processing']], 'The approval names the exact debt');
$updateNumber = static fn($value) => DB::table('invoices')->where('id', $invoice->id)->update(['number'=>$value]);
$updateNumber('changed');
same('billing_changed', $submit($d, $ref, $off)['reason'], 'A different displayed invoice number needs another approval');
$updateNumber($line['number']);

// Saving the event, closing the renewal and cancelling the invoice have one outcome.
$vetoInvoice = true;
Invoice::updating(static function ($row) use (&$vetoInvoice, $invoice) { if ($vetoInvoice && $row->id === $invoice->id) { return false; } });
same('refused', $submit($d, $ref, $off)['state'], 'The invoice must accept the cancellation');
$vetoInvoice = false;
same([true, 'pending', 'waiting', 0], [$on($d), $invoice->fresh()->status, $op->fresh()->state, $events($d)], 'No closure after a failed cancellation');
$veto = true;
Domain::updating(static function ($row) use (&$veto, $d) { if ($veto && $row->id === $d->id) { return false; } });
same('refused', $submit($d, $ref, $off)['state'], 'A veto rolls back the whole checked switch');
$veto = false;
same([true, 'pending', 'waiting', 0, 0], [$on($d), $invoice->fresh()->status, $op->fresh()->state, $invoice->adjustmentNotes()->count(), $events($d)], 'No partial closure');
$submit($d, $ref, $off); // The host loses the answer.
$done = $lookup($d, $ref);
same(['confirmed',false,'cancelled','rejected',1], [$done['state'],$done['enabled'],$invoice->fresh()->status,$op->fresh()->state,$events($d)],
    'domain.checked-auto-renew: Off and the approved cancellation commit together');
same($done, $submit($d, hash('sha256', $ref), $off), 'A UUID and its digest identify one committed decision');
same('reference_conflict', $submit($d, $ref, $before)['reason'], 'A preview that omitted the bill cannot recover this decision');
same('reference_conflict', $submit($d, $ref, $preview($d, true))['reason'], 'The opposite choice cannot take this reference');
$invoiceCount = Invoice::count();
$onReview = $preview($d, true);
same(['price_at_issue',false], [$onReview['change']['future_billing'],$onReview['change']['charge_now']], 'The switch makes no price promise or immediate charge');
$back = $submit($d, $key(), $onReview);
same([true, true, $invoiceCount], [$back['enabled'], $on($d), Invoice::count()], 'On enables future billing without issuing debt');
same($done, $submit($d, $ref, $off), 'Replaying Off after On still returns Off');
same([true,2], [$on($d), $events($d)], 'A replay cannot turn the switch back');

$next = $holding('staff-choice');
$rights = ['admin.domains.view','admin.domains.manage','admin.domains.holdings.stop'];
$staff = staffUser($rights);
$viewer = staffUser(['admin.domains.view']);
same('permission_required', $preview($next, false, $viewer)['reason'], 'Viewing a domain grants no write');
$staffOff = $preview($next, false, $staff);
same('target_changed', $submit($next, $key(), $staffOff)['reason'], 'Staff cannot lend a token to the owner');
same('target_changed', $submit($d, $key(), $staffOff, $staff)['reason'], 'Staff cannot move an approval to another domain');
same('reference_conflict', $submit($next, $ref, $staffOff, $staff)['reason'], 'The namespace spans actors and domains');
$role = $staff->role;
$role->newQuery()->whereKey($role->id)->update(['permissions'=>json_encode(array_slice($rights,0,2))]);
$staffRef = $key();
same('permission_required', $submit($next, $staffRef, $staffOff, $staff)['reason'], 'Manage alone cannot turn off billing');
same([true,0], [$on($next), $events($next)], 'Losing stop rights prevents the write');
$role->update(['permissions'=>[...$rights, 'admin.users.view']]);
$staffDone = $submit($next, $staffRef, $staffOff, $staff);
same($staffDone, $lookup($next, $staffRef), 'The customer can recover the staff change');
same('permission_required', $preview($next, true, $staff)['reason'], 'Resume requires its own permission');
$row = DB::table(Audit::TABLE)->find($staffDone['event_id']);
foreach ([Reader::Staff, Reader::Customer] as $reader) {
    $rowScope = domainHistory($next, $reader, 'auto_renew')[0];
    same([$user->id,$next->id], [$rowScope['owner_id'],$rowScope['domain_id']], 'History scopes a label to the customer and domain');
    same(hash('sha256',$staffRef), $rowScope['reference'], 'The host can match an approved switch to its request');
}
same([$staff->id,$user->id,false], [$row->actor_id,$row->owner_id,Audit::details($row)['data']['enabled']], 'staff.checked-auto-renew: The event keeps both people');
same($staff->first_name.' '.$staff->last_name, domainHistory($next, Reader::Staff, 'auto_renew')[0]['who'], 'Staff see the acting staff member');
expect(domainHistory($next, Reader::Customer, 'auto_renew')[0]['who'] !== null, 'The customer can distinguish a staff change');
DB::table('domains_domains')->where('id', $next->id)->update(['user_id'=>$other->id]);
same([], domainHistory($next, Reader::Customer, 'auto_renew'), 'A new owner receives no previous label');
same('not_owner', $lookup($next, $staffRef)['reason'], 'The old customer loses access');
same('permission_required', $lookup($next, $staffRef, $other)['reason'], 'The incoming owner cannot read the previous owner’s reference');
same($staffDone, $lookup($next, $staffRef, $viewer), 'Current staff can still find the earlier result');
DB::table('domains_domains')->where('id', $next->id)->update(['user_id'=>$user->id]);

// Processing money stays on the invoice and the owner sees the amount. A partial payment cannot be closed.
[$pending,$paying,,$bill] = $makeRenewal(placeholderComFixtureName('checked-processing-placeholder.com'), false);
$cancel = $preview($paying, false);
ExtensionHelper::addProcessingPayment($bill, null, $pending->amount, '0.00', 'processing');
same('billing_changed', $submit($paying, $key(), $cancel)['reason'], 'Processing changed the effect');
$keep = $preview($paying, false);
$line = $keep['change']['invoices'][0];
same(['keep_processing','processing',PricingRule::minor($pending->amount)], [$line['effect'],$line['payment_state'] ?? null,$line['processing'][0]['amount_minor']],
    'The complete processing charge and its state are shown');
same('confirmed', $submit($paying, $key(), $keep)['state'], 'A processing invoice survives checked Off');
same([false,'pending','waiting'], [$on($paying),$bill->fresh()->status,$pending->fresh()->state], 'No processing payment was cancelled');
[, $partial, , $part] = $makeRenewal(placeholderComFixtureName('checked-partial-placeholder.com'), false);
ExtensionHelper::addPayment($part, null, '1.00');
same(ChangeReason::InvoiceReview->value, $preview($partial, false)['reason'], 'A partial payment needs the domain page');
same('domain_page', $preview($partial, false)['next'], 'The host can direct the owner there');
// An error after commit can lose the reply, never the receipt or the identity of the request.
$late = $holding('late-reply');
$choice = $preview($late, false);
$lateRef = $key();
$lose = true;
Domain::updated(static function ($row) use ($late, &$lose): void {
    if ($lose && $row->id === $late->id) {
        DB::afterCommit(static fn()=>throw new DomainException('Callback failed'));
    }
});
$result = $submit($late, $lateRef, $choice);
$lose = false;
same(['unknown','check_status'], [$result['state'],$result['next']], 'A callback can fail after the change committed');
$receipt = $lookup($late, $lateRef);
same(['confirmed',false,1], [$receipt['state'],$on($late),$events($late)], 'Lookup resolves the lost response');
same($receipt, $submit($late, $lateRef, $choice), 'A replay after the callback does no work');
same('billing_changed', $submit($late, $key(), $choice)['reason'], 'A new request cannot use the old choice');
$preference->set($user, $late->id, true);
same(1, count(array_filter(domainHistory($late, Reader::Customer, 'auto_renew'), fn($e)=>$e['reference'] === null)), 'The ordinary switch has no host reference');
same('billing_changed', $submit($late, $key(), $choice)['reason'], 'A full cycle through Off and On invalidates an older preview');
$stored = DB::table(Audit::TABLE)->where('id', $receipt['event_id']);
$sweep = $clock->now()->modify('+14 months')->getTimestamp();
\Paymenter\Extensions\Servers\Domains\Holding\Retention\EventRetention::tick($sweep);
same(['cold:owner_auto_renew','owner_auto_renew'], [$stored->value('kind'), DB::table(Audit::TABLE)->find($staffDone['event_id'])->kind],
    'Ordinary owner receipts go cold while staff replay evidence stays active');
same($receipt, $lookup($late, $lateRef), 'A cold receipt still proves the original switch');
$batch = static fn() => DomainChanges::statuses($user, [
    ['kind'=>'auto_renew','domain_id'=>$late->id,'reference'=>$lateRef],
    ['kind'=>'auto_renew','domain_id'=>$d->id,'reference'=>$ref],
]);
same([$lateRef=>$receipt,$ref=>$done], $batch(), 'The approved choice survives another switch and the move to cold history');
$stored->update(['details'=>'unreadable']);
same('outcome_unavailable', $lookup($late, $lateRef)['reason'], 'Unreadable history does not prove refusal');
same($done, $batch()[$ref], 'Damaged evidence does not hide an unrelated receipt');
same('unknown', $submit($late, $lateRef, $choice)['state'], 'Unreadable history prevents a second write');
$stored->update(Audit::remnant());
same('unknown', $lookup($late, $lateRef)['state'], 'Erased history reveals no past choice');
same('no_request', $batch()[$lateRef]['reason'], 'An erased receipt has no visible outcome');
same('reference_conflict', $submit($late, $lateRef, $preview($late, false))['reason'], 'An erased reference stays spent');
same(true, $on($late), 'The later choice survives both forms of replay');
$nativeSuccessful = true;
echo "Checked Auto-renew passed.\n";
