<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    OperationClaims, OperationEvent, Operations, OperationWriter,
};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDecisions};
use Paymenter\Extensions\Servers\Domains\Money\Native\{MoneyOutcome, MoneyRequest, MoneyResult, MoneyScope};
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Credit,Invoice,InvoiceTransaction,Service};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\{Allocations\AccountCredit, Allocations\InvoiceBalance, Allocations\Posting, MoneyDisplay, StripeGateway, Native\InvoiceScope};
/** Operation returns read from the invoice money record; the receipt owner handles gateway I/O. */
final class ReceiptReturns
{
    private const CLOSED_ALLOCATION = 'excess', REFUND_INCREMENT = 'refund'; // Gateway owns excess; Domains owns the refund increment.
    /** Title and customer words for a retained return that needs a person to check it. */
    public const REVIEW=['Refund needs review','Our team is checking the payment return. Contact support with the invoice number.'];
    /** Staff words for a recorded return with no card share and no credit; customers read it as under review. */
    public const ZERO=['No credit added','Nothing was left on the payment to return.'];
    /** One money decision that may reserve a card return. A share needing its receipt owner rolls back the first locked decision.
     * Check each receipt's owner outside the locks and retry inside the gateway's scope, so the key and local result commit together.
     * A receipt first seen on that retry rolls back and retries once more. A failed owner check stays with the share that needs it.
     * @param \Closure(array, array): mixed $decide gets the locked facts and each receipt's checked owner */
    public static function close(Operation $seen, MoneyRequest $request, \Closure $decide): MoneyResult
    {
        for($round=0;;$round++){
            try{$invoice=$round===0||$seen->invoice_id===null?null:Invoice::find($seen->invoice_id);
                $rows=$invoice?InvoiceTransaction::with('gateway')->where('invoice_id',$invoice->id)->where('status',InvoiceTransactionStatus::Succeeded)->orderBy('id')->get():[];}
            catch(\Throwable $e){return new MoneyResult(MoneyOutcome::Failed,error:$e);} // The caller records refund repair, as for a failed decision.
            $prepared=self::owners($rows);$gateway=collect($prepared)->first(fn($owner)=>$owner instanceof StripeGateway);
            $scope=$gateway?static fn(\Closure $work):mixed=>$gateway->scope((int)$invoice->user_id,$work):null;
            $result=MoneyDecisions::run($request,static fn(array $l):mixed=>$decide($l,$prepared),$scope);
            if($round>=2||!$result->error instanceof ReceiptUnprepared){return $result;}
        }
    }
    /** Each card receipt's checked owner, or why it could not be checked. Read outside the locks.
     * @return array<string,StripeGateway|\Throwable> */
    public static function owners(iterable $rows): array
    {
        $prepared=[];
        foreach($rows as $row){
            if(PricingRule::minor($row->amount)<=0||!StripeGateway::known($row->gateway)||!is_string($row->transaction_id)||$row->transaction_id===''){continue;}
            try{$prepared[$row->transaction_id]=StripeGateway::checked($row->gateway);}
            catch(\Throwable $e){$prepared[$row->transaction_id]=$e;}
        }
        return $prepared;
    }
    /** Inside close(): reserve the gateway key for one receipt share before its local result is saved in the same commit. */
    private static function allocate(Operation $op,array $l,?InvoiceTransaction $row,string $prefix,int $minor,array $prepared): void
    {
        if(!is_string($row?->transaction_id)||$row->transaction_id===''){throw new OperationRefused(OperationFailure::PaymentReview,'Original payment identity is missing. Check the invoice transaction before retrying.');}
        $a=['transaction_id'=>(int)$row->id,'gateway_id'=>(int)$row->gateway_id,'receipt'=>$row->transaction_id,'key'=>$prefix.hash('sha256',$row->transaction_id),'amount_minor'=>$minor];
        $invoice=$l['invoices']->firstWhere('id',$op->invoice_id);self::requireReceipt($op,$l['service'],$row,$invoice,$a);
        $owner=array_key_exists($row->transaction_id,$prepared)?$prepared[$row->transaction_id]:throw new ReceiptUnprepared('Original payment changed. Refresh the invoice and try again.');
        if($owner instanceof \Throwable){throw new OperationRefused(OperationFailure::PaymentReview,'Original payment could not be checked. Review the gateway and try again.',$owner);}
        $owner->allocate($invoice,$row->transaction_id,$a['key'],$minor);
    }
    /** Caller runs inside close() with the owner/invoice/operation locks. The gateway keys, local credit and return
     * destination commit together. */
    public static function reserve(Operation $op,array $l,array $payment,array $money,array $prepared): bool
    {
        InvoiceMoney::requireDebt($money);
        if($money['returnable']===0){return true;}
        if(!array_filter($payment['payments'],fn($p)=>InvoiceMoney::heldFor($money,$p['id'])['card']>0)){return false;}
        $reserved=false;$bridge=[];$increment=self::increment($op,$money);
        foreach($payment['payments'] as $p){
            $share=InvoiceMoney::heldFor($money,$p['id']);
            if($p['amount_minor']>array_sum($share)){throw new OperationRefused(OperationFailure::PaymentReview,'Return exceeds available payment funds. Review the invoice balance and pending returns before retrying.');}
            if($share['card']===0){$bridge[$p['id']]=$p['amount_minor'];}
            else{self::allocate($op,$l,$l['transactions']->firstWhere('id',$p['id']),'domains:operation:'.$op->id.':'.$increment.':receipt:',$p['amount_minor'],$prepared);$reserved=true;}
        }
        if($bridge=array_filter($bridge)){AccountCredit::post($l,Posting::returned($op,$money,array_sum($bridge),$bridge));}
        self::decide($op,'original_payment');
        if($reserved){self::requireLedger($op,$l);}
        return true;
    }
    /** Adopt the gateway-owned closed return for reporting, never reallocating its share; reserve an own key inside close()
     * for a receipt without one. The adoption record names this request; no other request counts that return.
     * $money and $peers: the decision's current record and invoice peers, read here when not given. A false result
     * leaves the returned money record current; a true result ends this decision. */
    public static function adoptClosed(Operation $op,array $l,\DateTimeImmutable $now,array $prepared=[],?array &$money=null,?\Illuminate\Support\Collection $peers=null): bool
    {
        if($money===null||$peers===null){$money=InvoiceMoney::load($l,(int)$op->invoice_id,$peers);}
        $done=RefundPayment::creditedShares($op->safe_code===\Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof::CODE?$peers:[$op],$money);
        $bound=[];foreach($money['returns'] as $plans){foreach($plans as $p){foreach($p['allocations'] as $a){if(isset($a['gateway_key'])){$bound[]=$a['transaction_id'];}}}}
        $adopted=$reserved=false;
        foreach($l['transactions']->where('invoice_id',$op->invoice_id)->where('status',InvoiceTransactionStatus::Succeeded)->sortBy('id') as $row){
            if(PricingRule::minor($row->amount)<=0||!StripeGateway::known($row->gateway)){continue;}
            $entry = InvoiceMoney::ledgerAllocation($money,
                ['gateway_id'=>(int)$row->gateway_id, 'receipt'=>$row->transaction_id], self::CLOSED_ALLOCATION);
            if($money['invalidDebt']&&!$entry||$entry&&in_array((int)$row->id,$bound,true)){continue;}
            $gross=$entry?(int)$entry['amount_minor']:InvoiceMoney::heldFor($money,(int)$row->id)['card'];
            $prior=$done[$row->id]??0;if($gross===0||$prior===$gross){continue;}
            if($prior!==0){throw new OperationRefused(OperationFailure::PaymentReview,'Closed payment already has a partial return. Review the gateway return before adding credit.');}
            if(!$entry){self::allocate($op,$l,$row,'domains:closed:'.$op->id.':receipt:',$gross,$prepared);$reserved=true;continue;}
            if(!is_string($row->transaction_id)||$row->transaction_id===''){throw new OperationRefused(OperationFailure::PaymentReview,'Original payment identity is missing. Check the invoice transaction before retrying.');}
            $key='domains:closed:'.$op->id.':receipt:'.hash('sha256',$row->transaction_id);
            OperationWriter::at($now)->recordMoneyDecision((int)$op->id,OperationWriter::CLOSED_ADOPTION,$key,['allocation'=>$key]);$adopted=true;
        }
        if(!$adopted&&!$reserved){return false;}
        self::decide($op,'late');
        if($reserved){self::requireLedger($op,$l);}
        return true;
    }
    /** Inside close(): whether the operation has an earlier card return, which release() settles first and whose pending
     * share stops a new return. $money and $peers keep this one money read for the rest of the decision. */
    public static function earlier(?Operation $op,array $l,?array &$money,?\Illuminate\Support\Collection &$peers=null): bool
    {
        if($op?->return_to===null){return false;}
        $money=InvoiceMoney::load($l,(int)$op->invoice_id,$peers);
        return (bool)self::plans($op,$money);
    }
    /** The cause of the operation's next return: its first, or the next late return once the first is recorded. */
    public static function increment(Operation $op,array $money): string
    { return $op->returnDecided()?self::nextLate($op,$money):self::REFUND_INCREMENT; }
    public static function nextLate(Operation $op,array $money): string
    {
        $next=0;foreach(self::returns($op,$money) as $p){if(str_starts_with($p['increment'],'late:')){$next=max($next,(int)substr($p['increment'],5)+1);}}
        return 'late:'.$next;
    }
    /** Record where the return went, in the commit of its first posting or allocation. 'late' marks an operation whose only
     * returns came after it closed; a first return replaces it once. */
    public static function decide(Operation $op,string $to): void
    { if($op->return_to===null||($op->return_to==='late'&&$to!=='late')){Operations::apply($op, OperationEvent::Note, ['return_to'=>$to]);} }

    public static function lineDebt(Operation $op, ?array $money = null): int
    {
        if ($op->funding_basis !== 'paid_invoice') { return PricingRule::minor($op->amount); }
        $money ??= InvoiceMoney::project((int)$op->invoice_id);
        return $money['closedLineShares'][$op->invoice_item_id] ?? $money['lineShares'][$op->invoice_item_id] ?? 0;
    }

    /** A completed earlier return does not extinguish the rest of an issued line. */
    public static function remainingLine(Operation $op,array $money): int
    {
        $outcome=ReturnOutcome::of($op,$money);
        return $outcome->pending()>0?0:max(0,self::lineDebt($op,$money)-$outcome->returned());
    }

    /** What Cancel and refund will return to the payment, read before it runs as creditRejectedLocked posts it: the line's share once
     * credited, less earlier returns, within what the payments hold. Null when the invoice is not paid or its money can't be read. */
    public static function closingRefund(Operation $op): ?int
    {
        try{
            $invoice=Invoice::with(['items','adjustmentNotes'])->find($op->invoice_id);
            if($invoice?->status!=='paid'){return null;}
            $money=InvoiceMoney::project($invoice);$outcome=ReturnOutcome::of($op,$money);
            if($money['invalidDebt']||$outcome->pending()>0){return null;}
            return min(self::remainingLine($op,$money),InvoiceBalance::returnable($money,(int)$op->invoice_item_id));
        }catch(\Exception){return null;}
    }
    public static function retryableLine(Operation $op): bool
    {
        try{
            if(RefundCandidates::staffClosed($op)){return false;}
            if($op->return_to===null){return true;}
            $money=InvoiceMoney::project((int)$op->invoice_id);
            if(!$op->returnDecided()){return !self::plans($op,$money);}
            return self::remainingLine($op,$money)>0&&$money['returnable']>0;
        }catch(\Exception){return false;}
    }

    /** Returns to the original payment, refund first. An operation with no recorded return reads none without a money read. */
    public static function plans(Operation $op,?array $money=null): array
    {
        if($op->return_to===null){return [];}
        return array_values(array_filter(self::returns($op,$money??InvoiceMoney::project((int)$op->invoice_id)),fn($p)=>$p['to']==='original_payment'));
    }
    /** Every return in the invoice money record, the refund first and then each later return. */
    public static function returns(Operation $op,array $money): array
    { return $money['returns'][$op->id]??[]; }
    /** The money record with only the operation's first return, so later returns do not count toward it. */
    public static function firstOnly(Operation $op,array $money): array
    { $money['returns'][$op->id]=array_values(array_filter(self::returns($op,$money),fn($p)=>$p['increment']===self::REFUND_INCREMENT));return $money; }
    /** A return's local credit per payment: its shares less the card allocations. */
    private static function local(array $plan): array
    {
        $split=array_column($plan['payments'],'amount_minor','id');
        foreach($plan['allocations'] as $a){$split[$a['transaction_id']]-=$a['amount_minor'];}
        return array_filter($split);
    }

    /** Local credit IDs and shares, read from the native rows. Gateway credit has its own owner. */
    public static function creditShares(Operation $op,array $money,bool $gateway=true): array
    {
        $shares=[];
        $add=static function($id,$credit,$minor)use(&$shares):void{if($minor>0){$shares[$id][$credit]=($shares[$id][$credit]??0)+$minor;}};
        foreach(self::returns($op,$money) as $plan){
            foreach(self::local($plan) as $id=>$minor){$add($id,$plan['credit_id'],$minor);}
            foreach($plan['allocations'] as $a){
                $e=InvoiceMoney::ledgerAllocation($money,$a,$a['gateway_key']??$a['key']);
                $release=$money['released'][$op->id][$a['key']]??null;
                if($release){$add($a['transaction_id'],$release['credit_id'],$release['minor']);}
                elseif($gateway&&($e['state']??null)==='credited'){$add($a['transaction_id'],$e['credit_id'],$e['completed_minor']);}
            }
        }
        return $shares;
    }
    public static function ownsCredits(Invoice $invoice, array $ids, ?Credit $credit): bool
    {
        if (array_filter($ids, fn ($id) => !is_int($id) || $id < 1)) { return false; }
        $ids = array_unique($ids);
        // The balance may have changed since the return. Only its identity corroborates the audit.
        if ($credit && (int) $credit->user_id === (int) $invoice->user_id && $credit->currency_code === $invoice->currency_code) {
            $ids = array_diff($ids, [(int) $credit->id]);
        }
        return !$ids || Credit::whereKey($ids)->where('user_id', $invoice->user_id)->where('currency_code', $invoice->currency_code)->count() === count($ids);
    }
    /** A refund whose original payment or account-credit return has finished. Unreadable evidence stays under review. */
    public static function settled(Operation $op,?array $money=null): bool
    {
        try{if(!$op->returnDecided()){return false;}$money??=InvoiceMoney::project((int)$op->invoice_id);return ReturnOutcome::of($op,$money)->pending()===0;}
        catch(\DomainException){return false;}
    }
    /** Completed returns and automatic closed receipts are an expected pair, not new acquisition activity. */
    public static function activityTransactions(Operation $op,\Illuminate\Support\Collection $transactions,array $money): \Illuminate\Support\Collection
    {
        $keys=$ids=[];$original=array_column($op->policy['native_acquisition_closure']['payments']??[],0);
        foreach(ReturnOutcome::of($op,$money)->active() as [$a,$e]){
            if(ReturnOutcome::done($e)){if($e['state']==='credited'){$keys[]=$e['return_key'];}if(isset($a['gateway_key'])&&!in_array($a['transaction_id'],$original,true)&&$e['completed_minor']===$money['receipts'][$a['transaction_id']]['gross']){$ids[]=$a['transaction_id'];}}
        }
        // A sibling on this invoice can be refunded after this closure. Match only its completed local refund.
        // Keep earlier credits in the comparison so a change to the original snapshot still raises an alert.
        $siblings=[];
        foreach($money['returns'] as $owner=>$plans){
            if($owner===(int)$op->id){continue;}
            foreach($plans as $plan){
                if($plan['increment']!==self::REFUND_INCREMENT||$plan['to']!=='account_credit'){continue;}
                $key=InvoiceMoney::creditKey($owner,self::REFUND_INCREMENT,$plan['credit_id'],self::local($plan));
                $siblings[$key]=-$plan['bridge_minor'];
            }
        }
        return $transactions->whereNotIn('transaction_id',$keys)->whereNotIn('id',$ids)
            ->reject(fn($row)=>$row->is_credit_transaction&&(
                str_starts_with($row->transaction_id??'','domains-credit:'.$op->id.':')
                ||($row->status===InvoiceTransactionStatus::Succeeded&&isset($siblings[$row->transaction_id])
                    &&!in_array((int)$row->id,$original,true)&&PricingRule::minor($row->amount)===$siblings[$row->transaction_id])
            ));
    }
    /** Inside close(): the allocations just reserved read back from the owner's current ledger by exact key and amount. */
    private static function requireLedger(Operation $op,array $l): void
    { InvoiceMoney::lockedRecord($l,(int)$op->invoice_id,Operation::where('invoice_id',$op->invoice_id)->orderBy('id')->get()); }
    /** The return's state and recorded amounts from the one outcome read: review, zero, pending, sent (the gateway has the
     * refund reference), refunded, credited or
     * returned (both). Null without an original-payment return. @return ?array{0:string,1:int,2:int} [state, card, credit] */
    public static function status(Operation $op,?array $money=null): ?array
    {
        if($op->return_to===null){return null;}$review=['review',0,0];
        try{$money??=InvoiceMoney::project((int)$op->invoice_id);}
        catch(\Throwable){return $review;}
        if(!self::plans($op,$money)){return null;}
        if($money['N']+$money['recoveredElsewhere']<0){return $review;}
        $outcome=ReturnOutcome::of($op,$money);if($outcome->problem){return $review;}
        $states=$outcome->states();$card=$outcome->refunded();$credit=$outcome->credited();
        return [match(true){
            !$states&&$credit===0=>'zero',
            in_array('review',$states,true)=>'review',
            (bool)array_diff($states,['refunded','credited'])=>$outcome->sent()?'sent':'pending',
            // Words that say the return is account credit are wrong once a lost dispute removed credit from this order's receipt.
            $credit>0&&DisputeRecoveries::creditRemoved($op,$money)=>'review',
            $card>0&&$credit>0=>'returned',$card>0=>'refunded',default=>'credited'},$card,$credit];
    }
    public static function summary(Operation $op,?array $money=null): ?array { return self::words(self::status($op,$money)); }
    /** The recorded amounts: card allocations the gateway refunded, and bridge plus credited allocations as account credit. */
    public static function words(?array $status): ?array
    {
        [$state,$card,$credit]=$status??[null,0,0];$refunded=MoneyDisplay::charge($card).' refunded to the original payment';
        return match($state){null=>null,'review'=>self::REVIEW,'zero'=>self::ZERO,
            'pending'=>['Refund pending','The refund is not finished yet. We check its progress automatically.'],
            'sent'=>['Refund sent','The payment provider has the refund. We check its progress automatically.'],
            'returned'=>['Money returned',$refunded.' and '.self::credited($credit)],'refunded'=>['Refunded',$refunded.'.'],'credited'=>['Added to account credit',self::credited($credit)]};
    }
    /** The customer's summary: a recorded zero return has no customer words, so the page keeps it under review. */
    public static function customerSummary(Operation $op,?array $money=null): ?array { $s=self::summary($op,$money);return $s===self::ZERO?null:$s; }
    /** The recorded account credit, in the same words on customer and staff pages. */
    public static function credited(int $minor): string { return MoneyDisplay::charge($minor).' added to account credit.'; }
    private static function requireReceipt(Operation $op, Service $service, ?InvoiceTransaction $row, ?Invoice $invoice, array $allocation): void
    {
        if (!$row || $row->invoice_id !== $op->invoice_id || (int) $row->gateway_id !== $allocation['gateway_id']
            || $row->transaction_id !== $allocation['receipt'] || $row->status !== InvoiceTransactionStatus::Succeeded
            || !StripeGateway::known($row->gateway)) {
            throw new OperationRefused(OperationFailure::PaymentReview,'Original payment identity changed. Review the invoice transaction before retrying.');
        }
        if (!$invoice || (int) $invoice->user_id !== (int) $service->user_id || $invoice->currency_code !== 'USD') {
            throw new OperationRefused(OperationFailure::PaymentReview,'Payment owner or currency changed. Review the invoice before retrying.');
        }
    }

    /** Each paid purchase staff approval records the current proof of its original-payment return. */
    public static function purchaseReview(Operation $op, Domain $domain): ?array
    {
        if ($op->returnTo() !== 'original_payment' || !in_array($op->action, ['register', 'transfer'], true)) { return null; }
        $proof = RefundProof::purchaseReturn($op, $domain);
        return $proof === null ? null : ['proof' => $proof];
    }

    /** The one Domains step after Close: credit a voided allocation's remaining share once. AE Stripe owns every other return
     * state, so pending or review is no repair here. Each posting is one money decision on the order's invoice. Contention
     * retries it once; a second defers it without a new repair for contention. Its refund scan runs release again.
     * Returns only the new local credit. */
    public static function release(int $id,\DateTimeImmutable $now,string $retryRecord,?bool &$deferred=null): ?array
    {
        $deferred=false;OperationClaims::outside();$seen=Operation::findOrFail($id);
        if($seen->return_to===null){return null;}
        $phase=static function(\Closure $decide)use($seen,$retryRecord):MoneyResult {
            $d=$seen->domain()->firstOrFail();
            $r=MoneyDecisions::run(new MoneyRequest($d,released:$d->reservation_name===null,scope:MoneyScope::Invoice,invoiceId:(int)$seen->invoice_id,retryRecord:$retryRecord),
                static function(array $l)use($seen,$decide):mixed {
                    $op=$l['operations']->firstWhere('id',$seen->id)??throw new OperationRefused(OperationFailure::PaymentReview,'Payment return is missing. Review the request and invoice before retrying.');
                    InvoiceScope::cover($l,(int)$op->invoice_id);return $decide($op,$l);
                });
            if($r->error){throw $r->error;}
            return $r;
        };
        try{
            $seenMoney=InvoiceMoney::project((int)$seen->invoice_id);$plans=self::plans($seen,$seenMoney);
            if(!$plans){return null;}
            $failure=null;$minor=0;
            foreach(collect($plans)->flatMap(fn($p)=>$p['allocations'])->all() as $a){
                if(isset($seenMoney['released'][$id][$a['key']])){continue;}
                try{
                    // One locked read before the posting; the credit and its write-once decision commit together, even for zero.
                    $r=$phase(static function(Operation $op,array $l)use($plans,$a,$now):int {
                        $money=InvoiceMoney::load($l,(int)$op->invoice_id);
                        if(self::plans($op,$money)!==$plans){throw new OperationRefused(OperationFailure::PaymentReview,'Payment return changed. Refresh the request and review its payments before retrying.');}
                        if(isset($money['released'][$op->id][$a['key']])){return 0;}
                        $e=InvoiceMoney::ledgerAllocation($money,$a,$a['gateway_key']??$a['key'])??throw new OperationRefused(OperationFailure::PaymentReview,'Refund records don’t match. Check the invoice payments against the payment provider’s records.');
                        if($e['state']!=='void'){return 0;}
                        InvoiceMoney::requireDebt($money);
                        if($money['ownerHold']||InvoiceMoney::returnBlocked($money)){return 0;}
                        $minor=min($a['amount_minor'],array_sum(InvoiceMoney::heldFor($money,$a['transaction_id'])));
                        if (isset($money['closedLineShares'][$op->invoice_item_id])) {
                            $minor = min($minor, max(0, self::lineDebt($op, $money) - ReturnOutcome::of($op, $money)->returned()));
                        }
                        AccountCredit::post($l,Posting::voidRelease($op,$a['key'],$a['transaction_id'],$minor));
                        OperationWriter::at($now)->recordMoneyDecision((int)$op->id,OperationWriter::VOID_RELEASE,$a['key'],['allocation'=>$a['key'],'minor'=>$minor]);
                        return $minor;
                    });
                    if($r->outcome===MoneyOutcome::Deferred){$deferred=true;break;}
                    $minor+=$r->value;
                }catch(\Throwable $error){
                    // Release other voided allocations even when this receipt needs review.
                    $failure??=$error;
                }
            }
            if($deferred){if($failure!==null){RefundRepairs::failed($id,$now->getTimestamp());}return null;}
            if ($failure !== null) { throw $failure; }
            $checked=$phase(fn(Operation $op,array $l):bool=>RefundRepairs::finishLocked($op,$l,$now->getTimestamp(),release:true));
            if($checked->outcome===MoneyOutcome::Deferred){$deferred=true;return null;}
            if($checked->value){return null;}
            return $minor>0?['amount'=>PricingRule::decimal($minor),'currency'=>'USD']:null;
        }catch(\Throwable $e){RefundRepairs::failed($id,$now->getTimestamp());throw $e;}
    }
}
