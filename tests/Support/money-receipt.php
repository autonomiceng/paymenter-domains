<?php
// Offline gateway port fixture; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\DB;
class MoneyReceiptGateway extends \App\Classes\Extension\Gateway {
    public static array $returns=[];public static bool $lost=true;public static int $sends=0;public static ?\Closure $onAllocated=null;
    public static string $outcome='refunded';public static int $ledgerCalls=0,$projectionCalls=0;
    public static array $claimed=[];private static ?int $scope=null;
    /** Payments AE holds with no native row yet, by invoice: 'cancellable' clears on request, 'kept' stays open. */
    public static array $openPayments=[],$cancelledInvoices=[],$openChecks=[];public static ?\Closure $afterCancel=null;
    /** Receipt-owner doubles do not install a payment gate. Preserve their rows outside native settlement. */
    public static function nativeFixture(callable $work): mixed {
        expect(is_a('Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe',self::class,true)
            && !class_exists('Paymenter\\Extensions\\Gateways\\AeStripe\\NativeMoneyGuard',false),'Synthetic receipt owner only');
        $ids=\App\Models\Gateway::withTrashed()->where('extension','AeStripe')->pluck('id');
        return DB::transaction(function()use($ids,$work){
            DB::table('extensions')->whereIn('id',$ids)->update(['extension'=>'FixtureReceiptOwner']);
            try{return $work();}
            finally{DB::table('extensions')->whereIn('id',$ids)->update(['extension'=>'AeStripe']);}
        });
    }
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
    public static array $renewalDispatches=[];
    public function autoPayGeneration(\App\Models\User $user,bool $lock=false):int {return 0;}
    public function chargeDomainsRenewal(\App\Models\Invoice $invoice):bool {self::$renewalDispatches[]=(int)$invoice->id;return false;}
    public function autoPayDefault(\App\Models\User $user,bool $lock=false):?array {return null;}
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
    public function cancelInvoicePayments($invoice,bool $forCredit=false,?string $expectedAttemptKey=null,?array $scan=null,bool $automated=false):bool {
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
    /** The native receipt stands in for the provider payment; a claimed receipt needs no preparation. */
    public function prepareReceiptReturn(\App\Models\Invoice $invoice,string $receipt):?array {
        abort_unless(DB::transactionLevel()===0,409);if(isset(self::$claimed[$receipt])){return null;}
        $row=\App\Models\InvoiceTransaction::where('invoice_id',$invoice->id)->where('transaction_id',$receipt)->where('status','succeeded')->firstOrFail();
        return ['invoice_id'=>(int)$invoice->id,'user_id'=>(int)$invoice->user_id,'payment_intent_id'=>$receipt,'charge_id'=>null,'customer'=>'synthetic',
            'currency'=>strtolower($invoice->currency_code),'received_minor'=>\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor($row->amount)];
    }
    /** Reserves under the caller's scope and sends after commit, as AE Stripe does. */
    public function allocateReceiptReturn(\App\Models\Invoice $invoice,string $receipt,string $key,int $minor,?array $prepared=null):array {
        expect($key!=='excess','Domains must never allocate the gateway-owned closed return');
        abort_unless(DB::transactionLevel()>0&&self::$scope===(int)$invoice->user_id,409);
        if(!isset(self::$claimed[$receipt])){
            abort_unless([$prepared['invoice_id']??null,$prepared['user_id']??null,$prepared['payment_intent_id']??null,$prepared['currency']??null]
                ===[(int)$invoice->id,(int)$invoice->user_id,$receipt,strtolower($invoice->currency_code)],409);
            self::$claimed[$receipt]=$prepared['received_minor'];
        }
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
            $credit->update(['amount'=>\Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal(\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor($credit->amount)+self::$returns[$key]['amount_minor'])]);
            $row=$invoice->transactions()->where('transaction_id',self::$returns[$key]['key'])->lockForUpdate()->firstOrFail();
            DB::table('invoice_transactions')->where('id',$row->id)->update(['is_credit_transaction'=>true]);
            return $credit;
        });
        self::$returns[$key]['state']='credited';self::$returns[$key]['credit_id']=(int)$credit->id;
    }
    public static function complete(\App\Models\Invoice $invoice,string $key):void {
        if(!$invoice->transactions()->where('transaction_id',self::$returns[$key]['key'])->exists()){
            \App\Models\InvoiceTransaction::create(['invoice_id'=>$invoice->id,'amount'=>\Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal(-self::$returns[$key]['amount_minor']),'fee'=>'0.00','status'=>'succeeded','gateway_id'=>$invoice->transactions()->where('transaction_id',self::$returns[$key]['receipt']??substr($key,0,-7))->sole()->gateway_id,'transaction_id'=>self::$returns[$key]['key']]);
        }
        self::$returns[$key]['state']='refunded';
    }
}


// Only synthetic receipt-port fixtures use this native settlement adapter. Keep the real observer, money and status guard;
// restore the synthetic owner before after-commit processing so refund and Auto Pay authority remain visible.
expect(!class_exists('Paymenter\\Extensions\\Gateways\\AeStripe\\NativeMoneyGuard',false),'Do not replace the real payment gate');
app()->bind(\App\Listeners\InvoiceSettlementListener::class,static fn()=>new class extends \App\Listeners\InvoiceSettlementListener {
    public function handle($event):void {
        if(!is_a('Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe',MoneyReceiptGateway::class,true)){parent::handle($event);return;}
        MoneyReceiptGateway::nativeFixture(fn()=>parent::handle($event));
    }
});
