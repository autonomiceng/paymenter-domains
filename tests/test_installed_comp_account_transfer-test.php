<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
expect(is_file(__DIR__.'/../Domains/Money/Complimentary/ComplimentaryAccounts.php'),'Account complimentary transfer must be implemented');
// Native checkout, invoice observers and retained financial locks require the real Paymenter fixture.
require __DIR__.'/Support/transfer-fixture.php';
use App\Models\Role;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\{ComplimentaryAccounts, ComplimentaryCosts};
$staff=commerceUser();$staff->update(['role_id'=>Role::create(['name'=>'Account funding','permissions'=>['admin.domains.manage','admin.domains.fund','admin.domains.costs']])->id]);
ComplimentaryAccounts::set($user->id,$staff,true,'Complimentary transfers',$clock);
foreach([0,1] as $i){
    $state->calls=[];$op=$newTransfer(placeholderComFixtureName('comp-transfer-'.$i.'-placeholder.com'),$i,false);
    same('complimentary',$op->funding_basis,'Transfer admitted as complimentary for registrar '.$i);same('0.00',$op->amount,'Transfer customer pays zero');
    same('paid',App\Models\Invoice::findOrFail($op->invoice_id)->status,'Transfer has its own paid receipt');same(0,App\Models\Invoice::findOrFail($op->invoice_id)->transactions()->count(),'Transfer creates no native payment');
    $state->quote=$op->cost['estimated'];$makeTransfer($i);$sent=$engine->execute($op->id);
    expect(in_array($sent->state,['pending','uncertain'],true),'Complimentary transfer sends through the guarded engine: '.$sent->safe_code);
    same(1,count(array_intersect($state->calls,['TP_CreateOrder','transferDomain'])),'Exactly one transfer send');
    $engine->execute($op->id);same(1,count(array_intersect($state->calls,['TP_CreateOrder','transferDomain'])),'Paid receipt never replays a transfer');
    $state->calls=[];$op=$newTransfer(placeholderComFixtureName('comp-transfer-cap-'.$i.'-placeholder.com'),$i,false);
    $state->quote=PricingRule::decimal(PricingRule::units($op->cost['estimated'])+100,4);$makeTransfer($i);
    $held=$engine->execute($op->id);same('held',$held->state,'Transfer cost increase holds before sending');
    expect(ComplimentaryCosts::message($held)!==null,'Transfer cost increase gives staff an approval');same(0,count(array_intersect($state->calls,['TP_CreateOrder','transferDomain'])),'Held transfer costs nothing');
    ComplimentaryCosts::approve($held->id,$staff,$held->policy['complimentary_cost_review']['amount'],'Approved exact transfer cost',$clock);
    $makeTransfer($i);$sent=$engine->execute($op->id);expect(in_array($sent->state,['pending','uncertain'],true),'Approved transfer can send: '.$sent->safe_code);
    same(1,count(array_intersect($state->calls,['TP_CreateOrder','transferDomain'])),'staff.free-cost-transfer: Approval grants exactly one send');
}
// A complimentary transfer whose contact read still fails at its auth code deadline closes by itself: nothing sent, nothing to return.
$state->calls=[];$op=$newTransfer(placeholderComFixtureName('comp-transfer-cutoff-placeholder.com'),1,false);
$state->quote=$op->cost['estimated'];$makeTransfer(1);$state->contactReadLost=true;
$held=checkedAttempt(['held','registrar_read_failed',[]],fn()=>$engine->execute($op->id),fn($held)=>[$held->state,$held->safe_code,
    array_values(array_intersect($state->calls,['TP_CreateOrder','transferDomain']))],'The complimentary transfer waits on its read retry with nothing sent');$state->contactReadLost=false;
$cutoff=Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs::deadline($held,$clock->now())->modify('+60 seconds');
$clock->instant=$cutoff;Carbon\Carbon::setTestNow($cutoff);Carbon\CarbonImmutable::setTestNow($cutoff);Illuminate\Support\Facades\Cache::flush();
activeCommerceFacts($cutoff,$cutoff->modify('+3 days'),$ports);activeCommerceCostObservations($cutoff,$cutoff->modify('+3 days'),$ports);
expect(!$claims->readmitBalance($op->id),'The wake past the deadline does not readmit the transfer');
$viewer=commerceUser();$viewer->update(['role_id'=>Role::create(['name'=>'Transfer reads','permissions'=>[Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,'admin.domains.manage']])->id]);
Illuminate\Support\Facades\Auth::setUser($viewer);$notice=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh());
same(['transfer_setup_review_required',null,'Auth code deadline passed. Closes automatically.'],[$op->fresh()->safe_code,$notice['action']??null,
    \Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::reason($op->fresh())],'Staff see the deadline and that the order closes by itself');
same(null,$inputs->expireMissingCode($op->id),'The deadline closure returns no credit');
same(['rejected','transfer_code_timeout',[],'paid',0,'cancelled'],[$op->fresh()->state,$op->fresh()->safe_code,array_values(array_intersect($state->calls,['TP_CreateOrder','transferDomain'])),
    App\Models\Invoice::findOrFail($op->invoice_id)->status,App\Models\Invoice::findOrFail($op->invoice_id)->transactions()->count(),$op->domain->service->fresh()->status],
    'The deadline closes the unsent complimentary transfer and its service, and keeps the zero receipt');
echo "Complimentary transfer admission, cost caps and bounded approvals for both registrars passed\n";$nativeSuccessful=true;
