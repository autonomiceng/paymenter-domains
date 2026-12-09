<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent;
use Paymenter\Extensions\Servers\Domains\Money\{Native\InvoiceScope, Native\MoneyLockContext, StripeGateway};
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Credit, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{DisputeRecoveries, ReceiptReturns};

/** Signed invoice amounts, derived from retained evidence. Locked loads recover newly observed lost credit; display reads use project().
 * settled is invoice-wide: a kept peer can retain money after an operation's return finishes.
 * Operation returns keep their own completion checks; returnBlocked only vetoes completion on unsafe invoice evidence. */
final class InvoiceMoney
{
    public const MOVING = [InvoiceTransactionStatus::Succeeded, InvoiceTransactionStatus::Processing];

    public static function net(InvoiceTransaction $row): int
    {
        $amount=PricingRule::minor($row->amount);$refund=PricingRule::minor($row->refunded_amount??'0.00');
        if ($refund<0 || $refund>max(0,$amount)) { throw new OperationRefused(OperationFailure::PaymentReview,'Invalid refund amount. Check the original payment before retrying.'); }
        return $amount-$refund;
    }

    private static ?array $transfer = null;
    public static function ownsTransfer(InvoiceTransaction $row): bool
    {
        return self::$transfer!==null && self::$transfer[0]===$row && DB::transactionLevel()>0
            && [$row->invoice_id,$row->transaction_id,$row->amount,$row->status,(bool)$row->is_credit_transaction,$row->gateway_id]===self::$transfer[1];
    }

    public static function transferKey(int $op,string $increment,int $credit,array $split): string
    {
        ksort($split,SORT_NUMERIC);
        return 'domains-credit:'.$op.':'.hash('sha256',json_encode([$increment,$credit,$split],JSON_THROW_ON_ERROR));
    }

    /** Only called by a locked return or recovery decision, in the same commit as Credit and its retained evidence. */
    public static function transfer(Operation $op, array $l, string $increment, int $minor, ?Credit $credit, array $split): void
    {
        if ($minor === 0) { return; }
        if (DB::transactionLevel()<1 || ($l['advisory']??true)) { throw new \LogicException('Credit transfers require holding locks.'); }
        InvoiceScope::cover($l,(int)$op->invoice_id);
        $invoice=$l['invoices']->firstWhere('id',$op->invoice_id);
        if(!$credit?->exists||(int)$credit->user_id!==(int)$invoice->user_id||$credit->currency_code!==$invoice->currency_code
            ||array_sum($split)!==abs($minor)||array_diff_key($split,$l['transactions']->keyBy('id')->all())){
            throw new OperationRefused(OperationFailure::PaymentReview,'Credit account or payment shares changed. Review the invoice and credit history before retrying.');
        }
        $key=self::transferKey($op->id,$increment,$credit->id,$split);
        if ($l['transactions']->where('invoice_id',$op->invoice_id)->contains('transaction_id',$key)) { throw new OperationRefused(OperationFailure::PaymentReview,'This credit transfer already exists. Review the retained return before retrying.'); }
        $row = new InvoiceTransaction(['invoice_id'=>$op->invoice_id,'transaction_id'=>$key,'amount'=>PricingRule::decimal($minor),
            'status'=>InvoiceTransactionStatus::Succeeded,'is_credit_transaction'=>true,'fee'=>'0.00']);
        self::$transfer=[$row,[$row->invoice_id,$key,$row->amount,$row->status,true,null]];
        try {
            if (!$row->save() || !self::ownsTransfer($row)) { throw new OperationRefused(OperationFailure::PaymentReview,'Credit transfer was not recorded. Review the invoice and retry the return.'); }
        } finally { self::$transfer=null; }
        $l['transactions']->push($row);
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
        Operations::apply($op, OperationEvent::Note, ['funding'=>[...($op->funding??[]),'waiver_note'=>(int)$note->id,'waiver_minor'=>$minor]]);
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
        $f=$op->funding??[];if(!array_key_exists('waiver_note',$f)&&!array_key_exists('waiver_minor',$f)){return null;}
        $id=$f['waiver_note']??null;$minor=$f['waiver_minor']??null;$note=$invoice->adjustmentNotes->firstWhere('id',$id);
        if(!is_int($id)||!is_int($minor)||$minor<=0||!$note||$note->type!=='credit'||$note->status!==\App\Enums\AdjustmentNoteStatus::Active
            ||PricingRule::minor($note->amount)!==-$minor||$note->description!=='Waived domain line #'.$op->invoice_item_id){
            throw new OperationRefused(OperationFailure::PaymentReview,'The credit note changed. Review the invoice and retained credit note before retrying.');
        }
        return $id;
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
        if (!$invoice || (int)$invoice->user_id !== (int)$l['user']->id) { throw new OperationRefused(OperationFailure::PaymentReview,'Invoice owner changed. Review the original invoice before retrying.'); }
        $peers = Operation::where('invoice_id', $invoiceId)->orderBy('id')->lockForUpdate()->get();
        $record = self::lockedRecord($l, $invoiceId, $peers);
        foreach ($record['ledger'] as $entry) {
            $id = DisputeRecoveries::dispute($entry);
            if ($id === null) { continue; }
            foreach ($record['receipts'] as $pid => $r) {
                if ($r['receipt'] !== $entry['payment_intent_id'] || $r['gateway_id'] !== $entry['gateway_id']) { continue; }
                // A recorded loss holds the account even before discovery; later returns can raise what it owes.
                [$owed, $recorded] = DisputeRecoveries::obligation($peers, $id, (int)$pid, $r, (int)$entry['amount_minor']);
                if ($owed > $recorded || !DB::table('domains_obligation_alerts')->where('alert_key',DisputeRecoveries::key('account_money_hold',$id))->lockForUpdate()->first(['id'])) {
                    DisputeRecoveries::locked($l,$invoiceId,$entry,app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now(),$record);
                    $peers=Operation::where('invoice_id',$invoiceId)->orderBy('id')->lockForUpdate()->get();
                    // Callers save funding from their locked rows, so those rows must keep the recovery just written.
                    foreach($l['operations']??[] as $held){
                        $fresh=$peers->firstWhere('id',$held->id);
                        if($fresh){$held->funding=$fresh->funding;$held->syncOriginalAttribute('funding');}
                    }
                    $record=self::lockedRecord($l,$invoiceId,$peers);
                }
            }
        }
        return $record;
    }
    public static function ownerHeld(int $userId, bool $lock = false): bool
    {
        return DB::table('domains_obligation_alerts')->join('domains_domains','domains_domains.id','=','domains_obligation_alerts.domain_id')
            ->where('domains_domains.user_id',$userId)->where('code','account_money_hold')->whereNull('resolved_at')
            ->orderBy('domains_obligation_alerts.id')->when($lock,fn($q)=>$q->lockForUpdate())->get(['domains_obligation_alerts.id'])->isNotEmpty();
    }
    public static function lockedRecord(array $l,int $invoiceId,iterable $peers): array
    {
        if(DB::transactionLevel()<1||($l['advisory']??true)){throw new \LogicException('Money reads require holding locks.');}
        InvoiceScope::cover($l,$invoiceId);
        $invoice=$l['invoices']->firstWhere('id',$invoiceId);
        $invoice->setRelation('items',$l['items']->where('invoice_id',$invoiceId));
        if(!$invoice->relationLoaded('adjustmentNotes')||$invoice->wasChanged('status')&&$invoice->status===Invoice::STATUS_CANCELLED){$invoice->setRelation('adjustmentNotes',$invoice->adjustmentNotes()->orderBy('id')->lockForUpdate()->get());}
        return self::readRecord($invoice,$l['transactions']->where('invoice_id',$invoiceId),$peers,self::ownerHeld((int)$l['user']->id,true),locked:true,context:$l['money']??null);
    }
    /** Display and attention only by default. No recovery or payout authority. Locked ledger reads require the writer transaction. */
    public static function project(int|Invoice $invoiceId,?iterable $rows=null,?iterable $peers=null,?bool $ownerHold=null,bool $locked=false): array
    {
        $invoice=$invoiceId instanceof Invoice?$invoiceId:Invoice::findOrFail($invoiceId);
        $rows??=\App\Models\InvoiceTransaction::with('gateway')->where('invoice_id',$invoice->id)->orderBy('id')->get();
        $peers??=self::peers([(int)$invoice->id]);
        return self::readRecord($invoice,$rows,$peers,$ownerHold??self::ownerHeld((int)$invoice->user_id,$locked),locked:$locked);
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
        $held=DB::table('domains_obligation_alerts')->join('domains_domains','domains_domains.id','=','domains_obligation_alerts.domain_id')
            ->whereIn('domains_domains.user_id',$invoices->pluck('user_id')->unique())->where('code','account_money_hold')->whereNull('resolved_at')
            ->distinct()->pluck('domains_domains.user_id')->all();
        $out=[];$invoiceGateways=StripeGateway::discover();$receipts=null;
        if(!$invoiceGateways){try{$receipts=StripeGateway::receiptReader();}catch(\DomainException $refused){$receipts=fn()=>throw $refused;}}
        foreach($invoices as $invoice){
            try{$out[$invoice->id]=self::readRecord($invoice,$rows->get($invoice->id,collect()),$peers->get($invoice->id,collect()),in_array((int)$invoice->user_id,$held),invoiceGateways:$invoiceGateways,receipts:$receipts);}
            catch(\Throwable){$out[$invoice->id]=null;}
        }
        return $out;
    }
    private static function readRecord($invoice,iterable $transactions,iterable $peers,bool $ownerHold,bool $locked=false,?array $invoiceGateways=null,?MoneyLockContext $context=null,?\Closure $receipts=null): array
    {
        if(!$invoice){throw new OperationRefused(OperationFailure::PaymentReview,'Invoice missing. Find the original invoice before retrying.');}
        $rows = []; $ledger = []; $facts = []; $gateways = []; $gatewayHold=false;
        foreach ($transactions as $row) {
            $gateway = $row->gateway;
            $known = StripeGateway::known($gateway);
            $rows[] = ['id'=>(int)$row->id, 'amount'=>(string)$row->amount, 'status'=>$row->status->value,
                'gateway_id'=>(int)$row->gateway_id, 'transaction_id'=>$row->transaction_id, 'cardOk'=>$known,
                'refunded_amount'=>(string)($row->refunded_amount ?? '0.00'), 'creditTransfer'=>(bool)$row->is_credit_transaction];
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
        $funding = collect($peers)->map(fn ($op): array => ['id'=>(int)$op->id,'funding'=>$op->receiptFunding()])->all();
        $record=self::record($rows,$funding,$ledger,$ownerHold,PricingRule::minor($invoice->total),$invoice->status===Invoice::STATUS_CANCELLED,$facts,$gatewayHold);
        $unreconciledLoss=false;
        foreach($ledger as $entry){
            if(($id=DisputeRecoveries::dispute($entry))===null){continue;}
            foreach($record['receipts'] as $pid=>$r){
                if($r['receipt']!==$entry['payment_intent_id']||$r['gateway_id']!==$entry['gateway_id']){continue;}
                [$owed,$recorded]=DisputeRecoveries::obligation($peers,$id,(int)$pid,$r,(int)$entry['amount_minor']);
                if($owed>$recorded||!DB::table('domains_obligation_alerts')->where('alert_key',DisputeRecoveries::key('account_money_hold',$id))->when($locked,fn($q)=>$q->lockForUpdate())->first(['id'])){
                    $unreconciledLoss=true;
                }
            }
        }
        if($unreconciledLoss){$record['ownerHold']=true;$record['held']=$record['returnable']=0;}
        return [...$record,
            'attentionFingerprint'=>hash('sha256',json_encode([$rows,$funding,$ledger,$facts,$record['T']],JSON_THROW_ON_ERROR))];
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
    public static function record(iterable $rows, iterable $peers, array $ledger, bool $ownerHold = false,int $T=0,bool $cancelled=false,array $facts=[],bool $gatewayHold=false): array
    {
        $rows = [...$rows]; $peers = [...$peers];
        $receipts = []; $negative = []; $pending = false; $used = []; $allocations = []; $U = 0; $N = 0; $local = [];
        foreach ($rows as $row) {
            if ($row['status'] === 'processing') { $pending = true; }
            if ($row['status'] !== 'succeeded') { continue; }
            $minor = PricingRule::minor($row['amount']);
            $refunded = PricingRule::minor($row['refunded_amount'] ?? '0.00');
            if ($refunded<0 || $refunded>max(0,$minor)) { throw new OperationRefused(OperationFailure::PaymentReview,'Invalid refund amount. Review the original payment before retrying.'); }
            $N += $minor - $refunded;
            if (str_starts_with($row['transaction_id'] ?? '', 'domains-credit:')) {
                if (!($row['creditTransfer']??false) || isset($local[$row['transaction_id']]) || $refunded!==0 || $row['gateway_id']!==0) { throw new OperationRefused(OperationFailure::PaymentReview,'Duplicate or refunded credit transfer. Review the invoice payment history.'); }
                $local[$row['transaction_id']] = $minor; continue;
            }
            if ($minor <= 0) { if ($minor < 0 || $row['cardOk']) { $negative[$row['id']] = $row; } continue; }
            $fact=$facts[$row['id']]??null;
            if ($row['cardOk'] && (!$fact || $fact['gross']!==$minor || $fact['intent']!==$row['transaction_id']
                || $fact['refunded']!==$refunded || $fact['invalid'])) { throw self::unbound(); }
            if (!$row['cardOk'] && $fact) { throw self::unbound(); }
            $receipts[$row['id']] = ['gross'=>$minor, 'knownCard'=>(bool)$row['cardOk'], 'completed'=>0, 'reserved'=>0, 'credit'=>0, 'external'=>0,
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
        foreach ($peers as $peer) {
            $funding = $peer['funding'] ?? []; $recoveries = [];
            $take = static function(string $increment,int $minor,mixed $credit,array $split)use(&$local,$peer,$receipts):void {
                if (array_diff_key($split,$receipts)||array_sum($split)!==abs($minor)){throw self::unbound();}
                if ($minor===0) { return; }
                if (!is_int($credit)||$credit<=0){throw self::unbound();}
                $key=self::transferKey($peer['id'],$increment,$credit,$split);
                if (($local[$key]??null)!==$minor) { throw new OperationRefused(OperationFailure::PaymentReview,'Credit transfer does not match its retained return. Reconcile the invoice and credit history.'); }
                unset($local[$key]);
            };
            $plans = array_key_exists('refund',$funding) ? ['refund'=>$funding['refund']] : [];
            foreach ($funding['late_credits']??[] as $i=>$plan) { $plans['late:'.$i]=$plan; }
            foreach ($plans as $increment=>$plan) {
                if (ReceiptReturns::amount($plan) === null) { throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records do not agree. Review the invoice and credit history.'); }
                $split=ReceiptReturns::split($plan);
                foreach ($plan['allocations'] ?? [] as $a) {
                    $id = $a['transaction_id']; $r = $receipts[$id] ?? null;
                    if (!$r || $r['gateway_id'] !== $a['gateway_id'] || $r['receipt'] !== $a['receipt']) { throw new OperationRefused(OperationFailure::PaymentReview,'Original payment changed. Review the retained return before retrying.'); }
                    $key = $identity($a['gateway_id'], $a['receipt'], $a['gateway_key'] ?? $a['key']);
                    if (isset($allocations[$key])) { throw new OperationRefused(OperationFailure::PaymentReview,'A payment return is recorded twice. Review the retained payment records.'); }
                    // The owner's row is the only return state; a missing one is unreadable, never available funds.
                    $entry = $entries[$key] ?? throw new OperationRefused(OperationFailure::PaymentReview,'Payment return is missing from the records. Reconcile the original payment before retrying.');
                    if ((int)$entry['amount_minor'] !== $a['amount_minor']) { throw new OperationRefused(OperationFailure::PaymentReview,'Payment return amount changed. Reconcile the original payment before retrying.'); }
                    $release = $funding['released'][$a['key']] ?? null;
                    if ($release !== null && $entry['state'] !== 'void') { throw new OperationRefused(OperationFailure::PaymentReview,'Cancelled payment return changed. Reconcile the return history before retrying.'); }
                    $allocations[$key] = [$id, $a['amount_minor'], $entry, $release];
                    if ($release !== null) {
                        $released=$release['credit_minor']??null;
                        if(!is_int($released)||$released<0||$released>$a['amount_minor']){throw self::unbound();}
                        $take('void:'.hash('sha256',$a['key']),-$released,$release['credit_id']??null,$released?[$id=>$released]:[]);
                    }
                }
                $take($increment,-array_sum($split),$plan['credit_id']??null,$split);
                foreach ($split as $id=>$amount) { $receipts[$id]['credit'] += $amount; }
            }
            // Each peer numbers its increments for one dispute from 0; entries written before numbering count as 0.
            foreach ($funding['dispute_holds'] ?? [] as $recovery) {
                $id = $recovery['payment_id']; $next = $recoveries[$recovery['dispute_id']] ?? 0;
                if (!isset($receipts[$id]) || !is_int($recovery['removed_minor']) || $recovery['removed_minor'] < 0
                    || ($recovery['increment'] ?? 0) !== $next) { throw new OperationRefused(OperationFailure::PaymentReview,'Credit recovery records do not agree. Review the invoice and credit history.'); }
                $recoveries[$recovery['dispute_id']] = $next + 1;
                $take('recovery:'.DisputeRecoveries::key((string)$next,$recovery['dispute_id']),$recovery['removed_minor'],$recovery['credit_id']??null,$recovery['removed_minor']?[$id=>$recovery['removed_minor']]:[]);
                $receipts[$id]['recovered'] += $recovery['removed_minor'];
            }
        }
        if ($local) { throw new OperationRefused(OperationFailure::PaymentReview,'Unmatched domain credit transfer. Reconcile the retained return history.'); }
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
            $state=$entry['state'];$allocation=$allocations[$key]??null;$entry['completed_minor']=0;
            if ($state==='void' && ($release=$allocation[3]??null)!==null) {
                if (!is_int($release['credit_minor']??null) || $release['credit_minor']<0 || $release['credit_minor']>$allocation[1]) { throw self::unbound(); }
                $r['credit']+=$release['credit_minor'];
            } elseif ($state==='refunded' && !str_starts_with($entry['allocation_key'],'stripe:')) {
                $refund='refund:'.($entry['refund_id']??'');
                if(($facts[$id]['confirmed_refunds'][$refund]??null)!==(int)$entry['amount_minor']||!isset($cashShares[$id][$refund])){throw self::unbound();}
                $cash=$entry['completed_minor']=$cashShares[$id][$refund];unset($cashShares[$id][$refund]);
                $r['completed']+=$cash;$r['external']-=$cash;
            } elseif ($state==='credited') {
                $credit=$facts[$id]['credit_allocations'][$entry['allocation_key']]??null;
                if(!$credit||$credit['amount_minor']!==(int)$entry['amount_minor']||$credit['credit_id']!==(int)($entry['credit_id']??0)||$credit['key']!==$entry['return_key']){throw self::unbound();}
                $entry['completed_minor']=$credit['amount_minor'];
            }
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
        $pool = $N - $reserved;
        if ($pool !== $positive - $deficit) { throw new OperationRefused(OperationFailure::PaymentReview,'Invoice balance and payment shares differ. Reconcile the invoice payments before retrying.'); } $overdrawn = $pool < 0;
        $debt=self::debt($T,$cancelled);
        $held = ($overdrawn || $hold || $ownerHold || $debt['invalidDebt']) ? 0 : $pool;
        $returnable=$debt['invalidDebt']?0:max(0,$held-$T);
        $settled = $T===0 && !$debt['invalidDebt'] && $pool === 0 && $reserved === 0 && !$pending && !$hold && !$overdrawn;
        $fingerprint = hash('sha256', json_encode([$rows, $peers, $entries, $facts, $T, $ownerHold], JSON_THROW_ON_ERROR));
        return $debt+['ledger'=>array_values($entries)]+compact('hold','receipts', 'N', 'U', 'F', 'pending', 'ownerHold', 'deficit', 'pool', 'overdrawn', 'held', 'returnable', 'settled', 'fingerprint');
    }
    public static function held(array $record): int { return $record['held']; }
    /** Deterministic receipt-id order pays any invoice deficit before allowing another receipt out. */
    public static function heldFor(array $record, int $receiptId): array
    {
        $left = $record['returnable'];
        foreach ($record['receipts'] as $id=>$r) {
            $minor = min(max(0, $r['net']), $left); $left -= $minor;
            if ($id === $receiptId) { return ['card'=>$r['cardOk'] ? $minor : 0, 'credit'=>$r['cardOk'] ? 0 : $minor]; }
        }
        return ['card'=>0, 'credit'=>0];
    }
    public static function settled(array $record): bool { return $record['settled']; }
    public static function settledWithoutHold(array $record): bool { return self::settled($record) && !$record['ownerHold'] && !$record['invalidDebt']; }
    public static function returnBlocked(array $record): bool
    { return $record['overdrawn'] || $record['hold']; }
}
