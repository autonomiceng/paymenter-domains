<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Renewal completion: grace acknowledgement, outage recovery and actual cost, then claim safety and the staff answer.
// Each case starts from the same renewal fixture.
require __DIR__.'/Support/renewal-execution.php';
require_once __DIR__.'/Support/attempt-phase.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLateRenewal;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRefused;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalRequest;
$cases = [];
$cases['completion'] = static function () use ($makeRenewal, $clock, $cycles, $product, $renewBindings, $guard, $user, $compose, $state, $authority, $billing): void {
// Enom d1392a8 grace and covered renewal observation; MIT, Copyright (c) 2026 Autonomic Engineering.
// Grace requires the current account opt-in and a paid native late quote, not the old constructor flag.
[$old,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-grace-placeholder.com'),false);
$clock->instant=new DateTimeImmutable('2027-10-18T12:00:01Z');
$cycles->expireUnpaid($d->id);
same('renewal_cancelled_unpaid',$old->fresh()->safe_code,'Unpaid ordinary debt closes before the late quote');
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
$deployment=[];foreach(['domains.enom_identity.environment','domains.enom_test_sends_per_day','domains.enom_test_sends_per_minute'] as $key){$deployment[$key]=config($key);}
config(['domains.enom_identity.environment'=>'test','domains.enom_test_sends_per_day'=>10000,'domains.enom_test_sends_per_minute'=>10000]);
$server=$product->server;
fixtureRules($server, ['late_renewal'=>true]);
Cache::flush();$invoice=(new DomainBilling($renewBindings,$guard,$clock,catalogue: $GLOBALS['caps']??null))->invoice($d->id,$user,1);
$op=Paymenter\Extensions\Servers\Domains\Models\Operation::where('invoice_id',$invoice->id)->sole();
\App\Helpers\ExtensionHelper::addPayment($invoice,null,$op->amount);Cache::flush();[$engine,$writer,$completion]=$compose($b);
$writes=$state->writes;$state->fail=ReadCommand::Expired;
same('queued',$engine->run($op->id,$writer)->state,'Grace expiry read outage stays retryable');
same('renewal_reads_unavailable',$op->fresh()->safe_code,'Grace expiry outage retains its typed read reason');
same($writes,$state->writes,'Grace expiry outage sends nothing');
$state->fail=null;Cache::flush();
same('pending',$engine->run($op->id,$writer)->state,'Accepted grace shape retains the original nested order');
same($writes+1,$state->writes,'Grace expiry read recovery sends the paid late obligation once');
same(['UpdateExpiredDomains',['DomainName'=>$d->domain,'NumYears'=>1,'UseCreditCard'=>'no']],$state->lastWrite,'Explicit one-year grace account-balance command');
same('9002',$op->fresh()->provider_order_id,'Grace original order retained without inventing completion');
$state->expiry='2028-10-18'; $state->charge='8.00';
same('succeeded',$completion->run($op->id)->state,'Grace completes only with unique actual charge and matching full-term expiry');
config($deployment);
[$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-local-clock-placeholder.com')); [$engine,$writer,$completion]=$compose($b);
$engine->run($op->id,$writer); $state->expiry='2028-10-18'; $state->charge='8.00'; $state->billTime='6:02:00 AM';
$completed=$completion->run($op->id);
same('succeeded',$completed->state,'Captured renewal uses the same provider-local window');
expect(\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority::completed($completed,$d->fresh(),$b),'Renewal local proof remains usable for the next cycle');
// Both historical acquisition and current renewal settlement must survive independently.
$artisan = (require __DIR__.'/Support/demo-console.php')();
$priorEnvironment=config('domains.enom_identity.environment');
config(['domains.enom_identity.environment'=>'test']);
$receipt=static function()use($artisan,$d):array{
    same(0,$artisan->call('domains:test-purchase',['name'=>$d->domain,'user'=>(int)$d->user_id]),'Read retained purchase');
    return json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR);
};
$registration=$d->operations()->where('action','register')->sole();
same((int)$registration->invoice_id,$receipt()['proof']['invoice_id'],'A later renewal does not replace historical purchase payment');
$db=\Illuminate\Support\Facades\DB::class;
$schema=\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema::class;
foreach ([$registration->acquisitionAttempt()->facts->token->attemptId,
    \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($completed)->attempt()->token->attemptId] as $attemptId) {
    $db::beginTransaction();
    try {
        same(1,$db::table($schema::EVIDENCE)->where('attempt_id',$attemptId)->where('kind','settlement')->delete(),'Original settlement is retained');
        same(null,$receipt()['proof'],'A purchase requires both the initial and current expiry settlement');
    } finally { $db::rollBack(); }
}
config(['domains.enom_identity.environment'=>$priorEnvironment]);
[$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-transient-placeholder.com')); [$engine,$writer,$completion]=$compose($b);
same('pending',$engine->run($op->id,$writer)->state,'Original transient cycle sent');
$state->fail=ReadCommand::Info;
for($i=0;$i<6;$i++){ $completion->run($op->id); $clock->instant=$clock->now()->modify('+10 minutes'); }
same(\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation::POLL_LIMIT,$op->fresh()->policy['renewal_polls']??0,'Failed reads count toward the limit and checks stop there');
$op->fresh()->update(['policy'=>[...$op->fresh()->policy,'renewal_polls'=>0]]); \Illuminate\Support\Facades\Cache::flush();
$state->fail=null; $state->expiry='2028-10-18'; $state->charge='8.00';
same('succeeded',$completion->run($op->id)->state,'Valid original evidence completes after transient outage');
[$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-lower-actual-placeholder.com')); [$engine,$writer,$completion]=$compose($b);
$engine->run($op->id,$writer); $state->expiry='2028-10-18'; $state->charge='7.99';
same('succeeded',$completion->run($op->id)->state,'Incurred lower actual charge retained');
try { $authority->capture(new RenewalRequest($d->id,1,2,'2028-10-18','456')); throw new RuntimeException('Changed actual cost incorrectly reused'); }
catch(RenewalRefused $e){ same(RenewalCode::Cost,$e->reason,'Lower actual conservatively refuses future cost authority'); }
$clock->instant=new DateTimeImmutable('2028-09-27T12:00:00Z');
$count=App\Models\Invoice::count(); commerceReject(fn()=>$billing->invoice($d->id,$user)); same($count,App\Models\Invoice::count(),'Changed actual cost refuses new debt before native writes');
echo "Grace acknowledgement, outage recovery and actual-cost retention passed\n";
};
$cases['claims'] = static function () use ($makeRenewal, $compose, $state, $clock, $renewBindings): void {
// Enom d1392a8 grace and covered renewal observation; MIT, Copyright (c) 2026 Autonomic Engineering.
// Native funding, claim ownership and original support answers require the shared financial fixture.
[$op,$d,$b,$bill]=$makeRenewal(placeholderComFixtureName('renew-prewire-placeholder.com')); [$engine,$writer]=$compose($b); $writes=$state->writes;
$cancel=AttemptPhase::arm($op->id,\Paymenter\Extensions\Servers\Domains\Operations\Authority\StepKey::renew(),'seal',static function()use($bill):void{
    Illuminate\Support\Facades\DB::table('invoices')->where('id',$bill->id)->update(['status'=>'cancelled']);
});
same('held',$engine->run($op->id,$writer)->state,'Changed sealed authority retains positive prewire refusal');
same(get_object_vars($cancel->fired('Invoice cancelled after the seal')),get_object_vars(renewalAttempt($op)->attempt()->token),'The refusal is on the attempt whose seal saw the invoice cancelled');
same($writes,$state->writes,'Known prewire refusal never enters exchange'); same('definitely_unsent',renewalAttempt($op)->sendState()->value,'Typed definitely-unsent evidence retained');
$engine->run($op->id,$writer); same($writes,$state->writes,'Sealed prewire refusal cannot replay');
[$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-postsend-cancel-placeholder.com')); [$engine,$writer,$completion]=$compose($b); $engine->run($op->id,$writer);
App\Models\ServiceCancellation::create(['service_id'=>$d->service_id,'type'=>'end_of_period','reason'=>'Synthetic']);
$state->expiry='2028-10-18'; $state->charge='8.00'; same('succeeded',$completion->run($op->id)->state,'Future-only cancellation does not strand original paid reconciliation');
same('2028-10-18',$d->fresh()->provider_expires_at->format('Y-m-d'),'Original registrar proof advances owned expiry');same('active',$d->service->fresh()->status,'Registrar reconciliation preserves native paid status');
// An old lost renewal reply can use an audited support order, followed by exact independent readback.
[$op,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-support-answer-placeholder.com'));[$engine,$writer,$completion]=$compose($b);
$warnings = [];
app('events')->listen(Illuminate\Log\Events\MessageLogged::class, static function ($event) use (&$warnings): void {
    if ($event->message === 'Domains renewal reply not recorded.') { $warnings[] = [$event->level, $event->context]; }
});
$state->lost=true;$writes=$state->writes;same('uncertain',$engine->run($op->id,$writer)->state,'Missing reply remains uncertain');$attempt=\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($op->fresh())->identity();
expect(\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($op->fresh())->sendFailure()===null, 'Unclassified failure retains no invented reason');
same([['warning', ['operation_id' => $op->id, 'attempt_id' => renewalAttempt($op->fresh())->attempt()->token->attemptId, 'registrar' => $op->registrar_key, 'exception_class' => RuntimeException::class]]], $warnings, 'Unclassified failure logs its identity and type without the exception message');
$clock->instant=$clock->now()->modify('+25 hours');$state->lost=false;$state->expiry='2028-10-18';$state->charge='8.00';
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$renewBindings);
// Enom reads the domain on a lost reply before staff record its answer. The read alone cannot complete the renewal.
same('uncertain',$completion->run($op->id)->state,'A read without the answer keeps the renewal uncertain');
$staff=commerceUser();$role=\App\Models\Role::create(['name'=>'Renewal support answer','permissions'=>['admin.domains.view','admin.domains.manage-policy','admin.domains.settings.enom_answer']]);$staff->update(['role_id'=>$role->id]);
$reviewClass=\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::class;
$review=new $reviewClass($staff->id,$op->server_id,null,'enom_answer',$reviewClass::ticket($staff->id,$op->server_id,null,'enom_answer',$reviewClass::stamp($op->server_id,null)),'Record exact synthetic renewal answer');
(new \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites($renewBindings))->run($review,['operation_id'=>$op->id,
    'attempt_hash'=>\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::identity($op->fresh()),'outcome'=>'accepted','order_reference'=>'9002','case_reference'=>'synthetic-renewal-case','evidence'=>'Exact account and sealed renewal attempt were processed as order 9002.','confirmed'=>true],$clock->now());
same('succeeded',$completion->run($op->id)->state,'Supported renewal settles only through exact charge and expiry proof');
same($attempt,\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($op->fresh())->identity(),'Original sealed renewal evidence remains unchanged');
expect(\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority::completed($op->fresh(),$d->fresh(),$b),'Staff-supported renewal proof anchors the next cycle');
same($writes+1,$state->writes,'Support answer and reconciliation never send another renewal');
echo "Renewal claim safety and staff answer passed\n";
};
nativeFixtureCases($cases, compact('clock', 'state', 'renewBindings'));
echo "Renewal completion, its claims and the staff answer passed.\n"; $nativeSuccessful = true;
