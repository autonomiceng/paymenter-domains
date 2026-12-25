<?php
// Native paid order matrix: closure, refunds, hooks, contacts, retirement, staff and worker ports; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
ini_set('memory_limit','256M');
const NATIVE_PAID_SEED_CREDIT=true;
// Counts every registrar runtime the fixture composes; the worker ports case reads it.
$compositionCalls=0;
$runtimeCompositionWitness=static function()use(&$compositionCalls):void {$compositionCalls++;};
require __DIR__.'/Support/native-paid-cases.php';
require_once __DIR__.'/Support/stored-waits.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\Audit;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\Service;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\AcquisitionPaymentReview;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\NativeActivationInformation;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Native\NativePaidHooks;
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Money\Returns\StaffRefund;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionRetirement;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
$cases = [];
$cases['closure'] = static function () use (&$clock, &$tlds, &$cart, &$user, &$native, &$gap, &$paid, &$now, &$failCredit, &$transfers, &$e, &$retirement, &$alerts, &$phone, &$staffGap, &$new, &$savedPhone, &$refunds, &$staff, &$completed, &$prepare, &$reconcile): void {
    // The original mixed checkout set native time before these closure cases.
    Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
    // A real transfer timeout commits closure before credit; failure must not hide later money.
    fixtureTestTransfers($tlds[0]->server_id);
    $cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[0],'transfer'),'paid-refund-gap-placeholder.com');commerceCheckout($user,$cart)->assertHasNoErrors();
    $gap=Domain::where('domain','paid-refund-gap-placeholder.com')->sole()->operations()->sole();$paid($gap);$clock->instant=$now->modify('+31 days');
    $failCredit=true;Credit::saving(static function()use(&$failCredit):void {if($failCredit){$failCredit=false;throw new RuntimeException('Synthetic credit interruption');}});
    app()->bind(AcquisitionRetirement::class,static fn()=>throw new RuntimeException('Synthetic lost timeout wake'));
    try{$transfers->expireMissingCode($gap->id);expect(false,'Credit failure expected');}catch(RuntimeException $e){same('Synthetic credit interruption',$e->getMessage(),'Credit interruption is after closure: '.$e->getMessage());}
    app()->instance(AcquisitionRetirement::class,$retirement);
    expect(isset($gap->fresh()->policy['native_acquisition_closure']),'Timeout snapshot survives both lost wake and credit failure');
    same('rejected',$gap->fresh()->state,'Timeout closure committed before credit');same(null,MoneyFacts::returnOf($gap->fresh()),'Credit not yet issued');same(0,$alerts($gap)->count(),'Original payment in credit gap stays quiet without any inspection');
    InvoiceTransaction::create(['invoice_id'=>$gap->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'processing']);$retirement->inspect($gap->domain_id);$retirement->inspect($gap->domain_id);expect($alerts($gap)->count()>0,'Credit failure and lost wake cannot hide late payment');$clock->instant=$now;
    // Staff refund authorization is durable before credit, even if Service is not yet Cancelled.
    $phone->update(['value'=>'']);
    $staffGap=$new(placeholderComFixtureName('paid-staff-refund-gap-placeholder.com'),paid:false,setup:false);$paid($staffGap);$failCredit=true;
    $phone->update(['value'=>$savedPhone]);
    try{$refunds->refundHeld($staff,$staffGap->id,'customer_cancelled');expect(false,'Staff credit failure expected');}catch(RuntimeException $e){same('Synthetic credit interruption',$e->getMessage(),'Staff credit interrupted after authorization');}
    same('rejected',$staffGap->fresh()->state,'Staff closure survives credit interruption');same(null,MoneyFacts::returnOf($staffGap->fresh()),'Staff credit still pending');
    $retirement->inspect($staffGap->domain_id);same(0,$alerts($staffGap)->count(),'Original authorized payment stays quiet');
    $staffGap->domain->service->fresh()->update(['status'=>'cancelled']);$staffGap->domain->service->fresh()->update(['status'=>'active']);
    $retirement->inspect($staffGap->domain_id);same(1,$alerts($staffGap)->count(),'Reactivation after authorization but before credit is visible');
    InvoiceTransaction::create(['invoice_id'=>$staffGap->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'processing']);$retirement->inspect($staffGap->domain_id);expect($alerts($staffGap)->count()>0,'Staff credit failure cannot hide late money');
    // A guarded completed cancellation retains evidence even when every wake fails until reactivation.
    require __DIR__.'/Support/reconciliation-fixture.php';
    [$completed]=$prepare(placeholderComFixtureName('paid-completed-missed-wake-placeholder.com'));same('succeeded',$reconcile->run($completed->id)->state,'Real completed holding for cancellation recovery');
    App\Models\ServiceCancellation::create(['service_id'=>$completed->service_id,'type'=>'end_of_period','reason'=>'Stop future renewal']);
    app()->bind(AcquisitionRetirement::class,static fn()=>throw new RuntimeException('Synthetic lost cancellation wake'));
    $completed->domain->service->fresh()->update(['status'=>'cancelled']);
    expect(isset($completed->fresh()->policy['native_acquisition_closure']),'Guarded cancellation retains immutable evidence before callback');
    $completed->domain->service->fresh()->update(['status'=>'active']);
    app()->instance(AcquisitionRetirement::class,$retirement);$retirement->inspect($completed->domain_id);same(1,$alerts($completed)->count(),'Sweep recovers reactivation after missed cancellation wake');
    $clock->instant=$now;
};
$cases['refunds'] = static function () use (&$failed, &$new, &$preflight, &$paid, &$staff, &$delayedCreate, &$delayedUnsuspend, &$staleCreate, &$refunds, &$clock, &$creditBefore, &$user, &$retirement, &$alerts, &$credit, &$before, &$writer, &$manual, &$work, &$versions, &$activeOnly, &$declined, &$unsent, &$bill, &$posts, &$committed, &$op, &$method, &$path, &$data, &$intent, &$sent, &$id, &$capture, &$gateway, &$amount, &$body, &$time, &$signature, &$request, &$payment, &$actor, &$key, &$q, &$submit, &$allocations, &$reserved, &$audit, &$decision, &$hosting, &$plan, &$cart, &$product, &$held, &$host, &$act, &$action, &$ticket, &$quote, &$lines, &$refunded, &$closing, &$after): void {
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

    // The configured gateway takes the outer user scope. A real capture and posting use only synthetic HTTP.
    $unsent=$new(placeholderComFixtureName('staff-card-native-placeholder.com'),paid:false);
    $bill=Invoice::findOrFail($unsent->invoice_id);
    require __DIR__.'/Support/ae-pair.php';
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
};
$cases['hooks'] = static function () use (&$lost, &$new, &$queue, &$paid, &$jobClass, &$work, &$job, &$sent, &$writer, &$waiting, &$clock, &$transfer, &$now, &$manual, &$missing, &$before, &$savingEvent, &$saving, &$money, &$operation, &$notice, &$staff, &$paymentEvents, &$row, &$check, &$setup, &$listener): void {
    // Lost Paid listener: native siblings continue; fair scheduler recovers only retained work.
    Event::forget(App\Events\Invoice\Paid::class);expect(str_contains(NativePaidHooks::notices()['Start after payment'],'Paused'),'Missing exact Paid listener is visible');
    $lost=$new(placeholderComFixtureName('paid-lost-event-placeholder.com'),paid:false);$queue=Queue::getFacadeRoot();Queue::fake();$paid($lost);StoredWait::paidUnclaimed($lost)->check('Missing event leaves recoverable operation');
    $jobClass=Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class;
    Queue::assertNotPushed($jobClass);$work->tick();$job=Queue::pushed($jobClass,fn($job)=>$job->operationId===$lost->id)->sole();Queue::swap($queue);
    $sent=$writer->calls;$job->handle($work);$job->handle($work);same([$sent+1,'uncertain'],[$writer->calls,$lost->fresh()->state],'Scheduler recovers lost Paid wake; repeated delivery sends once');
    $waiting=$new(placeholderComFixtureName('paid-after-unpaid-scan-placeholder.com'),paid:false);Queue::fake();$clock->instant=$clock->now()->modify('+61 seconds');$work->tick();Queue::fake();$paid($waiting);
    Queue::assertNotPushed($jobClass);$clock->instant=$clock->now()->modify('+61 seconds');$work->tick();expect(Queue::pushed($jobClass,fn($job)=>$job->operationId===$waiting->id)->isNotEmpty(),'The sweep finds newly paid debt even after an unpaid scan');Queue::swap($queue);
    Event::listen(App\Events\Invoice\Paid::class,[NativePaidHooks::class,'paid']);
    // Multi-day transfer reconciliation cannot turn into a second acquisition send.
    $transfer=$new(placeholderComFixtureName('paid-long-transfer-placeholder.com'),paid:false,action:'transfer');$paid($transfer);expect(in_array($transfer->fresh()->state,['pending','uncertain'],true),'Transfer entered processing on first sync job: '.$transfer->fresh()->state.' / '.$transfer->fresh()->safe_code);$sent=$writer->calls;
    $clock->instant=$now->modify('+4 days');$work->operation($transfer->id);$manual($transfer);
    same('Available',NativePaidHooks::notices()['Start after payment'],'Paid listener restored before direct dispatch');
    $queue=Queue::getFacadeRoot();Queue::fake();
    try{
        // A replayed Paid event respects transfer pacing, and the wake lands once the next read is due.
        event(new App\Events\Invoice\Paid(Invoice::find($transfer->invoice_id)));
        Queue::assertNotPushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class);
        $clock->instant=(new DateTimeImmutable('@'.$transfer->fresh()->policy['reconciliation']['next_at']))->setTimezone($clock->now()->getTimezone());
        event(new App\Events\Invoice\Paid(Invoice::find($transfer->invoice_id)));
        Queue::assertPushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,static fn($job)=>$job->operationId===(int)$transfer->id);
    }finally{Queue::swap($queue);}
    same($sent,$writer->calls,'Days-long transfer reads retained attempt only');expect(in_array($transfer->fresh()->state,['pending','uncertain'],true),'Transfer remains processing until positive registry evidence');
    // Remove only saving. Keep the real callbacks for restoration, including the expiry guard.
    $clock->instant=$now;$missing=$new(placeholderComFixtureName('paid-no-service-hook-placeholder.com'),paid:false);
    $queue=Queue::getFacadeRoot();Queue::fake();$before=$writer->calls;$paid($missing);Queue::swap($queue);
    $savingEvent='eloquent.saving: '.Service::class;$saving=Event::getRawListeners()[$savingEvent];Event::forget($savingEvent);
    same(['Service saving model event'],NativePaidHooks::serviceMissing(),'Only saving is missing');
    $money=nativeFinancialSnapshot($missing);$operation=$missing->fresh()->getRawOriginal();
    $manual($missing);$work->operation($missing->id);
    same($before,$writer->calls,'Missing Service hooks pause acquisition send');
    StoredWait::paidUnclaimed($missing)->check('Missing hooks preserve unsent work without a permanent hold');
    same('paid',Invoice::findOrFail($missing->invoice_id)->status,'Native payment remains paid');
    same($money,nativeFinancialSnapshot($missing),'Deferred paid work preserves native and financial state');
    same($operation,$missing->fresh()->getRawOriginal(),'Deferred work preserves operation bytes');
    $notice='Required Service listeners are missing in this process: Service saving model event. New registrations and transfers that run here wait until a healthy process picks them up.';
    same($notice,NativePaidHooks::notices()['Paymenter payment events'],'Payment events notice describes current process');
    Illuminate\Support\Facades\Auth::login($staff);
    expect(!isset(Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($missing->domain)['Paymenter payment events']),'Process notice lives with registrar setup, not on each domain');
    $paymentEvents=array_values(array_filter(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::system()['failing'],fn(array $row)=>$row['label']==='Payment events'));
    expect(count($paymentEvents)===1&&$paymentEvents[0]['tone']==='danger'&&is_string($paymentEvents[0]['cause'])&&$paymentEvents[0]['cause']!=='','Missing service listeners fail the Payment events system check with a fix');
    $check=$paymentEvents[0]['cause'];
    $setup=Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$missing->server_id])->assertSeeInOrder(['System checks','Payment events',$check])->assertSeeInOrder(['System checks','Payment events',\Paymenter\Extensions\Servers\Domains\Presentation\State::Failed->label()]);
    same(1,substr_count(html_entity_decode($setup->html(),ENT_QUOTES),$check),'Registrar account System checks show the fact once');
    Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$missing->domain_id])->assertDontSee($notice);
    foreach($saving as$listener){Event::listen($savingEvent,$listener);}
    same([],NativePaidHooks::serviceMissing(),'Real saving guards restored');
    same('Available',NativePaidHooks::notices()['Paymenter payment events'],'Healthy payment events notice clears');
    expect(!isset(Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($missing->domain)['Paymenter payment events']),'Healthy domain fact clears');
    Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$missing->server_id])->assertDontSee($check);
    Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$missing->domain_id])->assertDontSee($notice);
    $manual($missing);$work->operation($missing->id);
    same($before+1,$writer->calls,'Actual saving guards allow one recovered send: '.$missing->fresh()->state.' / '.$missing->fresh()->safe_code);
};
$cases['contacts'] = static function () use (&$phone, &$user, &$savedPhone, &$late, &$new, &$before, &$writer, &$paid, &$nativeBeforeReplay, &$heldBeforeReplay, &$manual): void {
    // Missing account contacts keep native callbacks from automatically readmitting the hold.
    $phone=$user->properties()->where('key','phone')->sole();$savedPhone=$phone->value;$phone->update(['value'=>'']);
    $late=$new(placeholderComFixtureName('paid-late-contact-placeholder.com'),paid:false,setup:false);$before=$writer->calls;$paid($late);
    same($before,$writer->calls,'Incomplete contacts never send');same('held',$late->fresh()->state,'Contact setup holds');
    $nativeBeforeReplay=nativeFinancialSnapshot($late);$heldBeforeReplay=$late->fresh()->getRawOriginal();
    $manual($late);event(new App\Events\Invoice\Paid(Invoice::find($late->invoice_id)));same('held',$late->fresh()->state,'Native wake never readmits contact hold');
    same($heldBeforeReplay,$late->fresh()->getRawOriginal(),'Native contact-hold replay preserves operation bytes');
    same($nativeBeforeReplay,nativeFinancialSnapshot($late),'Native contact-hold replay preserves native/financial state (reminder alerts and deliveries excluded)');
    $phone->update(['value'=>$savedPhone]);ContactRecovery::replace($user,$late->id,'Owner supplied late contacts');$manual($late);same($before+1,$writer->calls,'Audited contact recovery permits one send');
};
$cases['retirement'] = static function () use (&$retired, &$new, &$retirement, &$cart, &$user, &$product, &$replacement, &$manual, &$refunds, &$alerts, &$cancelled, &$before, &$writer, &$paid, &$work, &$state, &$quiet): void {
    // A proven unpaid retirement releases its name; late money and native Active never reclaim it.
    $retired=$new(placeholderComFixtureName('paid-retired-placeholder.com'),paid:false);DB::transaction(fn()=>Invoice::findOrFail($retired->invoice_id)->update(['status'=>'cancelled']));Service::findOrFail($retired->service_id)->update(['status'=>'cancelled']);$retirement->inspect($retired->domain_id);
    same(UnpaidAcquisitionProof::CODE,$retired->fresh()->safe_code,'Use existing unpaid proof');$cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName('paid-retired-placeholder.com'));commerceCheckout($user,$cart)->assertHasNoErrors();$replacement=Domain::where('reservation_name','paid-retired-placeholder.com')->sole()->operations()->sole();App\Helpers\ExtensionHelper::addPayment($retired->invoice_id,null,$retired->amount,'0.00');$manual($retired);$refunds->creditRetired(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$retired->server_id)->sole());
    same(null,$retired->domain->fresh()->reservation_name,'Released name stays released');same('paid-retired-placeholder.com',$replacement->domain->fresh()->reservation_name,'New owner reservation retained');expect(count(MoneyFacts::lateReturns($retired->fresh()))===1&&$alerts($retired)->count()===0,'Retired late payment is durable review');
    // Cancelled partial-money acquisition cannot retire; retained cancellation intent survives Active.
    $cancelled=$new(placeholderComFixtureName('paid-cancelled-partial-placeholder.com'),paid:false);
    $cancelled->domain->service->update(['status'=>'cancelled']);InvoiceTransaction::create(['invoice_id'=>$cancelled->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'processing']);DB::table('invoices')->where('id',$cancelled->invoice_id)->update(['status'=>'cancelled']);$retirement->inspect($cancelled->domain_id);$before=$writer->calls;$paid($cancelled);$manual($cancelled);$work->operation($cancelled->id);
    same($before,$writer->calls,'Cancelled acquisition re-payment cannot spend');
    expect($alerts($cancelled)->count()>=1,'Cancelled acquisition money remains visible after native reactivation');same('paid-cancelled-partial-placeholder.com',$cancelled->domain->fresh()->reservation_name,'Uncertain cancellation keeps reservation');
    // Completed holdings and rejected-but-not-refunded orders are not closed acquisitions.
    foreach(['succeeded','rejected']as$state){
        $quiet=$new(placeholderComFixtureName('paid-quiet-'.$state.'-placeholder.com'));
        DB::table('domains_operations')->where('id',$quiet->id)->update(['state'=>$state]);
        DB::table('domains_domains')->where('id',$quiet->domain_id)->update(['status'=>$state==='succeeded'?'active':'registration_rejected']);
        DB::table('services')->where('id',$quiet->service_id)->update(['status'=>$state==='succeeded'?'cancelled':'active']);
        $retirement->inspect($quiet->domain_id);same(0,$alerts($quiet)->count(),'Ordinary completed cancellation or refund gap stays quiet');
        if($state==='succeeded'){$quiet->domain->service->fresh()->update(['status'=>'active']);same(1,$alerts($quiet)->count(),'Cancelled completed holding reactivation is reviewed');}
    }
};
$cases['staff'] = static function () use (&$cart, &$user, &$product, &$hosting, &$mixed, &$paid, &$failed, &$new, &$preflight, &$refunds, &$staff, &$retired, &$retirement, &$late, &$invoiceUrl, &$viewOnly): void {
    // Arrange the three visible states through native payment and closure paths.
    $cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName('paid-mixed-placeholder.com'));$hosting=commerceHosting();
    $cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$hosting->plans()->sole()->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>[]]);commerceCheckout($user,$cart)->assertHasNoErrors();
    $mixed=Domain::where('domain','paid-mixed-placeholder.com')->sole()->operations()->sole();
    DB::transaction(fn()=>Invoice::findOrFail($mixed->invoice_id)->items()->create(['reference_type'=>Credit::class,'reference_id'=>null,'description'=>'Account credit','price'=>'3.00','quantity'=>1]));$paid($mixed);
    $failed=$new(placeholderComFixtureName('paid-failed-placeholder.com'),paid:false);$preflight->supported=false;$paid($failed);$preflight->supported=true;
    $refunds->refundHeld($staff,$failed->id,'customer_cancelled');
    DB::table('invoices')->where('id',$failed->invoice_id)->update(['status'=>'pending']);$paid($failed);
    $retired=$new(placeholderComFixtureName('paid-retired-placeholder.com'),paid:false);
    DB::table('invoices')->where('id',$retired->invoice_id)->update(['status'=>'cancelled']);DB::table('services')->where('id',$retired->service_id)->update(['status'=>'cancelled']);$retirement->inspect($retired->domain_id);$paid($retired);
    // Actual staff queue and detail surfaces, including invoice permission narrowing.
    $late=Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains::class)->filterTable('status',['failed','cancelled']);
    $late->set('tableDeferredFilters',$late->get('tableFilters'))->call('applyTableFilters')->assertCanSeeTableRecords([$failed->domain,$retired->domain]);
    // The mixed order keeps its own step (registrar result not confirmed), not the late money one.
    same('Registrar has not confirmed the result. Check request #'.$mixed->id.'.',Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::status($mixed->domain->fresh())['step'],'Mixed order keeps its own next step');
    same('Payment activity after the order closed. Check the invoice.',Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::status($failed->domain->fresh())['step'],'Late payment shows its next step');
    $invoiceUrl=App\Admin\Resources\InvoiceResource::getUrl('edit',['record'=>$failed->invoice_id]);
    // The page head says the notice in place of the short step, with its invoice link.
    Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$failed->domain_id])->assertSee('Payment activity after the order closed. Check the invoice and payments before contacting the customer.')->assertSee('Open invoice')->assertSeeHtml('href="'.e($invoiceUrl).'"');
    $viewOnly=staffUser(['admin.domains.view']);Livewire\Livewire::actingAs($viewOnly)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$failed->domain_id])->assertSee('Payment activity after the order closed.')->assertDontSee('Open invoice')->assertDontSeeHtml('href="'.e($invoiceUrl).'"');
};
$cases['worker ports'] = static function () use (&$new, &$compositionCalls, &$writer, &$work): void {
    // A delivered wake on an unpaid order can stop before building a runtime.
    $probe=$new(placeholderComFixtureName('paid-worker-ports-placeholder.com'),paid:false);
    $compositionCalls=0;$before=$writer->calls;
    $work->operation((int)$probe->id);
    same(0,$compositionCalls,'An unpaid worker wake builds no registrar runtime');
    same($before,$writer->calls,'An unpaid worker wake makes no acquisition send');
    StoredWait::unpaid($probe,'pending')->check('Unpaid worker wake preserves the retained order');
};
nativeFixtureCases($cases, compact('clock', 'user'));
$nativeSuccessful = true;
