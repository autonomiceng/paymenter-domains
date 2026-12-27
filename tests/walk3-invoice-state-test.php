<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
require __DIR__.'/Support/staff-request-invoice-cases.php';
$nativeSuccessful=false;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts, RequestMoney};
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns;
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReturnOutcome;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,Edit,Intent,Query};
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
$record=\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project($invoice->fresh());same($own,array_sum(array_column($record['receipts'],'cashRefunded')),'Actual full cash refund');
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
same('original_payment',MoneyFacts::returnOf($op->fresh())['to']??null,'Cancel and refund reserves the original payment return');
same('Paid',RequestFacts::for($op->fresh())['invoice_state'],'An unfinished original payment return stays Paid');
$key=array_key_last(MoneyReceiptGateway::$returns);
MoneyReceiptGateway::complete(App\Models\Invoice::findOrFail($op->invoice_id),$key);
same(true,ReceiptReturns::settled($op->fresh()),'The original payment return settled');
same('Refunded',RequestFacts::for($op->fresh())['invoice_state'],'The staff request reports a full Cancel and refund return');
$assertRefundedInvoice($op);
// A two-domain cart paid once: refunding this domain leaves the other domain's payment, so the invoice stays Paid and
// the Refund row carries this domain's amount and where it went.
[$second,$secondPaid]=\Illuminate\Support\Facades\DB::transaction(fn()=>[App\Models\InvoiceItem::create(['invoice_id'=>$op->invoice_id,'description'=>'second-cart-placeholder.com','price'=>'12.49','quantity'=>1]),
    App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>'12.49','fee'=>'0.00','status'=>'succeeded','transaction_id'=>'synthetic-second-cart'])]);
$cart=\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$op->invoice_id);
// An invoice whose debt can't be read holds nothing back for this request, yet its payment is still there.
$empty=[...$cart,'receipts'=>[],'pending'=>false,'ownerHold'=>false,'held'=>0,'pool'=>0];
same([true,null],[RequestMoney::refundLimit($op,true,$empty)!==null,RequestMoney::refundLimit($op,true,[...$empty,'pool'=>500])],'Only an invoice with no money left has nothing to return');
expect(array_sum(array_column($cart['receipts'],'gross'))>MoneyFacts::returnOf($op->fresh())['minor'],'The cart payment is larger than this request\'s own return');
$facts=RequestFacts::for($op->fresh());
same(['Paid','Refund'],[$facts['invoice_state'],$facts['refund_label']??null],'A cart refund of one domain keeps the invoice Paid and shows the refund on its own row');
$returned=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::status($op->fresh());
same(['refunded',MoneyFacts::returnOf($op->fresh())['minor'],0],$returned,'The whole payment went back where it came from');
expect(str_contains((string)($facts['refund']??''),\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge($returned[1])),'The Refund row names this request\'s own amount');
\Illuminate\Support\Facades\DB::transaction(function()use($second,$secondPaid){DB::table('invoice_transactions')->where('id',$secondPaid->id)->delete();$second->delete();});
$invoice=App\Models\Invoice::findOrFail($op->invoice_id);
App\Models\InvoiceTransaction::create(['invoice_id'=>$invoice->id,'amount'=>'10.99','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-late-invoice']);
MoneyReceiptGateway::automatic($invoice,'synthetic-late-invoice',1099,'pending');
MoneyReceiptGateway::credit($invoice,'synthetic-late-invoice:excess');
Illuminate\Support\Facades\DB::transaction(function()use($op,$clock):void {
    $domain=$op->domain->fresh();$l=Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($domain,released:$domain->reservation_name===null);
    expect(ReceiptReturns::adoptClosed($l['operations']->firstWhere('id',$op->id),$l,$clock->now()),'The later payment has its own retained return');
});
// The later payment went to account credit, not back to the card, so the invoice itself is not refunded.
same([['refunded','credited'],'Paid'],[array_column(array_column(ReturnOutcome::of($op->fresh())->active(),1),'state'),RequestFacts::for($op->fresh())['invoice_state']],'A separate later credit keeps the original payment refund and the invoice Paid');
MoneyReceiptGateway::$returns[$key]['state']='review'; // The bank subsequently reports a failed refund.
MoneyReceiptGateway::credit(App\Models\Invoice::findOrFail($op->invoice_id),$key);
same(['credited','credited'],array_column(array_column(ReturnOutcome::of($op->fresh())->active(),1),'state'),'A failed original payment refund becomes account credit');
same(true,ReceiptReturns::settled($op->fresh()),'The account credit return settled');
same('Paid',RequestFacts::for($op->fresh())['invoice_state'],'A return credited to the account stays Paid');
// Request money follow-ups report every failing case before stopping.
$followups=[];$want=static function(bool $ok,string $message)use(&$followups):void{if(!$ok){$followups[]=$message;echo 'FOLLOWUP_FAIL '.$message."\n";}};
$staffFacts=static function($op)use($staff):array{Illuminate\Support\Facades\Auth::setUser($staff);return RequestFacts::for($op->fresh());};
// Two card receipts on one request: one was lost to a dispute and never planned, the other was refunded.
// Only part went back, so the invoice stays Paid and staff see the smaller return.
// $money returns the money record and the native credit split each return posts: increment => [payment id => minor, Credit].
$returnSetup=static function(string $name,\Closure $money)use($held,$gateway):array {
    $op=$held($name);$gross=\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)$op->amount);
    App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>$name.'-a','amount'=>'5.00']);
    $a=App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->sole();
    $b=App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::decimal($gross-500),'fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>$name.'-b']);
    [$record,$native]=$money($op,$a,$b,$gross);
    foreach($native as $increment=>[$split,$credit]){MoneyReceiptGateway::local($op,$increment,-array_sum($split),$split,$credit);}
    $op->update(['state'=>'rejected',...$record]);return [$op->fresh(),$a,$b,$gross];
};
[$op,$a,$b,$gross]=$returnSetup('request-invoice-half-placeholder.com',static fn($op,$a,$b,$gross)=>[
    MoneyFacts::returned(MoneyFacts::card([],[(int)$b->id=>$gross-500])),[]]);
$half='domains:operation:'.$op->id.':refund:receipt:'.hash('sha256',$b->transaction_id);
MoneyReceiptGateway::$returns[$half]=['state'=>'refunded','amount_minor'=>$gross-500,'refund_id'=>'synthetic-half-return','key'=>'fixture-return:half-b','receipt'=>$b->transaction_id,'invoice_id'=>(int)$op->invoice_id];
MoneyReceiptGateway::complete(App\Models\Invoice::findOrFail($op->invoice_id),$half);
$observeLoss=static function($op,$receipt,int $amount):void {
    $entry=['invoice_id'=>$op->invoice_id,'user_id'=>$op->domain->user_id,'currency'=>'USD','payment_intent_id'=>$receipt,'allocation_key'=>'stripe:dispute:synthetic_'.$op->id,'state'=>'lost','amount_minor'=>$amount];
    StaffInvoiceReversalGateway::$ledger[]=$entry;MoneyReceiptGateway::observe($entry);
};
$observeLoss($op,$a->transaction_id,500);
$facts=$staffFacts($op);$limit=RequestMoney::refundLimit($op->fresh(),false);
same(['refunded',true],[(\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::status($op->fresh())[0]??null),str_contains((string)($facts['refund']??''),\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge(\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::status($op->fresh())[1]))],'The refunded share settled to the original payment');
$want('Paid'===$facts['invoice_state'],'A request with only part of its line returned stays Paid');
$want($limit!==null&&str_contains($limit,\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::decimal($gross-500)))
    &&str_contains((string)($facts['refund_sub']??''),$limit),'Staff see the smaller amount actually returned');
MoneyReceiptGateway::$disputes=[]; // Independent invoice case, after the previous dispute is closed.
// A late payment on this request already has a gateway return in progress, so nothing is held yet nothing is lost:
// staff see no reason until the return finishes.
$op=$held('request-invoice-late-return-placeholder.com');$op->update(['state'=>'rejected']);$invoice=App\Models\Invoice::findOrFail($op->invoice_id);
App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-late-return']);
MoneyReceiptGateway::automatic($invoice,'synthetic-late-return',\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->sole()->amount),'pending');
same(0,\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$op->invoice_id)['held'],'The return in progress leaves nothing held');
$facts=$staffFacts($op);
$want(['No credit added',null]===[$facts['refund']??null,$facts['refund_sub']??null],'A return still in progress gives staff no lost or returned reason');
// A rejected provider transfer is never refunded by Domains, so a lost payment gives staff no refund wait reason.
$op=$held('request-invoice-provider-rejected-placeholder.com');$op->update(['state'=>'rejected','safe_code'=>'transfer_provider_rejected']);
App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-provider-rejected']);
$observeLoss($op,'synthetic-provider-rejected',\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($op->amount));
same(0,\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$op->invoice_id)['held'],'The lost payment leaves nothing held');
$facts=$staffFacts($op);
$want(['No credit added',null]===[$facts['refund']??null,$facts['refund_sub']??null],'A request no refund runs for gives staff no refund wait reason');
MoneyReceiptGateway::$disputes=[];
// A refund capped by a lost dispute, then the dispute was won and the rest went back as account credit: nothing is short.
[$op,$a,$b,$gross]=$returnSetup('request-invoice-late-credit-placeholder.com',static function($op,$a,$b,$gross){
    $credit=App\Models\Credit::firstOrCreate(['user_id'=>App\Models\Invoice::findOrFail($op->invoice_id)->user_id,'currency_code'=>'USD'],['amount'=>'0.00']);
    return [MoneyFacts::returned(MoneyFacts::credit((int)$credit->id,[(int)$a->id=>500],'2026-11-01T00:00:00+00:00')),
        ['refund'=>[[(int)$a->id=>500],(int)$credit->id]]];
});
$observeLoss($op,$b->transaction_id,$gross-500);
$capped=RequestMoney::refundLimit($op->fresh(),false);
expect($capped!==null&&str_contains((string)($staffFacts($op)['refund_sub']??''),$capped),'A capped refund tells staff why it is smaller');
// The won dispute reverses the chargeback.
MoneyReceiptGateway::$disputes=[];
Illuminate\Support\Facades\DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->where('is_credit_transaction',false)->where('amount','<',0)->delete();StaffInvoiceReversalGateway::$ledger=array_values(array_filter(StaffInvoiceReversalGateway::$ledger,fn($e)=>$e['invoice_id']!==$op->invoice_id));$owner=MoneyFacts::returnOf($op->fresh())['credit'];
MoneyFacts::retainLate($op,MoneyFacts::credit($owner,[(int)$b->id=>$gross-500],'2026-11-02T00:00:00+00:00'));
same(0,\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$op->invoice_id)['held'],'The later credit returned the rest');
$want(RequestMoney::refundLimit($op->fresh(),false)===null&&!str_contains((string)($staffFacts($op)['refund_sub']??''),$capped),'Money returned later as account credit counts toward the return');
// A closed return can be kept only as a late credit, with no refund record. A part of the price returned that way still says why it is smaller.
[$op]=$returnSetup('request-invoice-late-only-placeholder.com',static function($op,$a,$b,$gross){
    $credit=App\Models\Credit::firstOrCreate(['user_id'=>App\Models\Invoice::findOrFail($op->invoice_id)->user_id,'currency_code'=>'USD'],['amount'=>'0.00']);
    return [MoneyFacts::returned(null,late:true),['late:0'=>[[(int)$a->id=>500],(int)$credit->id]]];
});
$lateOnly=RequestMoney::refundLimit($op->fresh(),false);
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
            $runtime=app(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class);app()->offsetUnset($runtime::class);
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
        app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class)->refundHeld($staff,$peer->id,'customer_cancelled');
        same($case==='shared-loss'?1500:800,MoneyFacts::waiver($peer->refresh())['minor'],'Adjusted line waived');
    }
    $op->refresh();
    if($case==='return'){
        MoneyReceiptGateway::complete($bill,array_key_last(MoneyReceiptGateway::$returns));
        $want(RequestFacts::for($op)['invoice_state']==='Refunded','Full adjusted original payment reads Refunded');
        $want(RequestMoney::refundLimit($op,false)===null,'Full adjusted original payment has no refund limit');
    }else{foreach($ops as $peer){
        $facts=$staffFacts($peer);
        $want(str_contains((string)($facts['payment_reversed']['words']??''),'$'.number_format($paid/100,2))&&$invoiceLoss((string)($facts['refund_sub']??'')),
            'Full adjusted invoice loss stays invoice-wide, without attributing a line amount: '.$case);
    }}
}
expect($followups===[],'Adjusted money facts: '.json_encode($followups,JSON_THROW_ON_ERROR));
$nativeSuccessful=true;
