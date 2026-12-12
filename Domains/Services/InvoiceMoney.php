<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, OperationEvent, OperationWriter};
use Paymenter\Extensions\Servers\Domains\Money\{Native\InvoiceScope, Native\MoneyLockContext, StripeGateway};
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Invoice, InvoiceTransaction, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\DisputeRecoveries;

/** Signed invoice amounts, derived from retained evidence. Locked loads recover newly observed lost credit; display reads use project().
 * settled is invoice-wide: a kept peer can retain money after an operation's return finishes.
 * Operation returns keep their own completion checks; returnBlocked only vetoes completion on unsafe invoice evidence. */
final class InvoiceMoney
{
    public const OWNER_CHANGED = 'Invoice owner changed. Review the original invoice before retrying.';
    public const MOVING = [InvoiceTransactionStatus::Succeeded, InvoiceTransactionStatus::Processing];

    public static function net(InvoiceTransaction $row): int
    {
        $amount=PricingRule::minor($row->amount);$refund=PricingRule::minor($row->refunded_amount??'0.00');
        if ($refund<0 || $refund>max(0,$amount)) { throw new OperationRefused(OperationFailure::PaymentReview,'Invalid refund amount. Check the original payment before retrying.'); }
        return $amount-$refund;
    }

    /** The native key of a Domains account credit movement, in plain text: operation, cause ('refund', 'late:N', 'void:...'
     * or 'recovery:...'), the Credit row and each payment's share. The money record reads every movement back from it. */
    public static function creditKey(int $op,string $increment,int $credit,array $split): string
    {
        ksort($split,SORT_NUMERIC);
        $key='domains-credit:'.$op.':'.$increment.':'.$credit.':'.implode(',',array_map(fn($id,$minor)=>$id.'.'.$minor,array_keys($split),$split));
        if(strlen($key)>255){throw new OperationRefused(OperationFailure::PaymentReview,'This credit movement names too many payments. Review the invoice before retrying.');}
        return $key;
    }
    /** [operation, cause, Credit id, payment id => minor] of a key creditKey() wrote; null for any other text. */
    public static function creditParts(string $key): ?array
    {
        if(!preg_match('/^domains-credit:(\d+):(refund|late:\d+|void:[0-9a-f]{64}|recovery:[0-9a-f]{64}):(\d+):(\d+\.\d+(?:,\d+\.\d+)*)$/D',$key,$m)){return null;}
        $split=[];foreach(explode(',',$m[4]) as $share){[$id,$minor]=explode('.',$share);$split[(int)$id]=(int)$minor;}
        return min([(int)$m[1],(int)$m[3],...$split])>0&&self::creditKey((int)$m[1],$m[2],(int)$m[3],$split)===$key?[(int)$m[1],$m[2],(int)$m[3],$split]:null;
    }

    /** Live refusal owns one note, never the native cancellation note. The payment return is a separate decision. */
    public static function waive(Operation $op, array $l): void
    {
        InvoiceScope::cover($l,(int)$op->invoice_id);
        $invoice = $l['invoices']->firstWhere('id',$op->invoice_id);
        $invoice->setRelation('items',$l['items']->where('invoice_id',$invoice->id));
        if(!$invoice->relationLoaded('adjustmentNotes')||$invoice->wasChanged('status')&&$invoice->status===Invoice::STATUS_CANCELLED){$invoice->setRelation('adjustmentNotes',$invoice->adjustmentNotes()->orderBy('id')->lockForUpdate()->get());}
        if ($invoice->status === Invoice::STATUS_CANCELLED) { self::requireDebt(self::debt(PricingRule::minor($invoice->total),true)); return; }
        if (DB::transactionLevel() < 1 || ($l['advisory']??true) || $op->state !== 'rejected' || !$l['operations']->contains(fn($row)=>$row===$op)) {
            throw new OperationRefused(OperationFailure::PaymentReview,'No retained closure for this line. Close the request before waiving the debt.');
        }
        if (self::waiverNote($op,$invoice)!==null) { return; }
        $waivers=[];
        foreach(Operation::where('invoice_id',$invoice->id)->where('id','!=',$op->id)->orderBy('id')->lockForUpdate()->get() as $peer){
            if(($id=self::waiverNote($peer,$invoice))===null){continue;}
            if($peer->invoice_item_id===$op->invoice_item_id||isset($waivers[$id])){throw new OperationRefused(OperationFailure::PaymentReview,'The domain line already has a credit note. Review the earlier request before returning payment.');}
            $waivers[$id]=$peer->invoice_item_id;
        }
        $minor=self::lineShares($invoice,PricingRule::minor($invoice->total),$waivers)[$op->invoice_item_id]??0;
        if ($minor<=0 || PricingRule::minor($invoice->total) < $minor) {
            throw new OperationRefused(OperationFailure::PaymentReview,'The line debt cannot be waived. Review the invoice and adjustment notes before returning payment.');
        }
        $note = new \App\Models\AdjustmentNote(['invoice_id'=>$invoice->id,'type'=>'credit','amount'=>PricingRule::decimal(-$minor),
            'description'=>'Waived domain line #'.$op->invoice_item_id,'status'=>\App\Enums\AdjustmentNoteStatus::Active]);
        if (!$note->save()) { throw new OperationRefused(OperationFailure::PaymentReview,'Credit note was not recorded. Review the invoice and retry the closure.'); }
        Operations::apply($op, OperationEvent::Note, ['waiver_note_id'=>(int)$note->id]);
        $invoice->adjustmentNotes->push($note);
    }

    /** Allocate current debt over open positive lines; largest remainders first, then lower line id. */
    public static function lineShares(Invoice $invoice,int $debt,array $waived): array
    {
        $prices=$invoice->items->whereNotIn('id',$waived)->sortBy('id')->mapWithKeys(fn($row)=>[$row->id=>PricingRule::minor($row->price)*(int)$row->quantity])->filter(fn($minor)=>$minor>0)->all();
        $issued=array_sum($prices);$shares=$remainders=[];
        if($debt<0||(!$issued&&$debt!==0)){throw new OperationRefused(OperationFailure::PaymentReview,'The line debt cannot be allocated. Review the invoice and adjustment notes before retrying.');}
        foreach($prices as $id=>$price){
            $weighted=bcmul((string)$debt,(string)$price,0);
            $shares[$id]=(int)bcdiv($weighted,(string)$issued,0);
            $remainders[$id]=(int)bcmod($weighted,(string)$issued,0);
        }
        arsort($remainders,SORT_NUMERIC);
        foreach(array_slice(array_keys($remainders),0,$debt-array_sum($shares)) as $id){$shares[$id]++;}
        return $shares;
    }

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

    private static function debt(int $T,bool $cancelled): array
    { return ['T'=>$T,'invalidDebt'=>$T<0||($cancelled&&$T!==0)]; }
    /** Native evidence for retaining an unsent closure even if its receipt owner cannot be read. Not payout authority. */
    public static function nativeEvidence(Invoice $invoice,iterable $rows): array
    {
        $N=0;foreach($rows as $row){if($row->status===InvoiceTransactionStatus::Succeeded){$N+=self::net($row);}}
        return self::debt(PricingRule::minor($invoice->total),$invoice->status===Invoice::STATUS_CANCELLED)+['N'=>$N];
    }
    public static function requireDebt(array $record): void
    {
        if($record['invalidDebt']){throw new OperationRefused(OperationFailure::PaymentReview,'Invalid invoice debt. Review its lines and notes; correct a verified whole cancellation to zero before retrying.');}
    }
    public static function requireCoverage(array $record): void
    {
        self::requireDebt($record);
        if($record['T']<=0||self::held($record)<$record['T']){
            throw new OperationRefused(OperationFailure::PaymentReview,'Kept invoice debt is not fully funded or money is on hold. Review the payments, pending returns and holds before retrying.');
        }
    }

    public static function status(?int $id, ?int $owner = null): ?string
    { return Invoice::whereKey($id)->when($owner !== null, fn ($q) => $q->where('user_id',$owner))->value('status'); }

    public static function postings(?int $id): \Illuminate\Database\Eloquent\Builder
    { return InvoiceTransaction::where('invoice_id',$id); }

    public static function succeeded(?int $id): bool
    { return self::postings($id)->where('status',InvoiceTransactionStatus::Succeeded)->exists(); }

    public static function moving(?int $id): bool
    { return self::postings($id)->whereIn('status',self::MOVING)->exists(); }

    public static function movingInvoices(\Illuminate\Support\Collection $rows): array
    { return $rows->whereInStrict('status',self::MOVING)->pluck('invoice_id')->map(fn ($id) => (int)$id)->unique()->values()->all(); }

    public static function latestAttempts(\Illuminate\Support\Collection $rows): array
    { return $rows->sortBy('id')->keyBy('invoice_id')->pluck('status','invoice_id')->all(); }

    /** HoldingLocks must already own the user, credit, invoice and native transaction rows. */
    public static function load(array $l, int $invoiceId, ?\Illuminate\Support\Collection &$peers=null): array
    {
        if (DB::transactionLevel() < 1 || ($l['advisory'] ?? true)) { throw new \LogicException('Money reads require holding locks.'); }
        InvoiceScope::cover($l, $invoiceId);
        $invoice = $l['invoices']->firstWhere('id', $invoiceId);
        if (!$invoice || (int)$invoice->user_id !== (int)$l['user']->id) { throw new OperationRefused(OperationFailure::PaymentReview,self::OWNER_CHANGED); }
        $peers = Operation::where('invoice_id', $invoiceId)->orderBy('id')->lockForUpdate()->get();
        $record = self::lockedRecord($l, $invoiceId, $peers);
        foreach ($record['ledger'] as $entry) {
            $id = DisputeRecoveries::dispute($entry);
            if ($id === null) { continue; }
            foreach ($record['receipts'] as $pid => $r) {
                if ($r['receipt'] !== $entry['payment_intent_id'] || $r['gateway_id'] !== $entry['gateway_id']) { continue; }
                // Recover unused returned credit even before discovery; later returns can raise what is owed.
                [$owed, $recorded] = DisputeRecoveries::obligation($record, $id, (int)$pid, $r, (int)$entry['amount_minor']);
                if ($owed > $recorded || !DB::table('domains_obligation_alerts')->where('alert_key',DisputeRecoveries::key('dispute_recovery',$id))->lockForUpdate()->first(['id'])) {
                    DisputeRecoveries::locked($l,$invoiceId,$entry,app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now(),$record);
                    $record=self::lockedRecord($l,$invoiceId,$peers);
                }
            }
        }
        return $record;
    }
    public static function ownerHeld(int $userId): bool
    { $owner=User::find($userId); return $owner!==null&&AccountMoneyHolds::open($owner)!==[]; }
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
        $decisions=collect(OperationAttempts::moneyDecisions($peers->flatten(1)->pluck('id')->all()))->groupBy('operation_id');
        $out=[];$invoiceGateways=StripeGateway::discover();$receipts=null;$held=[];
        // Dispute holds come only from the AE gateway, so without one there is no owner to read.
        $users=$invoiceGateways?User::whereIn('id',$invoices->pluck('user_id')->unique())->get()->keyBy('id'):collect();
        if(!$invoiceGateways){try{$receipts=StripeGateway::receiptReader();}catch(\DomainException $refused){$receipts=fn()=>throw $refused;}}
        foreach($invoices as $invoice){
            $owned=$peers->get($invoice->id,collect());
            try{$held[$invoice->user_id]??=($owner=$users->get($invoice->user_id))!==null&&AccountMoneyHolds::open($owner)!==[];
                $out[$invoice->id]=self::readRecord($invoice,$rows->get($invoice->id,collect()),$owned,$held[$invoice->user_id],invoiceGateways:$invoiceGateways,receipts:$receipts,
                decisions:$owned->flatMap(fn($op)=>$decisions->get($op->id,collect()))->all());}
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
        if (!$gateways && ($receipts??StripeGateway::receipts(...))($invoice,$locked)) { throw self::unbound(); }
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
                if (!$id || isset($facts[$id]) || ($fact['invalid']??true)) { throw self::unbound(); }
                $facts[$id]=[...$fact,'intent'=>$intent];
            }
            $source=$owner->ledger($invoice,$locked);
            if(!is_iterable($source)){throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records could not be read. Restore the gateway and reconcile the invoice.');}
            foreach ($source as $entry) {
                $entry = (array)$entry;
                if ((int)($entry['invoice_id'] ?? 0) !== (int)$invoice->id || (int)($entry['user_id'] ?? 0) !== (int)$invoice->user_id
                    || strtoupper($entry['currency'] ?? '') !== $invoice->currency_code) { throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records changed. Reconcile the invoice with the gateway before retrying.'); }
                $payment=collect($rows)->first(fn($row)=>isset($facts[$row['id']]) && $facts[$row['id']]['intent']===$entry['payment_intent_id']);
                if (!$payment) { throw self::unbound(); }
                $ledger[] = [...$entry, 'gateway_id'=>$payment['gateway_id']];
            }
        }
        foreach($peers as $op){self::waiverNote($op,$invoice);}
        $owners=collect($peers)->map(fn($op):array=>['id'=>(int)$op->id,'return_to'=>$op->return_to])->all();
        $decisions??=OperationAttempts::moneyDecisions(array_column($owners,'id'));
        $record=self::record($rows,$owners,$ledger,$ownerHold,PricingRule::minor($invoice->total),$invoice->status===Invoice::STATUS_CANCELLED,$facts,$gatewayHold,$decisions,self::externalRecovery($invoice,$decisions));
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

    /** A recovered share may be a real credit payment on another invoice. Verify its retained native row, never
     * count it as a second payment on the original invoice. Older same-invoice recovery rows need no extra read. */
    private static function externalRecovery(Invoice $invoice,array $decisions): array
    {
        $expected=array_filter($decisions,fn($d)=>isset($d['credit_key'],$d['bill_invoice_id'])&&(int)$d['bill_invoice_id']!==(int)$invoice->id);
        if(!$expected){return [];}
        $rows=InvoiceTransaction::with('invoice')->whereIn('transaction_id',array_column($expected,'credit_key'))->get()->groupBy('transaction_id');
        $result=[];
        foreach($expected as $d){
            $key=$d['credit_key'];$matches=$rows->get($key,collect());$row=$matches->first();
            if($matches->count()!==1||isset($result[$key])||(int)$row->invoice_id!==(int)$d['bill_invoice_id']
                ||(int)$row->invoice?->user_id!==(int)$invoice->user_id||$row->invoice?->currency_code!==$invoice->currency_code
                ||$row->status!==InvoiceTransactionStatus::Succeeded||!$row->is_credit_transaction||$row->gateway_id!==null
                ||PricingRule::minor($row->amount)<=0||PricingRule::minor($row->refunded_amount??'0.00')!==0){throw self::unbound();}
            $result[$key]=['minor'=>PricingRule::minor($row->amount),'at'=>$row->created_at?->getTimestamp()];
        }
        return $result;
    }

    /** First ledger row matching the receipt identity and the caller's chosen allocation key. */
    public static function ledgerAllocation(array $money, array $receipt, mixed $key): ?array
    {
        return collect($money['ledger'])->first(fn ($entry) => $entry['gateway_id'] === $receipt['gateway_id']
            && $entry['payment_intent_id'] === $receipt['receipt'] && $entry['allocation_key'] === $key);
    }

    private static function unbound(): \DomainException
    { return new OperationRefused(OperationFailure::PaymentReview,'Payment records do not match their original transactions. Reconcile the invoice with the payment gateway before retrying.'); }

    /** Native signed rows, retained local plans and the payment owner's verified posting facts. No queries or I/O. */
    public static function record(iterable $rows, iterable $peers, array $ledger, bool $ownerHold = false,int $T=0,bool $cancelled=false,array $facts=[],bool $gatewayHold=false,array $decisions=[],array $externalRecovery=[]): array
    {
        $rows = [...$rows]; $peers = [...$peers];
        $receipts = []; $negative = []; $pending = false; $used = []; $U = 0; $N = 0; $local = $externalRecovery;
        foreach ($rows as $row) {
            if ($row['status'] === 'processing') { $pending = true; }
            if ($row['status'] !== 'succeeded') { continue; }
            $minor = PricingRule::minor($row['amount']);
            $refunded = PricingRule::minor($row['refunded_amount'] ?? '0.00');
            if ($refunded<0 || $refunded>max(0,$minor)) { throw new OperationRefused(OperationFailure::PaymentReview,'Invalid refund amount. Review the original payment before retrying.'); }
            $N += $minor - $refunded;
            if (str_starts_with($row['transaction_id'] ?? '', 'domains-credit:')) {
                if (!($row['creditTransfer']??false) || isset($local[$row['transaction_id']]) || $refunded!==0 || $row['gateway_id']!==0) { throw new OperationRefused(OperationFailure::PaymentReview,'Duplicate or refunded credit transfer. Review the invoice payment history.'); }
                $local[$row['transaction_id']] = ['minor'=>$minor,'at'=>$row['at']??null]; continue;
            }
            if ($minor <= 0) { if ($minor < 0 || $row['cardOk']) { $negative[$row['id']] = $row; } continue; }
            $fact=$facts[$row['id']]??null;
            if ($row['cardOk'] && (!$fact || $fact['gross']!==$minor || $fact['intent']!==$row['transaction_id']
                || $fact['refunded']!==$refunded || $fact['invalid'])) { throw self::unbound(); }
            if (!$row['cardOk'] && $fact) { throw self::unbound(); }
            $receipts[$row['id']] = ['gross'=>$minor, 'knownCard'=>(bool)$row['cardOk'],
                'refundable_minor'=>$fact['refundable_minor']??null, 'refund_refusal'=>$fact['refund_refusal']??null, 'completed'=>0, 'reserved'=>0, 'credit'=>0, 'external'=>0,
                'recovered'=>0, 'hold'=>$fact['hold']??false, 'review'=>false, 'cashRefunded'=>$refunded, 'gatewayCredit'=>$fact['credit']??0, 'disputeLosses'=>$fact['dispute_losses']??[], 'cardOk'=>(bool)($row['cardOk'] ?? false), 'gateway_id'=>$row['gateway_id'], 'receipt'=>$row['transaction_id']];
        }
        ksort($receipts, SORT_NUMERIC);
        $identity = static fn($gateway, $receipt, $key): string => json_encode([$gateway, $receipt, $key], JSON_THROW_ON_ERROR);
        $entries = [];
        foreach ($ledger as $entry) {
            if (!isset($entry['gateway_id'], $entry['payment_intent_id'], $entry['allocation_key'], $entry['state'], $entry['amount_minor'])
                || !ctype_digit((string)$entry['amount_minor'])) { throw new OperationRefused(OperationFailure::PaymentReview,'Payment return record is invalid. Reconcile the invoice with the gateway.'); }
            $observation = str_starts_with($entry['allocation_key'], 'stripe:');
            $states = $observation ? ['open','inquiry','warning','won','lost','cleared','refunded','failed'] : ['reserved','pending','review','refunded','credited','void'];
            if (!in_array($entry['state'], $states, true) || $observation && !preg_match('/^stripe:(refund|dispute):.+$/D', $entry['allocation_key'])) { throw new OperationRefused(OperationFailure::PaymentReview,'Payment return status is invalid. Reconcile the invoice with the gateway.'); }
            if ($entry['state'] === 'void' && ($entry['allocation_key'] === 'excess' || isset($entry['sent_at']) || isset($entry['refund_id']) || !empty($entry['recheck']))) { throw new OperationRefused(OperationFailure::PaymentReview,'Cancelled payment return is inconsistent. Review the original payment before retrying.'); }
            $key = $identity($entry['gateway_id'], $entry['payment_intent_id'], $entry['allocation_key']);
            if (isset($entries[$key]) && $entries[$key] !== $entry) { throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records conflict. Reconcile the original payment before retrying.'); }
            $entries[$key] = $entry;
        }
        [$returns,$released,$assessments,$staffRefunds]=self::owned($local,$receipts,$entries,$peers,$decisions);
        // AE validates its own postings and exposure. Bind those facts to the exact native payment,
        // consuming each signed movement once; workflow rows only establish local entitlement and completion.
        foreach ($facts as $id=>$fact) {
            if (!isset($receipts[$id]) || !$receipts[$id]['knownCard']) { throw self::unbound(); }
            $r=&$receipts[$id];
            foreach ($fact['movements'] as $key=>[$minor,$credit]) {
                $matches=array_filter($negative,fn($row)=>$row['transaction_id']===$key && $row['cardOk']);
                if (count($matches)>1) { throw self::unbound(); }
                foreach ($matches as $nativeId=>$row) {
                    if (isset($used[$nativeId]) || PricingRule::minor($row['amount'])!==$minor || (bool)$row['creditTransfer']!==$credit) { throw self::unbound(); }
                    $used[$nativeId]=true;
                }
            }
            $r['reserved']=$fact['reservation'];
            $r['external']=$fact['refunded']+$fact['loss'];
            $r['completed']=$fact['credit'];
            unset($r);
        }
        $cashShares=[];
        foreach($facts as $id=>$fact){
            $remaining=$fact['refunded'];$confirmed=$fact['confirmed_refunds'];ksort($confirmed,SORT_STRING);
            foreach($confirmed as $key=>$minor){$cashShares[$id][$key]=min($remaining,$minor);$remaining-=$cashShares[$id][$key];}
            $receipts[$id]['confirmedRefunds']=$cashShares[$id]??[];
        }
        foreach ($entries as $key=>&$entry) {
            $ids=array_keys(array_filter($receipts,fn($r)=>$r['gateway_id']===$entry['gateway_id'] && $r['receipt']===$entry['payment_intent_id']));
            if (count($ids)!==1 || !isset($facts[$id=$ids[0]])) { throw self::unbound(); }
            $r=&$receipts[$id];
            $state=$entry['state'];$entry['completed_minor']=0;
            if ($state==='refunded' && !str_starts_with($entry['allocation_key'],'stripe:')) {
                $refund='refund:'.($entry['refund_id']??'');
                if(($facts[$id]['confirmed_refunds'][$refund]??null)!==(int)$entry['amount_minor']||!isset($cashShares[$id][$refund])){throw self::unbound();}
                $cash=$entry['completed_minor']=$cashShares[$id][$refund];unset($cashShares[$id][$refund]);
                $r['completed']+=$cash;$r['external']-=$cash;
            } elseif ($state==='credited') {
                $credit=$facts[$id]['credit_allocations'][$entry['allocation_key']]??null;
                if(!$credit||$credit['amount_minor']!==(int)$entry['amount_minor']||$credit['credit_id']!==(int)($entry['credit_id']??0)||$credit['key']!==$entry['return_key']){throw self::unbound();}
                $entry['completed_minor']=$credit['amount_minor'];
            }
            // When the owner's return actually moved: Stripe's refund time, or its fallback credit's native row.
            $entry['completed_at']=match($state){'refunded'=>(int)($entry['provider_created_at']??$entry['updated_at']??0)?:null,
                'credited'=>collect($negative)->firstWhere('transaction_id',$entry['return_key']??null)['at']??null,default=>null};
            if (str_starts_with($entry['allocation_key'],'stripe:') && !($state==='refunded' && array_filter($entries,fn($other)=>!str_starts_with($other['allocation_key'],'stripe:') && $other['payment_intent_id']===$entry['payment_intent_id'] && $other['state']==='refunded' && ($other['refund_id']??null)===($entry['refund_id']??null)))) { $r['cardOk']=false; }
            $r['review']=$r['review']||$state==='review'||!empty($entry['recheck'])||str_starts_with($entry['allocation_key'],'stripe:dispute:')&&in_array($state,['open','inquiry','warning'],true);
            unset($r);
        }
        unset($entry);
        foreach ($receipts as $id=>&$r) {
            $r['net']=$r['gross']-($facts[$id]['actual']??$r['cashRefunded'])-$r['reserved']-$r['credit']+$r['recovered'];
        }
        unset($r);
        $F = 0;
        foreach ($negative as $id=>$row) {
            if (isset($used[$id])) { continue; }
            if ($row['cardOk'] || str_starts_with($row['transaction_id']??'','ae-loss-') || str_starts_with($row['transaction_id']??'','ae-return-')) { throw self::unbound(); }
            $F -= PricingRule::minor($row['amount']);
        }
        $deficit = $F; $positive = 0; $reserved = 0; $hold = $gatewayHold;
        foreach ($receipts as &$r) {
            $deficit += max(0, -$r['net']); $positive += max(0, $r['net']); $reserved += $r['reserved']; $hold = $hold || $r['hold'];
        }
        unset($r);
        $recoveredElsewhere=array_sum(array_column($externalRecovery,'minor'));
        $pool = $N + $recoveredElsewhere - $reserved;
        if ($pool !== $positive - $deficit) { throw new OperationRefused(OperationFailure::PaymentReview,'Invoice balance and payment shares differ. Reconcile the invoice payments before retrying.'); } $overdrawn = $pool < 0;
        $debt=self::debt($T,$cancelled);
        $held = ($overdrawn || $hold || $ownerHold || $debt['invalidDebt']) ? 0 : $pool;
        $returnable=$debt['invalidDebt']?0:max(0,$held-$T);
        $settled = $T===0 && !$debt['invalidDebt'] && $pool === 0 && $reserved === 0 && !$pending && !$hold && !$overdrawn;
        $fingerprint = hash('sha256', json_encode([$rows, $peers, $decisions, $entries, $facts, $T, $ownerHold], JSON_THROW_ON_ERROR));
        return $debt+['ledger'=>array_values($entries)]+compact('hold','receipts', 'N', 'U', 'F', 'pending', 'ownerHold', 'deficit', 'pool', 'recoveredElsewhere', 'overdrawn', 'held', 'returnable', 'settled', 'fingerprint', 'returns', 'released', 'assessments', 'staffRefunds');
    }
    /**
     * Each operation's returns, read from what moved: Domains credit rows (their keys name the operation, cause, Credit and
     * shares), AE allocations keyed to the operation, and the gateway's closed-invoice return of a receipt, which belongs only
     * to the request whose adoption record names it. Released void allocations and dispute assessments come from their decision rows.
     * Anything that does not tie back to an operation, a payment or a decision needs review. Adds Domains credit and
     * recovered credit to each receipt.
     * @return array{0:array<int,list<array>>,1:array<int,array<string,int>>,2:list<array>,3:array<string,array>} returns per operation (refund first,
     *   then late returns, then the closed-invoice return; 'at' is its Domains credit row's time), released {minor, credit_id,
     *   at: its decision's time} per operation and allocation key, dispute assessments, staff decisions keyed by allocation
     */
    private static function owned(array $local, array &$receipts, array $entries, array $peers, array $decisions): array
    {
        $disagree=static fn()=>new OperationRefused(OperationFailure::PaymentReview,'Payment return records do not agree. Review the invoice and credit history.');
        $to=array_column($peers,'return_to','id');ksort($to);$groups=$moved=$released=$assessments=$staffRefunds=[];
        foreach($local as $key=>['minor'=>$minor,'at'=>$at]){
            [$op,$increment,$credit,$split]=self::creditParts($key)??throw $disagree();
            $recovery=str_starts_with($increment,'recovery:');
            if(!array_key_exists($op,$to)||array_diff_key($split,$receipts)||array_sum($split)!==abs($minor)||($minor>0)!==$recovery){
                throw new OperationRefused(OperationFailure::PaymentReview,'Unmatched domain credit transfer. Reconcile the retained return history.');
            }
            foreach($split as $id=>$share){$receipts[$id][$recovery?'recovered':'credit']+=$share;}
            $moved[$op][$increment]=['credit'=>$credit,'split'=>$split,'at'=>$at,'key'=>$key];
        }
        $adopted=[];
        foreach($decisions as $d){
            if($d['kind']!==OperationWriter::CLOSED_ADOPTION){continue;}
            if(!preg_match('/^domains:closed:(\d+):receipt:([0-9a-f]{64})$/D',(string)($d['allocation']??''),$a)||(int)$a[1]!==$d['operation_id']||isset($adopted[$a[2]])){throw $disagree();}
            $adopted[$a[2]]=$a[0];
        }
        foreach($entries as $entry){
            $key=$entry['allocation_key'];$receipt=hash('sha256',(string)$entry['payment_intent_id']);
            if($excess=$key==='excess'){$key=$adopted[$receipt]??null;unset($adopted[$receipt]);}
            if($key===null||!preg_match('/^domains:(operation|closed):(\d+):(?:(refund|late:\d+):)?receipt:([0-9a-f]{64})$/D',$key,$m)){continue;}
            $ids=array_keys(array_filter($receipts,fn($r)=>$r['gateway_id']===$entry['gateway_id']&&$r['receipt']===$entry['payment_intent_id']));
            $op=(int)$m[2];$increment=$m[1]==='closed'?'closed':$m[3];
            if(count($ids)!==1||!array_key_exists($op,$to)||($m[1]==='closed')!==($m[3]==='')||!hash_equals($m[4],$receipt)){throw self::unbound();}
            if(isset($groups[$op][$increment]['allocations'][$key])){throw new OperationRefused(OperationFailure::PaymentReview,'A payment return is recorded twice. Review the retained payment records.');}
            $groups[$op][$increment]['allocations'][$key]=['transaction_id'=>$ids[0],'gateway_id'=>$entry['gateway_id'],'receipt'=>$entry['payment_intent_id'],'key'=>$key,
                'amount_minor'=>(int)$entry['amount_minor'],'state'=>$entry['state']]+($excess?['gateway_key'=>'excess']:[]);
        }
        if($adopted){throw $disagree();}
        foreach($decisions as $d){
            $op=$d['operation_id'];
            if($d['kind']===OperationWriter::CLOSED_ADOPTION){continue;}
            if($d['kind']===OperationWriter::STAFF_REFUND){
                $key=$d['key'];$receipt=$receipts[$d['payment']]??throw $disagree();
                $entry=self::ledgerAllocation(['ledger'=>$entries],$receipt,$key);
                if(!$entry||isset($staffRefunds[$key])||!$receipt['knownCard']||!array_key_exists($op,$to)
                    ||(int)$entry['amount_minor']!==array_sum($d['lines'])){throw $disagree();}
                $staffRefunds[$key]=$d+['void'=>$entry['state']==='void'];
                continue;
            }
            if($d['kind']===OperationWriter::VOID_RELEASE){
                $a=null;foreach($groups[$op]??[] as $g){$a??=$g['allocations'][$d['allocation']??'']??null;}
                $native=$moved[$op]['void:'.hash('sha256',(string)($d['allocation']??''))]??null;unset($moved[$op]['void:'.hash('sha256',(string)($d['allocation']??''))]);
                if(!$a||$a['state']!=='void'||!is_int($d['minor']??null)||$d['minor']<0||$d['minor']>$a['amount_minor']||isset($released[$op][$a['key']])
                    ||($native===null?$d['minor']!==0:$native['split']!==[$a['transaction_id']=>$d['minor']])){
                    throw new OperationRefused(OperationFailure::PaymentReview,'Cancelled payment return changed. Reconcile the return history before retrying.');
                }
                $released[$op][$a['key']]=['minor'=>$d['minor'],'credit_id'=>$native['credit']??null,'at'=>$d['recorded_at']??null];
            }else{
                $recovery='recovery:'.DisputeRecoveries::key((string)($d['increment']??''),(string)($d['dispute']??''));$native=$moved[$op][$recovery]??null;unset($moved[$op][$recovery]);
                if(!is_int($d['payment']??null)||!isset($receipts[$d['payment']])||!is_int($d['owed']??null)||!is_int($d['lost']??null)||($native!==null&&array_keys($native['split'])!==[$d['payment']])
                    ||(isset($d['credit_key'])&&($native['key']??null)!==$d['credit_key'])){
                    throw new OperationRefused(OperationFailure::PaymentReview,'Credit recovery records do not agree. Review the invoice and credit history.');
                }
                $removed=$native['split'][$d['payment']]??0;
                $assessments[]=['operation_id'=>$op,'dispute'=>$d['dispute'],'increment'=>$d['increment'],'payment'=>$d['payment'],'lost'=>$d['lost'],'owed'=>$d['owed'],'removed'=>$removed,'credit'=>$native['credit']??null,'at'=>$native['at']??null,'bill_invoice_id'=>$d['bill_invoice_id']??null];
            }
        }
        $returns=[];
        foreach($to as $op=>$destination){
            foreach($moved[$op]??[] as $increment=>$native){
                if(!preg_match('/^(refund|late:\d+)$/D',$increment)){throw $disagree();}
                $groups[$op][$increment]['native']=$native;
            }
            $order=array_keys($groups[$op]??[]);usort($order,fn($a,$b)=>[$a!=='refund',$a==='closed',(int)substr($a,5)]<=>[$b!=='refund',$b==='closed',(int)substr($b,5)]);
            if(isset($groups[$op]['refund'])!==in_array($destination,['original_payment','account_credit'],true)||(($groups[$op]??[])&&$destination===null)||!in_array($destination,[null,...Operation::RETURN_TO],true)){throw $disagree();}
            foreach($order as $increment){
                $g=$groups[$op][$increment];$allocations=array_values($g['allocations']??[]);$bridge=array_sum($g['native']['split']??[]);
                $plan=['increment'=>$increment,'to'=>$increment==='refund'?$destination:($allocations?'original_payment':'account_credit'),'credit_id'=>$g['native']['credit']??null,'bridge_minor'=>$bridge,'at'=>$g['native']['at']??null,'payments'=>[]];
                if(($plan['to']==='original_payment')!==(bool)$allocations){throw $disagree();}
                $paid=$g['native']['split']??[];foreach($allocations as $a){$paid[$a['transaction_id']]=($paid[$a['transaction_id']]??0)+$a['amount_minor'];}ksort($paid);
                foreach($paid as $id=>$minor){$plan['payments'][]=['id'=>$id,'amount_minor'=>$minor];}
                $plan['allocations']=array_map(fn($a)=>array_diff_key($a,['state'=>true]),$allocations);
                $plan['amount']=PricingRule::decimal(array_sum($paid));
                $returns[$op][]=$plan;
            }
        }
        return [$returns,$released,$assessments,$staffRefunds];
    }
    public static function held(array $record): int { return $record['held']; }
    /** Deterministic receipt-id order pays any invoice deficit before allowing another receipt out. */
    public static function heldFor(array $record, int $receiptId): array
    {
        $minor=self::share($record,$receiptId,$record['returnable']);
        return ($record['receipts'][$receiptId]['cardOk']??false) ? ['card'=>$minor,'credit'=>0] : ['card'=>0,'credit'=>$minor];
    }
    /** A deliberate refund can leave debt. Only the selected verified card can fund it. */
    public static function staffCardLimit(array $record,int $paymentId): int
    {
        $r=$record['receipts'][$paymentId]??null;
        if (!$r || !$r['knownCard'] || $record['pending'] || $r['refund_refusal']!==null
            || !is_int($r['refundable_minor']) || $r['refundable_minor']<=0) { return 0; }
        return min($r['refundable_minor'],self::share($record,$paymentId,$record['held']));
    }
    private static function share(array $record,int $receiptId,int $left): int
    {
        foreach ($record['receipts'] as $id=>$r) {
            $minor = min(max(0, $r['net']), $left); $left -= $minor;
            if ($id === $receiptId) { return $minor; }
        }
        return 0;
    }
    public static function settled(array $record): bool { return $record['settled']; }
    public static function settledWithoutHold(array $record): bool { return self::settled($record) && !$record['ownerHold'] && !$record['invalidDebt']; }
    public static function returnBlocked(array $record): bool
    { return $record['overdrawn'] || $record['hold']; }
}
