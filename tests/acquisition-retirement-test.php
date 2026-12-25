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
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionLateMoney, AcquisitionRetirement, UnpaidAcquisitionProof};
// The durable cursor does not need model events (the native cron invoice UPDATE bypasses them).
$solo=$new(placeholderComFixtureName('unpaid-solo-placeholder.com'),paid:false);$cancel($solo);$retirement->inspect($solo->domain_id);
same('rejected',$solo->fresh()->state,'Solo cancelled unpaid request is terminal');same(UnpaidAcquisitionProof::CODE,$solo->fresh()->safe_code,'Dedicated unfunded terminal code');
same(null,$solo->domain->fresh()->reservation_name,'Unfunded retirement releases reservation atomically');same('cancelled',$solo->domain->fresh()->status,'Owned acquisition closed');
expect(!in_array(\Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels::reason($solo->fresh()->safe_code),[null,'',\Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels::reason('cancelled')],true),'Retired request has its own staff reason');same([],MoneyFacts::evidence($solo->fresh()),'No account credit fabricated');$retirement->inspect($solo->domain_id);
$invoicePresenter=new \Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts),$native,new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing());
$closed=$invoicePresenter->invoiceOutcome($user,(int)$solo->invoice_id);same(['acquisition_cancelled_unpaid','pending',[$solo->domain->domain]],[$closed->kind,$closed->money,$closed->domains],'Retired acquisition is visible before any late payment or return note');
// The customer's list leaves out a name that was never paid for, under every chip. Staff keep the record.
$keptCancelled=$new(placeholderComFixtureName('paid-cancelled-placeholder.com'));DB::table('services')->where('id',$keptCancelled->service_id)->update(['status'=>'cancelled']);DB::table('domains_domains')->where('id',$keptCancelled->domain_id)->update(['status'=>'cancelled']);
foreach(['Audit\\EventSchema','Management\\Records\\DnsTemplatesSchema','Storefront\\Search\\PublicQuotaSchema','Holding\\Identity\\NativeIntentSchema'] as $schema){('Paymenter\\Extensions\\Servers\\Domains\\'.$schema)::install();}
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';app('router')->getRoutes()->refreshNameLookups();view()->addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
$listed=static function(string $query='')use($user):array {
    $request=Illuminate\Http\Request::create('/domains'.$query);$request->setUserResolver(static fn()=>$user);
    return array_map(static fn($row)=>$row->name,app(Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController::class)->index($request)->getData()['domains']->items());};
$current=$listed();$ended=$listed('?status=inactive');$cancelled=$listed('?status=cancelled');
same(false,in_array('unpaid-solo-placeholder.com',[...$current,...$ended,...$cancelled],true),'A never-paid order is never listed');
same([false,true,true],array_map(fn($names)=>in_array('paid-cancelled-placeholder.com',$names,true),[$current,$ended,$cancelled]),'A paid cancelled domain is under Ended, including through the old cancellation filter');
$second=commerceUser();$cart=commerceCart($second);commerceAdd($cart,$product,placeholderComFixtureName('unpaid-solo-placeholder.com'));commerceCheckout($second,$cart);
$again=Domain::where('reservation_name','unpaid-solo-placeholder.com')->sole()->operations()->sole();expect($again->domain_id!==$solo->domain_id,'Another customer can order a retired name');
// Wake-up runs after outer commit and is discarded on rollback.
AcquisitionRetirement::boot();$wake=$new(placeholderComFixtureName('unpaid-wake-placeholder.com'),paid:false);
DB::transaction(function()use($wake):void {App\Models\Invoice::find($wake->invoice_id)->update(['status'=>'cancelled']);$wake->domain->service->update(['status'=>'cancelled']);StoredWait::unpaid($wake,'cancelled')->check('No retirement before outer commit');});
same('rejected',$wake->fresh()->state,'After-commit wake retires');
$rollback=$new(placeholderComFixtureName('unpaid-rollback-placeholder.com'),paid:false);try{DB::transaction(function()use($rollback):void {App\Models\Invoice::find($rollback->invoice_id)->update(['status'=>'cancelled']);$rollback->domain->service->update(['status'=>'cancelled']);throw new RuntimeException('Rollback');});}catch(RuntimeException){}
StoredWait::unpaid($rollback,'pending')->check('Rollback drops retirement wake');
// End-of-period on an unpaid Pending managed service is normalized at the public write.
$eop=$new(placeholderComFixtureName('unpaid-eop-placeholder.com'),paid:false);$eopCancel=ServiceCancellation::create(['service_id'=>$eop->service_id,'type'=>'end_of_period','reason'=>'Unpaid forged future stop']);same('immediate',$eopCancel->fresh()->type,'No unfunded period exists');
$closed=$solo->domain->service->fresh();$closed->update(['status'=>'pending']);$closedCancel=ServiceCancellation::create(['service_id'=>$closed->id,'type'=>'end_of_period','reason'=>'Closed ledger has no unpaid period']);same('immediate',$closedCancel->fresh()->type,'Pending unpaid closed ledger still normalizes cancellation');same('unpaid-solo-placeholder.com',$again->domain->fresh()->reservation_name,'Closed ledger cancellation cannot reclaim a newer reservation');
// Actual queued native immediate listener cancels the whole shared invoice; its bulk update needs sweep recovery.
$hosting=commerceHosting();$cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName('unpaid-immediate-shared-placeholder.com'));$cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$hosting->plans()->sole()->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>[]]);commerceCheckout($user,$cart);
$immediate=Domain::where('domain','unpaid-immediate-shared-placeholder.com')->sole()->operations()->sole();$immediateCancellation=ServiceCancellation::create(['service_id'=>$immediate->service_id,'type'=>'end_of_period','reason'=>'Unpaid shared immediate cancellation']);same('immediate',$immediateCancellation->fresh()->type,'Shared unpaid end-of-period normalizes');
(new App\Listeners\CancellationCreatedListener)->handle(new App\Events\ServiceCancellation\Created($immediateCancellation));same('cancelled',$immediate->domain->service->fresh()->status,'Native immediate listener closes service');same('cancelled',App\Models\Invoice::find($immediate->invoice_id)->status,'Native immediate listener bulk-cancels whole shared invoice');$retirement->inspect($immediate->domain_id);same(null,$immediate->domain->fresh()->reservation_name,'Sweep after native immediate bulk update releases name');
// Payment can beat retirement after a rolled-back cancellation.
App\Helpers\ExtensionHelper::addPayment($rollback->invoice_id,null,$rollback->amount);
AcquisitionLateMoney::retainClosure($rollback->fresh(),collect(),'paid',$clock->now());
DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding::lock((int)$rollback->invoice_id)->requireInitial($rollback->fresh(),$rollback->domain->fresh()));
same(null,$invoicePresenter->invoiceOutcome($user,(int)$rollback->invoice_id),'A paid acquisition that can still run is not closed by a snapshot alone');
// The customer's confirmation is bound to the login, domain and action.
$billing=app(Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerAutoRenewController::class);
$post=static function($op,$actor,bool $confirmed=true){
    $r=Illuminate\Http\Request::create(route('domains.domains.cancel-order',$op->domain_id),'POST',$confirmed?['confirmed'=>'1']:[]);
    $r->setUserResolver(fn()=>$actor);$r->setLaravelSession(app('session')->driver());
    $r->request->set('_request_key',Paymenter\Extensions\Servers\Domains\Http\FormKeys::issue($r,'owner:'.$op->domain_id.':cancel-order'));return $r;
};
$purchase=$new(placeholderComFixtureName('cancel-transfer-placeholder.com'),false,action:'transfer');
$before=$fixtureSendCount();
commerceReject(fn()=>$billing->cancel($post($purchase,$second),$purchase->domain_id));
commerceReject(fn()=>$retirement->retire($purchase->domain_id,owner:$second));
$billing->cancel($post($purchase,$user,false),$purchase->domain_id);
same('pending',App\Models\Invoice::find($purchase->invoice_id)->status,'Opening the confirmation changes nothing');
$confirmed=$post($purchase,$user);$billing->cancel($confirmed,$purchase->domain_id);
try{$billing->cancel($confirmed,$purchase->domain_id);expect(false,'Repeated cancellation refused');}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(419,$e->getStatusCode(),'Cancel key is single use');}
same(['cancelled','cancelled',null,UnpaidAcquisitionProof::CODE,$before],[App\Models\Invoice::find($purchase->invoice_id)->status,$purchase->domain->service->fresh()->status,$purchase->domain->fresh()->reservation_name,$purchase->fresh()->safe_code,$fixtureSendCount()],'order.cancel: Only the unpaid transfer closes, without a send');
// A shared invoice keeps every issued line. The other order stays payable at its own price.
$cart=commerceCart($user);
foreach(['cancel-first-placeholder.com','keep-second-placeholder.com'] as $name){commerceAdd($cart,$product,placeholderComFixtureName($name));}
checkedAttempt([Operation::count()+2,$fixtureSendCount()],fn()=>readyCheckout($cart,$admission),
    fn()=>[Operation::count(),$fixtureSendCount()],'Shared checkout issues two orders without a send');
$first=Domain::where('domain','cancel-first-placeholder.com')->sole()->operations()->sole();
$peer=Domain::where('domain','keep-second-placeholder.com')->sole()->operations()->sole();
StoredWait::unpaid($first,'pending')->check('The order to cancel starts unpaid');
StoredWait::unpaid($peer,'pending')->check('The other order starts unpaid');
$bill=App\Models\Invoice::findOrFail($first->invoice_id);$lines=$bill->items->modelKeys();
$retirement->retire($first->domain_id,owner:$user);$bill->refresh();
same([$peer->invoice_id,'pending',$lines,(float)$peer->amount,null,'pending'],[$bill->id,$bill->status,$bill->items->modelKeys(),$bill->remaining,$first->domain->fresh()->reservation_name,$peer->domain->service->fresh()->status],'Only the selected line was credited');
same(false,AcquisitionRetirement::shared($bill),'The second order is now the only charge');
$attempt=App\Models\InvoiceTransaction::withoutEvents(fn()=>App\Models\InvoiceTransaction::create(['invoice_id'=>$bill->id,'amount'=>$peer->amount,'fee'=>'0.00','status'=>'processing']));
$request=$post($peer,$user);$request->session()->forget('errors');$billing->cancel($request,$peer->domain_id);
expect($request->session()->get('errors')?->has('cancel-order')===true,'A stale cancellation is refused after payment starts');
StoredWait::unpaid($peer,'pending')->check('The refused cancellation leaves payment in progress');
same([$peer->domain->domain,1,$before],[$peer->domain->fresh()->reservation_name,$bill->adjustmentNotes()->count(),$fixtureSendCount()],'Payment keeps the remaining charge and name without a send');
$attempt->forceFill(['status'=>'failed'])->saveQuietly();
$receipt='missing';
Illuminate\Support\Facades\Event::listen(App\Events\Invoice\Paid::class,static function($e)use(&$receipt,$invoicePresenter,$user):void {
    $receipt=$invoicePresenter->invoiceOutcome($user,(int)$e->invoice->id);
});
// The credit reduces the balance without changing the issued lines. Check payment against the adjusted invoice.
checkedAttempt(['paid',0.0,$fixtureSendCount()],fn()=>App\Helpers\ExtensionHelper::addPayment($bill->id,null,$peer->amount),
    fn()=>[$bill->refresh()->status,(float)$bill->remaining,$fixtureSendCount()],'Payment settles the remaining balance without a send');
DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding::lock((int)$bill->id)->requireInitial($peer->fresh(),$peer->domain->fresh()));
$retirement->inspect($first->domain_id);
$late=DB::table('domains_obligation_alerts')->where('domain_id',$first->domain_id)->where('code','acquisition_late_money')->whereNull('resolved_at')->exists();
same(['paid','active','cancelled','rejected',true,false],[$bill->fresh()->status,$peer->domain->service->fresh()->status,$first->domain->service->fresh()->status,
    $first->fresh()->state,UnpaidAcquisitionProof::neverPaid($first->fresh()),$late],'Paying the remaining order cannot fund or reactivate the waived line');
same(null,$receipt,'A payment for the remaining charges is not a late payment for the waived order');
// Staff changed the credit note later: the record can't be read, so the closed line stays and its money is under review.
$bill->adjustmentNotes()->sole()->forceFill(['description'=>'Goodwill'])->saveQuietly();
$edited=$invoicePresenter->invoiceOutcome($user,(int)$bill->id);
same(['acquisition_cancelled_unpaid','pending',null,[$first->domain->domain]],[$edited?->kind,$edited?->money,$edited?->amount,$edited?->domains],'An unreadable shared invoice still names the closed order');
echo "Unpaid acquisition retirement case passed.\n";$nativeSuccessful=true;
