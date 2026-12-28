<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real native funding, automatic readmission, seal and reconciliation must compose across a long unsent hold.
require_once __DIR__.'/bootstrap.php';
$transferEnvironment=Paymenter\Extensions\Servers\Domains\Data\Environment::Test;
require __DIR__.'/Support/transfer-completion-enom-fixture.php';
use Illuminate\Support\Facades\{Cache,DB,Mail,Queue};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{RuntimeComposition, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDispatch, RuntimeSchema, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, AccountReadBudget, HistoryAcceptances, WriteFeatures,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\{ReminderSchema};
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
RuntimeSchema::install();ReminderSchema::install();Queue::fake();
app()->instance(AccountBindings::class,$freshBindings);app()->instance(Clock::class,$clock);app()->instance(OperationClaims::class,$claims);app()->instance(TransferInputs::class,$inputs);
$advance=static function(int $seconds)use($clock):void {
    $clock->instant=$clock->now()->modify('+'.$seconds.' seconds');Cache::flush();
    Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
};
$op=$newTransfer(placeholderComFixtureName('long-balance-wait-placeholder.com'));$makeTransfer();
$offline=static fn()=>throw new LogicException('No unrelated send allowed');
$composition=RuntimeComposition::make($binding,$freshBindings,$clock,new WriteFeatures(transfer:true),$accepted,new RenewalAcceptance($binding),
    new TransferPrecheck($rdap),new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Registration($binding,$offline),$protocol,$offline,
    new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($binding,$offline),profiles:$profiles);
// Existing fixture preflight reads are synthetic; reconciliation uses the real Enom driver/parser.
$composition['reconciliation']=$reconcile;
$cataloguePorts=$ports;$ports=new RuntimePorts;$ports->register($binding->fingerprint,fn()=>$composition);
app()->instance(RuntimeDispatch::class,new RuntimeDispatch($clock));$runtime=new RuntimeWork($clock,$ports);
$state->funds='1.00';$runtime->operation($op->id);$held=$op->fresh();
same(['held','registrar_balance_insufficient','absent'],[$held->state,$held->safe_code,($held->acquisitionAttempt()?->attempt() ?? [])['seal']],'Shortfall retains a definitely-unsent transfer');
$claim=[$held->acquisitionStart()->getTimestamp(),($held->acquisitionAttempt()?->attempt() ?? [])['claim_key'],$held->acquisitionAttempt()->claimFunding()];
// Acquisitions now close after three days: exercise automatic recovery inside that window.
$advance(2*86400);
// A balance-only retry still requires current registrar support before its claim.
activeCommerceFacts($clock->now(),$clock->now()->modify('+1 day'),$cataloguePorts);
$runtime->operation($op->id);
same(['held',[]],[$op->fresh()->state,$state->calls],'Two days without registrar funds cannot send');
$state->funds='100.00';$advance(1800);
// Independent provider support is refreshed while the paid transfer waits for funds.
activeCommerceFacts($clock->now(),$clock->now()->modify('+1 day'),$cataloguePorts);
$runtime->operation($op->id);$sent=$op->fresh();
same('sealed',($sent->acquisitionAttempt()?->attempt() ?? [])['seal'],'Restored funds seal the original claim automatically: '.$sent->safe_code);
same(['TP_CreateOrder'],$state->calls,'Restored funds submit exactly one transfer');
$window=TransferPolling::start($sent);$deadline=TransferPolling::deadline($sent);
HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,9*86400,'enom_transfer_v1'));
$observe->name=$sent->domain->domain;$observe->fault='pending';$observe->charge=$sent->acquisitionAttempt()?->authorizedCost()['amount'];
$observe->billDate=(new DateTimeImmutable(($sent->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']))->setTimezone(new DateTimeZone('America/Denver'))->format('m/d/Y g:i:s A');
// A zero-wire first refusal must use the send window for both deadline and alert freshness.
$budget=new AccountReadBudget($clock);
for($i=0;$i<AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT;$i++){$token=$budget->acquire($binding,RequestOrigin::Background);$budget->release($binding,RequestOrigin::Background,$token);}
$runtime->operation($op->id);$deferred=$op->fresh();
same([],$observe->calls,'First status check yields before any provider read');
$d=$deferred->domain->fresh();$firstAlerts=ObligationAlerts::retained(['domain'=>$d,'operations'=>$d->operations()->get()],$clock->now()->getTimestamp());
$advance($deferred->policy['reconciliation']['next_at']-$clock->now()->getTimestamp());$runtime->operation($op->id);$pending=$op->fresh();
same('pending',$pending->policy['reconciliation']['transfer_status']??null,'The new transfer reaches Pending');
same('transfer_pending',$pending->policy['reconciliation']['reason'],'An old unsent hold does not exhaust the new pending watch');
same([],$firstAlerts,'A fresh first capacity wait is quiet despite the old claim');
same(false,$pending->policy['reconciliation']['staff_alert'],'Routine pending needs no staff recovery');
same($window+7*86400,$deadline,'The seven-day pending window starts with validated send authority');
$advance($pending->policy['reconciliation']['next_at']-$clock->now()->getTimestamp());$observe->fault='';$runtime->operation($op->id);$done=$op->fresh();
same('succeeded',$done->state,'The recovered transfer completes on its next automatic check');
same('active',$done->domain->service->status,'Automatic completion activates the native service');
same(['TP_CreateOrder'],$state->calls,'Capacity, polling and completion never resend');
same($claim,[$done->acquisitionStart()->getTimestamp(),($done->acquisitionAttempt()?->attempt() ?? [])['claim_key'],$done->acquisitionAttempt()->claimFunding()],'The original claim and funding identity stay fixed');
same($deadline,TransferPolling::deadline($done),'Capacity deferral and polling never move the send window');
expect(!isset($done->policy['staff_actions'])&&!isset($done->policy['reconciliation_resumptions']),'No staff action or manual recovery is needed');
// The former eight-day top-up must close and return payment through the normal scheduler, never stay stuck.
require __DIR__.'/Support/reminder-mail.php';
$advance(61);activeCommerceFacts($clock->now(),$clock->now()->modify('+1 day'),$cataloguePorts);activeCommerceCostObservations($clock->now(),$clock->now()->modify('+1 day'),$cataloguePorts);$state->funds='1.00';$expired=$newTransfer(placeholderComFixtureName('expired-balance-wait-placeholder.com'));
$runtime->operation($expired->id);same('held',$expired->fresh()->state,'Second paid transfer waits for funds');
$credit=static fn()=>PricingRule::minor((string)(App\Models\Credit::where('user_id',$user->id)->where('currency_code','USD')->value('amount')??'0.00'));$before=$credit();
$advance(8*86400);$state->funds='100.00';$runtime->operation($expired->id);$runtime->tickOperations();
same(['rejected','cancelled'],[$expired->fresh()->state,$expired->domain->service->fresh()->status],'Expired funds wait closes without staff intervention');
same($before+PricingRule::minor($expired->amount),$credit(),'Expired paid transfer returns its payment');
$notices=new Reminders($clock,$freshBindings);
expect($notices->remind($expired->domain_id),'Customer receives the return notice');
same('domains_domain_order_refunded',Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last()->emailTemplate->key,'Cutoff uses the payment return notice');
$advance(61);$runtime->tickOperations();$runtime->operation($expired->id);
same($before+PricingRule::minor($expired->amount),$credit(),'Repeated scheduler and worker cannot return twice');
same(false,$notices->remind($expired->domain_id),'Return notice keeps one delivery key');
same(['TP_CreateOrder'],$state->calls,'Expired transfer never reaches the registrar');
same(0,DB::table('domains_obligation_alerts')->where('domain_id',$expired->domain_id)->whereNull('resolved_at')->count(),'Proved-unsent transfer needs no staff repair');
echo "Long unsent balance hold, fresh pending window and automatic transfer completion passed.\n";$nativeSuccessful=true;
