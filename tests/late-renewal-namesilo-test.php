<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Contracts\Reads;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{LateRenewal, Profiles};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts, RequestNotice, StaffOperationReview, StaffOperations};
use Paymenter\Extensions\Servers\Domains\Models\Operation;

require __DIR__.'/Support/namesilo-renewal-fixture.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
require_once __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/registration-refusal-reply.php';
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.release','admin.domains.operations.refund','admin.domains.operations.resume_reads','admin.invoices.update']);
$clock->instant=$today=new DateTimeImmutable('2027-11-12T12:00:00Z');
$observeRenewal();
$lateBilling=new DomainBilling($renewBindings,$guard,$clock,catalogue:$GLOBALS['caps']);
app()->instance(DomainBilling::class,$lateBilling);
$cycles=new Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles($renewBindings,$clock);
$wire->status='Expired (grace period)';$wire->commands=[];
$invoice=static fn(int $years=1)=>$lateBilling->invoice($holding->id,$user,$years);
commerceReject($invoice);
$forecast=static fn()=>Reads::plannedRenewals($user,[$holding->id])[$holding->id];
same('too_late',$forecast()['reason'],'No bill is possible when late renewal is off');
fixtureRules($server,['late_renewal'=>true]);
$latePlan=$forecast();
same(['unknown','late_renewal_check',null,null,null,[]],[$latePlan['state'],$latePlan['reason'],$latePlan['planned_issue'],
    $latePlan['planned_due'],$latePlan['planned_charge'],$wire->commands],'Only a fresh grace check can decide whether the scan issues a bill');
commerceReject(fn()=>$invoice(2));
same([],$wire->commands,'A disabled or multi-year late renewal makes no reads');
$profile=Profiles::of($binding->registrarKey);
foreach(['net','us','co.uk'] as $extension){same(false,$profile->allowsLate($extension,$wire->expiry,$today),'Only .com opens late renewal');}
same([1],$lateBilling->renewalChoices($holding->fresh())['terms'],'Only one year is offered on the last day');
foreach(['Expired (restore period)','Expired (pending delete)','Expired (grace period) ','Active'] as $status){
    $wire->status=$status;Cache::flush();commerceReject($invoice);
}
$wire->status='Expired (grace period)';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
$restore=changeAcquisitionEvidence($result,'admission',static function(array $facts):array{
    $facts['registration_admission']['premium']=true;return $facts;
});
Cache::flush();commerceReject($invoice);$restore();
$wire->price='9.25';Cache::flush();$bill=$invoice();
$late=Operation::where('invoice_id',$bill->id)->sole();
same(['expiry'=>'2027-10-18','deadline'=>'2027-11-13T00:00:00+00:00'],$late->policy['renewal']['late'],'Day 25 is the final UTC day');
same(0,Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney::compare($late->policy['renewal']['cost_cap']['amount'],'9.25'),'Invoice freezes the new price');
$unpaid=nativeFixtureCheckpoint();$cutoff=new DateTimeImmutable($late->policy['renewal']['late']['deadline']);
$clock->instant=$cutoff->modify('-10 seconds');$cycles->expireUnpaid($holding->id);
same('pending',$bill->fresh()->status,'The unpaid invoice keeps the full last day');
$clock->instant=$cutoff;$cycles->expireUnpaid($holding->id);
same(['cancelled','renewal_cancelled_unpaid'],[$bill->fresh()->status,$late->fresh()->safe_code],'Unpaid late invoice closes at the frozen cutoff');
$unpaid();$clock->instant=$today;
App\Helpers\ExtensionHelper::addPayment($bill,null,$late->amount);
$paid=nativeFixtureCheckpoint();
$account=Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$binding->serverId)->sole();
$clock->instant=$cutoff;
$engine->run($late->id,$writer);
$refunds=new Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock);
$refunds->closeRefused($account);refundTurn();
same(['held','paid',0],[$late->fresh()->state,$bill->fresh()->status,$writes],'Paid unsent renewal waits for staff at the cutoff');
Illuminate\Support\Facades\Auth::login($staff);
same('refund',RequestNotice::for($late->fresh())['action']??null,'After cutoff the request offers Cancel and refund');
$cancel=static fn()=>same(['rejected',Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($late->amount)],$cancelAndRefund($staff,$late,$clock),'Staff return the whole payment');
$cancel();
$paid();$clock->instant=$today;
fixtureRules($server,['late_renewal'=>false]);
same(['late_renewal_paused',0],[$engine->run($late->id,$writer)->safe_code,$writes],'Turning the switch off also stops a paid renewal');
$paid();fixtureRules($server,['late_renewal'=>true]);
$wire->commands=[];
$wire->during=$change=static function($command)use(&$change,$wire):void{
    if($command==='getDomainInfo' && count(array_keys($wire->commands,'getAccountBalance'))===2){$wire->status='Expired (restore period)';}else{$wire->during=$change;}
};
$held=$engine->run($late->id,$writer);
same(['getDomainInfo','held',0,null],[end($wire->commands),$held->state,$writes,renewalAttempt($held)],'The final status read stops a restoration before seal');
$paid();$wire->status='Expired (grace period)';$wire->price='9.26';
same('renewal_cost_overrun',$engine->run($late->id,$writer)->safe_code,'Execution refreshes the price before sealing');
$paid();$wire->price='9.25';
$blocked='Domain is in restoration period and account has been configured not to process restorations via the API.';
$reply=static fn(string $detail,array $extra=[])=>json_encode(['request'=>['operation'=>'renewDomain'],'reply'=>['code'=>210,'detail'=>$detail]+$extra]);
$refusal=$reply($blocked);
$held=$engine->run($late->id,$writer);
same(['held','registrar_refused_restoration',true,false,1],[$held->state,$held->safe_code,renewalAttempt($held)?->sealedRefusal(),
    Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease::offered($held,$clock->now()),$writes],'A blocked restoration is final and bought nothing');
same('refund',RequestNotice::for($held)['action']??null,'A blocked restoration offers Cancel and refund');
$clock->instant=$cutoff;
same(false,isset(RequestFacts::for($held)['cutoff']),'A final refusal keeps its reason even after the deadline');
$cancel();
$paid();$clock->instant=$today;
$refusal=json_encode(['request'=>['operation'=>'renewDomain'],'reply'=>['code'=>300,'detail'=>'synthetic','domain'=>$holding->domain,'order_amount'=>'75.00']]);
$over=$engine->run($late->id,$writer);
same(['pending','actual_charge_changed',false],[$over->state,$over->safe_code,LateRenewal::accepted($binding)],'A changed reply amount stops new late orders while proof is pending');
foreach([$reply($blocked,['order_amount'=>'9.25']),str_replace('"code":210','"code":300,"code":210',$reply($blocked)),$reply($blocked.' ')] as $refusal){
    $paid();$count=$writes;$unknown=$engine->run($late->id,$writer);$engine->run($late->id,$writer);
    same(['uncertain','grace',1],[$unknown->state,renewalAttempt($unknown)?->mode(),$writes-$count],'Other replies leave one uncertain sealed send');
    commerceReject(fn()=>Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof::requireUnsent($unknown,$holding->fresh()));
}
$wire->status='Active';$observeCompletedRenewal(2027,'904');
$sent=nativeFixtureCheckpoint();
$wire->historyTotal='9.50';$different=$completeRenewal($late);
same(['actual_charge_changed',true,false],[$different->safe_code,$different->policy['renewal_execution']['staff_alert'],
    LateRenewal::accepted($binding)],'A different charge alerts staff and stops late renewals on this account');
same(ObligationAlerts::ACTIVE,ObligationAlerts::review($different,$holding->operations()->get(),$holding->fresh(),$clock->now()->getTimestamp()),'The charge needs staff review');
same(false,LateRenewal::chargeChanged($binding->registrarKey,str_repeat('a',64)),'Other accounts keep their late renewal permission');
$sent();
// Auto-renew still on holds the renewal open, but the charge it already shows stops new late orders.
$wire->auto='Yes';$open=$completion->run($late->id);$wire->auto='No';
same(['uncertain','actual_charge_changed','provider_auto_renew_unconfirmed',false],[$open->state,$open->safe_code,$open->policy['renewal_execution']['reason'],
    LateRenewal::accepted($binding)],'A different charge stops late renewals while registrar auto-renew is still on');
// Turning auto-renew off follows this reason, so only a read that answered may replace it.
HistoryAcceptances::save(new HistoryAcceptance($binding,'UTC',120,86400,'namesilo_renewal_v1'));$kept=[];$wire->commands=[];
$completion->run($late->id);$kept['wait']=$late->fresh()->policy['renewal_execution']['reason'];
$late->fresh()->update(['policy'=>['renewal_polls'=>5]+$late->fresh()->policy]);$completion->run($late->id);$kept['limit']=$late->fresh()->policy['renewal_execution']['reason'];
$stopped=$late->fresh();$key=StaffOperationReview::ticket($staff->id,$holding->id,$late->id,'resume_reads',StaffOperationReview::stamp($stopped,$stopped->domain),$clock);
(new StaffOperations($clock))->run($staff,$holding->id,$late->id,'resume_reads',$key,'Synthetic resume');$kept['resume']=$late->fresh()->policy['renewal_execution']['reason'];
same([array_fill_keys(['wait','limit','resume'],'provider_auto_renew_unconfirmed'),[]],[$kept,$wire->commands],'What a read proved outlasts checks that read nothing');
$sent();
HistoryAcceptances::save(new HistoryAcceptance($binding,'UTC',120,86400,'namesilo_renewal_v1'));
$window=renewalAttempt($late)->windowEnd();$clock->instant=$window->modify('+121 seconds');
$wire->historyDate=$window->modify('+3 seconds')->format('Y-m-d H:i:s');
$lagged=nativeFixtureCheckpoint();
$unproven=$completion->run($late->id);
same(['uncertain','actual_charge_changed',false],[$unproven->state,$unproven->safe_code,LateRenewal::accepted($binding)],'A delayed listing for a different charge stops spending without settling the renewal');
$lagged();$wire->historyTotal='9.25';
$completed=$completeRenewal($late);
same(['904','2028-10-18',true],[$completed->provider_order_id,$holding->fresh()->provider_expires_at->format('Y-m-d'),
    LateRenewal::accepted($binding)],'One matching order and full expiry prove the uncertain renewal');
echo "NameSilo late renewal, final refusal and charge checks passed\n"; $nativeSuccessful=true;
