<?php
// Adapted from Enom 444f31c staff activity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\{Admin\Support\Facts, Holding\Customer\DomainStateInputs, Models\Operation, Presentation\Missing, Presentation\State};
use Paymenter\Extensions\Servers\Domains\Money\{Complimentary\ComplimentaryCosts, MoneyDisplay, Returns\ReceiptReturns, Returns\RefundCandidates, Returns\ReturnOutcome};
use Paymenter\Extensions\Servers\Domains\Operations\{Authority\OperationEvent, Reconciliation\CapturedChargeReview, Reconciliation\OperationTerminalProof, Work\BalanceRetries};
use Paymenter\Extensions\Servers\Domains\{Registration\Checkout\UnpaidAcquisitionProof, Registration\Execution\ContactProfileHold, Renewal\Execution\RenewalAttempt};
/** The request page's money rows: invoice, refund and registrar cost. Each adds to the page's facts, so a read that fails keeps the rows already found. */
final class RequestMoney
{
    /** Staff words for a credit record that cannot be read or is still blocked; customers see ReceiptReturns::REVIEW. */
    private const CREDIT_CHECK=['Refund needs review','Check the invoice payment and the customer\'s account credit. Do not return it again.'];
    /** The invoice rows. Returns the reads the refund rows use: the invoice's reversals and its money. */
    public static function invoice(Operation $op, array &$out): array
    {
        $reversals=[];$invoice=null;$projected=null;
        $out['invoice']=$op->invoice_id ? Facts::invoiceName((int)$op->invoice_id) : null;
        if ($op->invoice_id) {
            // The preloaded invoice has only id and status. Amount and reversal reads need the full row.
            $invoice = \App\Models\Invoice::find($op->invoice_id);
            $out['payment_reversed'] = self::paymentReversed($invoice, $reversals);
            try{if($invoice){$projected=\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project($invoice);}}catch(\Throwable){}
            $out['invoice_state'] = self::invoiceState($op, $invoice, $reversals, $projected);
        }
        $out['invoice_sub']=$op->invoice_id ? null : Missing::NO_INVOICE;
        return [$reversals,$projected];
    }
    public static function refund(Operation $op, array &$out, array $p, bool $paid, bool $costs, ?array $reversals, ?array $projected): void
    {
        // The refund row appears once money is in question: a refund was recorded, one is possible, or a paid request ended.
        $closed=$op->state==='rejected'; $neverPaid=UnpaidAcquisitionProof::neverPaid($op)||RefundCandidates::nothingArrived($op);
        ['facts'=>$row,'waits'=>$waits]=self::refundRow($op,$p,$paid,$closed,$neverPaid); $out=[...$out,...$row];
        if($closed&&$op->returnDecided()&&RefundCandidates::matches($op)){$out['refund_fix']='credit';}
        $none=($out['refund']??null)==='No credit added';
        if(!$neverPaid&&(!$none||$waits)&&($limit=self::refundLimit($op,$none))!==null){$out['refund_sub']=trim(($out['refund_sub']??'').' '.$limit);}
        if($costs&&$op->moneyRecorded()){
            try{if($reversals===null){throw new \DomainException('Invoice reversals unavailable.');}$context=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReversals::summary($op,$reversals);if($context!==null){$out['refund_sub']=trim(($out['refund_sub']??'').' '.$context);}}
            catch(\Throwable){$out['refund_sub']=trim(($out['refund_sub']??'').' Couldn’t read refunds. Check the invoice payments.');}
        }
        // A closed request whose payment a lost dispute already took back: nothing was left to credit, and that is no staff step.
        // Only when the disputes took the whole payment and nothing is left. Otherwise the refund row keeps its next step.
        // The Payment row already shows the invoice loss.
        if ($op->state==='rejected'&&($out['refund']??null)==='No credit added'&&is_array($reversals)&&$projected!==null
            &&($total=array_sum(array_column($projected['receipts'],'gross')))>0
            &&array_sum(array_map(fn($r)=>[$r['kind']??null,$r['status']??null]===['dispute','lost']&&is_int($r['amount_minor']??null)?($r['actual_minor']??0):0,$reversals))>=$total
            &&($nothing=self::nothingLeft($projected))!==null) {
            $out['refund_sub']=$nothing;
        }
    }
    public static function cost(Operation $op, array &$out, ?RenewalAttempt $r, array $p, bool $paid, bool $untouched, bool $purchase, bool $unknown): void
    {
        $c=$op->cost??[];
        $exact=static fn(mixed $amount, mixed $currency)=>is_string($amount)&&is_string($currency)&&ctype_digit($amount[0]??'') ? MoneyDisplay::exact($amount,$currency) : null;
        [$actual,$quote]=self::costQuote($op,$r,$p,$c,$untouched,$purchase,$exact);
        if ($paid||isset($c['actual'])) {
            $out['cost']=$actual??($unknown&&$quote!==null?'Not confirmed':null);
            $out['cost_sub']=$out['registrar_refund'] ?? $quote ?? ($actual===null ? 'No cost recorded. Check at the registrar.' : null);
            // This request's own margin alert: another renewal's loss on the same domain is not this request's cost.
            if(\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::open([$op->domain_id])->where('operation_id',$op->id)->where('code','below_cost')->exists()
                &&\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::price($op,$op->domain,'below_cost')!==\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::CLEAR){
                $out['cost_sub']=trim(($out['cost_sub']??'').' '.\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::LABELS['below_cost']);
            }
            if(\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections::proved($op,$op->domain)
                && ($attempt = \Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer::attempt($op))
                && ($answer = \Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer::latest($attempt)?->answer)) {
                $out['cost_sub']='Registrar charge '.($exact($answer['charge'],'USD')??'Unknown').'; registrar refund '.($exact($answer['registrar_refund'],'USD')??'Unknown').'. We cover the failed fee.';
            }
        }
        if (CapturedChargeReview::hasProof($op)&&($observations=$p['captured_charge_observations']??[])) {
            $last=end($observations);
            $latest=$exact($last['proof']['charge']['amount']??null,$last['proof']['charge']['currency']??null);
            $read=$latest===null?'Latest check inconclusive':($latest===$out['cost']?'Same amount on recheck':'Latest check '.$latest);
            $out['cost_sub']=isset($out['cost_sub'])?$out['cost_sub'].(str_ends_with($out['cost_sub'],'.')?' '.$read:', '.lcfirst($read)).'.':$read.'.';
        }
    }
    /** What the refund row says, and whether credit can still be added. */
    private static function refundRow(Operation $op, array $p, bool $paid, bool $closed, bool $neverPaid): array
    {
        $out=[]; $waits=false;
        if ($neverPaid) { /* No money moved, so no refund row. */ }
        elseif ($status=ReceiptReturns::status($op)) {
            // A return to the card is a refund, not credit, so the row is named for what happened.
            $returned=ReceiptReturns::words($status); $out['refund_label']=in_array($status[0],['credited','zero'],true)?'Credit':'Refund';
            // The customer's words, with the recorded amounts. A finished card refund only says where the money went: its row is named Refund. A return under review gets the staff step.
            [$out['refund'],$out['refund_sub']]=match($status[0]){'refunded'=>[MoneyDisplay::charge($status[1]).' to the card',null],
                'review'=>[$returned[0],'Check the refund alert. Don’t refund it again.'],default=>$returned};
        }
        elseif ($op->moneyRecorded()) {
            try{$money=\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$op->invoice_id);
                [$out['refund'],$out['refund_sub']]=ReturnOutcome::of($op,$money)->pending()===0?self::creditWords($op,$money):self::CREDIT_CHECK;
            }catch(\Throwable){[$out['refund'],$out['refund_sub']]=self::CREDIT_CHECK;}
        }
        elseif (RefundCandidates::matches($op) || ($p['renewal_execution']['refundable_later']??false)===true) {
            $out['refund']='No credit added'; $out['refund_fix']=$op->state==='held' ? 'refund' : 'credit'; $waits=true;
        }
        elseif ($paid && $op->state==='rejected' && $op->funding_basis!=='paid_invoice') { [$out['refund'],$out['refund_sub']]=[null,Missing::NO_PAID_INVOICE]; }
        elseif ($closed && $op->funding_basis==='paid_invoice') {
            // Only the closed unpaid order sweep returns these; a rejected transfer gets no refund.
            $out['refund']='No credit added'; $waits=$op->safe_code===\Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof::CODE;
        }
        return ['facts'=>$out,'waits'=>$waits];
    }
    /** The registrar cost shown and the quote beside it: what it cost, the most it can cost, or not charged. */
    private static function costQuote(Operation $op, ?RenewalAttempt $r, array $p, array $c, bool $untouched, bool $purchase, \Closure $exact): array
    {
        $actual=$exact($c['actual']['amount']??null,$c['actual']['currency']??null);
        // Renewals authorize a fresh registrar cost at the seal; checkout estimates stay a separate quote.
        $quote=$op->action==='renew'
            ? (($cost=$r->authorizedCost())&&$cost->currency==='USD'&&($m=MoneyDisplay::exact($cost->amount)) ? 'Maximum cost: '.$m : null)
            : (($m=$exact($c['estimated']??null,$c['currency']??null)) && ($op->state!=='succeeded'||$m!==$actual) ? 'Estimated '.$m : null);
        // A local reservation refusal leaves an estimate and no registrar charge to read.
        if ($actual===null && $purchase && (BalanceRetries::pending($op) || $op->safe_code==='above_spend_limit')) { return [$quote??'Not charged yet',null]; }
        // Credit needs proof the request was never sent, so neither has a cost to miss.
        if ($actual===null&&$op->state==='rejected'&&$op->moneyRecorded()) { [$actual,$quote]=['Not charged',null]; }
        // A request never sent has no cost to miss. A renewal's saved cap is a spending limit, not a cost.
        $unsent=$actual===null&&($untouched&&StaffReviewHistory::startedAt($op)===null&&$op->provider_order_id===null&&!array_key_exists('dispatch_attempted_at',$p)
            &&in_array($op->state,OperationEvent::UNSENT,true)
            ||($op->state==='queued'||$op->state==='held'&&in_array($op->safe_code,ContactProfileHold::HOLDS,true))&&(ContactProfileHold::unsent($op)||ContactProfileHold::awaitingReadback($op)||ContactProfileHold::unanswered($op)));
        if ($unsent) {
            $actual='Not charged yet';
            if ($op->action==='renew'&&($p['renewal']['cost_cap']['currency']??null)==='USD'&&($m=$exact($p['renewal']['cost_cap']['amount']??null,'USD'))) { $quote='Spending limit '.$m; }
            elseif($quote!==null){
                $cap=isset($p['account_complimentary'])&&isset($c['estimated'])?ComplimentaryCosts::cap($op,(string)$c['estimated']):null;
                $quote.=$cap!==null&&\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney::compare($cap,(string)$c['estimated'])>0
                    ?', up to '.$exact($cap,'USD').' approved.'
                    :', the most it can cost.';
            }
        }
        // An unpaid request closed with its unsent proof never cost anything.
        $closedUnsent=$op->state==='rejected'&&in_array($op->safe_code,['renewal_cancelled_unpaid',UnpaidAcquisitionProof::CODE],true)&&($r?$r->closedUnsent():$purchase
            && OperationTerminalProof::acquisitionAuditMatches($op,'unpaid_closed',UnpaidAcquisitionProof::terminalEvidence($op))===true)&&!array_key_exists('dispatch_attempted_at',$p);
        if ($actual===null&&$closedUnsent) { [$actual,$quote]=['Not charged',null]; }
        return [$actual,$quote];
    }
    /** The invoice's own state in a word: Refunded only once everything paid on it went back. This request's own return
     * has its own Refund row, so refunding one domain of a shared invoice leaves the invoice Paid. */
    private static function invoiceState(Operation $op, ?\App\Models\Invoice $invoice, ?array $reversals, ?array $money): ?string
    {
        if($invoice?->status==='paid'&&$money!==null){
            try{
                $paid=array_sum(array_column($money['receipts'],'gross'));
                $original=ReceiptReturns::firstOnly($op,$money);
                // What actually went back: a share released after a lost dispute no longer counts as refunded.
                $sent=$op->returnTo()==='original_payment'?ReturnOutcome::of($op,$original)->completed():null;
                if((ReceiptReturns::status($op,$original)[0]??null)==='refunded'&&$sent!==null&&$sent>0&&$sent>=$paid){return 'Refunded';}
                $minor=0;foreach($reversals??[] as $row){
                if(($row['kind']??null)==='refund'&&($row['status']??null)==='refunded'&&is_int($row['actual_minor']??null)&&$row['actual_minor']>0){$minor+=$row['actual_minor'];}
            }if($minor>0&&$minor>=$paid){return 'Refunded';}}catch(\Throwable){}
        }
        if($invoice?->status==='pending'&&DomainStateInputs::processing($invoice->transactions,$invoice)){return State::PaymentProcessing->label();}
        return match($invoice?->status){'paid'=>'Paid','pending'=>'Unpaid','cancelled'=>'Cancelled',default=>null};
    }
    /** Why staff see less returned than this request paid, from the money still held on its invoice. $none: nothing was
     * returned yet. Null when nothing limits the return or the invoice money cannot be read; other rows cover a read failure. */
    public static function refundLimit(Operation $op, bool $none, ?array $money=null): ?string
    {
        if(!$op->invoice_id||$op->funding_basis!=='paid_invoice'){return null;}
        try{
            $money??=\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$op->invoice_id);
            if(!$none){
                // What actually went back: a share released after a lost dispute is not part of the return, and money
                // returned later, such as account credit after a won dispute, is.
                // A closed return can be kept only as a late credit, with no refund record, so every retained return counts.
                $outcome=ReturnOutcome::of($op,$money);if($outcome->pending()>0){return null;}
                $minor=$outcome->returned();
                return $minor>0&&$minor<ReceiptReturns::lineDebt($op,$money)?'Only '.MoneyDisplay::charge($minor).' was returned for this charge.':null;
            }
        }catch(\Exception){return null;}
        if(array_filter($money['receipts'],fn($r)=>$r['review'])){return 'Waits for the open dispute or refund to settle.';}
        if($money['ownerHold']){return 'Waits for the account hold to be released.';}
        return self::nothingLeft($money);
    }
    /** The one test for these words: no money left on the invoice, no return or payment still on its way, no open dispute or
     * refund. The held amount can't tell: it is also 0 while money is blocked. */
    private static function nothingLeft(array $money): ?string
    {
        return $money['pool']<=0&&!$money['pending']&&!array_filter($money['receipts'],fn($r)=>$r['reserved']>0||$r['hold']||$r['review'])
            ?'Nothing left to return.':null;
    }
    private static function paymentReversed(?\App\Models\Invoice $invoice, ?array &$rows): ?array
    {
        if (!$invoice) { return null; }
        try { $rows=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReversals::forInvoice($invoice); }
        catch (\Throwable) { $rows=null;return ['words'=>null,'act'=>true]; }
        $lines=[];$act=false;$hold=null;
        $owner=$invoice->user;
        try{$open=$owner?\Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds::open($owner):[];}
        catch(\Throwable){return ['words'=>null,'act'=>true];}
        foreach ($rows as $r) {
            // Missing or invalid money is a payment read problem: never show it as zero.
            if (!is_int($r['amount_minor']??null) || $r['amount_minor']<0) { return ['words'=>null,'act'=>true]; }
            $amount=MoneyDisplay::charge($r['actual_minor']??$r['amount_minor']);
            $lost=[$r['kind']??null,$r['status']??null]===['dispute','lost'];
            $held=null;
            if($r['kind']==='dispute'&&$owner&&($id=$r['id']??null)){
                $held=collect($open)->first(fn($h)=>$h['dispute']==='stripe:dispute:'.$id);
                $held=$held?['state'=>'open','bill_invoice_id'=>$held['bill_invoice_id']]
                    :\Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds::released($owner,'stripe:dispute:'.$id);
            }
            if ($held!==null) { $hold=$hold===null||$hold['state']==='released'?$held:$hold; }
            $line=match ([$r['kind']??null,$r['status']??null]) {
                ['dispute','lost']=>$amount.' lost to a dispute',
                ['dispute','open'],['dispute','inquiry']=>$amount.' under dispute. Submit evidence in Stripe before the deadline',
                ['refund','refunded']=>$amount.' refunded to the original payment method',
                ['refund','open']=>'Refund of '.$amount.' in progress',
                ['refund','failed']=>'Refund of '.$amount.' failed',
                default=>null,
            };
            if ($line===null) { continue; }
            $lines[]=$line.'.';
            $act=$act||($lost?($held['state']??null)==='open':(($r['needs_review']??false)||$r['kind']==='dispute'||$r['status']==='failed'));
        }
        // The hold is added only when a lost dispute opened one, so a row with no hold keeps its words and act alone.
        return $lines?['words'=>implode(' ',array_unique($lines)),'act'=>$act,...($hold!==null?['hold'=>$hold]:[])]:null;
    }
    /** Money returned as account credit: the amount, and why it is credit and not a refund to the payment. A first return
     * to account credit the registrar answer did not choose means the card return was unavailable. */
    private static function creditWords(Operation $op, array $money): array
    {
        $minor=0;
        foreach (ReceiptReturns::returns($op,$money) as $p) { if ($p['to']==='account_credit') { $minor+=\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($p['amount']); } }
        $value=$minor>0?'Added to account credit: '.MoneyDisplay::charge($minor):'Added to account credit';
        $why=$op->returnTo()==='account_credit'&&!\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::creditOnly($op)?'Original payment couldn’t be refunded.':null;
        return [$value,$why];
    }
}
