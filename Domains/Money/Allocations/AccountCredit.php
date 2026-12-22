<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Allocations;
use App\Enums\InvoiceTransactionStatus;
use App\Helpers\ExtensionHelper;
use App\Models\{Credit, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceScope;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};

/** The one Domains writer of account credit. A posting changes the locked credit balance and records its native invoice row
 * in the same commit; the caller's locked decision chooses the amount. The row's key is the record of what moved. */
final class AccountCredit
{
    private static ?array $transfer = null;

    public static function post(array $l, Posting $p): ?Credit
    {
        if ($p->minor === 0) { return $l['credit'] ?? null; }
        if (DB::transactionLevel()<1 || ($l['advisory']??true)) { throw new \LogicException('Credit postings require holding locks.'); }
        $credit = $l['credit'] ?? new Credit(['user_id' => $l['user']->id, 'currency_code' => 'USD', 'amount' => '0.00']);
        $balance = PricingRule::minor((string) $credit->amount) - $p->minor;
        if ($balance < 0) { throw new \LogicException('A credit posting cannot take more than the balance.'); }
        $credit->amount = PricingRule::decimal($balance); $credit->save();
        if ($p->op === null) { ExtensionHelper::addPayment($p->invoiceId, null, amount: PricingRule::decimal($p->minor), isCreditTransaction: true); }
        else { self::transfer($l, $p, $credit); }
        return $credit;
    }

    public static function ownsTransfer(InvoiceTransaction $row): bool
    {
        return self::$transfer!==null && self::$transfer[0]===$row && DB::transactionLevel()>0
            && [$row->invoice_id,$row->transaction_id,$row->amount,$row->status,(bool)$row->is_credit_transaction,$row->gateway_id]===self::$transfer[1];
    }

    private static function transfer(array $l, Posting $p, Credit $credit): void
    {
        $op = $p->op; $split = $p->split;
        InvoiceScope::cover($l,(int)$op->invoice_id);
        $invoice=$l['invoices']->firstWhere('id',$op->invoice_id);
        $target=$p->invoiceId??(int)$op->invoice_id;
        InvoiceScope::cover($l,$target);
        $bill=$l['invoices']->firstWhere('id',$target);
        if(!$bill||(int)$bill->user_id!==(int)$invoice->user_id||$bill->currency_code!==$invoice->currency_code){
            throw new OperationRefused(OperationFailure::PaymentReview,'Dispute invoice changed. Review the bill before applying account credit.');
        }
        if(!$credit->exists||(int)$credit->user_id!==(int)$invoice->user_id||$credit->currency_code!==$invoice->currency_code
            ||array_sum($split)!==abs($p->minor)||array_diff_key($split,$l['transactions']->keyBy('id')->all())){
            throw new OperationRefused(OperationFailure::PaymentReview,'Credit account or payment shares changed. Review the invoice and credit history before retrying.');
        }
        $key=InvoiceMoney::creditKey($op->id,$p->increment,$credit->id,$split);
        if ($l['transactions']->where('invoice_id',$target)->contains('transaction_id',$key)) { throw new OperationRefused(OperationFailure::PaymentReview,'This credit transfer already exists. Check the invoice payments and credit history.'); }
        $row = new InvoiceTransaction(['invoice_id'=>$target,'transaction_id'=>$key,'amount'=>PricingRule::decimal($p->minor),
            'status'=>InvoiceTransactionStatus::Succeeded,'is_credit_transaction'=>true,'fee'=>'0.00']);
        self::$transfer=[$row,[$row->invoice_id,$key,$row->amount,$row->status,true,null]];
        try {
            if (!$row->save() || !self::ownsTransfer($row)) { throw new OperationRefused(OperationFailure::PaymentReview,'Credit transfer was not recorded. Review the invoice and retry the return.'); }
        } finally { self::$transfer=null; }
        $l['transactions']->push($row);
    }
}
