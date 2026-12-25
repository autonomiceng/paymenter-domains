<?php
// Native paid hooks: missing listeners, scheduler recovery and unpaid worker wakes; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
ini_set('memory_limit','256M');
require_once __DIR__.'/Support/stored-waits.php';
// Counts every registrar runtime the fixture composes; the worker ports case reads it.
$compositionCalls=0;
$runtimeCompositionWitness=static function()use(&$compositionCalls):void {$compositionCalls++;};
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
