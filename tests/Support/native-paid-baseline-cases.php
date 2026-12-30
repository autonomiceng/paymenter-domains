<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/stored-waits.php';
require __DIR__.'/native-paid-cases.php';
use App\Helpers\ExtensionHelper;
use App\Models\{Credit,Invoice,Service};
use Illuminate\Support\Facades\{Artisan, DB};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\NativeActivationInformation;
// A product starts with the approved text; republishing keeps custom and deliberately cleared text.
same(NativeActivationInformation::TEXT,$product->fresh()->email_template,'Approved product information installed');
// A real mixed checkout; Credit is native and must receive its ordinary one-time contribution.
$cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName('paid-mixed-placeholder.com'));$hosting=commerceHosting();
$cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$hosting->plans()->sole()->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>[]]);commerceCheckout($user,$cart)->assertHasNoErrors();
$mixed=Domain::where('domain','paid-mixed-placeholder.com')->sole()->operations()->sole();$invoice=Invoice::findOrFail($mixed->invoice_id);
$template=new App\Models\NotificationTemplate;$template->forceFill(Database\Seeders\EmailTemplateSeeder::mapping['new_server_created']);
$mail=(new App\Mail\Mail($template,['service'=>$mixed->domain->service,'user'=>$user]))->render();
expect(str_contains($mail,'Your domain registration is in progress.')&&!str_contains($mail,'transfer')&&!str_contains($mail,'auth code'),'Native registration mail renders approved product information without transfer instructions');
expect(str_contains($mail,'href="'.e(route('services.show',$mixed->service_id)).'"'),'Native activation mail links to the service page');
foreach(['Staff-owned wording','',null]as$text){$product->fresh()->update(['email_template'=>$text]);activeFixtureRepublish($fixturePorts,$fixtureClock,$tlds[0]->id,$clock->now());same($text,$product->fresh()->email_template,'Publication preserves staff edit including blank/null');}
$host=Service::where('product_id',$hosting->id)->sole();
DB::transaction(fn()=>$invoice->items()->create(['reference_type'=>Credit::class,'reference_id'=>null,'description'=>'Account credit','price'=>'3.00','quantity'=>1]));
$early=[];Service::updating(static function($s)use(&$early,$mixed,$writer):void {if($s->id===$mixed->service_id&&$s->status==='active'){$early[]=['stored'=>Service::find($s->id)->status,'writes'=>$writer->calls];}});
// An early manual/sync job before payment can only wake the retained unpaid operation.
(new App\Jobs\Server\UnsuspendJob($mixed->domain->service))->handle();$manual($mixed);same(0,$writer->calls,'Unpaid early job cannot send');
ExtensionHelper::addPayment($invoice, null, '1.00', '0.00', 'mixed-deposit');
$balance = $invoice->fresh()->remaining;
ExtensionHelper::addProcessingPayment($invoice, null, $balance, '0.00', 'mixed-balance');
$manual($mixed);
same(['pending', 'pending', 0], [$invoice->fresh()->status, $host->fresh()->status, $writer->calls],
    'Partial payment and a processing balance cannot activate hosting or place a domain order');
ExtensionHelper::addPayment($invoice, null, $balance, '0.00', 'mixed-balance');
same('active',$host->fresh()->status,'Hosting sibling activates');expect($host->fresh()->expires_at!==null,'Hosting keeps native expiry');same('3.00',number_format((float)$user->credits()->sole()->amount,2,'.',''),'Native Credit sibling processed');
same(1,$writer->calls,'Native sync/Paid wakes send once');same('uncertain',$mixed->fresh()->state,'Owned status does not become active on payment');same(null,$mixed->domain->service->fresh()->expires_at,'Managed expiry stays null');same(null,$mixed->domain->fresh()->provider_expires_at,'No fabricated registrar expiry');
expect(count($early)>0&&$early[0]===['stored'=>'pending','writes'=>1],'Synchronous CreateJob sends before native Active save');
$count=Operation::count();$attempt=$mixed->fresh()->acquisitionAttempt()?->attempt();$nativeBeforeReplay=nativeFinancialSnapshot($mixed);
ExtensionHelper::addPayment($invoice, null, $balance, '0.00', 'mixed-balance');
commerceReject(fn () => ExtensionHelper::addFailedPayment($invoice, null, '1.00', '0.50', 'mixed-balance'));
same(['paid', 2, 'succeeded'], [$invoice->fresh()->status, $invoice->transactions()->count(),
    $invoice->transactions()->where('transaction_id', 'mixed-balance')->sole()->status->value],
    'A repeated success and a stale failure leave the two original receipts settled');
for($n=0;$n<2;$n++){event(new App\Events\Invoice\Paid($invoice->fresh()));$manual($mixed);$work->operation($mixed->id);}
same(1,$writer->calls,'Duplicate Paid/manual CreateJob never resend sealed work');same($count,Operation::count(),'No duplicate operation admission');same($attempt,$mixed->fresh()->acquisitionAttempt()?->attempt(),'Sealed evidence retained');same('3.00',number_format((float)$user->credits()->sole()->amount,2,'.',''),'Duplicate Paid wake never processes Credit again');
same($nativeBeforeReplay,nativeFinancialSnapshot($mixed),'Duplicate Paid/manual/worker replay preserves native/financial state (reminder alerts and deliveries excluded)');
// Queue/wake failure cannot interrupt unrelated native siblings.
$wakeFailure=$new(placeholderComFixtureName('paid-wake-failure-placeholder.com'),paid:false);
$wakeInvoice=Invoice::find($wakeFailure->invoice_id);
DB::transaction(fn()=>$wakeInvoice->items()->create(['reference_type'=>Service::class,'reference_id'=>$host->id,'description'=>'Hosting','price'=>'5.00','quantity'=>1]));
DB::transaction(fn()=>$wakeInvoice->items()->create(['reference_type'=>Credit::class,'description'=>'Account credit','price'=>'2.00','quantity'=>1]));
$dispatch=app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch::class);
app()->bind(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch::class,static fn()=>throw new RuntimeException('Synthetic unavailable queue'));
$manual($wakeFailure);$paid($wakeFailure);
same('active',$host->fresh()->status,'Hosting continues when domain wake fails');same('5.00',number_format((float)$user->credits()->sole()->amount,2,'.',''),'Credit continues when domain wake fails');
StoredWait::paidUnclaimed($wakeFailure)->check('Failed wake remains recoverable');
app()->instance(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch::class,$dispatch);

// Give cron a due hosting service from the same cart. The domain has its own renewal calendar.
config(['settings.credits_auto_use' => false]);
$host->refresh()->update(['expires_at' => now()->addDays(2)]);
$due = $host->fresh()->expires_at;
$bills = Invoice::count();
same(0, Artisan::call('app:cron-job'), 'Native cron bills due hosting');
$next = $host->invoices()->where('status', 'pending')->sole();
same($host->id, $next->items()->sole()->reference_id, 'Only hosting is on the new invoice');
same(0, Artisan::call('app:cron-job'), 'Cron can revisit a pending renewal');
ExtensionHelper::addPayment($next, null, $next->total, '0.00', 'hosting-renewal');
same(0, Artisan::call('app:cron-job'), 'Cron can revisit a paid renewal');
same([$bills + 1, $due->copy()->addMonth()->toDateString(), null, 'uncertain', 1],
    [Invoice::count(), $host->fresh()->expires_at->toDateString(), $mixed->domain->service->fresh()->expires_at,
        $mixed->fresh()->state, $writer->calls],
    'Hosting renews once and the unknown registration stays sealed');

$nativeSuccessful=true;
