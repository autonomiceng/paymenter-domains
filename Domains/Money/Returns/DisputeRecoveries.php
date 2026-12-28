<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, OperationWriter};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookDiagnostics;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDecisions};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Money\{Allocations\AccountCredit, Allocations\Posting, StripeGateway};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
use Paymenter\Extensions\Servers\Domains\Money\Native\{HoldingNativeLocks, InvoiceScope, MoneyOutcome, MoneyRequest, MoneyScope};
/** Lost bank disputes apply only unused returned credit to their bill. */
final readonly class DisputeRecoveries
{
    public function __construct(private Clock $clock) {}
    public static function key(string $code,string $dispute): string { return hash('sha256',$code.':'.$dispute); }
    /** The discovery cursor is the last loss read: its update time and payment allocation key. */
    private static function advance(array $cursor): void
    { FairDueScan::save('dispute_scan',0,['after_id'=>$cursor['at'],'pending'=>$cursor['key']]); }
    public function sweep(): void {$this->retry();$this->discover();}
    public function retry(): void
    {
        OperationClaims::outside();
        $q=DB::table('domains_obligation_alerts')->where('code','dispute_recovery')->whereNull('resolved_at');
        // Keep the invoice histories materialized together by the page reader bounded.
        $page=static function($rows)use(&$moneyFor):void{$moneyFor=InvoiceMoney::reader(Operation::whereIn('id',$rows->pluck('operation_id'))->pluck('invoice_id'));};
        foreach(FairDueScan::rows('dispute_retry',0,$q,25,null,$page) as $alert){
            try{
                $op=Operation::findOrFail($alert->operation_id);
                $record=$moneyFor((int)$op->invoice_id);
                foreach($record['ledger'] as $entry){
                    $id=self::dispute($entry);
                    if($id!==null&&hash_equals($alert->alert_key,self::key('dispute_recovery',$id))){$this->recover($entry);break;}
                }
            }catch(\Throwable){ /* Keep the retry record open; discovery has its own budget. */ }
        }
    }
    public function discover(): void
    {
        OperationClaims::outside();if(!$gateway=StripeGateway::discover(false)[0]??null){return;}
        $at=FairDueScan::position('dispute_scan');$cursor=['at'=>(int)$at->after_id,'key'=>(string)$at->pending];
        for($page=0;$page<10&&FairDueScan::room();$page++){
            try{$rows=StripeGateway::losses($gateway,(int)$cursor['at'],(string)$cursor['key']);}
            catch(\Throwable){HookDiagnostics::unavailable('Lost bank disputes','Stripe dispute read unavailable. Restore the paired extensions.',['Stripe dispute read']);return;}
            foreach($rows as $row){
                if(!FairDueScan::room()){return;}
                $row=(array)$row;
                $next=['at'=>(int)$row['updated_at'],'key'=>$row['payment_intent_id'].':'.$row['allocation_key']];
                $this->recover($row,$next);$cursor=$next;
            }
            if(count($rows)<100){break;}
        }
    }
    public static function dispute(array $entry): ?string
    {
        return ($entry['state']??null)==='lost'&&preg_match('/^stripe:dispute:(.+)$/D',$entry['allocation_key']??'',$m)?$m[1]:null;
    }
    public function recover(array $entry,?array $cursor=null): void
    {
        OperationClaims::outside();$id=self::dispute($entry)??throw new \DomainException('Lost dispute required.');
        $op=Operation::where('invoice_id',$entry['invoice_id'])->orderBy('id')->first();
        if(!$op){if($cursor!==null){self::advance($cursor);}return;}
        $d=$op->domain()->firstOrFail();
        $result=MoneyDecisions::run(new MoneyRequest($d,released:$d->reservation_name===null,scope:MoneyScope::Invoice,invoiceId:(int)$op->invoice_id,retryRecord:'dispute_recovery'),
            function(array $l)use($op,$entry,$cursor):bool {
                self::locked($l,(int)$op->invoice_id,$entry,$this->clock->now());
                if($cursor!==null){self::advance($cursor);}return true;
            });
        if(in_array($result->outcome,[MoneyOutcome::Deferred,MoneyOutcome::Failed],true)){
            // This transaction is the durable retry contract declared above. Failure stops discovery before its cursor moves.
            DB::transaction(function()use($op,$id,$cursor):void {
                self::recordRecovery($op,$id,$this->clock->now()->getTimestamp());
                if($cursor!==null){self::advance($cursor);}
            });
            return;
        }
        app(Reminders::class)->remind((int)$op->domain_id);
    }
    private static function recordRecovery(Operation $op,string $id,int $now,bool $retry=true): void
    {
        ObligationAlerts::recordDispute($op,self::key('dispute_recovery',$id),$now,$retry);
    }
    /** Receipts a lost dispute removed credit from, keyed by payment id, from every assessment on the invoice. */
    public static function removedReceipts(array $money): array
    { return array_fill_keys(array_column(array_filter($money['assessments'],fn($x)=>$x['removed']>0),'payment'),true); }
    /** True when a return plan paid from or allocated against a receipt in $removed: credit from it may be gone. */
    public static function planRemoved(array $plan,array $removed): bool
    {
        if(!$removed){return false;}
        foreach([...$plan['payments'],...$plan['allocations']] as $row){if(isset($removed[$row['transaction_id']??$row['id']])){return true;}}
        return false;
    }
    /** True when a lost dispute removed credit from any receipt this operation returned, recorded on it or on a peer. */
    public static function creditRemoved(Operation $op,array $money): bool
    {
        $removed=self::removedReceipts($money);
        foreach(ReceiptReturns::returns($op,$money) as $plan){if(self::planRemoved($plan,$removed)){return true;}}
        return false;
    }
    /** This dispute's total obligation on one receipt and the owed amount already assessed for it on any peer.
     * Only completed returns and credit count; reserved and pending allocations never create recovery debt.
     * Credit removed for this dispute is added back, so its own recovery never shrinks what it owes. */
    public static function obligation(array $money,string $id,int $receiptId,array $r,int $lost): array
    {
        $recorded=0;$own=0;
        foreach($money['assessments'] as $x){
            if($x['dispute']!==$id){continue;}
            $recorded+=$x['owed'];if($x['payment']===$receiptId){$own+=$x['removed'];}
        }
        return [min($lost,max(0,$r['credit']+$r['gatewayCredit']-($r['recovered']-$own)),
            max(0,$r['completed']+$r['external']+max(0,$lost-($r['disputeLosses']['stripe:dispute:'.$id]['amount_minor']??0))+$r['credit']-($r['recovered']-$own)-$r['gross'])),$recorded];
    }
    /** Reuses the caller's locks. No runner, remote sends or notices; load() uses this for a newly observed owed loss. */
    public static function locked(array $l,int $invoiceId,array $entry,\DateTimeImmutable $now,?array $money=null): void
    {
        if(DB::transactionLevel()<1||($l['advisory']??true)){throw new \LogicException('Dispute recovery requires holding locks.');}
        InvoiceScope::cover($l,$invoiceId);
        $id=self::dispute($entry)??throw new \DomainException('Lost dispute required.');
        $peers=HoldingNativeLocks::rows(Operation::where('invoice_id',$invoiceId));$op=$peers->firstOrFail();
        $invoice=$l['invoices']->firstWhere('id',$invoiceId);
        if(!$invoice||(int)$invoice->user_id!==(int)$entry['user_id']||strtoupper($entry['currency'])!==$invoice->currency_code){throw new \DomainException('Dispute invoice identity changed.');}
        $money??=InvoiceMoney::lockedRecord($l,$invoiceId,$peers);
        $lost=collect($money['ledger'])->first(fn($e)=>self::dispute($e)===$id&&$e['payment_intent_id']===$entry['payment_intent_id']);
        if(!$lost||(int)$lost['amount_minor']!==(int)$entry['amount_minor']){throw new \DomainException('Lost dispute evidence changed.');}
        self::recordRecovery($op,$id,$now->getTimestamp(),false);
        $receiptId=null;
        foreach($money['receipts'] as $pid=>$r){if($r['receipt']===$entry['payment_intent_id']&&$r['gateway_id']===$lost['gateway_id']){$receiptId=$pid;break;}}
        if($receiptId===null){throw new \DomainException('Original disputed payment is missing. Reconcile the invoice before retrying.');}
        $r=$money['receipts'][$receiptId];[$owed,$recorded]=self::obligation($money,$id,$receiptId,$r,(int)$entry['amount_minor']);
        $left=max(0,$owed-$recorded);$credit=$l['credit'];$unused=$credit?PricingRule::minor($credit->amount):0;
        $dispute=collect(AccountMoneyHolds::disputes($l['user']))->first(fn($row)=>$row['invoice_id']===$invoiceId&&$row['dispute']===$entry['allocation_key']);
        $billId=$dispute['bill_invoice_id']??null;$remaining=0;
        if($billId!==null&&$left>0&&$unused>0&&$dispute['state']==='lost'){
            InvoiceScope::cover($l,$billId);
            $bill=$l['invoices']->firstWhere('id',$billId);
            if(!$bill||(int)$bill->user_id!==(int)$invoice->user_id||$bill->currency_code!==$invoice->currency_code){
                throw new \DomainException('Dispute invoice changed. Review the bill before applying account credit.');
            }
            $bill->setRelation('items',$l['items']->where('invoice_id',$billId))->setRelation('transactions',$l['transactions']->where('invoice_id',$billId));
            if($bill->status==='pending'){$remaining=max(0,PricingRule::minor((string)$bill->remaining));}
        }
        foreach($peers as $peer){
            $shares=ReceiptReturns::creditShares($peer,$money)[$receiptId]??[];
            $share=array_sum($shares);
            if($credit&&array_diff(array_keys($shares),[$credit->id])&&$share>0&&$left>0){
                throw new \DomainException('The returned credit account changed. Review the invoice and credit history before recovering credit.');
            }
            $prior=array_filter($money['assessments'],fn($x)=>$x['operation_id']===(int)$peer->id&&$x['dispute']===$id);
            $amount=min($left,max(0,$share-array_sum(array_column($prior,'owed'))));if($amount===0){continue;}
            $removed=min($amount,$unused,$remaining);$unused-=$removed;$remaining-=$removed;$left-=$amount;
            // A later increment for the same dispute on this peer gets the next number; its decision row keeps what it owes.
            $increment=count($prior);
            $applied=[];
            if($removed>0){
                $posting=Posting::recovery($peer,$increment,$id,$receiptId,$removed,$billId);
                $credit=AccountCredit::post($l,$posting);
                $applied=['bill_invoice_id'=>$billId,'credit_key'=>InvoiceMoney::creditKey($peer->id,$posting->increment,$credit->id,$posting->split)];
            }
            OperationWriter::at($now)->recordMoneyDecision((int)$peer->id,OperationWriter::DISPUTE_ASSESSMENT,$increment.':'.$id,
                ['dispute'=>$id,'increment'=>$increment,'payment'=>$receiptId,'lost'=>(int)$entry['amount_minor'],'owed'=>$amount,...$applied]);
        }
        if($left>0){throw new \DomainException('Returned dispute shares need review.');}
        // An absent bill never spends later credit: the assessment above freezes this loss's amount.
        if($billId===null&&$owed>0&&($dispute['state']??null)!=='closed'){self::recordRecovery($op,$id,$now->getTimestamp());return;}
        ObligationAlerts::resolveKey(self::key('dispute_recovery',$id),$now->getTimestamp());
    }
}
