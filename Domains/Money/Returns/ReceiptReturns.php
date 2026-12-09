<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent;
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Credit,Invoice,InvoiceTransaction};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Services\{InvoiceMoney, MoneyDecisions, MoneyOutcome, MoneyRequest, MoneyResult, MoneyScope, OperationClaims, OperationFailure, OperationRefused, PricingRule, RefundProof};
use Paymenter\Extensions\Servers\Domains\Money\{MoneyDisplay, StripeGateway, Native\InvoiceScope};
/** Retained return plans; the receipt owner handles gateway I/O. */
final class ReceiptReturns
{
    private const CLOSED_ALLOCATION = 'excess', REFUND_INCREMENT = 'refund'; // Gateway owns excess; Domains owns the refund increment.
    /** Title and customer words for a retained return that needs a person to check it. */
    public const REVIEW=['Refund needs a check','Our team is checking the payment return. Contact support with the invoice number.'];
    /** Staff words for a recorded return with no card share and no credit; customers read it as under review. */
    public const ZERO=['No credit added','Nothing was left on the payment to return.'];
    /** One money decision that may reserve a card return. A share needing preparation rolls back the first locked decision.
     * Prepare receipts outside the locks and retry inside the gateway's scope, so the key and local result commit together.
     * A receipt first seen on that retry rolls back and retries once more. Failed preparation stays with the share that needs it.
     * @param \Closure(array, array): mixed $decide gets the locked facts and the prepared receipts */
    public static function close(Operation $seen, MoneyRequest $request, \Closure $decide): MoneyResult
    {
        for($round=0;;$round++){
            try{$invoice=$round===0||$seen->invoice_id===null?null:Invoice::find($seen->invoice_id);
                $rows=$invoice?InvoiceTransaction::with('gateway')->where('invoice_id',$invoice->id)->where('status',InvoiceTransactionStatus::Succeeded)->orderBy('id')->get():[];}
            catch(\Throwable $e){return new MoneyResult(MoneyOutcome::Failed,error:$e);} // The caller records refund repair, as for a failed decision.
            $prepared=[];$gateway=null;
            foreach($rows as $row){
                if(PricingRule::minor($row->amount)<=0||!StripeGateway::known($row->gateway)||!is_string($row->transaction_id)||$row->transaction_id===''){continue;}
                try{$owner=StripeGateway::checked($row->gateway);$gateway??=$owner;$prepared[$row->transaction_id]=$owner->prepare($invoice,$row->transaction_id);}
                catch(\Throwable $e){$prepared[$row->transaction_id]=$e;}
            }
            $scope=$gateway?static fn(\Closure $work):mixed=>$gateway->scope((int)$invoice->user_id,$work):null;
            $result=MoneyDecisions::run($request,static fn(array $l):mixed=>$decide($l,$prepared),$scope);
            if($round>=2||!$result->error instanceof ReceiptUnprepared){return $result;}
        }
    }
    /** Inside close(): reserve the gateway key for one receipt share before its local result is saved in the same commit. */
    private static function allocate(Operation $op,array $l,?InvoiceTransaction $row,string $prefix,int $minor,array $prepared): array
    {
        if(!is_string($row?->transaction_id)||$row->transaction_id===''){throw new OperationRefused(OperationFailure::PaymentReview,'Original payment identity is missing. Check the invoice transaction before retrying.');}
        $a=['transaction_id'=>(int)$row->id,'gateway_id'=>(int)$row->gateway_id,'receipt'=>$row->transaction_id,'key'=>$prefix.hash('sha256',$row->transaction_id),'amount_minor'=>$minor];
        $invoice=$l['invoices']->firstWhere('id',$op->invoice_id);self::requireReceipt($op,$l['domain'],$row,$invoice,$a);
        $evidence=array_key_exists($row->transaction_id,$prepared)?$prepared[$row->transaction_id]:throw new ReceiptUnprepared('Original payment changed. Refresh the invoice and try again.');
        if($evidence instanceof \Throwable){throw new OperationRefused(OperationFailure::PaymentReview,'Original payment could not be checked. Review the gateway and try again.',$evidence);}
        if($evidence!==null&&[$evidence['invoice_id']??null,$evidence['user_id']??null,$evidence['payment_intent_id']??null,$evidence['received_minor']??null]
            !==[(int)$invoice->id,(int)$invoice->user_id,$row->transaction_id,PricingRule::minor($row->amount)]){throw new ReceiptUnprepared('Original payment changed. Refresh the invoice and try again.');}
        StripeGateway::checked($row->gateway)->allocate($invoice,$row->transaction_id,$a['key'],$minor,$evidence);return $a;
    }
    /** Caller runs inside close() with the owner/invoice/operation locks. The plan, its gateway keys and their results commit together. */
    public static function reserve(Operation $op,array $l,array $payment,array $money,\DateTimeImmutable $now,array $prepared): bool
    {
        InvoiceMoney::requireDebt($money);
        if($money['returnable']===0){return true;}
        if(!array_filter($payment['payments'],fn($p)=>InvoiceMoney::heldFor($money,$p['id'])['card']>0)){return false;}
        $reserved=[];$bridge=0;$increment=self::increment($op);
        foreach($payment['payments'] as $p){
            $share=InvoiceMoney::heldFor($money,$p['id']);
            if($p['amount_minor']>array_sum($share)){throw new OperationRefused(OperationFailure::PaymentReview,'Return exceeds available payment funds. Review the invoice balance and pending returns before retrying.');}
            if($share['card']===0){$bridge+=$p['amount_minor'];}
            else{$reserved[]=self::allocate($op,$l,$l['transactions']->firstWhere('id',$p['id']),'domains:operation:'.$op->id.':'.$increment.':receipt:',$p['amount_minor'],$prepared);}
        }
        $credit=null;
        if($bridge>0){
            $credit=$l['credit']??new Credit(['user_id'=>$l['user']->id,'currency_code'=>'USD','amount'=>'0.00']);
            $credit->amount=PricingRule::decimal(PricingRule::minor((string)$credit->amount)+$bridge);$credit->save();
            InvoiceMoney::transfer($op,$l,$increment,-$bridge,$credit,self::split([...$payment,'to'=>'original_payment','allocations'=>$reserved,'bridge_minor'=>$bridge]));
        }
        $refund=[...$payment,'to'=>'original_payment','allocations'=>$reserved,
            'bridge_minor'=>$bridge,'credit_id'=>$credit?->id,'at'=>$now->format(DATE_ATOM)];
        self::retain($op,$refund);
        if($reserved){self::requireLedger($op,$l);}
        return true;
    }
    /** Adopt the gateway-owned closed return for reporting, never reallocating its share; reserve an own key inside close()
     * for a receipt without one. A false result leaves the returned money record current; a true result ends this decision. */
    public static function adoptClosed(Operation $op,array $l,\DateTimeImmutable $now,bool $existingOnly=false,array $prepared=[],?array &$money=null): bool
    {
        $money=InvoiceMoney::load($l,(int)$op->invoice_id,$peers);
        $done=RefundPayment::creditedShares($op->safe_code===\Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof::CODE?$peers:[$op]);
        $allocations=$reserved=$payments=[];$minor=0;
        foreach($l['transactions']->where('invoice_id',$op->invoice_id)->where('status',InvoiceTransactionStatus::Succeeded)->sortBy('id') as $row){
            if(PricingRule::minor($row->amount)<=0||!StripeGateway::known($row->gateway)){continue;}
            $entry = InvoiceMoney::ledgerAllocation($money,
                ['gateway_id'=>(int)$row->gateway_id, 'receipt'=>$row->transaction_id], self::CLOSED_ALLOCATION);
            if(($existingOnly||$money['invalidDebt'])&&!$entry){continue;}
            $gross=$entry?(int)$entry['amount_minor']:InvoiceMoney::heldFor($money,(int)$row->id)['card'];
            $prior=$done[$row->id]??0;if($gross===0||$prior===$gross){continue;}
            if($prior!==0){throw new OperationRefused(OperationFailure::PaymentReview,'Closed payment already has a partial return. Review the gateway return before adding credit.');}
            $payments[]=['id'=>(int)$row->id,'amount_minor'=>$gross];$minor+=$gross;
            if(!$entry){$allocations[]=$reserved[]=self::allocate($op,$l,$row,'domains:closed:'.$op->id.':receipt:',$gross,$prepared);continue;}
            if(!is_string($row->transaction_id)||$row->transaction_id===''){throw new OperationRefused(OperationFailure::PaymentReview,'Original payment identity is missing. Check the invoice transaction before retrying.');}
            $allocations[]=['transaction_id'=>(int)$row->id,'gateway_id'=>(int)$row->gateway_id,'receipt'=>$row->transaction_id,
                'key'=>'domains:closed:'.$op->id.':receipt:'.hash('sha256',$row->transaction_id),
                'gateway_key'=>self::CLOSED_ALLOCATION,'amount_minor'=>$gross];
        }
        if(!$allocations){return false;}
        $plan=['amount'=>PricingRule::decimal($minor),'currency'=>'USD','payments'=>$payments,'to'=>'original_payment',
            'allocations'=>$allocations,'bridge_minor'=>0,'credit_id'=>null,'at'=>$now->format(DATE_ATOM)];
        Operations::apply($op, OperationEvent::Note, ['funding'=>[...($op->funding??[]),'late_credits'=>[...($op->funding['late_credits']??[]),$plan]]]);
        if($reserved){self::requireLedger($op,$l);}
        return true;
    }
    public static function increment(Operation $op): string
    { return isset($op->funding['refund'])?'late:'.count($op->funding['late_credits']??[]):self::REFUND_INCREMENT; }

    public static function retain(Operation $op,array $plan): void
    {
        $f=$op->funding??[];
        if(isset($f['refund'])){
            $f['late_credits']=[...($f['late_credits']??[]),array_intersect_key($plan,array_flip(['payments','amount','currency','to','allocations','bridge_minor','credit_id','at']))];
        }else{$f['refund']=$plan;}
        Operations::apply($op, OperationEvent::Note, ['funding'=>$f]);
    }

    public static function lineDebt(Operation $op): int
    { return $op->funding['waiver_minor']??PricingRule::minor($op->amount); }

    /** A completed earlier return does not extinguish the rest of an issued line. */
    public static function remainingLine(Operation $op,array $money): int
    {
        return self::outstanding($op,$money)>0?0:max(0,self::lineDebt($op)-self::returnedMinor($op,$money));
    }

    public static function returnedMinor(Operation $op,array $money): int
    {
        $done=self::completedMinor($op,$money);
        foreach(self::effective($op) as $plan){$done+=array_sum(self::split($plan));}
        return max(0,$done-array_sum(array_column($op->funding['dispute_holds']??[],'removed_minor')));
    }

    public static function retryableLine(Operation $op): bool
    {
        try{
            if(self::malformed($op)){return false;}
            if(!array_key_exists('refund',$op->funding??[])){return !self::plans($op);}
            $money=InvoiceMoney::project((int)$op->invoice_id);return self::remainingLine($op,$money)>0&&$money['returnable']>0;
        }catch(\Throwable){return false;}
    }

    public static function plans(Operation $op): array
    {
        return array_values(array_filter(self::returns($op),fn($p)=>($p['to']??null)==='original_payment'));
    }
    /** Active allocations and actual per-receipt coverage; stored plans remain immutable. */
    public static function effective(Operation $op): array
    {
        $plans=self::returns($op);
        foreach($plans as &$p){
            if(self::amount($p)===null){throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records do not agree. Review the invoice and credit history before retrying.');}
            foreach($p['allocations']??[] as $i=>$a){
                $r=$op->funding['released'][$a['key']]??null;
                if($r===null){continue;}
                $credit=$r['credit_minor']??null;
                if(!is_int($credit)||$credit<0||$credit>$a['amount_minor']){throw new OperationRefused(OperationFailure::PaymentReview,'Released credit amount is invalid. Review the invoice and credit history before retrying.');}
                $drop=$a['amount_minor']-$credit;$p['amount']=PricingRule::decimal(PricingRule::minor($p['amount'])-$drop);
                $p['bridge_minor']+=$credit;unset($p['allocations'][$i]);
                if($credit>0){$p['credit_id']=$r['credit_id']??null;}
                foreach($p['payments'] as &$payment){if($payment['id']===$a['transaction_id']){$payment['amount_minor']-=$drop;break;}}unset($payment);
            }
        }unset($p);
        return $plans;
    }
    /** Isolate the original refund and its retained allocation results from later returns. */
    public static function originalRefund(Operation $op): Operation
    {
        $original=clone $op;$refund=$op->funding['refund']??null;
        $claim = array_intersect_key($op->funding ?? [], ['claim' => true, 'seal' => true]);
        $original->funding=[...$claim,'refund'=>$refund,'released'=>array_intersect_key(
            $op->funding['released']??[],array_flip(array_column($refund['allocations']??[],'key')))];
        return $original;
    }
    /** Every retained return, the refund first and then each late credit. */
    private static function returns(Operation $op): array
    {
        $funding=$op->receiptFunding();
        return [...array_values(array_intersect_key($funding,['refund'=>true])),...($funding['late_credits']??[])];
    }
    /** A retained original-payment plan's bridge credit in minor units. Null when the bridge is missing, not a nonnegative
     * integer, an allocation lacks its key or a positive integer amount, or bridge plus allocations differs from the plan
     * amount: the plan then needs staff review. */
    public static function bridge(array $plan): ?int
    {
        $bridge=$plan['bridge_minor']??null;
        if(!is_int($bridge)||$bridge<0||!is_array($plan['allocations']??null)){return null;}
        $total=$bridge;
        foreach($plan['allocations'] as $a){
            $minor=is_array($a)?($a['amount_minor']??null):null;
            if(!is_int($minor)||$minor<=0||!is_string($a['key']??null)||$a['key']===''){return null;}
            $total+=$minor;
        }
        try{return PricingRule::minor($plan['amount']??null)===$total?$bridge:null;}catch(\Throwable){return null;}
    }
    /** A retained return's amount in minor units. Null when its amount or paid-row coverage cannot be read, or an
     * original-payment plan does not balance: the return then needs staff review. */
    public static function amount(mixed $return): ?int
    {
        if(!is_array($return)||!is_array($payments=$return['payments']??null)){return null;}
        foreach($payments as $p){if(!is_array($p)||!is_int($p['id']??null)||!is_int($p['amount_minor']??null)){return null;}}
        if(($return['to']??null)==='original_payment'&&self::bridge($return)===null){return null;}
        try{return PricingRule::minor($return['amount']??null);}catch(\Throwable){return null;}
    }
    /** Exact positive payment shares left for local credit after owner allocations. */
    public static function split(array $plan): array
    {
        $minor=self::amount($plan);$split=[];
        if($minor===null||$minor<0){throw new OperationRefused(OperationFailure::PaymentReview,'Payment return amounts do not agree. Review the invoice and credit history.');}
        foreach($plan['payments'] as $p){
            if($p['id']<=0||$p['amount_minor']<0||isset($split[$p['id']])){throw new OperationRefused(OperationFailure::PaymentReview,'Payment return shares do not agree. Review the invoice and credit history.');}
            $split[$p['id']]=$p['amount_minor'];
        }
        foreach($plan['allocations']??[] as $a){$split[$a['transaction_id']]=($split[$a['transaction_id']]??0)-$a['amount_minor'];}
        $local=($plan['to']??null)==='original_payment'?self::bridge($plan):$minor;
        if(min([0,...$split])<0||array_sum($split)!==$local){throw new OperationRefused(OperationFailure::PaymentReview,'Payment return shares do not agree. Review the invoice and credit history.');}
        return array_filter($split);
    }

    /** Historical local credit IDs and shares are bound by the signed native rows. Gateway credit has its own owner. */
    public static function creditShares(Operation $op,array $money,bool $gateway=true): array
    {
        $shares=[];
        $add=static function($id,$credit,$minor)use(&$shares):void{if($minor>0){$shares[$id][$credit]=($shares[$id][$credit]??0)+$minor;}};
        foreach(self::returns($op) as $plan){
            foreach(self::split($plan) as $id=>$minor){$add($id,$plan['credit_id'],$minor);}
            foreach($plan['allocations']??[] as $a){
                $e=InvoiceMoney::ledgerAllocation($money,$a,$a['gateway_key']??$a['key']);
                $release=$op->funding['released'][$a['key']]??null;
                if($release){$add($a['transaction_id'],$release['credit_id'],$release['credit_minor']);}
                elseif($gateway&&($e['state']??null)==='credited'){$add($a['transaction_id'],$e['credit_id'],$e['completed_minor']);}
            }
        }
        return $shares;
    }
    /** Shape check for retained complimentary receipt credits. Settlement still needs the native receipt and credit rows. */
    public static function complimentaryCredits(Operation $op): ?array
    {
        $funding = $op->funding ?? [];
        if (!array_key_exists('late_credits', $funding)) { return ['credits' => [], 'payments' => []]; }
        $history = $funding['late_credits'];
        if ($op->funding_basis !== 'complimentary' || !in_array($op->action, ['register', 'transfer', 'renew'], true)
            || $op->invoice_id === null || $op->invoice_item_id === null
            || !is_array($history) || $history === []) { return null; }
        return self::accountCredits($history);
    }
    private static function accountCredits(array $history): ?array
    {
        if (!array_is_list($history)) { return null; }
        $credits = $payments = [];
        foreach ($history as $entry) {
            $amount = self::amount($entry);
            if ($amount === null || $amount <= 0 || PricingRule::decimal($amount) !== $entry['amount']
                || ($entry['to'] ?? null) !== 'account_credit' || ($entry['currency'] ?? null) !== 'USD'
                || array_diff(array_keys($entry), ['payments', 'amount', 'currency', 'to', 'credit_id', 'at'])
                || !is_int($entry['credit_id'] ?? null) || $entry['credit_id'] <= 0
                || !is_string($entry['at'] ?? null) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/D', $entry['at'])
                || !array_is_list($entry['payments'])) { return null; }
            $credits[$entry['credit_id']] = true;
            $allocated = [];
            foreach ($entry['payments'] as $payment) {
                $id = $payment['id']; $minor = $payment['amount_minor'];
                if ($id <= 0 || $minor <= 0 || isset($allocated[$id]) || array_diff(array_keys($payment), ['id', 'amount_minor'])) { return null; }
                $allocated[$id] = $minor;
                $total = ($payments[$id] ?? 0) + $minor;
                if (!is_int($total)) { return null; }
                $payments[$id] = $total;
            }
            if (array_sum($allocated) !== $amount) { return null; }
        }
        return ['credits' => array_keys($credits), 'payments' => $payments];
    }
    /** Corroborate the ownership and payment identities of incremental returns on a dedicated closed invoice. */
    public static function requireClosedHistory(Operation $op, Invoice $invoice, array $money, ?Credit $credit): void
    {
        $funding = $op->funding ?? [];
        $history = $funding['late_credits'] ?? [];
        $released = $funding['released'] ?? [];
        if (!is_array($history) || !array_is_list($history) || !is_array($released)) {
            throw new OperationRefused(OperationFailure::PaymentReview,'Closed payment return history is invalid. Reconcile the invoice and credit history before retrying.');
        }
        $cash = $allocations = [];
        foreach ($history as $plan) {
            if (($plan['to'] ?? null) === 'account_credit') { $cash[] = $plan; continue; }
            $minor = self::amount($plan);
            if (($plan['to'] ?? null) !== 'original_payment' || ($plan['currency'] ?? null) !== 'USD'
                || $minor === null || $minor <= 0 || self::bridge($plan) !== 0) {
                throw new OperationRefused(OperationFailure::PaymentReview,'Closed payment return is invalid. Review the invoice and payment history.');
            }
            $payments = array_column($plan['payments'], 'amount_minor', 'id');
            foreach ($plan['allocations'] as $a) {
                $id = $a['transaction_id'];
                if (isset($allocations[$a['key']]) || ($payments[$id] ?? null) !== $a['amount_minor']) {
                    throw new OperationRefused(OperationFailure::PaymentReview,'Closed payment return changed. Reconcile the original payment before retrying.');
                }
                unset($payments[$id]);
                $allocations[$a['key']] = true;
            }
            if ($payments || count($plan['payments']) !== count($plan['allocations'])) {
                throw new OperationRefused(OperationFailure::PaymentReview,'Closed payment return is incomplete. Reconcile the original payment before retrying.');
            }
        }
        $account = self::accountCredits($cash);
        if ($account === null || array_diff_key($released, $allocations)) {
            throw new OperationRefused(OperationFailure::PaymentReview,'Closed payment return history is invalid. Reconcile the invoice and credit history before retrying.');
        }
        foreach ($account['payments'] as $id => $minor) {
            if ($minor > ($money['receipts'][$id]['gross'] ?? 0)) {
                throw new OperationRefused(OperationFailure::PaymentReview,'Closed payment credit exceeds its payment. Review the credit history.');
            }
        }
        // A release that credited money must name the customer's own credit, like an account credit entry.
        $released = array_values(array_map(fn ($r) => $r['credit_id'] ?? null, array_filter($released, fn ($r) => ($r['credit_minor'] ?? 0) > 0)));
        if (!self::ownsCredits($invoice, [...$account['credits'], ...$released], $credit)) {
            throw new OperationRefused(OperationFailure::PaymentReview,'Closed payment credit owner changed. Review the credit account before retrying.');
        }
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
    /** Any retained return, refund or late credit, that cannot be read stays with staff: callers check this before any
     * amount, allocation or coverage arithmetic. */
    public static function malformed(Operation $op): bool
    {
        foreach(self::returns($op) as $r){if(self::amount($r)===null){return true;}}
        return false;
    }
    /** A retained refund whose original payment or account-credit return has finished. Unreadable evidence stays under review. */
    public static function settled(Operation $op,?array $money=null): bool
    { try{return isset($op->funding['refund'])&&!self::malformed($op)&&self::outstanding($op,$money??InvoiceMoney::project((int)$op->invoice_id))===0;}catch(\DomainException){return false;} }
    /** Local released evidence cannot be replaced by retrying the refund. */
    public static function releasedUnreadable(Operation $op): bool
    { if(self::malformed($op)){return false;} try{self::effective($op);return false;}catch(\DomainException){return true;} }
    /** Allocations the owner has not completed reserve funds; completed ones have their matched native reversal. */
    public static function outstanding(Operation $op,?array $money=null): int { return self::sum($op,$money,false); }
    /** Completed allocations for retained return reporting. */
    public static function completedMinor(Operation $op,array $money): int { return self::sum($op,$money,true); }
    private static function sum(Operation $op,?array $money,bool $completed): int
    {
        $minor=0;
        foreach(self::allocations($op,$money) as [$a,$e]){if(self::done($e)===$completed){$minor+=$completed?$e['completed_minor']:$a['amount_minor'];}}
        return $minor;
    }
    /** Completed returns and automatic closed receipts are an expected pair, not new acquisition activity. */
    public static function activityTransactions(Operation $op,\Illuminate\Support\Collection $transactions,array $money): \Illuminate\Support\Collection
    {
        $keys=$ids=[];$original=array_column($op->policy['native_acquisition_closure']['payments']??[],0);
        foreach(self::allocations($op,$money) as [$a,$e]){
            if(self::done($e)){if($e['state']==='credited'){$keys[]=$e['return_key'];}if(isset($a['gateway_key'])&&!in_array($a['transaction_id'],$original,true)&&$e['completed_minor']===$money['receipts'][$a['transaction_id']]['gross']){$ids[]=$a['transaction_id'];}}
        }
        return $transactions->whereNotIn('transaction_id',$keys)->whereNotIn('id',$ids)
            ->reject(fn($row)=>$row->is_credit_transaction&&str_starts_with($row->transaction_id??'','domains-credit:'.$op->id.':'));
    }
    /** Each active allocation with the owner's ledger row from one invoice record. InvoiceMoney::record() proves the matched
     * native reversal of a completed row. Without a caller record this reads the plain projection once and shares it through
     * $money. A missing row or unreadable ledger needs review: never completed, never available funds. */
    public static function allocations(Operation $op,?array &$money=null): array
    {
        $out=[];self::effective($op);
        // Released shares are checked too: the owner must still show their void, or the credit that replaced them needs review.
        foreach(self::returns($op) as $p){foreach($p['allocations']??[] as $a){
            try{$money??=InvoiceMoney::project((int)$op->invoice_id);}catch(\Throwable $e){throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records do not agree. Reconcile them with the gateway before retrying.',$e);}
            $e=InvoiceMoney::ledgerAllocation($money,$a,$a['gateway_key']??$a['key']);
            $released=isset($op->funding['released'][$a['key']]);
            if(!$e||(int)$e['amount_minor']!==$a['amount_minor']||$released&&$e['state']!=='void'){throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records do not agree. Reconcile them with the gateway before retrying.');}
            if(!$released){$out[]=[$a,$e];}
        }}
        return $out;
    }
    private static function done(array $entry): bool { return in_array($entry['state'],['refunded','credited'],true); }
    /** Inside close(): the plan just saved matches the owner's current ledger by exact key and amount. */
    private static function requireLedger(Operation $op,array $l): void
    { InvoiceMoney::lockedRecord($l,(int)$op->invoice_id,Operation::where('invoice_id',$op->invoice_id)->orderBy('id')->get()); }
    public static function summary(Operation $op,?array $money=null): ?array
    {
        $plans=self::plans($op);if(!$plans){return null;}$states=[];$bridge=0;$card=0;
        if(self::malformed($op)){return self::REVIEW;}
        try{$money??=InvoiceMoney::project((int)$op->invoice_id);}
        catch(\Throwable){return self::REVIEW;}
        if($money['N']<0){return self::REVIEW;}
        try{$effective=self::effective($op);$allocations=self::allocations($op,$money);}catch(\DomainException){return self::REVIEW;}
        foreach($effective as $p){$bridge+=($p['to']??null)==='account_credit'?PricingRule::minor($p['amount']):($p['bridge_minor']??0);}
        foreach ($allocations as [$a, $e]) {
            $states[] = $state = $e['state'];
            if ($state === 'refunded') { $card += $e['completed_minor']; } elseif ($state === 'credited') { $bridge += $e['completed_minor']; }
        }
        if(!$states&&$bridge===0){return self::ZERO;}
        if(array_intersect($states,['review'])){return self::REVIEW;}
        if(array_diff($states,['refunded','credited'])){return ['Refund processing','The refund is not finished yet. We check its progress automatically.'];}
        // Words that say the return is account credit are wrong once a lost dispute removed credit from this order's receipt.
        if($bridge>0&&DisputeRecoveries::creditRemoved($op)){return self::REVIEW;}
        // The recorded amounts: card allocations the gateway refunded, and bridge plus credited allocations as account credit.
        $refunded=MoneyDisplay::charge($card).' refunded to the original payment';$credited=self::credited($bridge);
        return match(true){$card>0&&$bridge>0=>['Money returned',$refunded.' and '.$credited],$card>0=>['Refunded',$refunded.'.'],default=>['Credit added',$credited]};
    }
    /** The customer's summary: a recorded zero return has no customer words, so the page keeps it under review. */
    public static function customerSummary(Operation $op): ?array { $s=self::summary($op);return $s===self::ZERO?null:$s; }
    /** The recorded account credit, in the same words on customer and staff pages. */
    public static function credited(int $minor): string { return MoneyDisplay::charge($minor).' added to account credit.'; }
    private static function requireReceipt(Operation $op, Domain $domain, ?InvoiceTransaction $row, ?Invoice $invoice, array $allocation): void
    {
        if (!$row || $row->invoice_id !== $op->invoice_id || (int) $row->gateway_id !== $allocation['gateway_id']
            || $row->transaction_id !== $allocation['receipt'] || $row->status !== InvoiceTransactionStatus::Succeeded
            || !StripeGateway::known($row->gateway)) {
            throw new OperationRefused(OperationFailure::PaymentReview,'Original payment identity changed. Review the invoice transaction before retrying.');
        }
        if (!$invoice || (int) $invoice->user_id !== (int) $domain->user_id || $invoice->currency_code !== $op->currency) {
            throw new OperationRefused(OperationFailure::PaymentReview,'Payment owner or currency changed. Review the invoice before retrying.');
        }
    }

    /** Each paid purchase staff approval records the current proof of its original-payment return. */
    public static function purchaseReview(Operation $op, Domain $domain): ?array
    {
        $plan = $op->receiptFunding()['refund'] ?? null;
        if (($plan['to'] ?? null) !== 'original_payment' || !in_array($op->action, ['register', 'transfer'], true)) { return null; }
        $proof = RefundProof::purchaseReturn($op, $domain);
        return $proof === null ? null : ['proof' => $proof];
    }

    /** The one Domains step after Close: credit a voided allocation's remaining share once. AE Stripe owns every other return
     * state, so pending or review is no repair here. Each posting is one money decision on the order's invoice. Contention
     * retries it once; a second defers it without a new repair for contention. Its refund scan runs release again.
     * Returns only the new local credit. */
    public static function release(int $id,\DateTimeImmutable $now,string $retryRecord,?bool &$deferred=null): ?array
    {
        $deferred=false;OperationClaims::outside();$seen=Operation::findOrFail($id);$plans=self::plans($seen);
        if(!$plans){return null;}
        // An unbalanced plan stays with staff: no automatic resolution until it is reviewed.
        if(self::malformed($seen)){RefundRepairs::failed($id,$now->getTimestamp());return null;}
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
            $failure=null;$minor=0;
            foreach(collect($plans)->flatMap(fn($p)=>$p['allocations'])->all() as $a){
                if(isset($seen->funding['released'][$a['key']])){continue;}
                try{
                    // One locked read before the posting; the credit and its write-once marker commit together, even for zero.
                    $r=$phase(static function(Operation $op,array $l)use($plans,$a,$now):int {
                        if(self::plans($op)!==$plans){throw new OperationRefused(OperationFailure::PaymentReview,'Payment return changed. Refresh the request and review its payments before retrying.');}
                        if(isset($op->funding['released'][$a['key']])){return 0;}
                        $money=InvoiceMoney::load($l,(int)$op->invoice_id);
                        $e=InvoiceMoney::ledgerAllocation($money,$a,$a['gateway_key']??$a['key'])??throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records do not agree. Reconcile them with the gateway before retrying.');
                        if($e['state']!=='void'){return 0;}
                        InvoiceMoney::requireDebt($money);
                        if($money['ownerHold']||InvoiceMoney::returnBlocked($money)){return 0;}
                        $minor=min($a['amount_minor'],array_sum(InvoiceMoney::heldFor($money,$a['transaction_id'])));
                        $credit=$l['credit']??new Credit(['user_id'=>$l['user']->id,'currency_code'=>'USD','amount'=>'0.00']);
                        if($minor>0){$credit->amount=PricingRule::decimal(PricingRule::minor($credit->amount)+$minor);$credit->save();
                            InvoiceMoney::transfer($op,$l,'void:'.hash('sha256',$a['key']),-$minor,$credit,[$a['transaction_id']=>$minor]);}
                        Operations::apply($op, OperationEvent::Note, ['funding'=>[...$op->funding,'released'=>[...($op->funding['released']??[]),$a['key']=>['credit_minor'=>$minor,'credit_id'=>$credit->id,'at'=>$now->format(DATE_ATOM)]]]]);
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
