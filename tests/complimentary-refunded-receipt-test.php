<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic receipt evidence only.
declare(strict_types=1);
require __DIR__.'/Support/operation-fixture.php';
use App\Helpers\ExtensionHelper;
use App\Models\{Gateway, Invoice, InvoiceTransaction, Role};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Services\{ComplimentaryAccounts, HolderPricing, NativeDomainGuard, PricingRule, Refunds};
class ComplimentaryRefundGateway extends \App\Classes\Extension\Gateway {
    public static array $ledger = []; public static int $locks=0;
    public function pay(Invoice $invoice, $total) { return ''; }
    public function receiptLedgerProjection(Invoice $invoice):array {return self::$ledger[$invoice->id] ?? [];}
    public function receiptLedger(Invoice $invoice): array { self::$locks++; return self::$ledger[$invoice->id] ?? []; }
}
class_alias(ComplimentaryRefundGateway::class, 'Paymenter\\Extensions\\Gateways\\ComplimentaryRefund\\ComplimentaryRefund');
Gateway::create(['extension' => 'ComplimentaryRefund', 'name' => 'Synthetic refunded receipt', 'type' => 'gateway', 'enabled' => true]);
(new NativeDomainGuard(new HolderPricing($prices), $clock))->boot();
app()->instance(Clock::class, $clock); app()->instance(Refunds::class, new Refunds($clock));
$staff = commerceUser();
$staff->update(['role_id' => Role::create(['name' => 'Complimentary refunded receipts', 'permissions' => ['admin.domains.fund']])->id]);
ComplimentaryAccounts::set($user->id, $staff, true, 'Complimentary refunded fixture', $clock);
$credit = static fn () => PricingRule::minor((string) ($user->credits()->where('currency_code', 'USD')->value('amount') ?? '0.00'));
require __DIR__.'/Support/owner-pages.php';
$presenter=new \Paymenter\Extensions\Servers\Domains\Services\NativePresenter($owners,$native,new HolderPricing($prices));
$results = []; $expected = [];
// The gateway refunded part or all of a 10.00 payment on the zero receipt before the missed handler's sweep.
foreach ([0 => 1000, 400 => 600, 1000 => 0] as $refunded => $owed) {
    $op = $new(placeholderComFixtureName('comp-refunded-'.$refunded.'-placeholder.com'), false, true, 'register');
    $invoice = Invoice::findOrFail($op->invoice_id); $reference = 'comp-refunded-'.$refunded;
    InvoiceTransaction::withoutEvents(static fn () => ExtensionHelper::addPayment($invoice, 'ComplimentaryRefund', '10.00', '0.00', $reference));
    ComplimentaryRefundGateway::$ledger[$invoice->id] = $refunded === 0 ? [] : [['invoice_id' => (int) $invoice->id, 'user_id' => (int) $user->id,
        'currency' => 'USD', 'payment_intent_id' => $reference, 'allocation_key' => 'stripe:refund:re_'.$refunded, 'state' => 'refunded', 'amount_minor' => $refunded]];
    $before = $credit();
    $refunds = app(Refunds::class); $account = Account::where('server_id', $op->server_id)->sole();
    $refunds->creditRetired($account); $first = $credit() - $before;
    $refunds->creditRetired($account); $refunds->creditRenewalReceipts((int) $invoice->id);
    $fresh = $op->fresh(); $invoice = $invoice->fresh(); $beforeLocks=ComplimentaryRefundGateway::$locks;
    $results[$refunded] = [$first, $credit() - $before, $invoice->status,
        isset($presenter->invoice($user,$invoice->id)[$fresh->invoice_item_id]), ComplimentaryRefundGateway::$locks-$beforeLocks];
    $expected[$refunded] = [$owed, $owed, 'paid', true, 0];
}
same($expected, $results, 'A refunded complimentary receipt credits only its unrefunded remainder, once, and the native invoice line stays valid without a ledger lock: '.json_encode($results));
echo "Refunded complimentary receipts credit only the remainder.\n"; $nativeSuccessful = true;
