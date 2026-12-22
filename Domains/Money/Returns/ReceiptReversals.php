<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Paymenter\Extensions\Servers\Domains\Money\{MoneyDisplay, StripeGateway};
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Credit,Invoice};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
/** Local gateway observations plus Domains' outside-gateway credit evidence. No money or service writes. */
final class ReceiptReversals
{
    public static function forInvoice(Invoice $seen): array
    {
        $invoice=Invoice::findOrFail($seen->id);$credits=[];if($invoice->currency_code!=='USD'){return [];}
        $ops=Operation::where('invoice_id',$invoice->id)->with('item')
            ->whereHas('domain',fn($q)=>$q->where('user_id',$invoice->user_id)->whereHas('service',fn($q)=>$q->where('user_id',$invoice->user_id)))
            ->orderBy('id')->limit(251)->get();
        if($ops->isEmpty()){return [];}
        if($ops->count()>250){throw new \DomainException('Invoice domain history needs review.');}
        $money=\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project($invoice);
        foreach($ops as $op){
            foreach(ReceiptReturns::creditShares($op,$money,false) as $id=>$shares){$credits[$id]=($credits[$id]??0)+array_sum($shares);}
        }
        $balance=PricingRule::minor((string)(Credit::where('user_id',$invoice->user_id)->where('currency_code',$invoice->currency_code)->value('amount')??'0.00'));
        $result=[];$observed=[];
        foreach($invoice->transactions()->where('status',InvoiceTransactionStatus::Succeeded)->with('gateway')->orderBy('id')->get() as $payment){
            if(PricingRule::minor($payment->amount)<=0||!is_string($payment->transaction_id)||$payment->transaction_id===''
                ||!StripeGateway::known($payment->gateway)){continue;}
            foreach(StripeGateway::checked($payment->gateway)->reversals($invoice,$payment->transaction_id) as $r){
                if(($r['invoice_id']??null)!==(int)$invoice->id||($r['user_id']??null)!==(int)$invoice->user_id
                    ||($r['payment_intent_id']??null)!==$payment->transaction_id||strtoupper($r['currency']??'')!==$invoice->currency_code){
                    throw new \DomainException('Receipt reversal identity changed. Check the invoice payment.');
                }
                $key=json_encode([$payment->gateway_id,$payment->transaction_id,$r['kind'],$r['id']],JSON_THROW_ON_ERROR);
                if(isset($observed[$key])){continue;}$observed[$key]=true;
                $receipt=$money['receipts'][$payment->id];
                $actual=match([$r['kind'],$r['status']]){
                    ['refund','refunded']=>$receipt['confirmedRefunds']['refund:'.$r['id']]??null,
                    ['dispute','lost']=>$receipt['disputeLosses']['stripe:dispute:'.$r['id']]['amount_minor']??null,
                    default=>null,
                };
                $result[]=[...$r,'actual_minor'=>$actual,'domains_credited_minor'=>$credits[$payment->id]??0,'domains_unattributed_minor'=>0,'credit_balance_minor'=>$balance];
            }
        }
        return $result;
    }
    /** Staff's existing Credit row, using current observations rather than an old inbox notice. */
    public static function summary(Operation $op, ?array $rows=null): ?string
    {
        $invoice=$op->invoice_id?Invoice::find($op->invoice_id):null;if(!$invoice){return null;}
        $lines=[];$money=fn(int $minor)=>MoneyDisplay::charge($minor);
        foreach($rows??self::forInvoice($invoice) as $r){
            $line=ucfirst($r['kind']).' '.$r['status'].': Domains credit '.$money($r['domains_credited_minor']);
            if($r['domains_unattributed_minor']>0){$line.='; invoice credit without a receipt split '.$money($r['domains_unattributed_minor']);}
            if($r['credited_minor']>0){$line.='; gateway credit '.$money($r['credited_minor']);}
            $line.='; account balance '.$money($r['credit_balance_minor']).'.';
            if($r['needs_review']){$line.=$r['kind']==='dispute'&&$r['status']==='open'?' Submit evidence in Stripe before the deadline.':' Check the invoice and credit history before making an adjustment.';}
            $lines[]=$line;
        }
        return $lines?implode(' ',$lines):null;
    }
}
