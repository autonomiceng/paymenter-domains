<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
require __DIR__.'/Support/staff-request-invoice-cases.php';
$nativeSuccessful=false;
use Paymenter\Extensions\Servers\Domains\Admin\Support\RequestFacts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,Edit,Intent,Query};
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings,PricingRule};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Illuminate\Support\Facades\{Auth,DB};
$assertRefundedInvoice=static function($op):void {
    $facts=RequestFacts::for($op->fresh());$sub='Auto Pay off';
    $value=Paymenter\Extensions\Servers\Domains\Admin\Support\RequestRows::invoice($facts['invoice'],$facts['invoice_state'],$sub);
    $invoiceRow=Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Row::make('Invoice',$value);
    Filament\Schemas\Schema::make(Livewire\Livewire::test(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$op->id])->instance())->components([$invoiceRow])->getComponents();
    $rendered=strip_tags($invoiceRow->toEmbeddedHtml());
    expect($value->state!==Paymenter\Extensions\Servers\Domains\Presentation\State::Paid&&!preg_match('/\bPaid\b/',$rendered),'A fully refunded invoice never renders as Paid');
    expect(str_contains($rendered,'Refunded')&&str_contains($rendered,$facts['invoice'])&&str_contains($rendered,$sub),'The invoice row retains its name, refunded money fact and Auto Pay detail');
};
foreach(['partial'=>['amount_minor'=>500],'open'=>['status'=>'open'],'failed'=>['status'=>'failed'],'read failure'=>'unreadable'] as $name=>$over){
    StaffInvoiceReversalGateway::$observations['pi_staff_invoice']=is_array($over)?$row($over):$over;
    same('Paid',RequestFacts::for($op->fresh())['invoice_state'],$name.' does not report a full refund');
}
StaffInvoiceReversalGateway::$observations['pi_staff_invoice']=$row(['kind'=>'refund','status'=>'refunded','amount_minor'=>$own]);
StaffInvoiceReversalGateway::$ledger=[['invoice_id'=>$invoice->id,'user_id'=>$invoice->user_id,'currency'=>'USD','payment_intent_id'=>'pi_staff_invoice','allocation_key'=>'stripe:refund:re_staff','refund_id'=>'re_staff','state'=>'refunded','amount_minor'=>$own]];
MoneyReceiptGateway::observe(StaffInvoiceReversalGateway::$ledger[0]);
$record=\Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project($invoice->fresh());same($own,array_sum(array_column($record['receipts'],'cashRefunded')),'Actual full cash refund');
$reversed=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReversals::forInvoice($invoice);
same($own,$reversed[0]['actual_minor'],'The displayed refund binds to actual cash');
same('Refunded',RequestFacts::for($op->fresh())['invoice_state'],'The staff request reports a full webhook refund');
$assertRefundedInvoice($op);

$op=$held('request-invoice-return-placeholder.com');
App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-receipt']);
MoneyReceiptGateway::$lost=false;MoneyReceiptGateway::$outcome='pending';
Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$op->id])
    ->callAction('refund',data:['reason'=>'Customer cancelled the request'])->assertHasNoActionErrors();
same('rejected',$op->fresh()->state,'Cancel and refund closes the request');
same('original_payment',$op->fresh()->funding['refund']['to']??null,'Cancel and refund reserves the original payment return');
same('Paid',RequestFacts::for($op->fresh())['invoice_state'],'An unfinished original payment return stays Paid');
$key=array_key_last(MoneyReceiptGateway::$returns);
MoneyReceiptGateway::complete(App\Models\Invoice::findOrFail($op->invoice_id),$key);
same(true,ReceiptReturns::settled($op->fresh()),'The original payment return settled');
same('Refunded',RequestFacts::for($op->fresh())['invoice_state'],'The staff request reports a full Cancel and refund return');
$assertRefundedInvoice($op);
// A two-domain cart: this request's own return covers its own line, so it reads Refunded, not Paid for the whole invoice.
$second=\Illuminate\Support\Facades\DB::transaction(fn()=>App\Models\InvoiceItem::create(['invoice_id'=>$op->invoice_id,'description'=>'second-cart-placeholder.com','price'=>'12.49','quantity'=>1]));
expect(Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)App\Models\Invoice::findOrFail($op->invoice_id)->total)>ReceiptReturns::amount($op->fresh()->funding['refund']),'The cart invoice is larger than this request\'s own return');
same('Refunded',RequestFacts::for($op->fresh())['invoice_state'],'A cart refund of one domain reports that domain refunded');
\Illuminate\Support\Facades\DB::transaction(fn()=>$second->delete());
$invoice=App\Models\Invoice::findOrFail($op->invoice_id);
App\Models\InvoiceTransaction::create(['invoice_id'=>$invoice->id,'amount'=>'10.99','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-late-invoice']);
MoneyReceiptGateway::automatic($invoice,'synthetic-late-invoice',1099,'pending');
MoneyReceiptGateway::credit($invoice,'synthetic-late-invoice:excess');
Illuminate\Support\Facades\DB::transaction(function()use($op,$clock):void {
    $domain=$op->domain->fresh();$l=Paymenter\Extensions\Servers\Domains\Services\HoldingLocks::take($domain,released:$domain->reservation_name===null);
    expect(ReceiptReturns::adoptClosed($l['operations']->firstWhere('id',$op->id),$l,$clock->now()),'The later payment has its own retained return');
});
same([['refunded','credited'],'Refunded'],[array_column(array_column(ReceiptReturns::allocations($op->fresh()),1),'state'),RequestFacts::for($op->fresh())['invoice_state']],'A separate later credit preserves the full original payment refund');
MoneyReceiptGateway::$returns[$key]['state']='review'; // The bank subsequently reports a failed refund.
MoneyReceiptGateway::credit(App\Models\Invoice::findOrFail($op->invoice_id),$key);
same(['credited','credited'],array_column(array_column(ReceiptReturns::allocations($op->fresh()),1),'state'),'A failed original payment refund becomes account credit');
same(true,ReceiptReturns::settled($op->fresh()),'The account credit return settled');
same('Paid',RequestFacts::for($op->fresh())['invoice_state'],'A return credited to the account stays Paid');
// Request money follow-ups report every failing case before stopping.
$followups=[];$want=static function(bool $ok,string $message)use(&$followups):void{if(!$ok){$followups[]=$message;echo 'FOLLOWUP_FAIL '.$message."\n";}};
$staffFacts=static function($op)use($staff):array{Illuminate\Support\Facades\Auth::setUser($staff);return RequestFacts::for($op->fresh());};
// Two card receipts on one request: one was lost to a dispute and never planned, the other was refunded.
// Only part went back, so the invoice stays Paid and staff see the smaller return.
$returnSetup=static function(string $name,\Closure $funding)use($held,$gateway):array {
    $op=$held($name);$gross=Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)$op->amount);
    App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>$name.'-a','amount'=>'5.00']);
    $a=App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->sole();
    $b=App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal($gross-500),'fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>$name.'-b']);
    $f=$funding($op,$a,$b,$gross);
    foreach([...(isset($f['refund'])?['refund'=>$f['refund']]:[]),...(isset($f['late_credits'][0])?['late:0'=>$f['late_credits'][0]]:[])] as $increment=>$plan){
        $split=ReceiptReturns::split($plan);if($split){MoneyReceiptGateway::local($op,$increment,-array_sum($split),$split,$plan['credit_id']);}
    }
    $op->update(['state'=>'rejected','funding'=>$f]);return [$op->fresh(),$a,$b,$gross];
};
$allocation=static fn($row,string $key,int $minor)=>['transaction_id'=>(int)$row->id,'gateway_id'=>(int)$row->gateway_id,'receipt'=>$row->transaction_id,'key'=>$key,'amount_minor'=>$minor];
[$op,$a,$b,$gross]=$returnSetup('request-invoice-half-placeholder.com',static fn($op,$a,$b,$gross)=>[
    'refund'=>['amount'=>Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal($gross-500),'currency'=>'USD','payments'=>[['id'=>(int)$b->id,'amount_minor'=>$gross-500]],
        'to'=>'original_payment','allocations'=>[$allocation($b,'half-b',$gross-500)],'bridge_minor'=>0,'credit_id'=>null,'at'=>'2026-11-01T00:00:00+00:00']]);
MoneyReceiptGateway::$returns['half-b']=['state'=>'refunded','amount_minor'=>$gross-500,'refund_id'=>'synthetic-half-return','key'=>'fixture-return:half-b','receipt'=>$b->transaction_id,'invoice_id'=>(int)$op->invoice_id];
MoneyReceiptGateway::complete(App\Models\Invoice::findOrFail($op->invoice_id),'half-b');
$observeLoss=static function($op,$receipt,int $amount):void {
    $entry=['invoice_id'=>$op->invoice_id,'user_id'=>$op->domain->user_id,'currency'=>'USD','payment_intent_id'=>$receipt,'allocation_key'=>'stripe:dispute:synthetic_'.$op->id,'state'=>'lost','amount_minor'=>$amount];
    StaffInvoiceReversalGateway::$ledger[]=$entry;MoneyReceiptGateway::observe($entry);
};
$observeLoss($op,$a->transaction_id,500);
$facts=$staffFacts($op);$limit=RequestFacts::refundLimit($op->fresh(),false);
same('Refunded',$facts['refund']??null,'The refunded share settled to the original payment');
$want('Paid'===$facts['invoice_state'],'A request with only part of its line returned stays Paid');
$want($limit!==null&&str_contains($limit,\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge(Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal($gross-500)))
    &&str_contains((string)($facts['refund_sub']??''),$limit),'Staff see the smaller amount actually returned');
// A late payment on this request already has a gateway return in progress, so nothing is held yet nothing is lost:
// staff see no reason until the return finishes.
$op=$held('request-invoice-late-return-placeholder.com');$op->update(['state'=>'rejected']);$invoice=App\Models\Invoice::findOrFail($op->invoice_id);
App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-late-return']);
MoneyReceiptGateway::automatic($invoice,'synthetic-late-return',Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->sole()->amount),'pending');
same(0,Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project((int)$op->invoice_id)['held'],'The return in progress leaves nothing held');
$facts=$staffFacts($op);
$want(['No credit added',null]===[$facts['refund']??null,$facts['refund_sub']??null],'A return still in progress gives staff no lost or returned reason');
// A rejected provider transfer is never refunded by Domains, so a lost payment gives staff no refund wait reason.
$op=$held('request-invoice-provider-rejected-placeholder.com');$op->update(['state'=>'rejected','safe_code'=>'transfer_provider_rejected']);
App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-provider-rejected']);
$observeLoss($op,'synthetic-provider-rejected',Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor($op->amount));
same(0,Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project((int)$op->invoice_id)['held'],'The lost payment leaves nothing held');
$facts=$staffFacts($op);
$want(['No credit added',null]===[$facts['refund']??null,$facts['refund_sub']??null],'A request no refund runs for gives staff no refund wait reason');
// A refund capped by a lost dispute, then the dispute was won and the rest went back as account credit: nothing is short.
[$op,$a,$b,$gross]=$returnSetup('request-invoice-late-credit-placeholder.com',static function($op,$a,$b,$gross){
    $credit=App\Models\Credit::firstOrCreate(['user_id'=>App\Models\Invoice::findOrFail($op->invoice_id)->user_id,'currency_code'=>'USD'],['amount'=>'0.00']);
    return ['refund'=>['payments'=>[['id'=>(int)$a->id,'amount_minor'=>500]],'amount'=>'5.00','currency'=>'USD','to'=>'account_credit',
        'bridge_reason'=>'gateway_return_unavailable','credit_id'=>(int)$credit->id,'at'=>'2026-11-01T00:00:00+00:00']];
});
$observeLoss($op,$b->transaction_id,$gross-500);
$capped=RequestFacts::refundLimit($op->fresh(),false);
expect($capped!==null&&str_contains((string)($staffFacts($op)['refund_sub']??''),$capped),'A capped refund tells staff why it is smaller');
// The won dispute reverses the chargeback.
Illuminate\Support\Facades\DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->where('is_credit_transaction',false)->where('amount','<',0)->delete();StaffInvoiceReversalGateway::$ledger=array_values(array_filter(StaffInvoiceReversalGateway::$ledger,fn($e)=>$e['invoice_id']!==$op->invoice_id));$funding=$op->fresh()->funding;
$funding['late_credits']=[['payments'=>[['id'=>(int)$b->id,'amount_minor'=>$gross-500]],'amount'=>Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal($gross-500),'currency'=>'USD','to'=>'account_credit','credit_id'=>$funding['refund']['credit_id'],'at'=>'2026-11-02T00:00:00+00:00']];
MoneyReceiptGateway::local($op,'late:0',500-$gross,[$b->id=>$gross-500],$funding['refund']['credit_id']);
$op->update(['funding'=>$funding]);
same(0,Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project((int)$op->invoice_id)['held'],'The later credit returned the rest');
$want(RequestFacts::refundLimit($op->fresh(),false)===null&&!str_contains((string)($staffFacts($op)['refund_sub']??''),$capped),'Money returned later as account credit counts toward the return');
// A closed return can be kept only as a late credit, with no refund record. A part of the price returned that way still says why it is smaller.
[$op]=$returnSetup('request-invoice-late-only-placeholder.com',static function($op,$a,$b,$gross){
    $credit=App\Models\Credit::firstOrCreate(['user_id'=>App\Models\Invoice::findOrFail($op->invoice_id)->user_id,'currency_code'=>'USD'],['amount'=>'0.00']);
    return ['late_credits'=>[['payments'=>[['id'=>(int)$a->id,'amount_minor'=>500]],'amount'=>'5.00','currency'=>'USD','to'=>'account_credit','credit_id'=>(int)$credit->id,'at'=>'2026-11-03T00:00:00+00:00']]];
});
$lateOnly=RequestFacts::refundLimit($op->fresh(),false);
expect($lateOnly!==null&&str_contains($lateOnly,'$5.00'),'A partial return kept only as a late credit says why it is smaller: '.json_encode($lateOnly));
expect($followups===[],'Request money follow-ups: '.json_encode($followups,JSON_THROW_ON_ERROR));
// A discount before payment reduces the actual line debt, not the original operation amount.
$account=Account::where('server_id',$tlds[0]->server_id)->sole();$binding=AccountBindings::binding($account);$query=new Query($binding,[$tlds[0]->tld],'register');
$ports->apply(Edit::override($binding,$tlds[0]->tld,new Intent(sell:true,longest:3,transfers:true),
    ['mode'=>'fixed','round_up'=>'none','fixed'=>['register'=>'10.00','renew'=>'14.00','transfer'=>'13.00']]),$ports->readOffers($query,Context::Staff)[0]->revision);
foreach(['external','return','loss','shared-loss'] as $case){
    $processing=$account->processing_enabled;
    DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
    try{
        if($case==='loss'){ // Prepare both carts before the first lost payment holds the owner.
            $cart=commerceCart($user);$names=['shared-debit-a-placeholder.com','shared-debit-b-placeholder.com'];
            foreach($names as $name){commerceAdd($cart,$product,$name);}
            $runtime=app(\Paymenter\Extensions\Servers\Domains\Services\Runtime::class);app()->offsetUnset($runtime::class);
            try{commerceCheckout($user,$cart)->assertHasNoErrors();}finally{app()->instance($runtime::class,$runtime);}
            $shared=Operation::whereHas('domain',fn($q)=>$q->whereIn('domain',$names))->orderBy('invoice_item_id')->get();same(2,$shared->count(),'Native two-domain cart');same(1,$shared->pluck('invoice_id')->unique()->count(),'Shared invoice');
        }
        if($case==='shared-loss'){$ops=$shared;$op=$ops->first();}else{$op=$new('adjusted-'.$case.'-placeholder.com',false);$ops=collect([$op]);}
    }finally{DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>$processing]);}
    $bill=App\Models\Invoice::findOrFail($op->invoice_id);
    same(1000,PricingRule::minor($op->amount),'Issued domain price');$paid=match($case){'loss'=>900,'shared-loss'=>2000,default=>800};
    if($case!=='shared-loss'){DB::transaction(fn()=>$bill->adjustmentNotes()->create(['type'=>'credit','amount'=>'-2.00','description'=>'Invoice discount']));}
    App\Helpers\ExtensionHelper::addPayment($bill,'AeStripe',PricingRule::decimal($paid),'0.00','synthetic-adjusted-'.$case);
    if($case==='shared-loss'){DB::transaction(fn()=>$bill->adjustmentNotes()->create(['type'=>'debit','amount'=>'10.00','description'=>'Additional charge']));}
    foreach($ops as $peer){$peer->refresh()->update(['state'=>'held','safe_code'=>'staff_review_required']);}
    if($case==='external'){
        $entry=['invoice_id'=>$bill->id,'user_id'=>$bill->user_id,'currency'=>'USD','payment_intent_id'=>'synthetic-adjusted-external',
            'allocation_key'=>'stripe:refund:synthetic-external','refund_id'=>'synthetic-external','state'=>'refunded','amount_minor'=>$paid];
        StaffInvoiceReversalGateway::$ledger[]=$entry;MoneyReceiptGateway::observe($entry);
        StaffInvoiceReversalGateway::$observations['synthetic-adjusted-external']=[['kind'=>'refund','id'=>'synthetic-external','status'=>'refunded','needs_review'=>false,
            'invoice_id'=>(int)$bill->id,'user_id'=>(int)$bill->user_id,'payment_intent_id'=>'synthetic-adjusted-external','currency'=>'usd','amount_minor'=>$paid,'credited_minor'=>0]];
        $want($staffFacts($op)['invoice_state']==='Refunded','Full adjusted invoice-wide refund reads Refunded');
        continue;
    }
    if(in_array($case,['loss','shared-loss'],true)){
        $observeLoss($op,'synthetic-adjusted-'.$case,$paid);
        StaffInvoiceReversalGateway::$observations['synthetic-adjusted-'.$case]=[['kind'=>'dispute','id'=>'synthetic_'.$op->id,'status'=>'lost','needs_review'=>false,
            'invoice_id'=>(int)$bill->id,'user_id'=>(int)$bill->user_id,'payment_intent_id'=>'synthetic-adjusted-'.$case,'currency'=>'usd','amount_minor'=>$paid,'credited_minor'=>0]];
    }
    Auth::setUser($staff);
    foreach($ops as $peer){
        app(Paymenter\Extensions\Servers\Domains\Services\Refunds::class)->refundHeld($staff,$peer->id,'customer_cancelled');
        same($case==='shared-loss'?1500:800,$peer->refresh()->funding['waiver_minor'],'Adjusted line waived');
    }
    $op->refresh();
    if($case==='return'){
        MoneyReceiptGateway::complete($bill,array_key_last(MoneyReceiptGateway::$returns));
        $want(RequestFacts::for($op)['invoice_state']==='Refunded','Full adjusted original payment reads Refunded');
        $want(RequestFacts::refundLimit($op,false)===null,'Full adjusted original payment has no refund limit');
    }else{
        $facts=$staffFacts($op);
        if($case==='loss'){$want(str_contains((string)($facts['refund_sub']??''),'$8.00'),'Full adjusted loss identifies the 8.00 line, not the 9.00 paid or 10.00 issued');}
        else{foreach($ops as $peer){
            $facts=$staffFacts($peer);
            $want(str_contains((string)($facts['payment_reversed']['words']??''),'$20.00')&&str_contains((string)($facts['refund_sub']??''),'no money remains')&&!preg_match('/\$[0-9]/',(string)($facts['refund_sub']??'')),'Shared underfunded loss names invoice payment, not a per-line loss');
        }}
    }
}
expect($followups===[],'Adjusted money facts: '.json_encode($followups,JSON_THROW_ON_ERROR));
$nativeSuccessful=true;
