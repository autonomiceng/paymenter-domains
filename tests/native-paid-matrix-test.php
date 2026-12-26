<?php
// Native paid order matrix: closure, contacts, retirement and staff; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
ini_set('memory_limit','256M');
const NATIVE_PAID_SEED_CREDIT=true;
require __DIR__.'/Support/native-paid-cases.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\AcquisitionPaymentReview;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\NativeActivationInformation;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Native\NativePaidHooks;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionRetirement;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery;
$cases = [];
$cases['closure'] = static function () use (&$clock, &$tlds, &$cart, &$user, &$native, &$gap, &$paid, &$now, &$failCredit, &$transfers, &$e, &$retirement, &$alerts, &$phone, &$staffGap, &$new, &$savedPhone, &$refunds, &$staff, &$completed, &$prepare, &$reconcile, &$reuseOperationCatalogue, &$observation, &$wire, &$state, &$env, &$command, &$parameters, &$uid, &$token, &$timeoutMs, &$s, &$hook, &$expiry, &$item, &$data, &$ns, &$registry, &$verify, &$c, &$binding, &$fixtureEnding, &$readBindings, &$claims, &$caps, &$ports, &$fundedRegistration, &$restoredRegistration, &$name, &$mode, &$nameservers, &$refreshCatalogue, &$preflight, &$fixtureTimer, &$op, &$claimed, &$domain, &$ctx, &$sealed, &$result, &$freshOperation, &$installedFixture, &$fixtureActivation, &$fixtureEnvironment, &$activeCommerceFixture, &$fixtureRegistrars, &$fixtureNameSiloLocal, &$useFundedRegistration, &$transferCheck, &$eligibility, &$bindings, &$offers, &$admission, &$invoiceBinding, &$restoredOperation, &$key, &$value, &$product, &$installed, &$setup, &$action, &$term, &$code, &$fixtureSendCount, &$runtime, &$previous, &$legacyContacts, &$checkout, &$sends, &$complimentary, &$pay, &$request, &$submit, &$nativeMoney, &$rows, &$table, &$row, &$calls, &$during, &$fail, &$supported, &$ageSeconds, &$premium, &$freshSeconds, &$cost, &$context, &$writer, &$blockedUntil, &$disabled, &$reservations, &$ready, &$engine, &$last, &$consume, &$wrongBinding, &$disposition, &$saved, &$answer, &$assertNoSend, &$before, &$fixtureOffers, &$body, &$account, &$q, &$rev, &$transfer, &$storefront, &$fixture, &$server, &$b, &$costs, &$identity, &$credentials, &$tld, &$prices, &$retained, &$terms, &$price, &$intent, &$covered, &$kind, &$invoice, &$reason, &$invoiceStatus, &$wait, &$label, &$total, &$settled, &$policy, &$paidAt, &$utc, &$at, &$audit, &$old, &$net, &$amount, &$expected, &$observed, &$actual, &$operationId, &$query, &$steps, &$operation, &$cookies, &$cookiePath, &$queued, &$componentStack, &$established, &$payment, &$page, &$required, &$params, &$beforeOrderId, &$legacy, &$contact, &$plan, &$owner, &$status, &$hosting, &$service, &$site, &$example, &$parsed, &$eligible, &$activation, &$environment, &$ending, &$active, &$authorize, &$registrars, &$nameSiloLocal, &$identities, &$standard, &$snapshot, &$catalogue, &$runtimePorts, &$reads, &$verifier, &$factory, &$driver, &$review, &$role, &$actor, &$class, &$n, &$a, &$first, &$changes, &$call, &$caller, &$until, &$t, &$p, &$reset, &$template, &$r, &$producer, &$after, &$due, &$accounts, &$limit, &$out, &$operationSnapshot, &$prefix, &$seeded, &$path, &$baseline, &$connection, &$pdo, &$sql, &$objects, &$object, &$models, &$model, &$restores, &$consumed, &$schema, &$fallbacks, &$selection, &$register, &$target, &$revision, &$actions, &$port, &$stops, &$raw, &$f, &$endings, &$known, &$facts, &$rates, &$rate, &$beforeRead, &$reconciliationReferences, &$transferable, &$readClaims, &$capabilities, &$response, &$method, &$milliseconds, &$read, &$attempt, &$instant, &$start, &$count, &$begin, &$end, &$doc, &$list, &$fields, &$ids, &$date, &$id, &$payload, &$root, &$fragment, &$bill, &$years, &$placed): void {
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
nativeFixtureCases($cases, compact('clock', 'user'));
$nativeSuccessful = true;
