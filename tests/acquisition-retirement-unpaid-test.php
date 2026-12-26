<?php
// Unpaid acquisition retirement: cron, staff, late payment and reissue rollback; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/Support/acquisition-retirement.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\Service;
use App\Models\ServiceCancellation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\AcquisitionActions;
use Paymenter\Extensions\Servers\Domains\Catalogue\Context;
use Paymenter\Extensions\Servers\Domains\Catalogue\Edit;
use Paymenter\Extensions\Servers\Domains\Catalogue\Intent;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Catalogue\Query;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeCancellation;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIdentity;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIntentSchema;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionRetirement;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEvidence;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
$cases = [];
$cases['cron'] = static function () use (&$clock, &$cart, &$user, &$product, &$hosting, &$mixed, &$shared, &$retirement, &$staff, &$ticket, &$soloCron, &$new, &$binding, &$query, &$tlds, &$ports, &$partial, &$deposit, &$depositServices, &$invoiceEvents, &$e, &$invoiceId, &$seed, &$copy, &$source, &$changes, &$row, &$id, &$retained, &$seedDomain, &$seedService, &$seedInvoice, &$seedItem, &$i, &$name, &$order, &$service, &$property, &$invoice, &$item, &$checkout, &$domain, &$op, &$obsolete, &$account, &$open, &$money, &$nativeMoney, &$first, &$paidMoney): void {
    (new NativeDomainGuard(new HolderPricing(),$clock))->boot();
    // Native full cron, shared hosting invoice, cancellation events and all-null stock.
    $cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName('unpaid-mixed-placeholder.com'));$hosting=commerceHosting();
    $cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$hosting->plans()->sole()->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>[]]);commerceCheckout($user,$cart);
    $mixed=Domain::where('domain','unpaid-mixed-placeholder.com')->sole()->operations()->sole();
    $shared=App\Models\Invoice::findOrFail($mixed->invoice_id);same(2,$shared->items()->count(),'Shared native invoice fixture');
    commerceReject(fn()=>$retirement->retire($mixed->domain_id,$staff,$ticket($mixed),'Shared pending invoice refuses'));same('pending',$shared->fresh()->status,'Staff shared-invoice refusal changes no invoice');same('pending',$mixed->domain->service->fresh()->status,'Staff shared-invoice refusal changes no service');
    $soloCron=$new(placeholderComFixtureName('unpaid-solo-cron-placeholder.com'),paid:false);DB::table('services')->where('id',$soloCron->service_id)->update(['created_at'=>$clock->now()->modify('-8 days')]);
    DB::table('services')->whereIn('id',$shared->items()->pluck('reference_id'))->update(['created_at'=>$clock->now()->modify('-8 days')]);
    // A partial payment on a never-claimed mixed order must not roll back the daily cron.
    $binding=AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$mixed->server_id)->sole());
    $query=new Query($binding,[$tlds[0]->tld],'register');
    $ports->apply(Edit::override($binding,$tlds[0]->tld,new Intent(sell:true,longest:3,transfers:true),
        ['mode'=>'fixed','round_up'=>'none','fixed'=>['register'=>'30.00','renew'=>'14.00','transfer'=>'13.00']]),$ports->readOffers($query,Context::Staff)[0]->revision);
    $hosting->plans()->sole()->prices()->sole()->update(['price'=>'70.00']);
    $cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName('partial-mixed-cron-placeholder.com'));
    $cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$hosting->plans()->sole()->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>[]]);commerceCheckout($user,$cart)->assertHasNoErrors();
    $partial=Domain::where('domain','partial-mixed-cron-placeholder.com')->sole()->operations()->sole();
    $deposit=App\Models\Invoice::findOrFail($partial->invoice_id);
    same('30.00',$partial->amount,'Domain invoice share');
    same(100.0,(float)$deposit->total,'Mixed invoice total');
    App\Helpers\ExtensionHelper::addPayment($deposit,null,'40.00','0.00');
    same('pending',$deposit->fresh()->status,'Partial payment leaves invoice pending');
    // Hide other intentionally adversarial fixtures from this real upstream cron qualification.
    DB::table('services')->whereNotIn('id',[$mixed->service_id,$soloCron->service_id])->where('status','pending')->update(['created_at'=>$clock->now()]);
    $depositServices=$deposit->items()->pluck('reference_id');
    DB::table('services')->whereIn('id',$depositServices)->update(['created_at'=>$clock->now()->modify('-8 days')]);
    $invoiceEvents=0;App\Models\Invoice::updated(function()use(&$invoiceEvents):void {$invoiceEvents++;});
    try{same(0,Illuminate\Support\Facades\Artisan::call('app:cron-job'),'Daily cron completes');}
    catch(\Illuminate\Validation\ValidationException $e){same('pending',$deposit->fresh()->status,'Failed cron rolls back invoice cancellation');throw $e;}
    same('cancelled',$deposit->fresh()->status,'Cron cancels the part-paid invoice');
    same(['credit','-100.00'],[$deposit->adjustmentNotes()->sole()->type,$deposit->adjustmentNotes()->sole()->amount],'Native cancellation offsets the full invoice');
    same(2,Service::whereIn('id',$depositServices)->where('status','cancelled')->count(),'Cron cancels both services on the part-paid invoice');
    same('40.00',$deposit->transactions()->sole()->amount,'Deposit remains recorded');
    StoredWait::unpaid($partial,'cancelled')->check('Order remains open for retirement');
    same($partial->domain->domain,$partial->domain->fresh()->reservation_name,'Name remains reserved');
    same('cancelled',$shared->fresh()->status,'Vanilla cron cancels the whole shared invoice');same('cancelled',$mixed->domain->service->fresh()->status,'Vanilla cron cancels managed service');
    same(3,$invoiceEvents,'Vanilla cron emits an Invoice update event for each cancelled invoice');
    foreach([$shared->id,$soloCron->invoice_id] as $invoiceId){
        same('credit',App\Models\Invoice::findOrFail($invoiceId)->adjustmentNotes()->sole()->type,'Native cancellation creates one credit note');
    }
    same('cancelled',App\Models\Invoice::find($soloCron->invoice_id)->status,'Vanilla cron cancels solo invoice');same('cancelled',$soloCron->domain->service->fresh()->status,'Vanilla cron cancels solo service');$retirement->inspect($soloCron->domain_id);same(null,$soloCron->domain->fresh()->reservation_name,'Solo cron retirement releases name');
    $retirement->inspect($mixed->domain_id);same(null,$mixed->domain->fresh()->reservation_name,'Sweep releases shared-invoice unpaid acquisition');same(null,$product->fresh()->stock,'Cron never replenishes managed stock');
    // Retained reviews cannot starve an obsolete review beyond the first 25 domains.
    // One real checkout supplies the review fixtures; copying its native rows avoids 24 repeated Livewire renders.
    // Each review still has its own order, service, invoice, line, domain and frozen checkout identity.
    $seed=$new(placeholderComFixtureName('review-fair-0-placeholder.com'),paid:false);
    $copy=static function(Illuminate\Database\Eloquent\Model $source,array $changes=[]):Illuminate\Database\Eloquent\Model {
        $row=$source->replicate();
        $row->forceFill(['created_at'=>$source->created_at,'updated_at'=>$source->updated_at,...$changes]);
        $id=DB::table($row->getTable())->insertGetId($row->getAttributes());
        return $row->newQuery()->findOrFail($id);
    };
    $retained=[$seed];$seedDomain=$seed->domain;$seedService=$seedDomain->service;
    $seedInvoice=App\Models\Invoice::findOrFail($seed->invoice_id);
    $seedItem=App\Models\InvoiceItem::findOrFail($seed->invoice_item_id);
    for($i=1;$i<25;$i++){
        $name=placeholderComFixtureName('review-fair-'.$i.'-placeholder.com');
        $order=$copy($seedService->order);
        $service=$copy($seedService,['order_id'=>$order->id,'label'=>$name]);
        foreach($seedService->properties as $property){
            $copy($property,['model_id'=>$service->id,...($property->key==='domain'?['value'=>$name]:[])]);
        }
        $invoice=$copy($seedInvoice,['number'=>null]);
        $item=$copy($seedItem,['invoice_id'=>$invoice->id,'reference_id'=>$service->id,
            'description'=>str_replace($seedDomain->domain,$name,$seedItem->description)]);
        $checkout=[...$seedDomain->snapshot['checkout'],'name'=>$name,'order_id'=>$order->id,'service_id'=>$service->id,
            'invoice_id'=>$invoice->id,'invoice_item_id'=>$item->id];
        $domain=$copy($seedDomain,['domain'=>$name,'sld'=>substr($name,0,-4),'reservation_name'=>$name,'service_id'=>$service->id,
            'snapshot'=>[...$seedDomain->snapshot,'checkout'=>$checkout]]);
        $retained[]=$copy($seed,['domain_id'=>$domain->id,'service_id'=>$service->id,'invoice_id'=>$invoice->id,
            'invoice_item_id'=>$item->id,'operation_key'=>'invoice-item:'.$item->id,
            'policy'=>[...$seed->policy,CheckoutEvidence::DIGEST=>CheckoutEvidence::digest($domain,$checkout)]]);
    }
    foreach($retained as $op){
        // Invalid copies must fail here instead of surviving because the review sweep catches identity refusals.
        same($op->id,DB::transaction(fn()=>UnpaidAcquisitionProof::require(HoldingLocks::take($op->domain,foreignInvoices:true))->id),'Review fixture retains valid unpaid acquisition proof');
        \Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::record($op->domain,'acquisition_retirement_review',$clock->now()->getTimestamp());
    }
    $obsolete=$new(placeholderComFixtureName('review-fair-obsolete-placeholder.com'));
    \Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::record($obsolete->domain,'acquisition_retirement_review',$clock->now()->getTimestamp());
    $account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$obsolete->server_id)->sole();
    $open=static fn($op)=>DB::table('domains_obligation_alerts')->where('domain_id',$op->domain_id)->where('code','acquisition_retirement_review')->whereNull('resolved_at')->exists();
    $money=$nativeMoney();
    (new AcquisitionRetirement($clock))->expireUnpaid($account);
    expect($open($obsolete),'The first sweep respects the 25-domain review limit');
    (new AcquisitionRetirement($clock))->expireUnpaid($account);
    expect(!$open($obsolete),'A later sweep reaches the obsolete review behind 25 retained reviews');
    foreach($retained as $op){expect($open($op),'Unproved retirement keeps its review');}
    same($money,$nativeMoney(),'Review cleanup leaves money and jobs unchanged');
    // A new service instance must wrap and revisit a previously retained review.
    $first=$retained[0];DB::table('invoices')->where('id',$first->invoice_id)->update(['status'=>'paid']);
    App\Models\InvoiceTransaction::create(['invoice_id'=>$first->invoice_id,'amount'=>$first->amount,'fee'=>'0.00','status'=>'succeeded']);
    $paidMoney=$nativeMoney();(new AcquisitionRetirement($clock))->expireUnpaid($account);
    expect(!$open($first),'The durable review cursor wraps to the beginning');
    same($paidMoney,$nativeMoney(),'Review sweeps leave money and jobs unchanged');
    echo "Unpaid acquisition retirement case passed.\n";
};
$cases['staff'] = static function () use (&$background, &$new, &$key, &$ticket, &$money, &$nativeMoney, &$retirement, &$clock, &$staff, &$control, &$stamp, &$before, &$saved, &$field, &$value, &$copy, &$item, &$staffOp, &$bad, &$permissions, &$other, &$prior, &$audit, &$countTransactions, &$lateLocks, &$reviewer, &$paymentReviews): void {
    // Background closure evidence must not invalidate a review of unchanged authority and money.
    $background=$new(placeholderComFixtureName('unpaid-background-placeholder.com'),paid:false);
    DB::table('services')->where('id',$background->service_id)->update(['status'=>'cancelled']);
    $key=$ticket($background);$money=$nativeMoney();$retirement->inspect($background->domain_id);
    expect(isset($background->fresh()->policy['native_acquisition_closure']),'Inspection retained background closure evidence');
    DB::table('domains_operations')->where('id',$background->id)->update(['updated_at'=>$clock->now()->modify('+1 minute')]);
    same($money,$nativeMoney(),'Background closure retains payment history');
    $retirement->retire($background->domain_id,$staff,$key,'Retire unchanged reviewed unpaid order');
    same(null,$background->domain->fresh()->reservation_name,'Background closure preserves usable staff review');
    // Every other policy field and all money/authority fields still invalidate the shared stamp.
    $control=$new(placeholderComFixtureName('unpaid-stamp-control-placeholder.com'),paid:false);
    $stamp=static fn()=>StaffHoldingReview::stamp(HoldingLocks::take($control->domain->fresh(),advisory:true));
    $before=$stamp();$saved=$control->getRawOriginal();
    foreach(['policy'=>[...$control->policy,'dispatch_attempted_at'=>'2026-10-19T00:00:00Z'],'authority_generation'=>$control->authority_generation+1,'account_fingerprint'=>str_repeat('f',64),'state'=>'pending']as$field=>$value){
        $copy=$control->fresh();$copy->$field=$value;DB::table('domains_operations')->where('id',$control->id)->update([$field=>$copy->getAttributes()[$field]]);
        expect($before!==$stamp(),'Review stamp retains '.$field.' authority');
        DB::table('domains_operations')->where('id',$control->id)->update([$field=>$saved[$field]]);
    }
    $item=$control->item()->firstOrFail();
    DB::table('invoice_items')->where('id',$item->id)->update(['price'=>'99.00']);
    expect($before!==$stamp(),'Review stamp retains native line price authority');
    DB::table('invoice_items')->where('id',$item->id)->update(['price'=>$item->getRawOriginal('price')]);
    $money=MoneyFacts::stored($control);MoneyFacts::forge($control,'unknown-record');expect($before!==$stamp(),'Review stamp retains money authority');MoneyFacts::restore($control,$money);
    // Staff action, fresh identity/permission/reason snapshot and retained audit.
    $staffOp=$new(placeholderComFixtureName('unpaid-staff-placeholder.com'),paid:false);$key=$ticket($staffOp);
    foreach([str_repeat('é',4),str_repeat('é',501),"valid\xff"] as $bad){commerceReject(fn()=>$retirement->retire($staffOp->domain_id,$staff,$ticket($staffOp),$bad));}
    commerceReject(fn()=>$retirement->retire($staffOp->domain_id,$staff,$key,"Bad\nreason"));
    $staffOp->domain->service->forceFill(['label'=>'Changed after review'])->save();commerceReject(fn()=>$retirement->retire($staffOp->domain_id,$staff,$key,'Stale review refuses'));
    $key=$ticket($staffOp);$staff->role->update(['permissions'=>['admin.domains.view']]);commerceReject(fn()=>$retirement->retire($staffOp->domain_id,$staff,$key,'Revoked staff refuses'));$staff->role->update(['permissions'=>$permissions]);
    $key=$ticket($staffOp);$other=staffUser($permissions);commerceReject(fn()=>$retirement->retire($staffOp->domain_id,$other,$key,'Wrong actor refuses'));
    $prior=$staffOp->fresh();StoredWait::unpaid($prior,'pending')->check('Refused retirements leave the unpaid order waiting');same('pending',App\Models\Invoice::find($staffOp->invoice_id)->status,'Refused retirements leave the unpaid order waiting');
    $retirement->retire($staffOp->domain_id,$staff,$ticket($staffOp),str_repeat('🦦',500));
    same(null,$staffOp->domain->fresh()->reservation_name,'Staff action releases unpaid name');same('cancelled',App\Models\Invoice::find($staffOp->invoice_id)->status,'request.cancel-unpaid: Staff action closes sole pending debt');
    $audit=$staffOp->fresh()->policy['unpaid_retirement'];same($staff->id,$audit['actor_id'],'Staff audit actor');same(str_repeat('🦦',500),$audit['reason'],'Staff audit reason');same($prior->state,$audit['before']['operation'],'Staff audit prior state');
    commerceReject(fn()=>$retirement->retire($staffOp->domain_id,$staff,$key,'Replay cannot retire again'));
    commerceReject(fn()=>operationWrite($staffOp->fresh(),['policy'=>array_diff_key($staffOp->fresh()->policy,['unpaid_retirement'=>true])]));
    // Released names stay released after money arrives; terminal work remains nonspendable.
    App\Models\InvoiceTransaction::create(['invoice_id'=>$staffOp->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'processing']);
    $retirement->inspect($staffOp->domain_id);same('rejected',$staffOp->fresh()->state,'Late money never reopens work');same(null,$staffOp->domain->fresh()->reservation_name,'Late money never steals back a reservation');
    same(1,DB::table('domains_obligation_alerts')->where('domain_id',$staffOp->domain_id)->where('code','acquisition_late_money')->count(),'Late money durable review');
    $countTransactions=false;$lateLocks=0;
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionBeginning::class,static function()use(&$countTransactions,&$lateLocks){if($countTransactions){$lateLocks++;}});
    $countTransactions=true;$retirement->inspect($staffOp->domain_id);$retirement->inspect($staffOp->domain_id);$countTransactions=false;
    same(0,$lateLocks,'Repeated late-money identity avoids native locking transactions');
    foreach(['status'=>'succeeded','amount'=>'2.00'] as $field=>$value){
        DB::table('invoice_transactions')->where('invoice_id',$staffOp->invoice_id)->update([$field=>$value]);
        $lateLocks=0;$countTransactions=true;$retirement->inspect($staffOp->domain_id);$countTransactions=false;
        expect($lateLocks>0,'Changed transaction '.$field.' takes locked late-money recheck');
    }
    same(3,DB::table('domains_obligation_alerts')->where('domain_id',$staffOp->domain_id)->where('code','acquisition_late_money')->count(),'Payment status and amount each retain a distinct alert');
    $reviewer=staffUser(['admin.domains.view','admin.domains.manage-policy','admin.invoices.view',Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionPaymentReviews::PERMISSION]);
    $paymentReviews=new Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionPaymentReviews($clock);
    $paymentReviews->review($reviewer,$staffOp->domain_id,$paymentReviews->ticket($reviewer,$staffOp->domain_id),'Reviewed the late payment and account credit',true);
    $lateLocks=0;$countTransactions=true;$retirement->inspect($staffOp->domain_id);$countTransactions=false;
    expect($lateLocks>0,'Resolved late-money alert receives a locked recheck');
    same(0,DB::table('domains_obligation_alerts')->where('domain_id',$staffOp->domain_id)->whereNull('resolved_at')->count(),'Same reviewed late-money identity stays resolved after locked recheck');
    DB::table('invoices')->where('id',$staffOp->invoice_id)->update(['status'=>'paid']);
    DB::transaction(fn()=>(new App\Services\Invoice\ProcessPaidInvoiceService)->handle(App\Models\Invoice::findOrFail($staffOp->invoice_id)));same('active',$staffOp->domain->service->fresh()->status,'Late native paid activation never throws');same(null,$staffOp->domain->service->fresh()->expires_at,'Late native paid activation keeps null expiry');$retirement->inspect($staffOp->domain_id);same('rejected',$staffOp->fresh()->state,'Late activation never reopens work');
    same(4,DB::table('domains_obligation_alerts')->where('domain_id',$staffOp->domain_id)->where('code','acquisition_late_money')->count(),'Native service and invoice status changes retain new late-money evidence');
    $lateLocks=0;$countTransactions=true;$retirement->inspect($staffOp->domain_id);$retirement->inspect($staffOp->domain_id);$countTransactions=false;
    same(0,$lateLocks,'Repeated activated-service identity also skips locking');
    echo "Unpaid retirement staff review, audit and late money passed.\n";
};
$cases['late-payment'] = static function () use (&$invoicePresenter, &$clock, &$native, &$lateNative, &$new, &$lateBill, &$lateRetirementRefused, &$op, &$cancelEvent, &$cancelListeners, &$lateCancel, &$listener, &$retirement, &$paidEvent, &$event, &$closedOutcome, &$user): void {
    $invoicePresenter=new \Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts),$native,new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing());
    AcquisitionRetirement::boot();
    $lateNative=$new(placeholderComFixtureName('native-cancel-paid-placeholder.com'),paid:false);$lateBill=App\Models\Invoice::findOrFail($lateNative->invoice_id);
    // Keep this real cancellation/late-payment case between native closure and ledger
    // retirement, as its presenter assertion requires. The native listener updates the
    // service before bulk-cancelling the invoice, so sweep recovery attempts retirement.
    $lateRetirementRefused=false;
    Operation::updating(static function(Operation $op)use($lateNative,&$lateRetirementRefused):void {
        if((int)$op->id===(int)$lateNative->id&&$op->state==='rejected'){$lateRetirementRefused=true;throw new DomainException('Synthetic delayed retirement');}
    });
    // Listener discovery has no sort order. Run cancellation before its notification,
    // so its notification caches the already-cancelled service.
    $cancelEvent=App\Events\ServiceCancellation\Created::class;
    $cancelListeners=app('events')->getRawListeners()[$cancelEvent];
    app('events')->forget($cancelEvent);
    app('events')->listen($cancelEvent,App\Listeners\CancellationCreatedListener::class.'@handle');
    app('events')->listen($cancelEvent,App\Listeners\SendMailListener::class.'@handle');
    try{$lateCancel=ServiceCancellation::create(['service_id'=>$lateNative->service_id,'type'=>'immediate','reason'=>'Cancel before payment']);}
    finally{app('events')->forget($cancelEvent);foreach($cancelListeners as $listener){app('events')->listen($cancelEvent,$listener);}}
    same('cancelled',$lateCancel->service->status,'Notification caches the completed native cancellation');
    same('cancelled',$lateBill->fresh()->status,'Native cancellation has closed the invoice before sweep recovery');
    // A repeated native status save need not emit another update. Recover from durable state.
    $retirement->inspect((int)$lateNative->domain_id);
    expect($lateRetirementRefused,'Sweep recovery attempted automatic retirement after native cancellation');
    StoredWait::unpaid($lateNative,'cancelled')->check('A refused retirement retains the native cancellation window');
    $paidEvent=false;
    Illuminate\Support\Facades\Event::listen(App\Events\Invoice\Paid::class,static function($event)use($lateBill,&$paidEvent):void {
        if($event->invoice->id===$lateBill->id){$paidEvent=true;}
    });
    DB::transaction(fn()=>App\Models\InvoiceTransaction::create(['invoice_id'=>$lateBill->id,'amount'=>$lateNative->amount,'fee'=>'0.00','status'=>'succeeded']));
    same(false,$paidEvent,'No Paid event for the cancelled acquisition');
    same('succeeded',$lateBill->transactions()->sole()->status->value,'The late receipt is recorded');
    same('cancelled',$lateBill->fresh()->status,'The late receipt leaves the acquisition invoice cancelled');
    $closedOutcome=$invoicePresenter->invoiceOutcome($user,(int)$lateBill->id);
    same(['acquisition_cancelled_unpaid','pending',null,[$lateNative->domain->domain]],[$closedOutcome?->kind,$closedOutcome?->money,$closedOutcome?->amount,$closedOutcome?->domains],'Owner sees native acquisition cancellation before terminal retirement');
    StoredWait::lateReceipt($lateNative)->check('The money read does not finish refused retirement');
    echo "Unpaid acquisition retirement case passed.\n";
};
$cases['reissue-rollback'] = static function () use (&$cart, &$user, &$product, &$hosting, &$refusedReissue, &$invoiceCount, &$refusedOnce, &$op, &$closed, &$retirement, &$n, &$peer, &$bad, &$fault, &$failure, &$close, &$e): void {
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
    $fault=new RuntimeException('Synthetic failed write');$failure=null;
    Operation::updating(static function(Operation $op)use($bad,&$fault):void {
        if($fault&&(int)$op->id===(int)$bad->id){throw $fault;}
    });
    $close=static fn()=>$retirement->closeUnpaid((int)$bad->invoice_id,\Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::notice('expired'));
    try{$close();}catch(RuntimeException $e){$failure=$e;}
    same([null,null],[$peer('two')->reservation_name,$peer('three')->reservation_name],'A failed order does not keep its invoice peers reserved');
    same('unpaid-peer-one-placeholder.com',$peer('one')->reservation_name,'The failed order keeps its name');
    same(true,$failure===$fault,'The caller still learns that one order was not closed');
    $fault=null;$close();same(null,$peer('one')->reservation_name,'The next try frees the last name');
};
nativeFixtureCases($cases, compact('clock', 'staff'));
$nativeSuccessful = true;
