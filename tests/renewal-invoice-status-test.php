<?php
// Current renewal invoice and retained cancellation history. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/reminders.php';
require_once __DIR__.'/Support/renewal-attempts.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers\RequestsRelationManager;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;

staffPanel();Auth::login($staff);
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
\Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
[$d,$oldInvoice,$old]=$make(placeholderComFixtureName('renewal-invoice-status-placeholder.com'));
$cycles=new RenewalCycles($bindings,$clock);
$cycles->retireUnpaid($old->id);
$openAlert=static fn()=>DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','renewal_unpaid')->whereNull('resolved_at')->exists();
$reminders->remind($d->id);
expect($openAlert(),'The latest cancelled renewal needs attention when nothing replaces it');
Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful()->assertSee('Unpaid renewal invoice cancelled');
$oldRow=$old->fresh()->getAttributes();$invoiceRow=$oldInvoice->fresh()->getAttributes();
$replacement=$billing->invoice($d->id,$d->service->user);
same('pending',$replacement->status,'A new renewal invoice is open for the same expiry');
$replacementOp=$d->operations()->where('invoice_id',$replacement->id)->sole();
same($old->base_expires_at->format('Y-m-d'),$replacementOp->base_expires_at->format('Y-m-d'),'Replacement is for the cancelled renewal cycle');
ObligationAlerts::record($d,'operation_review',$clock->now()->getTimestamp());
$facts=DomainDecisions::for($d->fresh());
same([\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceName((int)$replacement->id),'pending'],[$facts['Open invoice']['value'],$facts['Open invoice']['state']],'Billing names the current invoice before another reminder check');
$page=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful()->assertDontSee('Unpaid renewal invoice cancelled')->assertSee('Registrar request needs a check');
$shown=domainPage($page->html())['invoice'];same(['pending',array_filter([$facts['Open invoice']['url']])],[$shown['state'],$shown['links']],'The page links the current invoice in its state');
$reminders->remind($d->id);
expect(!$openAlert(),'An open replacement resolves the old cancelled-invoice warning');
$reminders->remind($d->id);
expect(!$openAlert(),'Repeated reminder checks do not reopen the old warning');
same($oldRow,$old->fresh()->getAttributes(),'Old request and its retirement audit stay in history');
same($invoiceRow,$oldInvoice->fresh()->getAttributes(),'Old cancelled invoice stays in history');
Livewire::actingAs($staff)->test(RequestsRelationManager::class,['ownerRecord'=>$d->fresh(),'pageClass'=>ViewDomain::class])
    ->assertSee('Search changes')->assertSee('Request #'.$old->id)->assertSee('Renewal cancelled: not paid');

// Latest payment status is read from the transaction batch.
foreach (['failed'=>true,'processing'=>false] as $paymentStatus=>$declined) {
    App\Models\InvoiceTransaction::withoutEvents(fn()=>App\Models\InvoiceTransaction::create(['invoice_id'=>$replacement->id,'amount'=>'1.00','fee'=>'0.00','status'=>$paymentStatus]));
    $domain=$d->fresh();$inputs=\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs::one($domain);
    DB::flushQueryLog();DB::enableQueryLog();
    $current=\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStates::cycle($domain,$inputs,$clock->now())['current'];
    $reads=array_filter(DB::getQueryLog(),fn($q)=>str_contains($q['query'],'invoice_transactions'));
    DB::disableQueryLog();
    same($declined,$current['declined']??false,'The newest transaction determines the decline message');
    same([],$reads,'Projecting a batched renewal does not query its transactions again');
}
// Staff read a payment on its way in the customer's words until the invoice's deadline, then that the invoice is under review. They keep their own link to it.
$open=static fn()=>DomainDecisions::for($d->fresh())['Open invoice']??null;$at=$clock->instant;
foreach([[$at,__('invoices.payment_processing')],[new DateTimeImmutable($d->provider_expires_at->format('Y-m-d').'T12:00:00Z'),\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::INVOICE['review']]] as [$clock->instant,$word]){
    same([$word,\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceUrl((int)$replacement->id)],[$open()['sub']??null,$open()['url']??null],'Staff read the invoice with a payment on its way at '.$clock->instant->format('Y-m-d'));
}
DB::table('invoice_transactions')->where('invoice_id',$replacement->id)->update(['status'=>'failed']);
same([\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::INVOICE['review'],false],[$open()['sub']??null,isset(DomainDecisions::for($d->fresh())['Next invoice'])],'Past its deadline an unpaid invoice is under review, not due');
$clock->instant=$at;

// If the replacement is itself cancelled, it becomes the latest unpaid renewal again.
$cycles->retireUnpaid($replacementOp->id);
$reminders->remind($d->id);$reminders->remind($d->id);
expect($openAlert(),'Cancelling the latest invoice restores the actionable warning');
Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful()
    ->assertSee('Unpaid renewal invoice cancelled')->assertDontSee('Unpaid: invoice #'.$replacement->id);

// A paid renewal cancelled with its payment returned is settled: Next invoice reads the History row's state, not under review.
[$returnedDomain,$returnedInvoice,$returnedOp]=$make(placeholderComFixtureName('renewal-invoice-returned-placeholder.com'));
require __DIR__.'/Support/money-receipt.php';class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
$gateway=App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Money receipt fixture','type'=>'gateway','enabled'=>true]);
$receipt=App\Models\InvoiceTransaction::withoutEvents(fn()=>App\Models\InvoiceTransaction::create(['invoice_id'=>$returnedInvoice->id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'receipt_renewal_returned']));
MoneyReceiptGateway::automatic($returnedInvoice,$receipt->transaction_id,100);
$returnedOp->refresh()->forceFill(['state'=>'rejected','safe_code'=>'refund_approved'])->saveQuietly();
MoneyFacts::adopt($returnedOp,$receipt->transaction_id);
$returnedDomain=$returnedDomain->fresh();
same(['refunded',100,0],Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::status($returnedOp->fresh()),'The whole card payment is returned');
$history=Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::summary($returnedOp->fresh())[1];
expect(str_contains($history,'$1.00'),'The return names its amount');
same($history,RenewalCycles::lateNote($returnedOp->fresh()),'History reads the completed return');
same(['status'=>'returned','note'=>$history],\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStates::cycle($returnedDomain,\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs::one($returnedDomain),$clock->now())['current']??null,'Next invoice reads the same settled return as History');
Auth::setUser($staff);same([\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceName((int)$returnedInvoice->id),\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::INVOICE['returned']],array_values(array_intersect_key(DomainDecisions::for($returnedDomain)['Open invoice']??[],['value'=>1,'sub'=>1])),'Staff keep the returned renewal invoice, as the customer does');
require __DIR__.'/Support/owner-pages.php';$inRedemption($returnedDomain);
expect(str_contains($redemptionInvoice($returnedDomain,'2027-11-25')['text']??'',$history),'Redemption keeps the returned payment and its note');
// Damaged reply evidence on the settled renewal never turns its recorded return back into a review.
sealRenewal($returnedOp,reply:RenewalReply::unknown(),at:$clock->now());
DB::table(\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema::EVIDENCE)->where(['operation_id'=>$returnedOp->id,'kind'=>'reply'])->update(['evidence'=>'returned-unreadable-fixture']);
same(['status'=>'returned','note'=>$history],\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStates::cycle($returnedDomain,\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs::one($returnedDomain),$clock->now())['current']??null,'Unreadable attempt evidence keeps the settled return');

// A card return still on its way: History names it, and the renewal invoice stays under review.
[$movingDomain,$movingInvoice,$movingOp]=$make(placeholderComFixtureName('renewal-invoice-returning-placeholder.com'));
$receipt=App\Models\InvoiceTransaction::withoutEvents(fn()=>App\Models\InvoiceTransaction::create(['invoice_id'=>$movingInvoice->id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'receipt_renewal_returning']));
MoneyReceiptGateway::automatic($movingInvoice,$receipt->transaction_id,100,'pending');
$movingOp->refresh()->forceFill(['state'=>'rejected','safe_code'=>'refund_approved'])->saveQuietly();
MoneyFacts::adopt($movingOp,$receipt->transaction_id);$movingDomain=$movingDomain->fresh();
expect(RenewalCycles::lateNote($movingOp->fresh())!==null,'History names the return on its way');
same('review',\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStates::cycle($movingDomain,\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs::one($movingDomain),$clock->now())['current']['status']??null,'A return that is not finished keeps the renewal under review');

echo "Current renewal invoice replaces the cancelled-invoice warning without changing history.\n";
$nativeSuccessful=true;
