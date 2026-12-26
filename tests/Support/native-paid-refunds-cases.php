<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-paid-cases.php';
use App\Models\{Audit,Credit,Invoice,InvoiceTransaction,Service};
use Illuminate\Support\Facades\{Auth,DB,Event,Queue};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns, Refunds, StaffRefund};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\AcquisitionPaymentReview;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview,StaffOperations,StaffReviewRefused};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\NativeActivationInformation;
use Paymenter\Extensions\Servers\Domains\Money\Native\NativePaidHooks;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    AcquisitionRetirement, ContactSetup, UnpaidAcquisitionProof,
};
// Explicit failure before send can be credited once; original payment history is quiet.
$failed=$new(placeholderComFixtureName('paid-failed-placeholder.com'),paid:false);$preflight->supported=false;$paid($failed);$preflight->supported=true;
same('held',$failed->fresh()->state,'Unsupported registration remains held');$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.invoices.update','admin.invoices.view']);
$delayedCreate=serialize(new App\Jobs\Server\CreateJob($failed->domain->service,false));$delayedUnsuspend=serialize(new App\Jobs\Server\UnsuspendJob($failed->domain->service));$staleCreate=new App\Jobs\Server\CreateJob($failed->domain->service,false);
$refunds=new Refunds($clock);$creditBefore=number_format((float)$user->credits()->sole()->amount,2,'.','');$refunds->refundHeld($staff,$failed->id,'customer_cancelled');
same('rejected',$failed->fresh()->state,'Refund terminalizes request');same('cancelled',$failed->domain->service->fresh()->status,'Refund cancels native service');
$retirement=app(AcquisitionRetirement::class);$retirement->inspect($failed->domain_id);same(0,$alerts($failed)->count(),'Retained original refunded payment is not late money');
$credit=number_format((float)$user->credits()->sole()->amount,2,'.','');$before=$writer->calls;$manual($failed);unserialize($delayedCreate)->handle();unserialize($delayedUnsuspend)->handle();$staleCreate->handle();event(new App\Events\Invoice\Paid(Invoice::find($failed->invoice_id)));$work->operation($failed->id);$refunds->creditRejected($failed->id);
same($before,$writer->calls,'Late job after refund cannot spend');same($credit,number_format((float)$user->credits()->sole()->amount,2,'.',''),'Late wake never credits twice');
// Re-paying the same invoice reactivates native Service, never the owned request.
DB::table('invoices')->where('id',$failed->invoice_id)->update(['status'=>'pending']);$paid($failed);
same('rejected',$failed->fresh()->state,'Re-paid refunded acquisition stays terminal');same($credit,number_format((float)$user->credits()->sole()->amount,2,'.',''),'Re-payment is not auto-credited');expect($alerts($failed)->count()>=1,'New refunded-invoice money is durable review');
$versions=$alerts($failed)->count();$retirement->inspect($failed->domain_id);same($versions,$alerts($failed)->count(),'Repeated sweep is one activity');
InvoiceTransaction::create(['invoice_id'=>$failed->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'processing']);$retirement->inspect($failed->domain_id);same($versions+1,$alerts($failed)->count(),'Second late payment creates visible activity');
same('active',$failed->domain->service->fresh()->status,'Native unconditional reactivation is tolerated');
// Service reactivation alone is a discrepancy even with the original refund payment set.
$activeOnly=$new(placeholderComFixtureName('paid-active-only-placeholder.com'));$declined=InvoiceTransaction::create(['invoice_id'=>$activeOnly->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'failed']);$activeOnly->update(['state'=>'held','safe_code'=>'staff_review']);$refunds->refundHeld($staff,$activeOnly->id,'customer_cancelled');same(0,$alerts($activeOnly)->count(),'Refund itself stays quiet');
$activeOnly->domain->service->update(['status'=>'active']);same(1,$alerts($activeOnly)->count(),'Native Active without new money triggers retained discrepancy');

if (!is_file(dirname(__DIR__, 2).'/.cache/ae-pair/manifest.json')) {
    $nativeSuccessful = true;
    return;
}

// The configured gateway takes the outer user scope. A real capture and posting use only synthetic HTTP.
$unsent=$new(placeholderComFixtureName('staff-card-native-placeholder.com'),paid:false);
$bill=Invoice::findOrFail($unsent->invoice_id);
require __DIR__.'/ae-pair.php';
$user->properties()->create(['key'=>'stripe_id','value'=>'cus_nativeRefund']);
$posts=[];
$committed=false;
Operation::updated(static function(Operation $op)use($unsent,&$committed):void {
    if ($op->id===$unsent->id && $op->wasChanged('state') && $op->state==='rejected') {
        DB::afterCommit(static function()use(&$committed):void { $committed=true; });
    }
});
fakePairedStripe(static function($method,$path,$data)use(&$intent,&$posts,&$committed,&$sent){
    if ($path==='/v1/payment_intents/'.$intent['id']) { return $intent; }
    if ($path==='/v1/refunds' && $method==='get') { return ['data'=>array_values($sent),'has_more'=>false]; }
    if ($method==='get' && str_starts_with($path,'/v1/refunds/')) { return $sent[basename($path)]; }
    if ($path==='/v1/refunds' && $method==='post') {
        $posts[]=[$committed,(int)$data['amount']];
        $intent['latest_charge']['amount_refunded']+=(int)$data['amount'];
        $id='re_nativeRefund'.count($posts);
        return $sent[$id]=['id'=>$id,'status'=>'succeeded','currency'=>'usd','created'=>time(),
            'payment_intent'=>$intent['id'],'amount'=>(int)$data['amount'],'metadata'=>$data['metadata']];
    }
    throw new RuntimeException('Unexpected Stripe fixture request');
});
$capture=static function(Invoice $bill)use(&$intent,&$sent,$gateway,$preflight):InvoiceTransaction {
    $sent=[];
    $amount=PricingRule::minor($bill->total);
    $intent=['id'=>'pi_nativeRefund'.$bill->id,'status'=>'succeeded','amount'=>$amount,'amount_received'=>$amount,'currency'=>'usd',
        'customer'=>'cus_nativeRefund','metadata'=>['invoice_id'=>(string)$bill->id,'ae_stripe_gateway'=>'1']];
    $body=json_encode(['api_version'=>Paymenter\Extensions\Gateways\AeStripe\StripeRequest::API_VERSION,
        'type'=>'payment_intent.succeeded','data'=>['object'=>$intent]],JSON_THROW_ON_ERROR);
    $time=time();$signature=hash_hmac('sha256',$time.'.'.$body,'synthetic-pair-signature');
    $request=Illuminate\Http\Request::create('/extensions/ae-stripe/webhook','POST',[],[],[],['HTTP_STRIPE_SIGNATURE'=>'t='.$time.',v1='.$signature],$body);
    $preflight->supported=false;
    same(200,$gateway->webhook($request)->getStatusCode(),'Gateway captures the domain payment');
    $preflight->supported=true;
    $intent['latest_charge']=['id'=>'ch_nativeRefund'.$bill->id,'amount_refunded'=>0,'disputed'=>false];
    return $bill->transactions()->sole();
};
$amount=PricingRule::minor($bill->total);
$payment=$capture($bill);
$actor=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.costs','admin.invoices.view','admin.invoices.update',
    'admin.invoice_transactions.update',StaffOperationReview::permission('refund'),StaffOperationReview::permission('hold'),StaffHoldingReview::permission('stop')]);
Auth::setUser($actor);
$key='staff:'.Illuminate\Support\Str::uuid();
$q=StaffRefund::quote($actor,$bill->id,$payment->id,$key);
$submit=fn()=>StaffRefund::decide($actor,$bill->id,$payment->id,$q['ticket'],[$unsent->invoice_item_id=>200],'Customer changed plans');
$allocations=static fn()=>collect($gateway->receiptLedgerProjection($bill))->where('kind','allocation')->pluck('allocation_key')->all();
// The staff audit is written after reservation, while the gateway's send still waits for commit.
$reserved=null;
Audit::creating(static function(Audit $audit)use(&$reserved,$allocations):void {
    if ($audit->event==='ae_stripe_staff_refund' && $reserved===null) {
        $reserved=$allocations();
        throw new RuntimeException('Synthetic refund audit failure');
    }
});
try { $submit(); throw new RuntimeException('Refund committed without its audit'); }
catch (StaffReviewRefused) {}
same([[$key],[],[],false],[$reserved,$allocations(),$posts,$committed],'Rollback removes the reservation without sending or closing the request');
$decision=$submit();
same($decision,$submit(),'Real gateway replay after posting');
same([[$key],[[true,200]]],[$allocations(),$posts],'Replay leaves one allocation and one send after the request closure commits');
same(['refunded','paid',200,0,1,$amount-200],[$gateway->receiptReturnStatus($bill,$intent['id'],$key)['state'],$bill->fresh()->status,
    PricingRule::minor($payment->fresh()->refunded_amount),PricingRule::minor($bill->fresh()->remaining),$bill->adjustmentNotes()->count(),
    InvoiceMoney::staffCardLimit(InvoiceMoney::project($bill->id),$payment->id)],'The refund posts one credit note and the paid invoice owes nothing');

// A hosting refund leaves the held registration's full share for Cancel and refund.
$hosting=commerceHosting();
$plan=$hosting->plans()->sole();
$plan->prices()->update(['price'=>20]);
$cart=commerceCart($user);
commerceAdd($cart,$product,placeholderComFixtureName('cancel-after-hosting-placeholder.com'));
$cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$plan->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>[]]);
commerceCheckout($user,$cart)->assertHasNoErrors();
$held=Domain::where('domain','cancel-after-hosting-placeholder.com')->sole()->operations()->sole();
$bill=Invoice::findOrFail($held->invoice_id);
$host=$bill->items()->where('id','!=',$held->invoice_item_id)->sole();
$payment=$capture($bill);
Auth::setUser($actor);
$act=static function(string $action)use($actor,$held,$clock):void {
    $held->refresh();
    $ticket=StaffOperationReview::ticket($actor->id,$held->domain_id,$held->id,$action,StaffOperationReview::stamp($held,$held->domain),$clock);
    (new StaffOperations($clock))->run($actor,$held->domain_id,$held->id,$action,$ticket,'Customer cancelled registration');
};
$act('hold');
$quote=fn()=>StaffRefund::quote($actor,$bill->id,$payment->id,'staff:'.Illuminate\Support\Str::uuid());
StaffRefund::decide($actor,$bill->id,$payment->id,$quote()['ticket'],[$host->id=>1000],'Partial hosting refund');
$lines=$quote()['lines'];
$refunded=fn()=>PricingRule::minor($payment->fresh()->refunded_amount);
same(['held',1000,1000,780],[$held->refresh()->state,$refunded(),$lines[$host->id]['remaining_minor'],$lines[$held->invoice_item_id]['remaining_minor']],
    'Staff can still refund half the hosting charge and all of the registration');
$closing=ReceiptReturns::closingRefund($held);
$before=$user->credits()->sum('amount');
$act('refund');
$after=$refunded();
$refunds->creditRejected($held->id);
same([780,1780,1780,$before],[$closing,$after,$refunded(),$user->credits()->sum('amount')],
    'Cancel quotes and returns the registration share once, including on retry');

$nativeSuccessful=true;
