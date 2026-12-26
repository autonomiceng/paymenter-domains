<?php
// Offline gateway port fixture; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\{Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule as FixturePrice;
require_once __DIR__.'/money-facts.php';
// Exercise the double against the published contract whenever the verified export is present.
$aeContract=dirname(__DIR__,2).'/.cache/ae-pair/extension/AeStripe/Contracts/ReceiptOwner.php';
if (is_file(dirname(__DIR__,2).'/.cache/ae-pair/manifest.json')) {
    require_once $aeContract;
} else {
    // Only the nominal type is needed for the adapter to accept the standalone test double.
    interface FixtureReceiptOwner {}
    class_alias(FixtureReceiptOwner::class, \Paymenter\Extensions\Gateways\AeStripe\Contracts\ReceiptOwner::class);
}
class MoneyReceiptGateway extends \App\Classes\Extension\Gateway implements \Paymenter\Extensions\Gateways\AeStripe\Contracts\ReceiptOwner {
    public static array $returns=[];public static bool $lost=true;public static int $sends=0;public static ?\Closure $onAllocated=null;
    public static string $outcome='refunded';public static int $ledgerCalls=0,$projectionCalls=0;
    public static array $claimed=[];private static ?int $scope=null;
    /** Payments AE holds with no native row yet, by invoice: 'cancellable' clears on request, 'kept' stays open. */
    public static array $openPayments=[],$cancelledInvoices=[],$openChecks=[];public static ?\Closure $afterCancel=null;
    public function pay(\App\Models\Invoice $invoice,$total){return '';}
    public function receiptLedgerProjection(\App\Models\Invoice $invoice):array {self::$projectionCalls++;return $this->receiptLedger($invoice);}
    public function receiptLedger(\App\Models\Invoice $invoice):array {
        self::$ledgerCalls++;$ledger=[];
        foreach(self::$returns as $key=>$result){
            $excess=str_ends_with($key,':excess');
            $receipt=$excess?substr($key,0,-7):$result['receipt'];
            if(isset($result['invoice_id'])?$result['invoice_id']!==(int)$invoice->id:!$invoice->transactions()->where('transaction_id',$receipt)->where('amount','>',0)->exists()){continue;}
            $ledger[]=[...$result,'invoice_id'=>(int)$invoice->id,'user_id'=>(int)$invoice->user_id,'currency'=>$invoice->currency_code,
                'payment_intent_id'=>$receipt,'allocation_key'=>$excess?'excess':$key,'return_key'=>$result['key']];
        }
        return $ledger;
    }
    public function receiptPostingFacts(\App\Models\Invoice $invoice,bool $locked=false):array {
        $rows=$invoice->transactions()->get()->map(fn($row)=>['id'=>(int)$row->id,'transaction_id'=>$row->transaction_id,'status'=>$row->status->value,
            'amount'=>$row->amount,'refunded_amount'=>$row->refunded_amount,'cardOk'=>$row->gateway?->extension==='AeStripe','creditTransfer'=>(bool)$row->is_credit_transaction])->all();
        $facts=self::fixtureFacts($rows,$locked?$this->receiptLedger($invoice):$this->receiptLedgerProjection($invoice));
        return ['authoritative'=>$locked,'invalid'=>(bool)array_filter($facts,fn($f)=>$f['invalid']),'hold'=>(bool)array_filter($facts,fn($f)=>$f['hold']),
            'receipts'=>array_column($facts,null,'intent')];
    }
    public static function fixtureFacts(array $rows,array $ledger):array {
        $facts=[];$byKey=array_column($rows,null,'transaction_id');$ledger=array_unique($ledger,SORT_REGULAR);
        foreach($rows as $row){
            if(!$row['cardOk']||$row['status']!=='succeeded'||($gross=FixturePrice::minor($row['amount']))<=0){continue;}
            $intent=$row['transaction_id'];$refunded=FixturePrice::minor($row['refunded_amount']??'0.00');
            $credit=$loss=$reservation=0;$hold=$invalid=false;$movements=$confirmed_refunds=$dispute_losses=$credit_allocations=[];
            foreach($ledger as $entry){
                if(($entry['payment_intent_id']??null)!==$intent){continue;}
                $key=$entry['allocation_key'];$state=$entry['state'];$minor=(int)$entry['amount_minor'];
                if($state==='refunded'||($entry['cash_status']??null)==='confirmed'){
                    $refund='refund:'.($entry['refund_id']??substr($key,14));
                    $invalid=$invalid||isset($confirmed_refunds[$refund])&&$confirmed_refunds[$refund]!==$minor;
                    $confirmed_refunds[$refund]=$minor;
                }
                if($state==='credited'){$movements[$entry['return_key']]=[-$minor,true];$credit+=$minor;$credit_allocations[$key]=['key'=>$entry['return_key'],'credit_id'=>(int)$entry['credit_id'],'amount_minor'=>$minor];}
                if(str_starts_with($key,'stripe:dispute:')){
                    $movement='ae-loss-'.hash('sha256',$intent.':'.$key);$posted=FixturePrice::minor($byKey[$movement]['amount']??'0.00');
                    if($state==='lost'){$invalid=$invalid||$posted!==-($entry['posted_minor']??$minor);$movements[$movement]=[$posted,false];$loss-=$posted;$dispute_losses[$key]=['amount_minor'=>-$posted];}
                    else{if(isset($byKey[$movement])){$movements[$movement]=[0,false];}}
                }
                if(in_array($state,['reserved','pending','review','open','inquiry','warning'],true)){
                    $hold=true;if(($entry['cash_status']??null)!=='confirmed'){$reservation+=($entry['reservation_minor']??$minor);}
                }
            }
            $invalid=$invalid||$refunded!==array_sum($confirmed_refunds);
            $actual=$refunded+$loss+$credit;$facts[$row['id']]=compact('intent','gross','refunded','credit','loss','actual','reservation','hold','invalid','movements','confirmed_refunds','dispute_losses','credit_allocations')+['receipt_id'=>$row['id'],'cash_notes_minor'=>0];
        }
        return $facts;
    }
    /** A synthetic reversal is recorded at the fixture's observation step, not when reading money. */
    public static function observe(array $entry):void {
        $row=\App\Models\InvoiceTransaction::where('invoice_id',$entry['invoice_id'])->where('transaction_id',$entry['payment_intent_id'])->sole();
        $key=$entry['allocation_key'];$minor=(int)($entry['posted_minor']??$entry['amount_minor']);
        self::disputeObservation($entry);
        if(str_starts_with($key,'stripe:refund:')&&$entry['state']==='refunded'){
            DB::table('invoice_transactions')->where('id',$row->id)->update(['refunded_amount'=>FixturePrice::decimal($minor)]);
        }elseif(str_starts_with($key,'stripe:dispute:')){
            $id='ae-loss-'.hash('sha256',$row->transaction_id.':'.$key);
            if($entry['state']==='lost'||DB::table('invoice_transactions')->where('transaction_id',$id)->exists()){
                DB::table('invoice_transactions')->updateOrInsert(['invoice_id'=>$row->invoice_id,'transaction_id'=>$id],['amount'=>FixturePrice::decimal($entry['state']==='lost'?-$minor:0),'gateway_id'=>$row->gateway_id,'fee'=>0,'status'=>'succeeded','created_at'=>now(),'updated_at'=>now()]);
            }
        }
    }
    public static function local($op,string $increment,int $minor,array $split,?int $creditId=null): int { return MoneyFacts::row($op,$increment,$minor,$split,$creditId); }
    /** Prove one signed account-credit movement by its original payment split and actual Credit owner. */
    public static function signedCredit($op,string $increment,array $split): \App\Models\InvoiceTransaction {
        $op=$op->fresh();$bill=\App\Models\Invoice::findOrFail($op->invoice_id);
        $creditId=(int)\App\Models\Credit::where('user_id',$bill->user_id)->where('currency_code',$bill->currency_code)->sole()->id;
        $plan=$increment==='refund'?MoneyFacts::returnOf($op):MoneyFacts::lateReturns($op)[(int)substr($increment,5)];
        same([$creditId,$split,array_sum($split)],[$plan['credit'],$plan['paid'],$plan['minor']],'Return binds actual Credit and original payments');
        $key=MoneyFacts::creditKey($op->id,$increment,$creditId,$split);
        $row=$bill->transactions()->where('transaction_id',$key)->sole();
        same([-array_sum($split),0,0,'succeeded',true,null],[FixturePrice::minor($row->amount),FixturePrice::minor($row->refunded_amount),FixturePrice::minor($row->fee),$row->status->value,(bool)$row->is_credit_transaction,$row->gateway_id],'Exact signed credit transaction');
        return $row;
    }
    public static array $renewalDispatches=[];
    public function autoPayGeneration(\App\Models\User $user,bool $lock=false):int {return 0;}
    public function chargeDomainsRenewal(\App\Models\Invoice $invoice):bool {self::$renewalDispatches[]=(int)$invoice->id;return false;}
    public function autoPayDefault(\App\Models\User $user,bool $lock=false):?array {return null;}
    public static array $disputes=[];
    public function accountDisputes(\App\Models\User $user):array {
        return array_map(function($row){
            $bill=$row['bill_invoice_id']===null?null:\App\Models\Invoice::find($row['bill_invoice_id']);
            return $row['state']==='lost'&&in_array($bill?->status,['paid','cancelled'],true)?[...$row,'state'=>'closed']:$row;
        },array_values(self::$disputes[(int)$user->id]??[]));
    }
    public static function disputeObservation(array $entry):void {
        if(!str_starts_with($entry['allocation_key'],'stripe:dispute:')){return;}
        $invoice=\App\Models\Invoice::findOrFail($entry['invoice_id']);
        $id=$entry['allocation_key'];
        $billId=self::$disputes[$invoice->user_id][$id]['bill_invoice_id']??null;
        if(array_key_exists('bill_invoice_id',$entry)){$billId=$entry['bill_invoice_id'];}
        elseif($entry['state']==='lost'&&$billId===null){
            if($invoice->status==='pending'){$billId=(int)$invoice->id;}
            else{
                $bill=\App\Models\Invoice::create(['user_id'=>$invoice->user_id,'currency_code'=>$invoice->currency_code,'status'=>'pending','due_at'=>now()]);
                $bill->items()->create(['quantity'=>1,'price'=>FixturePrice::decimal((int)$entry['amount_minor']),'description'=>'Synthetic dispute bill']);
                $billId=(int)$bill->id;
            }
        }
        self::$disputes[$invoice->user_id][$id]=['invoice_id'=>(int)$invoice->id,'dispute'=>$id,
            'amount_minor'=>(int)$entry['amount_minor'],'state'=>$entry['state'],'bill_invoice_id'=>$billId];
    }
    public function lostDisputes(int $afterAt,string $afterKey,int $limit):array {return [];}
    public function receiptReversalProjection(\App\Models\Invoice $invoice,string $receipt):array {return $this->receiptReversals($invoice,$receipt);}
    public function receiptReversals(\App\Models\Invoice $invoice,string $receipt):array {return [];}
    /** Mirrors AE Stripe: the scope opens the outer transaction and a rollback leaves no reservation behind. */
    public function withReceiptScope(int $owner,callable $callback):mixed {
        abort_unless(DB::transactionLevel()===0,409);$before=[self::$returns,self::$claimed,self::$sends,self::$lost];$committed=false;
        try{return DB::transaction(function()use($owner,$callback,&$committed,$before){
            DB::afterCommit(function()use(&$committed){$committed=true;});self::$scope=$owner;
            try{$value=$callback();}finally{self::$scope=null;}
            // A lost reply follows every send, as AE Stripe reports each send failure itself and never stops the others.
            DB::afterCommit(function()use($before){if(self::$lost&&self::$sends>$before[2]){self::$lost=false;throw new RuntimeException('Synthetic reply lost after acceptance');}});
            return $value;
        });}catch(\Throwable $e){if(!$committed){[self::$returns,self::$claimed,self::$sends,self::$lost]=$before;}throw $e;}
    }
    /** Mirrors AE Stripe: cancelling may call Stripe, so it runs outside transactions, and only a cleared invoice returns true. */
    public function cancelInvoicePayments($invoice):bool {
        same(0,DB::transactionLevel(),'Payment cancellation runs outside every transaction');
        $id=(int)$invoice->id;self::$cancelledInvoices[]=$id;
        if((self::$openPayments[$id]??null)==='cancellable'){unset(self::$openPayments[$id]);}
        $cleared=!isset(self::$openPayments[$id]);$next=self::$afterCancel;self::$afterCancel=null;$next?->__invoke($id);
        return $cleared;
    }
    /** Inside a transaction only under the owner's scope, as AE Stripe requires. */
    public function invoicePaymentOpen(\App\Models\Invoice $invoice):bool {
        abort_unless(DB::transactionLevel()===0||self::$scope===(int)$invoice->user_id,409);
        self::$openChecks[]=[(int)$invoice->id,DB::transactionLevel(),self::$scope];
        return isset(self::$openPayments[(int)$invoice->id]);
    }
    public function invoiceReversalSummary(\App\Models\Invoice $invoice):array {throw new LogicException('Domains does not read the reversal summary');}
    public function refundPayment(\App\Models\Invoice $invoice,int $transactionId,string $key,int $minor,string $reason):array {
        $intent=$invoice->transactions()->findOrFail($transactionId)->transaction_id;
        return $this->allocateReceiptReturn($invoice,$intent,$key,$minor);
    }
    /** Reserves under the caller's scope and sends after commit, as AE Stripe does. The native receipt stands in for AE's record. */
    public function allocateReceiptReturn(\App\Models\Invoice $invoice,string $receipt,string $key,int $minor):array {
        expect($key!=='excess','Domains must never allocate the gateway-owned closed return');
        abort_unless(DB::transactionLevel()>0&&self::$scope===(int)$invoice->user_id,409);
        self::$claimed[$receipt]??=FixturePrice::minor(\App\Models\InvoiceTransaction::where('invoice_id',$invoice->id)->where('transaction_id',$receipt)->where('status','succeeded')->firstOrFail()->amount);
        if(!isset(self::$returns[$key])){
            $used=array_sum(array_map(fn($r)=>$r['amount_minor'],array_filter(self::$returns,fn($r,$k)=>$r['state']!=='void'&&(($r['receipt']??null)===$receipt||$k===$receipt.':excess'),ARRAY_FILTER_USE_BOTH)));
            abort_unless($minor<=self::$claimed[$receipt]-$used,409);
            self::$sends++;self::$returns[$key]=['state'=>'reserved','amount_minor'=>$minor,'refund_id'=>null,'key'=>'fixture-return:'.$key,'receipt'=>$receipt,'invoice_id'=>(int)$invoice->id];
            DB::afterCommit(function()use($invoice,$key):void {
                self::$returns[$key]=[...self::$returns[$key],'state'=>self::$outcome,'refund_id'=>self::$outcome==='void'?null:'synthetic-return:'.$key];
                if(self::$outcome==='refunded'){self::complete($invoice,$key);}
                $next=self::$onAllocated;self::$onAllocated=null;$next?->__invoke();
            });
        }
        same($minor,self::$returns[$key]['amount_minor'],'Allocation key freezes exact amount');
        return self::$returns[$key];
    }
    public static function automatic(\App\Models\Invoice $invoice,string $receipt,int $minor,string $state='refunded'):void {
        $key=$receipt.':excess';self::$sends++;
        self::$returns[$key]=['state'=>$state,'amount_minor'=>$minor,'refund_id'=>'synthetic-auto-return:'.$receipt,'key'=>'fixture-return:'.$key,'receipt'=>$receipt,'invoice_id'=>(int)$invoice->id];
        if($state==='refunded'){self::complete($invoice,$key);}
    }
    public static function credit(\App\Models\Invoice $invoice,string $key):void {
        if(self::$returns[$key]['state']==='credited'){return;}
        $credit=DB::transaction(function()use($invoice,$key):\App\Models\Credit {
            $credit=\App\Models\Credit::firstOrCreate(['user_id'=>$invoice->user_id,'currency_code'=>$invoice->currency_code],['amount'=>'0.00']);
            $credit->update(['amount'=>\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::decimal(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($credit->amount)+self::$returns[$key]['amount_minor'])]);
            $row=$invoice->transactions()->where('transaction_id',self::$returns[$key]['receipt']??substr($key,0,-7))->lockForUpdate()->firstOrFail();
            if((self::$returns[$key]['cash_status']??null)==='confirmed'){DB::table('invoice_transactions')->where('id',$row->id)->update(['refunded_amount'=>FixturePrice::decimal(FixturePrice::minor($row->refunded_amount)-self::$returns[$key]['amount_minor'])]);}
            $invoice->transactions()->create(['amount'=>\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::decimal(-self::$returns[$key]['amount_minor']),
                'fee'=>0,'status'=>'succeeded','transaction_id'=>self::$returns[$key]['key'],'gateway_id'=>$row->gateway_id,'is_credit_transaction'=>true]);
            return $credit;
        });
        self::$returns[$key]['state']='credited';self::$returns[$key]['cash_status']='failed';self::$returns[$key]['credit_id']=(int)$credit->id;
    }
    public static function complete(\App\Models\Invoice $invoice,string $key):void {
        if((self::$returns[$key]['cash_status']??null)==='confirmed'){return;}
        $row=$invoice->transactions()->where('transaction_id',self::$returns[$key]['receipt']??substr($key,0,-7))->sole();
        $minor=\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($row->refunded_amount)+self::$returns[$key]['amount_minor'];
        DB::table('invoice_transactions')->where('id',$row->id)->update(['refunded_amount'=>\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::decimal($minor)]);
        self::$returns[$key]['refund_id']??='synthetic-return:'.$key;self::$returns[$key]['provider_created_at']??=now()->getTimestamp(); // Stripe's refund time, as AE records it.
        self::$returns[$key]['state']='refunded';self::$returns[$key]['cash_status']='confirmed';
    }
}

// Synthetic receipt owners only: restore their rows before native after-commit and Auto Pay processing.
expect(!class_exists('Paymenter\\Extensions\\Gateways\\AeStripe\\NativeMoneyGuard',false),'Do not replace the real payment gate');
app()->bind(\App\Listeners\InvoiceSettlementListener::class,static fn()=>new class extends \App\Listeners\InvoiceSettlementListener {
    public function handle($event):void {
        if(!is_a('Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe',MoneyReceiptGateway::class,true)){parent::handle($event);return;}
        DB::transaction(function()use($event){
            $rows=DB::table('extensions')->whereIn('id',\App\Models\Gateway::withTrashed()->where('extension','AeStripe')->pluck('id'));
            $rows->update(['extension'=>'FixtureReceiptOwner']);
            try{parent::handle($event);}finally{$rows->update(['extension'=>'AeStripe']);}
        });
    }
});

class InvariantReceiptGateway extends MoneyReceiptGateway
{
    public static array $observations = [];
    public static array $requests = []; public static array $ledger = []; public static bool $unreadable = false;
    public static int $ledgerLocks=0; public static int $conflicts = 0; public static array $lostRows = [];
    public function lostDisputes(int $afterAt,string $afterKey,int $limit):array
    {
        same(0,DB::transactionLevel(),'Discovery runs outside money transactions');
        return array_slice(array_values(array_filter(self::$lostRows,fn($e)=>$e['updated_at']>$afterAt||$e['updated_at']===$afterAt&&strcmp($e['payment_intent_id'].':'.$e['allocation_key'],$afterKey)>0)),0,$limit);
    }
    public function allocateReceiptReturn(Invoice $invoice, string $receipt, string $key, int $minor): array
    {
        self::$requests[$key] = ['receipt'=>$receipt, 'amount'=>$minor];
        return parent::allocateReceiptReturn($invoice, $receipt, $key, $minor);
    }
    public function receiptLedger(Invoice $invoice): array
    { self::$ledgerLocks++;expect(DB::transactionLevel() > 0, 'Ledger reads require the caller transaction');return $this->receiptLedgerProjection($invoice); }
    public function receiptLedgerProjection(Invoice $invoice):array
    {
        if(self::$conflicts>0){self::$conflicts--; $e=new PDOException('Synthetic contention');$e->errorInfo=['40001',1213,'Synthetic'];throw $e;}
        if (self::$unreadable) { throw new RuntimeException('Synthetic unreadable ledger'); }
        $ledger = [...array_filter(self::$ledger,fn($e)=>$e['invoice_id']===(int)$invoice->id),...parent::receiptLedger($invoice)];
        foreach (self::$observations as $receipt=>$observations) {
            foreach ($observations as $o) {
                if ($o['invoice_id'] === (int)$invoice->id && InvoiceTransaction::where('invoice_id',$invoice->id)
                    ->where('transaction_id',$receipt)->first()?->gateway?->extension === 'AeStripe') {
                    $ledger[] = [...$o, 'allocation_key'=>'stripe:'.$o['kind'].':'.$o['id'], 'state'=>$o['status']];
                }
            }
        }
        return $ledger;
    }
    public function receiptReversalProjection(Invoice $invoice,string $receipt):array {return $this->receiptReversals($invoice,$receipt);}
    public function receiptReversals(Invoice $invoice, string $receipt): array
    {
        return array_values(array_filter(self::$observations[$receipt]??[],fn($o)=>$o['invoice_id']===(int)$invoice->id));
    }
}
class InvariantCreditGateway extends MoneyReceiptGateway
{
    public function receiptLedger(Invoice $invoice):array {throw new LogicException('Native credit gateway must not be read as AE');}
}
