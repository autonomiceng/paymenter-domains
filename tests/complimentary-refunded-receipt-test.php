<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic receipt evidence only.
declare(strict_types=1);
require __DIR__.'/Support/operation-fixture.php';
use App\Helpers\ExtensionHelper;
use App\Models\{Gateway, Invoice, InvoiceTransaction, Role};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{HolderPricing, PricingRule};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\{ComplimentaryAccounts, ComplimentaryInvoices};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
require __DIR__.'/Support/money-receipt.php';
class ComplimentaryRefundGateway extends MoneyReceiptGateway {
    public static array $ledger = []; public static int $locks=0;
    public function receiptLedgerProjection(Invoice $invoice):array {return [...self::$ledger[$invoice->id] ?? [], ...parent::receiptLedger($invoice)];}
    public function receiptLedger(Invoice $invoice): array { self::$locks++; return $this->receiptLedgerProjection($invoice); }
}
class_alias(ComplimentaryRefundGateway::class, 'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
Gateway::create(['extension' => 'AeStripe', 'name' => 'Synthetic refunded receipt', 'type' => 'gateway', 'enabled' => true]);
(new NativeDomainGuard(new HolderPricing(), $clock))->boot();
app()->instance(Clock::class, $clock); app()->instance(Refunds::class, new Refunds($clock));
$staff = commerceUser();
$staff->update(['role_id' => Role::create(['name' => 'Complimentary refunded receipts', 'permissions' => ['admin.domains.fund']])->id]);
ComplimentaryAccounts::set($user->id, $staff, true, 'Complimentary refunded fixture', $clock);
$credit = static fn () => PricingRule::minor((string) ($user->credits()->where('currency_code', 'USD')->value('amount') ?? '0.00'));
require __DIR__.'/Support/owner-pages.php';
$presenter=new \Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter($owners,$native,new HolderPricing());
$results = []; $expected = []; MoneyReceiptGateway::$lost = false;
$returned = static fn (Invoice $invoice) => array_sum(array_column(array_filter(MoneyReceiptGateway::$returns, static fn ($r) => $r['invoice_id'] === (int) $invoice->id), 'amount_minor'));
// The gateway refunded part or all of a 10.00 payment on the zero receipt before the missed handler's sweep.
foreach ([0 => 1000, 400 => 600, 1000 => 0] as $refunded => $owed) {
    $op = $new(placeholderComFixtureName('comp-refunded-'.$refunded.'-placeholder.com'), false, true, 'register');
    $invoice = Invoice::findOrFail($op->invoice_id); $reference = 'comp-refunded-'.$refunded;
    InvoiceTransaction::withoutEvents(static fn () => ExtensionHelper::addPayment($invoice, 'AeStripe', '10.00', '0.00', $reference));
    $before = $credit();
    $refunds = app(Refunds::class); $account = Account::where('server_id', $op->server_id)->sole();
    $repair = static fn () => DB::table('domains_obligation_alerts')->where('operation_id', $op->id)->where('code', 'refund_repair')->whereNull('resolved_at')->exists();
    if ($refunded === 1000) {
        ComplimentaryRefundGateway::$ledger[$invoice->id] = [['invoice_id' => 0]];
        $refunds->creditRetired($account);
        same([true, $before], [$repair(), $credit()], 'An unreadable complimentary receipt keeps a refund repair without crediting');
    }
    ComplimentaryRefundGateway::$ledger[$invoice->id] = [['invoice_id' => (int) $invoice->id, 'user_id' => (int) $user->id,
        'currency' => 'USD', 'payment_intent_id' => $reference, 'allocation_key' => 'stripe:refund:re_'.$refunded, 'state' => $refunded===0?'failed':'refunded', 'amount_minor' => $refunded?:1000]];
    MoneyReceiptGateway::observe(ComplimentaryRefundGateway::$ledger[$invoice->id][0]);
    $refunds->creditRetired($account); $first = $credit() - $before;
    if ($refunded === 1000) {
        same(false, $repair(), 'The next sweep resolves a fully returned complimentary receipt repair');
    }
    $refunds->creditRetired($account); $refunds->creditRenewalReceipts((int) $invoice->id);
    $fresh = $op->fresh(); $invoice = $invoice->fresh(); $beforeLocks=ComplimentaryRefundGateway::$locks;
    $results[$refunded] = [$first, $credit() - $before, $invoice->status,
        isset($presenter->invoice($user,$invoice->id)[$fresh->invoice_item_id]), ComplimentaryRefundGateway::$locks-$beforeLocks];
    $expected[$refunded] = [$owed, $owed, 'paid', true, 0];
}
same($expected, $results, 'A refunded complimentary receipt credits only its unrefunded remainder, once, and the native invoice line stays valid without a ledger lock: '.json_encode($results));
// A card payment goes back to its card and the rest becomes account credit, each once. A refund that was never sent becomes credit.
foreach (['refunded', 'void'] as $end) {
    MoneyReceiptGateway::$outcome = 'pending';
    $op = $new(placeholderComFixtureName('comp-mixed-'.$end.'-placeholder.com'), false, true, 'register');
    $invoice = Invoice::findOrFail($op->invoice_id); $before = $credit(); $account = Account::where('server_id', $op->server_id)->sole();
    InvoiceTransaction::withoutEvents(static function () use ($invoice, $end): void {
        ExtensionHelper::addPayment($invoice, null, '2.00', '0.00', 'comp-bank-'.$end);
        ExtensionHelper::addPayment($invoice, 'AeStripe', '10.00', '0.00', 'comp-card-'.$end);
    });
    $sweep = static function () use ($account, $invoice): void { app(Refunds::class)->creditRetired($account); app(Refunds::class)->creditRenewalReceipts((int) $invoice->id); };
    $ready = static fn (): bool => ComplimentaryInvoices::receipt($op->fresh(), $invoice->fresh(), $invoice->items()->sole(), $invoice->items()->get(), $invoice->transactions()->get(), $user->credits()->where('currency_code', 'USD')->sole());
    $sweep(); $sweep();
    same([200, 1000, false], [$credit() - $before, $returned($invoice), $ready()], 'A pending card refund keeps the complimentary order waiting: '.$end);
    $key = array_key_last(MoneyReceiptGateway::$returns);
    if ($end === 'refunded') { MoneyReceiptGateway::complete($invoice, $key); }
    else { MoneyReceiptGateway::$returns[$key] = [...MoneyReceiptGateway::$returns[$key], 'state' => 'void', 'refund_id' => null]; }
    $sweep(); $sweep();
    same([$end === 'refunded' ? 200 : 1200, 1000, true], [$credit() - $before, $returned($invoice), $ready()], 'Everything went back once and the order can go on: '.$end);
}
echo "A complimentary receipt returns card money to its card and the rest as credit.\n"; $nativeSuccessful = true;
