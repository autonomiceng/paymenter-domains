<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';

use App\Models\Invoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, DomainChanges};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;

app()->instance(Clock::class, $clock);
app()->instance(DomainBilling::class, $billing);
[$near] = $holder(placeholderComFixtureName('checked-issue-boundary-placeholder.com'));
[$domain,$binding] = $holder(placeholderComFixtureName('checked-early-placeholder.com'));
$start = new DateTimeImmutable('2027-09-12T00:00:00Z');
$clock->instant = $start->modify('-1 second');
activeCommerceFacts($clock->now(), $start->modify('+30 days'), $fixturePorts);
$observeRenewalCost($binding);
$kind = DomainChanges::RenewNow;
$preview = static fn() => $kind->preview($user, $user->id, $domain->id, ['years'=>1]);
$ref = bin2hex(random_bytes(32));
$plan = $preview();
same($clock->now()->modify('+7 days')->getTimestamp(), $plan['change']['early_close_at'], 'A new order shows its projected unpaid closure');
$clock->instant = $start;
Carbon::setTestNow($start);
$result = $kind->submit($user, $user->id, $domain->id, $ref, $plan['token']);
same('confirmed', $result['state'], 'Crossing midnight keeps the same week from creation');
$op = $domain->operations()->findOrFail($result['operation_id']);
$close = $start->modify('+7 days');
$clock->instant = $close->modify('-1 second');
$reuse = $preview();
$cycles->closeEarlyUnpaid($domain->id);
same('waiting', $op->fresh()->state, 'The sweep cannot close the invoice yet');
$ref = bin2hex(random_bytes(32));
DB::table($op->getTable())->where('id', $op->id)->update(['created_at'=>$start->modify('+1 hour')]);
same('billing_changed', $kind->submit($user, $user->id, $domain->id, $ref, $reuse['token'])['reason'],
    'A different closing time requires approval even if the invoice is still payable');
DB::table($op->getTable())->where('id', $op->id)->update(['created_at'=>$start]);
$clock->instant = $close;
$ref = bin2hex(random_bytes(32));
same('invoice_review', $kind->submit($user, $user->id, $domain->id, $ref, $reuse['token'])['reason'], 'The approval expires when the invoice can close');
same([$op->invoice_id,$close->getTimestamp()], [$reuse['change']['invoice_id'],$reuse['change']['early_close_at']],
    'Reuse has only one second left before the sweep can close the existing invoice');
same(['invoice_review','no_request'], [$preview()['reason'],$kind->status($user, $user->id, $domain->id, $ref)['reason']],
    'An immediately closable invoice cannot be confirmed');
$cycles->closeEarlyUnpaid($domain->id);
same('rejected', $op->fresh()->state, 'The actual sweep closes it at the displayed instant');

$previewNear = static fn() => $kind->preview($user, $user->id, $near->id, ['years'=>1]);
$submitNear = static fn($p) => $kind->submit($user, $user->id, $near->id, bin2hex(random_bytes(32)), $p['token']);
$clock->instant = new DateTimeImmutable('2027-09-19T23:59:59Z');
$before = $previewNear();
same(['2027-09-27',strtotime('2027-09-26T23:59:59Z')], [$before['change']['regular_issue'],$before['change']['early_close_at']],
    'The week can end one second before regular issue');
$ordered = $clock->now()->modify('+1 second');
Carbon::setTestNow($clock->now());
$cross = true;
Invoice::created(static function () use ($clock, $ordered, &$cross): void {
    if (!$cross) { return; }
    $cross = false;
    $clock->instant = $ordered;
    Carbon::setTestNow($ordered);
});
$invoices = Invoice::count();
$ref = bin2hex(random_bytes(32));
$during = $kind->submit($user, $user->id, $near->id, $ref, $before['token']);
same([false,'billing_changed',$invoices,'no_request'], [$cross,$during['reason'] ?? null,Invoice::count(),
    $kind->status($user, $user->id, $near->id, $ref)['reason'] ?? null],
    'Midnight between the locked check and saving the order rolls back the invoice and its receipt');
$at = $previewNear();
same(null, $at['change']['early_close_at'], 'No early close when the week ends on the regular issue day');
same('billing_changed', $submitNear($before)['reason'], 'Losing early closure changes the promise before approval');
same(0, $near->operations()->where('action','renew')->count(), 'A changed closure creates no renewal');
$issued = $submitNear($at);
same('confirmed', $issued['state'], 'The customer can approve the invoice without early closure');
$later = $near->operations()->findOrFail($issued['operation_id']);
same($ordered->getTimestamp(), $later->created_at->getTimestamp(), 'The saved order sets the start of the week');
$clock->instant = $ordered->modify('+7 days');
$cycles->closeEarlyUnpaid($near->id);
same('waiting', $later->fresh()->state, 'The sweep leaves the week-old invoice open on the regular issue day');
$nativeSuccessful = true;
echo "Checked early renewal passed.\n";
