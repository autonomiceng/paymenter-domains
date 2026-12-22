<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
const NATIVE_PAID_PAIR=true; require dirname(__DIR__).'/native-paid-boundary-test.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
$nativeSuccessful=false;
[$bill,$host]=$mixed('loss-share-placeholder');
$total=(int)round($bill->total*100);$id=$capture($bill,$total);
$lose=function(string $dispute,string $intent,int $minor)use(&$disputes,$deliver):void {
    $disputes[$dispute]=['id'=>$dispute,'payment_intent'=>$intent,'amount'=>$minor,'currency'=>'usd','status'=>'lost','balance_transactions'=>[['amount'=>-$minor,'fee'=>0,'currency'=>'usd']]];
    $deliver('charge.dispute.closed',$disputes[$dispute]);
};
$lose('du_fixtureLoss',$id,100);
$money=InvoiceMoney::project($bill->fresh());
same($total-100,$money['pool'],'Posted bank loss reduces the native pool exactly once');
same($total-100,reset($money['receipts'])['net'],'Posted bank loss is attributed to its original payment');
echo "paired case: share after loss\n";
$nativeSuccessful=true;
$nativeSuccessful=false;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
Illuminate\Support\Facades\Queue::fake();
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.release','admin.invoices.update']);
// The loss holds the account against new orders; staff release it so the cases below can order.
\Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds::release($staff,(int)$bill->user_id,\Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds::key('stripe:dispute:du_fixtureLoss'));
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
app(Refunds::class)->refundHeld($staff,$op->id,'customer_cancelled');same($before,$user->credits()->sum('amount'),'Held invoice cannot add account credit');expect(MoneyFacts::returnOf($op->fresh())===null,'Held invoice cannot allocate a new return');
$outside['status']='failed';$refunds[$outside['id']]=$outside;$deliver('refund.updated',$outside);
$line=PricingRule::minor($op->amount);$waiver=$line-intdiv(2000*$line,9000);$money=InvoiceMoney::project($bill->fresh());
same([$waiver,2000+$waiver],[MoneyFacts::waiver($op->fresh())['minor'],array_sum(InvoiceMoney::heldFor($money,$bill->transactions()->where('amount','>',0)->sole()->id))],'After hold clears, adjusted retained invoice debt still caps the share');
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
$a=MoneyFacts::returnOf($op->fresh())['allocations'][0];$record=InvoiceMoney::project($bill->fresh());
same('void',InvoiceMoney::ledgerAllocation($record,$a,$a['key'])['state'],'Actual AE owner voids unsent allocation on outside refund');
app(Refunds::class)->creditRejected($op->id);app(Refunds::class)->creditRejected($op->id);
same([100,$line-100,-100,2,100],[PricingRule::minor((string)$user->credits()->sum('amount'))-$before,
    PricingRule::minor($bill->transactions()->where('amount','>',0)->sole()->refunded_amount),
    PricingRule::minor($bill->transactions()->where('amount','<',0)->sole()->amount),$bill->adjustmentNotes()->count(),
    MoneyFacts::released($op->fresh())[$a['key']]['minor']],'Void release returns only residual credit and retains the plan exactly once');
echo "paired case: void release after outside refund\n";
App\Helpers\ExtensionHelper::addPayment($bill->fresh(),null,($line+100)/100);
app(Refunds::class)->creditRejected($op->id);app(Refunds::class)->creditRejected($op->id);
same($line,PricingRule::minor((string)$user->credits()->sum('amount'))-$before,'New funding returns the rest of the line after a void release');
$nativeSuccessful=true;
$nativeSuccessful=false;$failures=[];
[$op,$bill,$id]=$prepareMoneyCase('partial-return-placeholder');
$op->update(['state'=>'held','safe_code'=>'staff_review']);$line=PricingRule::minor($op->amount);
$outside=['id'=>'re_fixturePartial','payment_intent'=>$id,'amount'=>$line-100,'currency'=>'usd','status'=>'succeeded','created'=>time()];
$refunds[$outside['id']]=$outside;$deliver('refund.updated',$outside);
$before=PricingRule::minor((string)$user->credits()->sum('amount'));
app(Refunds::class)->refundHeld($staff,$op->id,'customer_cancelled');
$first=MoneyFacts::returnRecords($op->fresh())['refund'];same(100,MoneyFacts::returnOf($op->fresh())['minor'],'First return is only the free line share');
App\Helpers\ExtensionHelper::addPayment($bill->fresh(),null,($line+100)/100);
app(Refunds::class)->creditRejected($op->id);app(Refunds::class)->creditRejected($op->id);
$actual=PricingRule::minor((string)$user->credits()->sum('amount'))-$before;
if($actual!==$line||MoneyFacts::returnRecords($op->fresh())['refund']!==$first){$failures[]='Partial return retry failed to return only the remaining line amount';}
expect($failures===[],implode('; ',$failures));
echo "paired case: signed credit identity and partial return retry\n";

$checks = [];
foreach (['partial-first', 'full-first', 'void-order'] as $case) {
    $op = $new('single-line-'.$case.'-placeholder.com', false);
    $bill = Invoice::findOrFail($op->invoice_id);
    same(1, $bill->items()->count(), 'Refund fixture has one invoice line');
    $op->update(['state'=>'held','safe_code'=>'staff_review']);
    $line = PricingRule::minor($bill->total);
    $id = $capture($bill, $line);
    $residual = $case === 'full-first' ? 0 : 100;
    $outside = ['id'=>'re_fixtureSingle'.str_replace('-', '', $case), 'payment_intent'=>$id,
        'amount'=>$line-$residual, 'currency'=>'usd', 'status'=>'succeeded', 'created'=>time()];
    $refunds[$outside['id']] = $outside;
    $intents[$id]['latest_charge'] = ['id'=>'ch_fixtureSingle','amount_refunded'=>$outside['amount'],'disputed'=>false];
    if ($case !== 'void-order') { $deliver('refund.updated', $outside); }
    $before = PricingRule::minor((string)$user->credits()->sum('amount'));
    $refused = null;
    try { app(Refunds::class)->refundHeld($staff,$op->id,'customer_cancelled'); }
    catch (OperationRefused $e) { $refused = $e->reason; }
    app(Refunds::class)->creditRejected($op->id);app(Refunds::class)->creditRejected($op->id);
    $op->refresh();
    same($case === 'void-order' ? null : $line, $op->policy[InvoiceMoney::CLOSED_LINE_ENTITLEMENT] ?? null,
        'A capped or absent waiver retains the full line entitlement across retries');
    $checks[$case] = [
        PricingRule::minor((string)$user->credits()->sum('amount'))-$before,
        $op->state, $op->waiver_note_id !== null,
        PricingRule::minor($bill->fresh()->total), $bill->adjustmentNotes()->count(), $refused,
    ];
}
same([
    'partial-first'=>[100,'rejected',true,0,2,null],
    'full-first'=>[0,'rejected',false,0,1,null],
    'void-order'=>[100,'rejected',true,0,1,null],
],$checks,'Single-line cancellations return only unrefunded cash and finish without negative invoice totals');

foreach ([true, false] as $refundFirst) {
    [$op,$bill,$id] = $prepareMoneyCase('full-line-'.($refundFirst ? 'first' : 'void').'-placeholder');
    $op->update(['state'=>'held','safe_code'=>'staff_review']);
    $line = PricingRule::minor($op->amount);
    $outside = ['id'=>'re_fixtureFullLine'.(int)$refundFirst,'payment_intent'=>$id,'amount'=>$line,
        'currency'=>'usd','status'=>'succeeded','created'=>time()];
    $refunds[$outside['id']] = $outside;
    $intents[$id]['latest_charge'] = ['id'=>'ch_fixtureFullLine','amount_refunded'=>$line,'disputed'=>false];
    if ($refundFirst) { $deliver('refund.updated', $outside); }
    $before = PricingRule::minor((string)$user->credits()->sum('amount'));
    app(Refunds::class)->refundHeld($staff,$op->id,'customer_cancelled');
    app(Refunds::class)->creditRejected($op->id);app(Refunds::class)->creditRejected($op->id);
    same([0,'rejected'],[PricingRule::minor((string)$user->credits()->sum('amount'))-$before,$op->fresh()->state],
        'A fully refunded domain line adds no credit on a mixed invoice');
}
$nativeSuccessful=true;

$nativeSuccessful=false;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\HoldingDeparture;
use Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds;
use Paymenter\Extensions\Servers\Domains\Money\StripeGateway;
// The customer got the payment back twice, by refund and by dispute. Paying the dispute bill returns the second one.
[$renewal,$bill,$id]=$prepareMoneyCase('refund-then-dispute-placeholder');
$renewal->update(['action'=>'renew','state'=>'succeeded','completed_at'=>now()]);
$refund=['id'=>'re_fixtureTwice','payment_intent'=>$id,'amount'=>9000,'currency'=>'usd','status'=>'succeeded','created'=>time()];
$refunds[$refund['id']]=$refund;$deliver('refund.updated',$refund);
$lose('du_fixtureTwice',$id,9000);
$dispute=collect(StripeGateway::disputes($user->fresh()))->firstWhere('dispute','stripe:dispute:du_fixtureTwice');
$blocks=static function()use($renewal,$bill,$clock):array {
    $money=InvoiceMoney::project($bill->fresh());
    return [HoldingDeparture::preview($renewal->domain->fresh(),$clock->now()->getTimestamp())['block']['line']??null,$money['overdrawn'],$money['returnable']];
};
same(['lost',[HoldingDeparture::OWNER_HOLD,true,0]],[$dispute['state'],$blocks()],'The unpaid dispute bill holds the account and the renewal invoice is overdrawn');
$disputeBill=Invoice::findOrFail($dispute['bill_invoice_id']);
$paidBill=$capture($disputeBill,9000);
same(['paid',[]],[$disputeBill->fresh()->status,AccountMoneyHolds::open($user->fresh())],'Paying the dispute bill ends the account hold');
same([HoldingDeparture::STALE,false,0],$blocks(),'The paid dispute bill leaves the renewal invoice settled, so only the registrar read is still due');
same([false,0],DB::transaction(function()use($renewal,$bill):array {
    $money=InvoiceMoney::load(HoldingLocks::take($renewal->domain->fresh()),(int)$bill->id);return [$money['overdrawn'],$money['pool']];
}),'Confirm reads the same settled invoice under its locks');
$refund=['id'=>'re_fixtureBill','payment_intent'=>$paidBill,'amount'=>9000,'currency'=>'usd','status'=>'succeeded','created'=>time()];
$refunds[$refund['id']]=$refund;$deliver('refund.updated',$refund);
same([HoldingDeparture::OVERDRAWN,true,0],$blocks(),'Refunding the dispute bill leaves the invoice overdrawn again');
echo "paired case: paid dispute bill settles the refunded invoice\n";
$nativeSuccessful=true;
