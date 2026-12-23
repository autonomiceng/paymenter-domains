<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/Support/acquisition-retirement.php';
use App\Models\{Service,ServiceCancellation};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\AcquisitionActions;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{
    DomainReservations, HoldingLocks, NativeCancellation, NativeIntentSchema,
};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIdentity;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionRetirement, UnpaidAcquisitionProof};
AcquisitionRetirement::boot();
// A refused close rolls back the replacement invoice too; never return a payment link to it.
// Native rows and the retirement transaction are required to reproduce the rolled-back invoice ID.
$cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName('unpaid-reissue-rollback-placeholder.com'));
$hosting=commerceHosting();$cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$hosting->plans()->sole()->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>[]]);commerceCheckout($user,$cart);
$refusedReissue=Domain::where('domain','unpaid-reissue-rollback-placeholder.com')->sole()->operations()->sole();
$invoiceCount=App\Models\Invoice::count();$refusedOnce=false;
Operation::updating(static function(Operation $op)use($refusedReissue,&$refusedOnce):void {
    if((int)$op->id===(int)$refusedReissue->id&&$op->state==='rejected'){$refusedOnce=true;throw new DomainException('Synthetic retirement refusal after reissue');}
});
$closed=$retirement->closeUnpaid((int)$refusedReissue->invoice_id,\Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::notice('expired'));
expect($refusedOnce,'The close refused after creating its replacement invoice');
same(null,$closed['invoice'],'A rolled-back replacement invoice never becomes a payment link');
same($invoiceCount,App\Models\Invoice::count(),'The refused close rolls back the replacement invoice');
StoredWait::unpaid($refusedReissue,'pending')->check('A refused close retains the unpaid order and reserved name');same($refusedReissue->domain->domain,$refusedReissue->domain->fresh()->reservation_name,'A refused close retains the unpaid order and reserved name');

// A failed local write keeps one order's name; the other names on the same unpaid invoice are still freed.
$cart=commerceCart($user);foreach(['one','two','three'] as $n){commerceAdd($cart,$product,placeholderComFixtureName('unpaid-peer-'.$n.'-placeholder.com'));}
checkedWait(StoredWait::unpaid($refusedReissue,'pending'),fn()=>commerceCheckout($user,$cart),fn()=>DB::table(Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema::STEPS)->count(),'Another order leaves the refused one waiting');
$peer=static fn(string $n)=>Domain::where('domain','unpaid-peer-'.$n.'-placeholder.com')->sole();
$bad=$peer('one')->operations()->sole();StoredWait::unpaid($bad,'pending')->check('The new order waits for payment');
$fault=true;$failure=null;
Operation::updating(static function(Operation $op)use($bad,&$fault):void {
    if($fault&&(int)$op->id===(int)$bad->id){throw new RuntimeException('Synthetic failed write');}
});
$close=static fn()=>$retirement->closeUnpaid((int)$bad->invoice_id,\Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::notice('expired'));
try{$close();}catch(RuntimeException $e){$failure=$e->getMessage();}
same([null,null],[$peer('two')->reservation_name,$peer('three')->reservation_name],'A failed order does not keep its invoice peers reserved');
same('unpaid-peer-one-placeholder.com',$peer('one')->reservation_name,'The failed order keeps its name');
same('Synthetic failed write',$failure,'The caller still learns that one order was not closed');
$fault=false;$close();same(null,$peer('one')->reservation_name,'The next try frees the last name');

$nativeSuccessful=true;
