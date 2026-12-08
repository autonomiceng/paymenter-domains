<?php
// A request names its bill the way the invoice list does and says when the gateway took money back.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/staff-operation-fixture.php';
use App\Models\InvoiceTransaction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Admin\Support\RequestFacts;
$op=$held('staff-request-invoice-placeholder.com');\Illuminate\Support\Facades\Auth::setUser($staff);
// An unpaid bill has no number yet: it reads Proforma #id, never a bare id that another bill's INV number could match.
DB::table('invoices')->where('id',$op->invoice_id)->update(['number'=>null]);
same('Proforma #'.$op->invoice_id,RequestFacts::for($op->fresh())['invoice'],'An unnumbered invoice reads Proforma #id');
DB::table('invoices')->where('id',$op->invoice_id)->update(['number'=>'INV-29']);
same('INV-29',RequestFacts::for($op->fresh())['invoice'],'A numbered invoice reads its INV number');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertSee('INV-29')->assertDontSee('Invoice #'.$op->invoice_id)->assertDontSee('lost to a dispute');
// A dispute lost on that invoice shows on the request in amber.
require __DIR__.'/money-receipt.php';
class StaffInvoiceReversalGateway extends MoneyReceiptGateway {
    public static array $observations=[];
    public static int $reads=0;
    public static array $ledger=[];
    public function receiptLedger(\App\Models\Invoice $invoice):array {return [...parent::receiptLedger($invoice),...array_filter(self::$ledger,fn($e)=>$e['invoice_id']===(int)$invoice->id)];}
    public function receiptReversalProjection(\App\Models\Invoice $invoice,string $receipt):array {return $this->receiptReversals($invoice,$receipt);}
    public function receiptReversals(\App\Models\Invoice $invoice,string $receipt):array {
        self::$reads++;
        if((self::$observations[$receipt]??null)==='unreadable'){throw new RuntimeException('Synthetic gateway read failure');}
        return array_values(array_filter(self::$observations[$receipt]??[],fn($r)=>$r['invoice_id']===(int)$invoice->id));
    }
}
class_alias(StaffInvoiceReversalGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
$gateway=\App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Reversal fixture','type'=>'gateway','enabled'=>true]);
InvoiceTransaction::where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'pi_staff_invoice']);
$invoice=\App\Models\Invoice::findOrFail($op->invoice_id);
StaffInvoiceReversalGateway::$observations['pi_staff_invoice']=[['kind'=>'dispute','id'=>'dp_staff','status'=>'lost','needs_review'=>true,
    'invoice_id'=>(int)$invoice->id,'user_id'=>(int)$invoice->user_id,'payment_intent_id'=>'pi_staff_invoice','currency'=>strtolower($invoice->currency_code),
    'amount_minor'=>1099,'credited_minor'=>0,'credit_balance_minor'=>0]];
same(['words'=>'$10.99 lost to a dispute.','act'=>true],RequestFacts::for($op->fresh())['payment_reversed']??null,'The request states the lost dispute and its amount');
StaffInvoiceReversalGateway::$reads=0;
$html=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertSee('$10.99 lost to a dispute.')->html();
same(1,StaffInvoiceReversalGateway::$reads,'One request render reads invoice reversals once');
$at=strpos($html,'$10.99 lost to a dispute.');$before=substr($html,max(0,$at-3000),3000);
preg_match_all('/data-domains-tone="([a-z]+)"/',$before,$tones);
same('warn',end($tones[1])?:null,'The lost dispute reads amber');
// Every recognised refund and dispute state has its words, and only disputes, failures and flagged rows ask staff to act.
$row=static fn(array $over)=>[['kind'=>'refund','id'=>'re_staff','status'=>'refunded','needs_review'=>false,
    'invoice_id'=>(int)$invoice->id,'user_id'=>(int)$invoice->user_id,'payment_intent_id'=>'pi_staff_invoice','currency'=>strtolower($invoice->currency_code),
    'amount_minor'=>1099,'credited_minor'=>0,'credit_balance_minor'=>0,...$over]];
$cases=[
    'open dispute'=>[['kind'=>'dispute','status'=>'open'],['words'=>'$10.99 under dispute. Submit evidence in Stripe before the deadline.','act'=>true]],
    'inquiry'=>[['kind'=>'dispute','status'=>'inquiry'],['words'=>'$10.99 under dispute. Submit evidence in Stripe before the deadline.','act'=>true]],
    'refunded'=>[[],['words'=>'$10.99 refunded to the original payment.','act'=>false]],
    'refunded for review'=>[['needs_review'=>true],['words'=>'$10.99 refunded to the original payment.','act'=>true]],
    'refund in progress'=>[['status'=>'open'],['words'=>'Refund of $10.99 in progress.','act'=>false]],
    'refund failed'=>[['status'=>'failed'],['words'=>'Refund of $10.99 failed.','act'=>true]],
    'unknown state'=>[['status'=>'pending_review'],null],
    // Missing or invalid money is a payment read problem, never zero dollars.
    'missing amount'=>[['amount_minor'=>null],['words'=>null,'act'=>true]],
    'invalid amount'=>[['amount_minor'=>'10.99'],['words'=>null,'act'=>true]],
    'negative amount'=>[['amount_minor'=>-1099],['words'=>null,'act'=>true]],
];
$actual=[];
foreach($cases as $name=>[$over,$expected]){
    $observed=$row($over);if(array_key_exists('amount_minor',$over)&&$over['amount_minor']===null){unset($observed[0]['amount_minor']);}
    StaffInvoiceReversalGateway::$observations['pi_staff_invoice']=$observed;
    $actual[$name]=RequestFacts::for($op->fresh())['payment_reversed']??null;
}
same(array_map(fn($case)=>$case[1],$cases),$actual,'Reversal words follow each state: '.json_encode($actual));
StaffInvoiceReversalGateway::$observations['pi_staff_invoice']=[];
same(null,RequestFacts::for($op->fresh())['payment_reversed']??null,'No reversal rows show nothing');
// A gateway read failure and missing money both show the payment cause on the page, not a key notice.
foreach(['gateway failure'=>'unreadable','missing amount'=>$row(['amount_minor'=>'unknown'])] as $name=>$observed){
    StaffInvoiceReversalGateway::$observations['pi_staff_invoice']=$observed;
    Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertSee('Could not read refunds and disputes. Check the invoice payments.')->assertDontSee('encryption key');
}
// A closed request with no credit says a lost dispute already returned its money only when the dispute took the whole payment
// and the invoice money holds nothing more. The payment row shows the amount; the refund row never attributes it to a line.
$open=$op->only(['state','funding_basis']);$op->update(['state'=>'rejected','funding_basis'=>'paid_invoice']);
// The dispute's account hold is open, as after any lost dispute, so the refund waits for it.
$accountHold=DB::table('domains_obligation_alerts')->insertGetId(['alert_key'=>Paymenter\Extensions\Servers\Domains\Money\Returns\DisputeRecoveries::key('account_money_hold','dp_share'),
    'domain_id'=>$op->domain_id,'operation_id'=>$op->id,'generation'=>$op->authority_generation,'code'=>'account_money_hold','first_seen'=>1,'last_seen'=>1]);
$lost=static function(int $minor)use($invoice):void {
    $who=['invoice_id'=>(int)$invoice->id,'user_id'=>(int)$invoice->user_id,'payment_intent_id'=>'pi_staff_invoice'];
    StaffInvoiceReversalGateway::$observations['pi_staff_invoice']=[['kind'=>'dispute','id'=>'dp_share','status'=>'lost','needs_review'=>true,...$who,
        'currency'=>strtolower($invoice->currency_code),'amount_minor'=>$minor,'credited_minor'=>0,'credit_balance_minor'=>0]];
    StaffInvoiceReversalGateway::$ledger=[[...$who,'currency'=>$invoice->currency_code,'allocation_key'=>'stripe:dispute:dp_share','state'=>'lost','amount_minor'=>$minor]];
    MoneyReceiptGateway::observe(StaffInvoiceReversalGateway::$ledger[0]);
};
$own=Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)$invoice->fresh()->total);
$returned=static function()use($op):array{$facts=RequestFacts::for($op->fresh());return [$facts['refund']??null,(string)($facts['refund_sub']??'')];};
$waiting='The refund waits until the hold is released.';
$invoiceLoss=static fn(string $sub):bool=>str_contains($sub,'invoice payment')&&str_contains($sub,'no money remains')&&!preg_match('/\$[0-9]/',$sub);
$lost($own);[$refund,$sub]=$returned();
same('No credit added',$refund,'A closed request with a lost dispute adds no credit');
expect($invoiceLoss($sub)&&!str_contains($sub,$waiting),'A dispute that took the whole payment explains the invoice loss without attributing an amount: '.$sub);
// Paid twice: the second payment is still held, so the refund still waits for the hold.
$second=InvoiceTransaction::where('invoice_id',$op->invoice_id)->orderBy('id')->firstOrFail()->replicate();$second->transaction_id='pi_staff_second';$second->save();
[,$sub]=$returned();
expect(!str_contains($sub,'no money remains')&&str_contains($sub,$waiting),'A request paid twice keeps the waiting words after one payment is lost: '.$sub);
DB::table('invoice_transactions')->where('id',$second->id)->delete();
// Cart invoice: another line joins the bill. A dispute for this request's line amount is still part of the payment.
$other=DB::transaction(fn()=>\App\Models\InvoiceItem::create(['invoice_id'=>$invoice->id,'description'=>'Other cart line','price'=>'20.00','quantity'=>1]));
DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->where('amount','>',0)->update(['amount'=>number_format(($own+2000)/100,2,'.','')]);
$lost($own);[,$sub]=$returned();
expect(!str_contains($sub,'no money remains')&&str_contains($sub,$waiting),'A partial dispute on a cart invoice keeps the waiting words: '.$sub);
DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->where('amount','>',0)->update(['amount'=>number_format(($own+2000)/100,2,'.','')]);
$lost($own+2000);[,$sub]=$returned();
DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->where('amount','>',0)->update(['amount'=>number_format($own/100,2,'.','')]);
expect($invoiceLoss($sub),'A full dispute on a cart invoice does not attribute a loss to its own line: '.$sub);
// Tests that build on this file start from the held request with its single line.
DB::table('invoice_items')->where('id',$other->id)->delete();$op->update($open);DB::table('domains_obligation_alerts')->where('id',$accountHold)->delete();
DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->where('amount','<',0)->delete();
InvoiceTransaction::where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id]);
StaffInvoiceReversalGateway::$observations['pi_staff_invoice']=[];StaffInvoiceReversalGateway::$ledger=[];
echo "Request invoice name and reversal passed.\n";
$nativeSuccessful=true;
