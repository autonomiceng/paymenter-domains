<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Models\Operation;

require __DIR__.'/Support/namesilo-renewal-fixture.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
require_once __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/registration-refusal-reply.php';
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.release','admin.domains.operations.refund','admin.invoices.update']);
$clock->instant=$today=new DateTimeImmutable('2027-11-12T12:00:00Z');
$observeRenewal();
$lateBilling=new Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling($renewBindings,$guard,$clock,catalogue:$GLOBALS['caps']);
$cycles=new Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles($renewBindings,$clock);
$wire->status='Expired (grace period)';$wire->commands=[];
$invoice=static fn(int $years=1)=>$lateBilling->invoice($holding->id,$user,$years);
commerceReject($invoice);
fixtureRules($server,['late_renewal'=>true]);
commerceReject(fn()=>$invoice(2));
same([],$wire->commands,'A disabled or multi-year late renewal makes no reads');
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
$clock->instant=$cutoff;$cycles->expireUnpaid($holding->id);
same(['cancelled','renewal_cancelled_unpaid'],[$bill->fresh()->status,$late->fresh()->safe_code],'Unpaid late invoice closes at the frozen cutoff');
$unpaid();$clock->instant=$today;
App\Helpers\ExtensionHelper::addPayment($bill,null,$late->amount);
$paid=nativeFixtureCheckpoint();
$account=Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$binding->serverId)->sole();
$clock->instant=$cutoff;
$engine->run($late->id,$writer);
$refunds=new Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock);
$refunds->closeRefused($account);$refunds->retryPending();
same(['held','paid',0],[$late->fresh()->state,$bill->fresh()->status,$writes],'Paid unsent renewal waits for staff at the cutoff');
$cancel=static fn()=>same(['rejected',Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($late->amount)],$cancelAndRefund($staff,$late,$clock),'Staff return the whole payment');
$cancel();
$paid();$clock->instant=$today;
$wire->commands=[];
$wire->during=$change=static function()use(&$change,$wire):void{
    if(count($wire->commands)===8){$wire->status='Expired (restore period)';}else{$wire->during=$change;}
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
same(['held','renewal_restore_refused',true,false,1],[$held->state,$held->safe_code,renewalAttempt($held)?->sealedRefusal(),
    Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease::offered($held,$clock->now()),$writes],'A blocked restoration is final and bought nothing');
$cancel();
foreach([$reply($blocked,['order_amount'=>'9.25']),$reply($blocked.' ')] as $refusal){
    $paid();$count=$writes;$unknown=$engine->run($late->id,$writer);$engine->run($late->id,$writer);
    same(['uncertain','grace',1],[$unknown->state,renewalAttempt($unknown)?->mode(),$writes-$count],'Other replies leave one uncertain sealed send');
    commerceReject(fn()=>Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof::requireUnsent($unknown,$holding->fresh()));
}
$wire->status='Active';$observeCompletedRenewal(2027,'904');$wire->historyTotal='9.25';
$sent=nativeFixtureCheckpoint();
$wire->historyTotal='9.50';$different=$completeRenewal($late);
same(['actual_charge_changed',true,false],[$different->safe_code,$different->policy['renewal_execution']['staff_alert'],
    Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\LateRenewal::accepted($binding)],'A different charge alerts staff and stops late renewals on this account');
$sent();$wire->historyTotal='9.25';
$completed=$completeRenewal($late);
same(['904','2028-10-18',true],[$completed->provider_order_id,$holding->fresh()->provider_expires_at->format('Y-m-d'),
    Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\LateRenewal::accepted($binding)],'One matching order and full expiry prove the uncertain renewal');
echo "NameSilo renewal history, repeat anchors and final status recheck passed\n"; $nativeSuccessful=true;
