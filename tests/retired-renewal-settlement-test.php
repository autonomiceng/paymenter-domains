<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');

use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundPayment, Refunds};

$refunds = new Refunds($clock); $failures = [];
$check = static function(bool $ok, string $message) use (&$failures): void {
    if (!$ok) { $failures[] = $message; echo 'SETTLEMENT_FAIL '.$message."\n"; }
};
$balance = static fn()=>PricingRule::minor((string)(Credit::where('user_id',$user->id)->where('currency_code','USD')->value('amount') ?? '0.00'));
$rows = static fn()=>[Invoice::count(), InvoiceTransaction::count(), $balance()];

// Fully returned retired debt leaves the owner free to choose a new renewal before one is billed.
[$credited, $creditedDomain, , $creditedInvoice] = $makeRenewal('retired-credit-choices-placeholder.com', false);
$cycles->retireUnpaid($credited->id);
$clock->instant = new DateTimeImmutable('2027-10-17T12:00:00Z');
InvoiceTransaction::create(['invoice_id'=>$creditedInvoice->id, 'amount'=>$credited->amount, 'fee'=>'0.00', 'status'=>'succeeded']);
same(['amount'=>$credited->amount,'currency'=>'USD'], $refunds->creditRejected($credited->id), 'Late credit is actually returned');
$before = $rows();
try {
    $options = $billing->requestOptions($creditedDomain->fresh());
    $choices = $billing->renewalChoices($creditedDomain->fresh());
    $check(in_array(1, $options['terms'], true) && isset($choices['lines'][1]), 'Fully credited retired renewal keeps its owner renewal choices');
} catch (DomainException $e) {
    $check(false, 'Fully credited retired renewal keeps its owner renewal choices');
}
same($before, $rows(), 'Renewal choices create no debt or money writes');
same(0, DB::transactionLevel(), 'Renewal choices keep their advisory read contract');
$refused = false;
try { InvoiceMoney::load(HoldingLocks::take($creditedDomain->fresh(), advisory:true), (int)$creditedInvoice->id); }
catch (LogicException) { $refused = true; }
expect($refused, 'Authoritative money reads still refuse advisory locks');
$replacement = $billing->invoice($creditedDomain->id, $user);
expect($replacement->id !== $creditedInvoice->id, 'Returned credit permits a replacement invoice under current locks');
same($replacement->id, $billing->invoice($creditedDomain->id, $user)->id, 'Replacement billing remains once-only');

// A gateway has reserved the full receipt but Domains has not observed its return plan yet.
[$pending, $pendingDomain, , $pendingInvoice] = $makeRenewal('retired-pending-replacement-placeholder.com', false);
$cycles->retireUnpaid($pending->id);
$clock->instant = new DateTimeImmutable('2027-10-17T12:00:00Z');
$gateway = Gateway::create(['extension'=>'AeStripe','name'=>'Offline settlement receipts','type'=>'gateway','enabled'=>true]);
InvoiceTransaction::create(['invoice_id'=>$pendingInvoice->id, 'amount'=>$pending->amount, 'fee'=>'0.00', 'status'=>'succeeded',
    'gateway_id'=>$gateway->id, 'transaction_id'=>'synthetic_pending_retirement']);
MoneyReceiptGateway::automatic($pendingInvoice, 'synthetic_pending_retirement', PricingRule::minor($pending->amount), 'pending');
expect(MoneyFacts::lateReturns($pending->fresh())===[], 'The pending gateway return has not been adopted');
DB::transaction(function() use ($pending, $pendingDomain, $pendingInvoice, $check): void {
    $l = HoldingLocks::take($pendingDomain->fresh()); $money = InvoiceMoney::load($l, (int)$pendingInvoice->id);
    same(0, InvoiceMoney::held($money), 'Gateway reservation leaves no money available for a new payout');
    same(false, InvoiceMoney::settled($money), 'Gateway reservation is not completed settlement');
    $check(!RefundPayment::retiredSettled($pending->fresh(), $l), 'Unobserved pending gateway return blocks retired settlement');
});
$before = $rows(); $blocked = false;
try { $billing->invoice($pendingDomain->id, $user); } catch (DomainException) { $blocked = true; }
$check($blocked && $rows() === $before, 'Unobserved pending gateway return blocks replacement billing without new debt');
// Only the fixed refusal path can safely continue through completion without a premature replacement.
if ($blocked) {
    $sends = MoneyReceiptGateway::$sends;
    $refunds->creditRejected($pending->id);
    same(['excess'], array_column(MoneyFacts::lateReturns($pending->fresh())[0]['allocations'],'gateway_key'), 'The existing pending return is adopted once');
    same(false, InvoiceMoney::project((int)$pendingInvoice->id)['settled'], 'Adopting the pending return does not complete it');
    commerceReject(fn()=>$billing->invoice($pendingDomain->id, $user));
    MoneyReceiptGateway::complete($pendingInvoice, 'synthetic_pending_retirement:excess');
    $refunds->creditRejected($pending->id);
    same(true, InvoiceMoney::project((int)$pendingInvoice->id)['settled'], 'Gateway completion and the native reversal settle the receipt');
    MoneyReceiptGateway::$returns['synthetic_pending_retirement:excess']['state'] = 'pending'; // The gateway reopens the return.
    $check(!RefundPayment::retiredSettled($pending->fresh(), HoldingLocks::take($pendingDomain->fresh(), advisory:true)), 'Owner choices read the gateway ledger, not retained evidence');
    MoneyReceiptGateway::$returns['synthetic_pending_retirement:excess']['state'] = 'refunded';
    $replacement = $billing->invoice($pendingDomain->id, $user);
    expect($replacement->id !== $pendingInvoice->id, 'Completed return releases replacement billing');
    same($replacement->id, $billing->invoice($pendingDomain->id, $user)->id, 'Completed return permits only one replacement');
    same($sends, MoneyReceiptGateway::$sends, 'Settlement checks never send another gateway return');
}
// An early closure may accept a late payment and return it as credit. A subsequent loss can
// leave an unpaid remainder after that credit has been used elsewhere.
[$lost, $lostDomain, , $lostInvoice] = $makeRenewal('retired-loss-replacement-placeholder.com', false, beforeBill: static function () use ($clock): void {
    $clock->instant = new DateTimeImmutable('2027-09-20T12:00:00Z');
});
$clock->instant = new DateTimeImmutable('2027-09-21T12:00:00Z');
DB::transaction(fn()=>$lostInvoice->update(['status'=>'cancelled']));
$cycles->closeEarlyUnpaid($lostDomain->id);
expect(RenewalCycles::closedEarly($lost->fresh()), 'This is an early unpaid closure');
$clock->instant = new DateTimeImmutable('2027-10-17T12:00:00Z');
$receipt = 'synthetic_late_lost';
$minor = PricingRule::minor($lost->amount);
InvoiceTransaction::create(['invoice_id'=>$lostInvoice->id, 'amount'=>$lost->amount, 'fee'=>'0.00', 'status'=>'succeeded',
    'gateway_id'=>$gateway->id, 'transaction_id'=>$receipt]);
MoneyReceiptGateway::automatic($lostInvoice, $receipt, $minor,'pending');
MoneyReceiptGateway::credit($lostInvoice, $receipt.':excess');
$refunds->creditRejected($lost->id);
expect(RefundPayment::retiredSettled($lost->fresh(), HoldingLocks::take($lostDomain->fresh(), advisory:true)),
    'The fully credited early closure is settled before the loss');
Credit::where('user_id',$user->id)->where('currency_code','USD')->update(['amount'=>'0.00']);
MoneyReceiptGateway::$returns['stripe:dispute:synthetic_late_lost'] = ['receipt'=>$receipt, 'invoice_id'=>(int)$lostInvoice->id,
    'state'=>'lost', 'amount_minor'=>$minor, 'key'=>null];
MoneyReceiptGateway::observe(['invoice_id'=>$lostInvoice->id,'payment_intent_id'=>$receipt,'allocation_key'=>'stripe:dispute:synthetic_late_lost','state'=>'lost','amount_minor'=>$minor]);
$money = InvoiceMoney::project((int)$lostInvoice->id);
same([-$minor,true], [$money['pool'],$money['ownerHold']], 'The owner projection blocks new money immediately on a recorded loss before discovery');
$check(!RefundPayment::retiredSettled($lost->fresh(), HoldingLocks::take($lostDomain->fresh(), advisory:true)),
    'Negative pool alone blocks retired settlement');
DB::transaction(function() use ($lost, $lostDomain, $lostInvoice, $minor, $check): void {
    $l = HoldingLocks::take($lostDomain->fresh());
    $money = InvoiceMoney::load($l, (int)$lostInvoice->id);
    same([-$minor,true], [$money['pool'],$money['ownerHold']], 'Locked discovery records the loss and holds the owner');
    $check(!RefundPayment::retiredSettled($lost->fresh(), $l), 'Negative pool blocks locked retired settlement');
});
same($minor, MoneyFacts::losses($lost->fresh())[0]['remainder'], 'Spent credit leaves the full loss owed');

// The same owner's separate, exactly settled receipt must also refuse retirement while the hold is open.
$money = InvoiceMoney::project((int)$creditedInvoice->id);
same([0,true,true], [$money['pool'],$money['settled'],$money['ownerHold']], 'The separate receipt is exactly settled but its owner is held');
foreach ([true,false] as $advisory) {
    $read = fn()=>RefundPayment::retiredSettled($credited->fresh(), HoldingLocks::take($creditedDomain->fresh(), advisory:$advisory));
    $check(!($advisory ? $read() : DB::transaction($read)), 'Owner hold alone blocks retired settlement (advisory: '.(int)$advisory.')');
}
same([], $failures, 'Retired renewal choices and replacement billing respect completed settlement');
$nativeSuccessful = true;
