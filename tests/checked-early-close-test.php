<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, DomainChanges};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;

app()->instance(Clock::class, $clock);
app()->instance(DomainBilling::class, $billing);
[$domain,$binding] = $holder(placeholderComFixtureName('checked-early-placeholder.com'));
$clock->instant = $start = new DateTimeImmutable('2027-09-12T12:00:00Z');
activeCommerceFacts($start, $start->modify('+30 days'), $fixturePorts);
$observeRenewalCost($binding);
$kind = DomainChanges::RenewNow;
$preview = static fn() => $kind->preview($user, $user->id, $domain->id, ['years'=>1]);
$ref = bin2hex(random_bytes(32));
$plan = $preview();
same(7, $plan['change']['early_unpaid_days'], 'A new early order can close after a week');
$result = $kind->submit($user, $user->id, $domain->id, $ref, $plan['token']);
$op = $domain->operations()->findOrFail($result['operation_id']);
DB::table($op->getTable())->where('id', $op->id)->update(['created_at'=>$start]);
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
$nativeSuccessful = true;
echo "Checked early renewal passed.\n";
