<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/acquisition-retirement.php';
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
use App\Models\{Gateway,Invoice,InvoiceTransaction};
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Admin\Support\ListNote;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionRetirement;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionLateMoney;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, StaffDomainInputs};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;

AcquisitionRetirement::boot();
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.invoices.update']);
Auth::login($staff);
MoneyReceiptGateway::$lost=false;
$gateway=Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic receipt','type'=>'gateway','enabled'=>true]);
$op=$new(placeholderComFixtureName('money-recheck-refund-placeholder.com'));
DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'receipt_recheck_original']);
[$claimed]=$claims->claim($op->id);
same('held',$claims->finish($claimed)->state,'Completed unsealed worker did not send');
OperationTerminalProof::encode($claims,$op->id);
$refunds=new Refunds($clock);
$refunds->creditRejected($op->id);
$refunds->creditRejected($op->id);
$op=$op->fresh();$domain=$op->domain->fresh();
same(true,OperationTerminalProof::safe($op,$domain),'Original registration is terminal and definitely unsent');
same('original_payment',MoneyFacts::returnOf($op)['to'],'Refund used original payment');
same(false,isset($op->policy['native_acquisition_closure']),'Ordinary refund has no native closure snapshot');
same(false,isset(MoneyFacts::returnOf($op)['allocations'][0]['gateway_key']),'Ordinary refund is not a gateway-owned excess return');
$rows=InvoiceTransaction::where('invoice_id',$op->invoice_id)->orderBy('id')->get();
same([PricingRule::minor($op->amount)],[...$rows->map(fn($r)=>PricingRule::minor($r->refunded_amount))],'Only original payment and its exact reversal exist');
$record=DB::transaction(fn()=>InvoiceMoney::load(HoldingLocks::take($domain),(int)$op->invoice_id));
same([0,true,['refunded']],[$record['pool'],$record['settled'],array_column($record['ledger'],'state')],'Independent money record proves zero unsettled money');
$money=$nativeMoney();
$alerts=static fn()=>DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','acquisition_late_money')->whereNull('resolved_at');
$retirement->inspect($domain->id);$first=$alerts()->count();
$retirement->inspect($domain->id);$second=$alerts()->count();
$inputs=StaffDomainInputs::for([$domain->fresh()])[$domain->id];
$status=DomainDecisions::status($domain->fresh(),$inputs);$note=DomainDecisions::note($status,null);
echo 'REFUND_RECHECK '.json_encode(['pool'=>$record['pool'],'settled'=>$record['settled'],'invoice_status'=>Invoice::find($op->invoice_id)->status,
    'native_amounts'=>$rows->pluck('amount')->all(),'open_alerts_first'=>$first,'open_alerts_repeat'=>$second,
    'staff_late'=>$inputs['late'],'staff_alert_codes'=>array_column($inputs['alerts'],'code'),
    'detail_step'=>$status['step'],'list_note'=>ListNote::clause($note['text'],$status['request'])],JSON_THROW_ON_ERROR)."\n";
same($money,$nativeMoney(),'Inspections and staff projections write no money');
same(1,MoneyReceiptGateway::$sends,'No repeated refund was sent');
same([0,0,false],[$first,$second,$inputs['late']],'Settled original refund must not require late-payment review');

// A successful peer's retained money must not reopen this completed return.
$kept=$new('recheck-kept-placeholder.com');$kept->update(['state'=>'succeeded']);
DB::table('domains_operations')->where('id',$kept->id)->update(['invoice_id'=>$op->invoice_id]);
$payment=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>','0')->sole();
DB::table('invoice_transactions')->where('id',$payment->id)->update(['amount'=>PricingRule::decimal(PricingRule::minor($payment->amount)+200)]);
$record=InvoiceMoney::project((int)$op->invoice_id);
same([200,false],[$record['pool'],$record['settled']],'Shared invoice retains the kept peer payment');
$retirement->inspect($domain->id);$retirement->inspect($domain->id);
same(0,$alerts()->count(),'A completed shared-invoice refund raises no late-money alert');

// Two cancellations on a paid invoice. The second snapshot already contains the first credit.
$cart=commerceCart($user);$names=['recheck-one-placeholder.com','recheck-two-placeholder.com'];
foreach($names as $name){commerceAdd($cart,$product,$name);}
commerceCheckout($user,$cart)->assertHasNoErrors();
$pair=Operation::whereHas('domain',fn($q)=>$q->whereIn('domain',$names))->orderBy('id')->get();
$bill=$pair->pluck('invoice_id')->unique()->sole();
DB::table('invoices')->where('id',$bill)->update(['status'=>'paid']);
InvoiceTransaction::create(['invoice_id'=>$bill,'amount'=>PricingRule::decimal($pair->sum(fn($line)=>PricingRule::minor($line->amount))),'fee'=>'0.00','status'=>'succeeded']);
foreach($pair as $line){
    $line->update(['state'=>'held','safe_code'=>'staff_review']);
    $refunds->refundHeld($staff,$line->id,'customer_cancelled');
}
same([1,2],$pair->map(fn($line)=>count($line->fresh()->policy['native_acquisition_closure']['payments']))->all(),'Only the later closure includes the earlier credit');
ObligationAlerts::record($pair->first()->domain,'acquisition_late_money',$clock->now()->getTimestamp(),(int)$pair->first()->id,'old_sibling_credit');
$recheckPair=static function()use($retirement,$pair):array{
    foreach($pair as $line){$retirement->inspect($line->domain_id);}
    return $pair->map(fn($line)=>ObligationAlerts::hasOpen((int)$line->id,['acquisition_late_money']))->all();
};
same([false,false],$recheckPair(),'A sibling refund on the same invoice clears stale alerts and leaves both cancellations settled');
InvoiceTransaction::create(['invoice_id'=>$bill,'amount'=>'0.01','fee'=>'0.00','status'=>'succeeded']);
same([true,true],$recheckPair(),'An actual new payment on the closed invoice still needs review');

// Settlement also closes false rows retained by an earlier build.
ObligationAlerts::record($domain,'acquisition_late_money',$clock->now()->getTimestamp(),(int)$op->id,'synthetic_old_projection');
$retirement->inspect($domain->id);same(0,$alerts()->count(),'A settled prefilter clears an already-open false alert');
$pending=InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>'0.01','fee'=>'0.00','status'=>'processing']);
$retirement->inspect($domain->id);$active=$alerts()->sole();
$identity=InvoiceMoney::project((int)$op->invoice_id)['attentionFingerprint'];
MoneyReceiptGateway::disputeObservation(['invoice_id'=>$op->invoice_id,'allocation_key'=>'stripe:dispute:synthetic_attention_owner_hold','state'=>'open','amount_minor'=>100]);
same($identity,InvoiceMoney::project((int)$op->invoice_id)['attentionFingerprint'],'An unrelated owner hold never changes attention identity');
DB::table('invoice_transactions')->where('id',$pending->id)->update(['status'=>'failed']);$retirement->inspect($domain->id);
same(0,$alerts()->count(),'Automatic settlement resolves pending-payment attention');
DB::table('invoice_transactions')->where('id',$pending->id)->update(['status'=>'processing']);$retirement->inspect($domain->id);
same((int)$active->id,(int)$alerts()->sole()->id,'The same evidence reopens after automatic resolution');
$staff->role->update(['permissions'=>['admin.domains.view','admin.domains.manage-policy','admin.invoices.view',\Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionPaymentReviews::PERMISSION]]);
$reviews=new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionPaymentReviews($clock);
$reviews->review($staff,(int)$domain->id,$reviews->ticket($staff,(int)$domain->id),'Reviewed the same pending payment',true);
$retirement->inspect($domain->id);same(0,$alerts()->count(),'Only an audited staff acknowledgement suppresses the same evidence');
// G3: on a fully retired order, a receipt that grows after its credit is still uncovered money.
MoneyReceiptGateway::$disputes=[]; // The owner hold above refuses new domain carts.
$retired=$new('recheck-retired-placeholder.com');$retiredPayment=InvoiceTransaction::where('invoice_id',$retired->invoice_id)->where('amount','>','0')->sole();
DB::table('invoice_transactions')->where('id',$retiredPayment->id)->update(['amount'=>'1.00']);
DB::table('domains_operations')->where('id',$retired->id)->update(['state'=>'rejected','safe_code'=>\Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof::CODE]);
$cid=MoneyFacts::creditOf($retired);
DB::transaction(fn()=>Invoice::findOrFail($retired->invoice_id)->update(['status'=>'cancelled']));
MoneyFacts::retainLate($retired,MoneyFacts::credit($cid,[(int)$retiredPayment->id=>100]));
$activity=new ReflectionMethod(AcquisitionLateMoney::class,'activity');
$retiredActivity=static fn()=>$activity->invoke(null,$retired->fresh(),'cancelled','cancelled',
    InvoiceMoney::postings($retired->invoice_id)->orderBy('id')->get(),InvoiceMoney::project((int)$retired->invoice_id));
same(false,$retiredActivity(),'A fully credited retired receipt needs no inspection');
DB::table('invoice_transactions')->where('id',$retiredPayment->id)->update(['amount'=>'2.00']);
same(true,$retiredActivity(),'The same receipt grown past its credit needs inspection');
// AE returns an overpayment on its own; cancelling the paid line later counts only the line's own refund.
$over=$new('recheck-overpaid-placeholder.com');
DB::table('invoice_transactions')->where('invoice_id',$over->invoice_id)->where('amount','>','0')
    ->update(['gateway_id'=>$gateway->id,'transaction_id'=>'receipt_overpaid','amount'=>PricingRule::decimal(PricingRule::minor($over->amount)+200)]);
MoneyReceiptGateway::automatic(Invoice::findOrFail($over->invoice_id),'receipt_overpaid',200);
[$overClaim]=$claims->claim($over->id);$claims->finish($overClaim);OperationTerminalProof::encode($claims,$over->id);
$refunds->creditRejected($over->id);$refunds->creditRejected($over->id);
$overOutcome=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReturnOutcome::of($over->fresh());
same([PricingRule::minor($over->amount),PricingRule::minor($over->amount)],[$overOutcome->returned(),$overOutcome->refunded()],'The overpayment AE returned is not the cancelled line\'s refund');
$nativeSuccessful=true;
