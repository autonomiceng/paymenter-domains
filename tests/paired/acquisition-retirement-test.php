<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require dirname(__DIR__).'/Support/acquisition-retirement.php';
require dirname(__DIR__).'/Support/ae-pair.php';
use App\Models\Invoice;
use Illuminate\Support\Facades\{DB, Queue};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, AttemptState};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{PayCheck, UnpaidAcquisitionProof};

Queue::fake();
$user->properties()->create(['key'=>'stripe_id','value'=>'cus_fixture']);
$intents = $calls = [];
fakePairedStripe(static function ($method, $path) use (&$intents, &$calls) {
    $calls[] = [$method, $path, DB::transactionLevel()];
    if ($method !== 'get' || !isset($intents[basename($path)])) { throw new RuntimeException('Unexpected payment request'); }
    return $intents[basename($path)];
});
// A checkout payment exists at the gateway before Paymenter has a transaction for it.
$attempt = static function ($op, string $status) use ($user, &$intents): Invoice {
    $bill = Invoice::findOrFail($op->invoice_id);
    $id = 'pi_fixture'.$bill->id;
    $total = (int) round($bill->total * 100);
    $intent = ['id'=>$id, 'status'=>$status, 'customer'=>'cus_fixture', 'currency'=>'usd', 'amount'=>$total,
        'amount_received'=>$status === 'succeeded' ? $total : 0, 'metadata'=>['invoice_id'=>(string)$bill->id, 'ae_stripe_gateway'=>'1']];
    $intents[$id] = $intent;
    if ($status === 'succeeded') { $intents[$id]['latest_charge'] = pairedCharge($intent); }
    Attempt::admit($user, $bill, ['key'=>'checkout_'.$bill->id, 'intent_id'=>$id, 'customer'=>'cus_fixture',
        'amount_minor'=>$total, 'agreement_id'=>null, 'request'=>$intent]);
    same(0, $bill->transactions()->count(), 'No native payment yet');
    return $bill;
};
$sent = $fixtureSendCount();
$paid = $new(placeholderComFixtureName('paid-before-cancel-placeholder.com'), false);
$bill = $attempt($paid, 'succeeded');
commerceReject(fn () => $retirement->retire($paid->domain_id, $staff, $ticket($paid), 'Cancel unpaid order'));
StoredWait::paidUnclaimed($paid)->check('Staff cancellation discovers the payment');
same([$paid->domain->domain, 1], [$paid->domain->fresh()->reservation_name, $bill->transactions()->count()], 'One payment keeps the name');

$transfer = $new(placeholderComFixtureName('processing-before-cancel-placeholder.com'), false, action:'transfer');
$processing = $attempt($transfer, 'processing');
refusedWait(StoredWait::codeBeforePayment($transfer), fn () => $retirement->retire($transfer->domain_id, owner:$user),
    $fixtureSendCount, 'Customer cancellation leaves the transfer and its code intact');
same(AttemptState::Funds, Attempt::find($user, $processing)->state, 'The gateway still owns the processing payment');

$order = $new(placeholderComFixtureName('unknown-before-expiry-placeholder.com'), false);
$mixed = Invoice::findOrFail($order->invoice_id);
DB::transaction(fn () => $mixed->items()->create(['description'=>'Other service', 'price'=>'8.00', 'quantity'=>1]));
$count = Invoice::count();
$invoice = $attempt($order, 'unrecognized');
$account = Account::where('server_id', $order->server_id)->sole();
DB::table('domains_operations')->where('id', $order->id)->update(['created_at'=>$clock->now()->modify('-2 hours')]);
$retirement->expireUnpaid($account);
StoredWait::unpaid($order, 'pending')->check('An unknown payment keeps the order for the next scan');
same([$order->domain->domain, $count, 0], [$order->domain->fresh()->reservation_name, Invoice::count(),
    DB::table('domains_obligation_alerts')->where('domain_id', $order->domain_id)->count()], 'No release, replacement invoice or permanent review');
$intents['pi_fixture'.$invoice->id]['status'] = 'canceled';
$retirement->expireUnpaid($account);
same(['cancelled', UnpaidAcquisitionProof::CODE, null], [$invoice->fresh()->status, $order->fresh()->safe_code,
    $order->domain->fresh()->reservation_name], 'A verified cancellation with no funds releases the name');
same($count + 1, Invoice::count(), 'Only the cleared invoice gets a replacement for the other charge');

// A Confirm just sent has no answer yet. Even a second visit must leave it alone.
$sentOrder = $new(placeholderComFixtureName('recent-payment-placeholder.com'), false);
$recent = $attempt($sentOrder, 'requires_confirmation');
Attempt::claim($user, $recent, 1, []);
// Paymenter has deleted the gateway, but its installed code still knows about the attempt.
$gatewayRow->delete();
foreach ([1, 2] as $visit) {
    same(['invoice'=>null, 'also'=>[]], $retirement->closeUnpaid($recent->id, PayCheck::notice('expired')),
        'A recent payment cannot be cancelled or replaced');
    StoredWait::unpaid($sentOrder, 'pending')->check('The order still awaits its payment');
}
same(array_map(fn ($i) => ['get', '/v1/payment_intents/pi_fixture'.$i->id, 0], [$bill, $processing, $invoice, $invoice]),
    $calls, 'Only payment reads outside transactions');
same($sent, $fixtureSendCount(), 'Retirement never sends a registrar order');
$nativeSuccessful = true;
