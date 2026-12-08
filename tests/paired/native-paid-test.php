<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
const NATIVE_PAID_PAIR=true; require dirname(__DIR__).'/native-paid-boundary-test.php';
use Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
$nativeSuccessful=false;
[$bill,$host]=$mixed('loss-share-placeholder');
$total=(int)round($bill->total*100);$id=$capture($bill,$total);
$disputes['du_fixtureLoss']=['id'=>'du_fixtureLoss','payment_intent'=>$id,'amount'=>100,'currency'=>'usd','status'=>'lost'];
$deliver('charge.dispute.closed',$disputes['du_fixtureLoss']);
$money=InvoiceMoney::project($bill->fresh());
same($total-100,$money['pool'],'Posted bank loss reduces the native pool exactly once');
same($total-100,reset($money['receipts'])['net'],'Posted bank loss is attributed to its original payment');
echo "paired case: share after loss\n";
$nativeSuccessful=true;
$nativeSuccessful=false;
use Paymenter\Extensions\Servers\Domains\Services\{OperationFailure,OperationRefused,PricingRule,Refunds,RuntimeWork,StaffOperationReview,StaffOperations};
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
Illuminate\Support\Facades\Queue::fake();
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.release','admin.invoices.update']);
$prepareMoneyCase=function(string $name)use($new,$capture,$clock):array {
    $op=$new($name.'.com',false);$bill=Invoice::findOrFail($op->invoice_id);
    DB::transaction(fn()=>$bill->items()->create(['description'=>'Kept charges','price'=>PricingRule::decimal(9000-PricingRule::minor($op->amount)),'quantity'=>1]));
    $id=$capture($bill,9000);same('paid',$bill->fresh()->status,'Actual AE capture funds invoice before outside return');
    return [$op->fresh(),$bill->fresh(),$id];
};
[$op,$bill,$id]=$prepareMoneyCase('money-hold-placeholder');
DB::transaction(fn()=>$bill->adjustmentNotes()->create(['type'=>'credit','amount'=>'-20.00','description'=>'Credit note']));
$outside=['id'=>'re_fixtureHold','payment_intent'=>$id,'amount'=>3000,'currency'=>'usd','status'=>'pending','created'=>time()];
$refunds[$outside['id']]=$outside;$deliver('refund.updated',$outside);
$money=InvoiceMoney::project($bill->fresh());same([6000,0],[$money['pool'],array_sum(InvoiceMoney::heldFor($money,$bill->transactions()->where('amount','>',0)->sole()->id))],'Outside pending return bars new allocation even though native net exceeds live debt');
$before=$writer->calls;$work->operation($op->id);same($before,$writer->calls,'Held native funding cannot dispatch registrar request');
$op->refresh()->update(['state'=>'held','safe_code'=>'staff_review']);$before=$user->credits()->sum('amount');
app(Refunds::class)->refundHeld($staff,$op->id,'customer_cancelled');same($before,$user->credits()->sum('amount'),'Held invoice cannot add account credit');expect(!isset($op->fresh()->funding['refund']),'Held invoice cannot allocate a new return');
$outside['status']='failed';$refunds[$outside['id']]=$outside;$deliver('refund.updated',$outside);
$line=PricingRule::minor($op->amount);$waiver=$line-intdiv(2000*$line,9000);$money=InvoiceMoney::project($bill->fresh());
same([$waiver,2000+$waiver],[$op->fresh()->funding['waiver_minor'],array_sum(InvoiceMoney::heldFor($money,$bill->transactions()->where('amount','>',0)->sole()->id))],'After hold clears, adjusted retained invoice debt still caps the share');
echo "paired case: outstanding outside return and residual share\n";

$deployment=config()->getMany(['domains.enom_writes.registration','domains.enom_identity.environment','domains.enom_catalogue.enabled']);config(['domains.enom_writes.registration'=>true,'domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true]);
[$op,$bill,$id]=$prepareMoneyCase('price-hold-return-placeholder');
$op->update(['state'=>'held','safe_code'=>'registrar_price_increased']);
auth()->login($staff);
expect(HeldRelease::offered($op->fresh(),$clock->now()),'Covered price hold offers release before a return opens');
$outside=['id'=>'re_fixturePriceHold','payment_intent'=>$id,'amount'=>3000,'currency'=>'usd','status'=>'pending','created'=>time()];
$refunds[$outside['id']]=$outside;$deliver('refund.updated',$outside);
$offered=HeldRelease::offered($op->fresh(),$clock->now());$reason=null;
$ticket=StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,'release',StaffOperationReview::stamp($op->fresh(),$op->domain->fresh()),$clock);
try{(new StaffOperations($clock))->run($staff,$op->domain_id,$op->id,'release',$ticket,'Reviewed current invoice');}
catch(OperationRefused $e){$reason=$e->reason;}
same([false,OperationFailure::PaymentReview,'held'],[$offered,$reason,$op->fresh()->state],'Open real AE return blocks both price hold release offer and locked writer');
$outside['status']='failed';$refunds[$outside['id']]=$outside;$deliver('refund.updated',$outside);
expect(HeldRelease::offered($op->fresh(),$clock->now()),'Cleared return restores the price hold offer');config($deployment);auth()->login($user);
echo "paired case: release shares the live AE spend gate\n";

[$auto,$bill]=$prepareMoneyCase('money-tick-placeholder');
$note=DB::transaction(fn()=>$bill->adjustmentNotes()->create(['type'=>'debit','amount'=>'1.00','status'=>'active','description'=>'Additional charge']));
$before=$writer->calls;$claims->claim($auto->id);$held=$auto->fresh()->safe_code;DB::transaction(fn()=>$note->update(['status'=>'voided']));
$clock->instant=$clock->now()->modify('+61 seconds');Illuminate\Support\Facades\Cache::flush();Illuminate\Support\Facades\Queue::fake();
$work->tickOperations();$job=Illuminate\Support\Facades\Queue::pushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class)->first(fn($job)=>$job->operationId===$auto->id);
$job?->handle($work);$work->operation($auto->id);
same(['invoice_unpaid',true,1],[$held,$job!==null,$writer->calls-$before],'Real scheduler resumes virgin paid invoice hold once after debt is corrected: '.json_encode([$held,$job!==null,$writer->calls-$before,$auto->fresh()->safe_code]));

[$op,$bill,$id]=$prepareMoneyCase('money-void-placeholder');
$op->update(['state'=>'held','safe_code'=>'staff_review']);$line=PricingRule::minor($op->amount);
$outside=['id'=>'re_fixtureVoid','payment_intent'=>$id,'amount'=>$line-100,'currency'=>'usd','status'=>'succeeded','created'=>time()];
$refunds[$outside['id']]=$outside;$intents[$id]['latest_charge']=['id'=>'ch_fixtureVoid','amount_refunded'=>$line-100,'disputed'=>false];
$before=PricingRule::minor((string)$user->credits()->sum('amount'));
app(Refunds::class)->refundHeld($staff,$op->id,'customer_cancelled');
$plan=$op->fresh()->funding['refund'];$a=$plan['allocations'][0];$record=InvoiceMoney::project($bill->fresh());
same('void',InvoiceMoney::ledgerAllocation($record,$a,$a['key'])['state'],'Actual AE owner voids unsent allocation on outside refund');
app(Refunds::class)->creditRejected($op->id);app(Refunds::class)->creditRejected($op->id);
same([100,$line-100,-100,1,100],[PricingRule::minor((string)$user->credits()->sum('amount'))-$before,
    PricingRule::minor($bill->transactions()->where('amount','>',0)->sole()->refunded_amount),
    PricingRule::minor($bill->transactions()->where('amount','<',0)->sole()->amount),$bill->adjustmentNotes()->count(),
    $op->fresh()->funding['released'][$a['key']]['credit_minor']],'Void release returns only residual credit and retains the plan exactly once');
echo "paired case: void release after outside refund\n";
$nativeSuccessful=true;
$nativeSuccessful=false;$failures=[];
$original=$op->fresh()->getRawOriginal('funding');$damaged=$op->fresh();$funding=$damaged->funding;
$funding['released'][$a['key']]['credit_id']+=100;$damaged->funding=$funding;
DB::table('domains_operations')->where('id',$op->id)->update(['funding'=>$damaged->getAttributes()['funding']]);
try{InvoiceMoney::project($bill->fresh());$failures[]='Changed retained credit identity was accepted';}catch(DomainException){}
DB::table('domains_operations')->where('id',$op->id)->update(['funding'=>$original]);
[$op,$bill,$id]=$prepareMoneyCase('partial-return-placeholder');
$op->update(['state'=>'held','safe_code'=>'staff_review']);$line=PricingRule::minor($op->amount);
$outside=['id'=>'re_fixturePartial','payment_intent'=>$id,'amount'=>$line-100,'currency'=>'usd','status'=>'succeeded','created'=>time()];
$refunds[$outside['id']]=$outside;$deliver('refund.updated',$outside);
$before=PricingRule::minor((string)$user->credits()->sum('amount'));
app(Refunds::class)->refundHeld($staff,$op->id,'customer_cancelled');
$first=$op->fresh()->funding['refund'];same(100,PricingRule::minor($first['amount']),'First return is only the free line share');
App\Helpers\ExtensionHelper::addPayment($bill->fresh(),null,($line+100)/100);
app(Refunds::class)->creditRejected($op->id);app(Refunds::class)->creditRejected($op->id);
$actual=PricingRule::minor((string)$user->credits()->sum('amount'))-$before;
if($actual!==$line||$op->fresh()->funding['refund']!==$first){$failures[]='Partial return retry failed to return only the remaining line amount';}
expect($failures===[],implode('; ',$failures));
echo "paired case: signed credit identity and partial return retry\n";
$nativeSuccessful=true;
