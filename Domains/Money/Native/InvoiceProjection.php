<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Native;

use App\Enums\InvoiceTransactionStatus;
use App\Models\{Invoice, InvoiceTransaction, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\InvoiceBalance;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{AccountMoneyHolds, DisputeRecoveries};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, StripeGateway};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts;

/** Read the same invoice, gateway and operation evidence for display and locked decisions.
 * Unreconciled losses hold the projection. Only the locked writer can recover credit. */
final class InvoiceProjection
{
    public static function waiverNote(Operation $op,Invoice $invoice): ?int
    {
        if($op->waiver_note_id===null){return null;}
        $note=$invoice->adjustmentNotes->firstWhere('id',$op->waiver_note_id);
        if(!$note||$note->type!=='credit'||$note->status!==\App\Enums\AdjustmentNoteStatus::Active
            ||PricingRule::minor($note->amount)>=0||$note->description!=='Waived domain line #'.$op->invoice_item_id){
            throw new OperationRefused(OperationFailure::PaymentReview,'The credit note changed. Review the invoice and retained credit note before retrying.');
        }
        return (int)$note->id;
    }

    public static function ownerHeld(int $userId): bool
    { $owner=User::find($userId); return $owner!==null&&AccountMoneyHolds::open($owner)!==[]; }

    public static function lineAmounts(Invoice $invoice, iterable $peers, int $cashNotes): array
    {
        $closedLineShares = [];
        $unwaived = 0;
        foreach ($peers as $op) {
            $noteId = self::waiverNote($op, $invoice);
            $policy = $op->policy ?? [];
            $retained = array_key_exists(InvoiceMoney::CLOSED_LINE_ENTITLEMENT, $policy);
            if ($noteId === null && !$retained) { continue; }
            if (isset($closedLineShares[$op->invoice_item_id])) {
                throw new OperationRefused(OperationFailure::PaymentReview, 'The domain line already has a credit note. Review the earlier request before returning payment.');
            }
            $waiver = $noteId === null ? 0 : -PricingRule::minor($invoice->adjustmentNotes->firstWhere('id', $noteId)->amount);
            $share = $retained ? $policy[InvoiceMoney::CLOSED_LINE_ENTITLEMENT] : $waiver;
            if (!is_int($share) || $share < $waiver) { throw InvoiceBalance::unbound(); }
            $closedLineShares[$op->invoice_item_id] = $share;
            $unwaived += $share - $waiver;
        }
        $lineBasis = max(0, PricingRule::minor($invoice->total) + $cashNotes - $unwaived);
        $lineShares = InvoiceMoney::lineShares($invoice, $lineBasis, array_keys($closedLineShares));
        return compact('lineBasis', 'lineShares', 'closedLineShares');
    }

    public static function cashNotes(array $facts): int
    {
        return array_sum(array_map(fn ($fact) => $fact['cash_notes_minor'], $facts));
    }

    /** Read note amounts before posting a waiver or copying retained invoice charges. */
    public static function lockedCashNotes(Invoice $invoice, iterable $transactions): int
    {
        if ($invoice->adjustmentNotes->where('type', 'credit')->isEmpty()) { return 0; }
        foreach ($transactions as $row) {
            if ($row->status === InvoiceTransactionStatus::Succeeded && StripeGateway::known($row->gateway)) {
                $posting = StripeGateway::checked($row->gateway)->facts($invoice, true);
                if ($posting['invalid'] || !$posting['authoritative']) { throw InvoiceBalance::unbound(); }
                return self::cashNotes($posting['receipts']);
            }
        }
        return 0;
    }
    public static function lockedRecord(array $l,int $invoiceId,iterable $peers,?bool $ownerHold=null): array
    {
        if(DB::transactionLevel()<1||($l['advisory']??true)){throw new \LogicException('Money reads require holding locks.');}
        InvoiceScope::cover($l,$invoiceId);
        $invoice=$l['invoices']->firstWhere('id',$invoiceId);
        $invoice->setRelation('items',$l['items']->where('invoice_id',$invoiceId));
        if(!$invoice->relationLoaded('adjustmentNotes')||$invoice->wasChanged('status')&&$invoice->status===Invoice::STATUS_CANCELLED){$invoice->setRelation('adjustmentNotes',$invoice->adjustmentNotes()->orderBy('id')->lockForUpdate()->get());}
        return self::readRecord($invoice,$l['transactions']->where('invoice_id',$invoiceId),$peers,$ownerHold??AccountMoneyHolds::open($l['user'])!==[],locked:true,context:$l['money']??null);
    }
    /** Display and attention only by default. No recovery or payout authority. Locked ledger reads require the writer transaction. */
    public static function project(int|Invoice $invoiceId,?iterable $rows=null,?iterable $peers=null,?bool $ownerHold=null,bool $locked=false): array
    {
        $invoice=$invoiceId instanceof Invoice?$invoiceId:Invoice::findOrFail($invoiceId);
        $rows??=\App\Models\InvoiceTransaction::with('gateway')->where('invoice_id',$invoice->id)->orderBy('id')->get();
        $peers??=self::peers([(int)$invoice->id]);
        return self::readRecord($invoice,$rows,$peers,$ownerHold??self::ownerHeld((int)$invoice->user_id),locked:$locked);
    }
    /** Bounded peer reads shared by display batches and advisory replacement proofs. */
    public static function peers(array $invoiceIds): \Illuminate\Support\Collection
    {
        $peers=collect();
        Operation::whereIn('invoice_id',$invoiceIds)->chunkById(100,function($rows)use(&$peers):void{$peers=$peers->concat($rows);});
        return $peers;
    }
    /** Reuse one invoice/payment/peer batch. Unreadable invoices stay unknown without hiding the other invoices. */
    public static function projectBatch(iterable $invoices,iterable $rows,iterable $peers): array
    {
        $invoices=collect($invoices);if($invoices->isEmpty()){return [];}
        (new \Illuminate\Database\Eloquent\Collection($invoices->all()))->loadMissing(['items','adjustmentNotes']);
        $rows=collect($rows)->groupBy('invoice_id');$peers=collect($peers)->groupBy('invoice_id');
        $decisionRows=OperationAttempts::moneyDecisionRows($peers->flatten(1)->pluck('id')->all())->groupBy('operation_id');
        $out=[];$invoiceGateways=StripeGateway::discover();$receipts=null;$held=[];
        // Dispute holds come only from the AE gateway, so without one there is no owner to read.
        $users=$invoiceGateways?User::whereIn('id',$invoices->pluck('user_id')->unique())->get()->keyBy('id'):collect();
        if(!$invoiceGateways){try{$receipts=StripeGateway::receiptReader();}catch(\DomainException $refused){$receipts=fn()=>throw $refused;}}
        foreach($invoices as $invoice){
            $owned=$peers->get($invoice->id,collect());
            try{
                $decisions=$owned->flatMap(fn($op)=>$decisionRows->get($op->id,collect()))->map(OperationAttempts::decodeMoneyDecision(...))->all();
                $held[$invoice->user_id]??=($owner=$users->get($invoice->user_id))!==null&&AccountMoneyHolds::open($owner)!==[];
                $out[$invoice->id]=self::readRecord($invoice,$rows->get($invoice->id,collect()),$owned,$held[$invoice->user_id],invoiceGateways:$invoiceGateways,receipts:$receipts,
                decisions:$decisions);}
            catch(\Throwable){$out[$invoice->id]=null;}
        }
        return $out;
    }
    private static function readRecord($invoice,iterable $transactions,iterable $peers,bool $ownerHold,bool $locked=false,?array $invoiceGateways=null,?MoneyLockContext $context=null,?\Closure $receipts=null,?array $decisions=null): array
    {
        if(!$invoice){throw new OperationRefused(OperationFailure::PaymentReview,'Invoice missing. Find the original invoice before retrying.');}
        $rows = []; $ledger = []; $facts = []; $gateways = []; $gatewayHold=false;
        foreach ($transactions as $row) {
            $gateway = $row->gateway;
            $known = StripeGateway::known($gateway);
            $rows[] = ['id'=>(int)$row->id, 'amount'=>(string)$row->amount, 'status'=>$row->status->value,
                'gateway_id'=>(int)$row->gateway_id, 'transaction_id'=>$row->transaction_id, 'cardOk'=>$known,
                'refunded_amount'=>(string)($row->refunded_amount ?? '0.00'), 'creditTransfer'=>(bool)$row->is_credit_transaction, 'at'=>$row->created_at?->getTimestamp()];
            if (!$known || isset($gateways[$gateway->id])) { continue; }
            $gateways[$gateway->id] = $gateway;
        }
        // Prefer the posted AE gateway when present; its ledger already covers the whole invoice.
        if (!$gateways) { $gateways=$invoiceGateways??$context?->receiptGateways(StripeGateway::discover(...))??StripeGateway::discover(); }
        if (!$gateways && ($receipts??StripeGateway::receipts(...))($invoice,$locked)) { throw InvoiceBalance::unbound(); }
        foreach (array_slice($gateways,0,1) as $gateway) {
            if($locked&&DB::transactionLevel()<1){throw new \LogicException('Money reads require holding locks.');}
            $owner=StripeGateway::checked($gateway);
            $posting=$owner->facts($invoice,$locked);
            if (($posting['invalid']??true) || ($locked && !($posting['authoritative']??false))) {
                throw new OperationRefused(OperationFailure::PaymentReview,'Payment return evidence is invalid or not current. Reconcile the invoice payments before retrying.');
            }
            $gatewayHold=(bool)$posting['hold'];
            foreach ($posting['receipts'] as $intent=>$fact) {
                $id=$fact['receipt_id']??null;
                if (!$id || isset($facts[$id]) || ($fact['invalid']??true)) { throw InvoiceBalance::unbound(); }
                $facts[$id]=[...$fact,'intent'=>$intent];
            }
            $source=$owner->ledger($invoice,$locked);
            if(!is_iterable($source)){throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records could not be read. Restore the gateway and reconcile the invoice.');}
            foreach ($source as $entry) {
                $entry = (array)$entry;
                if ((int)($entry['invoice_id'] ?? 0) !== (int)$invoice->id || (int)($entry['user_id'] ?? 0) !== (int)$invoice->user_id
                    || strtoupper($entry['currency'] ?? '') !== $invoice->currency_code) { throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records changed. Reconcile the invoice with the gateway before retrying.'); }
                $payment=collect($rows)->first(fn($row)=>isset($facts[$row['id']]) && $facts[$row['id']]['intent']===$entry['payment_intent_id']);
                if (!$payment) { throw InvoiceBalance::unbound(); }
                $ledger[] = [...$entry, 'gateway_id'=>$payment['gateway_id'], ...self::billPaid($owner,$invoice,$entry)];
            }
        }
        $lines = self::lineAmounts($invoice, $peers, self::cashNotes($facts));
        $owners=collect($peers)->map(fn($op):array=>['id'=>(int)$op->id,'return_to'=>$op->return_to])->all();
        $decisions??=OperationAttempts::moneyDecisions(array_column($owners,'id'));
        $record=InvoiceBalance::record($rows,$owners,$ledger,$ownerHold,PricingRule::minor($invoice->total),$invoice->status===Invoice::STATUS_CANCELLED,$facts,$gatewayHold,$decisions,self::externalRecovery($invoice,$decisions),$lines);
        $unreconciledLoss=false;
        foreach($ledger as $entry){
            if(($id=DisputeRecoveries::dispute($entry))===null){continue;}
            foreach($record['receipts'] as $pid=>$r){
                if($r['receipt']!==$entry['payment_intent_id']||$r['gateway_id']!==$entry['gateway_id']){continue;}
                [$owed,$recorded]=DisputeRecoveries::obligation($record,$id,(int)$pid,$r,(int)$entry['amount_minor']);
                if($owed>$recorded){
                    $unreconciledLoss=true;
                }
            }
        }
        if($unreconciledLoss){$record['hold']=true;$record['settled']=false;$record['held']=$record['returnable']=0;}
        return [...$record,
            'attentionFingerprint'=>hash('sha256',json_encode([$rows,$owners,$decisions,$ledger,$facts,$record['T']],JSON_THROW_ON_ERROR))];
    }

    /** What the customer paid on a lost dispute's separate bill, less what the card gateway returned from it.
     * @return array{bill_paid_minor?:int} */
    private static function billPaid(StripeGateway $owner,Invoice $invoice,array $entry): array
    {
        $id=(int)($entry['bill_invoice_id']??0);
        if($id===0||$id===(int)$invoice->id||DisputeRecoveries::dispute($entry)===null){return [];}
        $bill=Invoice::where('user_id',$invoice->user_id)->where('currency_code',$invoice->currency_code)->where('status',Invoice::STATUS_PAID)->find($id);
        $facts=$bill?$owner->facts($bill,false):['invalid'=>true];
        if($facts['invalid']){return [];}
        $receipts=$facts['receipts'];$paid=min((int)$entry['amount_minor'],PricingRule::minor($bill->total)+self::cashNotes($receipts));
        $paid-=array_sum(array_column($receipts,'actual'))+array_sum(array_column($receipts,'reservation'));
        return $paid>0?['bill_paid_minor'=>$paid]:[];
    }

    /** A recovered share may be a real credit payment on another invoice. Verify its retained native row, never
     * count it as a second payment on the original invoice. Older same-invoice recovery rows need no extra read. */
    private static function externalRecovery(Invoice $invoice,array $decisions): array
    {
        $expected=array_filter($decisions,fn($d)=>isset($d['credit_key'],$d['bill_invoice_id'])&&(int)$d['bill_invoice_id']!==(int)$invoice->id);
        if(!$expected){return [];}
        $restorations=array_map(fn($id)=>'ae-win-'.$id,array_unique(array_column($expected,'bill_invoice_id')));
        $rows=InvoiceTransaction::with(['invoice','gateway'])->whereIn('transaction_id',[...array_column($expected,'credit_key'),...$restorations])->get()->groupBy('transaction_id');
        $result=$bills=[];
        foreach($expected as $d){
            $key=$d['credit_key'];$matches=$rows->get($key,collect());$row=$matches->first();
            if($matches->count()!==1||isset($result[$key])||(int)$row->invoice_id!==(int)$d['bill_invoice_id']
                ||(int)$row->invoice?->user_id!==(int)$invoice->user_id||$row->invoice?->currency_code!==$invoice->currency_code
                ||$row->status!==InvoiceTransactionStatus::Succeeded||!$row->is_credit_transaction||$row->gateway_id!==null
                ||PricingRule::minor($row->amount)<=0||PricingRule::minor($row->refunded_amount??'0.00')!==0){throw InvoiceBalance::unbound();}
            $result[$key]=['minor'=>PricingRule::minor($row->amount),'at'=>$row->created_at?->getTimestamp()];
            $bills[$row->invoice_id][$key]=$result[$key]['minor'];
        }
        // One win restores all credit on the bill, including any paid directly by the customer.
        foreach($bills as $bill=>$shares){
            $matches=$rows->get('ae-win-'.$bill);
            if(!$matches){continue;}
            $row=$matches->first();
            if($matches->count()!==1||(int)$row->invoice_id!==$bill||$row->status!==InvoiceTransactionStatus::Succeeded
                ||!$row->is_credit_transaction||!StripeGateway::known($row->gateway)||PricingRule::minor($row->refunded_amount??'0.00')!==0
                ||-PricingRule::minor($row->amount)<array_sum($shares)){throw InvoiceBalance::unbound();}
            foreach($shares as $key=>$minor){$result[$key]['restored']=true;}
        }
        return $result;
    }
}
