<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
ini_set('memory_limit','256M');
const NATIVE_PAID_PAIR=true; require dirname(__DIR__).'/native-paid-boundary-test.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, StripeGateway};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};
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
// Retain the payment of a historical cancelled invoice with no return on its books.
[, $bill, $id] = $prepareMoneyCase('cancelled-with-inquiry-placeholder');
$bill->updateQuietly(['status'=>'cancelled']);
$inquiry = ['id'=>'du_fixtureInquiry', 'payment_intent'=>$id, 'amount'=>60, 'currency'=>'usd', 'status'=>'warning_needs_response'];
$disputes[$inquiry['id']] = $inquiry;
$deliver('charge.dispute.created', $inquiry);
$win = ['id'=>'du_fixtureWin', 'payment_intent'=>$id, 'amount'=>100, 'currency'=>'usd', 'status'=>'won'];
$disputes[$win['id']] = $win;
$deliver('charge.dispute.closed', $win);
$reversals = StripeGateway::checked(StripeGateway::discover()[0])->reversals($bill->fresh(), $id);
$remainingCash = $gateway->displayRefundAmount(9000, $bill->currency_code, $bill);
$nextStep = collect($reversals)->firstWhere('status', 'won')['next_step'] ?? '';
expect(str_contains($nextStep, $remainingCash), 'A dispute win reports '.$remainingCash.' as cash on the cancelled invoice: '.$nextStep);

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
// The invoice also charges for something else, so AE Stripe can name the cancelled line only by the words of its credit note.
same((int)$op->invoice_item_id,\Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal::cancelledOrder($bill->fresh(),$waiver,$bill->currency_code)?->id,'AE Stripe recognizes the waived line');
echo "paired case: outstanding outside return and residual share\n";

$deployment=config()->getMany(['domains.enom_identity.environment']);config(['domains.enom_identity.environment'=>'test']);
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
use Paymenter\Extensions\Servers\Domains\Holding\Retention\HoldingDeparture;
use Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds;
// The customer got the payment back twice, by refund and by dispute, and is billed for the second one.
[$renewal,$bill,$id]=$prepareMoneyCase('refund-then-dispute-placeholder');
$renewal->update(['action'=>'renew','state'=>'succeeded','completed_at'=>now()]);
$refund=['id'=>'re_fixtureTwice','payment_intent'=>$id,'amount'=>9000,'currency'=>'usd','status'=>'succeeded','created'=>time()];
$refunds[$refund['id']]=$refund;$deliver('refund.updated',$refund);
$lose('du_fixtureTwice',$id,9000);
$dispute=collect(StripeGateway::disputes($user->fresh()))->firstWhere('dispute','stripe:dispute:du_fixtureTwice');
$disputeBill=Invoice::findOrFail($dispute['bill_invoice_id']);
// The first blocking line, then what the invoice itself says: only its own payments change that.
$blocks=static function($renewal,Invoice $bill)use($clock):array {
    $money=InvoiceMoney::project($bill->fresh());
    return [HoldingDeparture::preview($renewal->domain->fresh(),$clock->now()->getTimestamp())['block']['line']??null,$money['deficit'],$money['recoveredElsewhere'],$money['returnable']];
};
same([HoldingDeparture::OWNER_HOLD,9000,0,0],$blocks($renewal,$bill),'The unpaid dispute bill holds the account');
AccountMoneyHolds::release($staff,(int)$user->id,AccountMoneyHolds::key($dispute['dispute']));
same([HoldingDeparture::OVERDRAWN,9000,0,0],$blocks($renewal,$bill),'A released hold still blocks while the bill is unpaid');
$paidBill=$capture($disputeBill,9000);
same('paid',$disputeBill->fresh()->status,'The customer pays the dispute bill');
// This fixture has no registrar absence read, so that line is the last one left.
same([HoldingDeparture::STALE,9000,0,0],$blocks($renewal,$bill),'The paid bill opens the money check and leaves the invoice as it was');
$extra=App\Models\InvoiceTransaction::create(['invoice_id'=>$bill->id,'amount'=>'-5.00','status'=>App\Enums\InvoiceTransactionStatus::Succeeded,'transaction_id'=>'synthetic-extra']);
same([HoldingDeparture::OVERDRAWN,9500,0,0],$blocks($renewal,$bill),'A deficit beyond the closed dispute still blocks');
DB::table('invoice_transactions')->where('id',$extra->id)->delete();
// Stripe gives back part of the loss and staff return that part of the bill.
$lose('du_fixtureTwice',$id,6000);
$refund=['id'=>'re_fixtureBill','payment_intent'=>$paidBill,'amount'=>3000,'currency'=>'usd','status'=>'succeeded','created'=>time()];
$refunds[$refund['id']]=$refund;$deliver('refund.updated',$refund);
same([HoldingDeparture::STALE,6000,0,0],$blocks($renewal,$bill),'A returned overpayment on the bill changes neither the check nor the invoice');
// One settled loss does not stand in for another payment's unpaid one on the same invoice.
$renewal=$new('two-disputes-placeholder.com',false);$bill=Invoice::findOrFail($renewal->invoice_id);
$line=PricingRule::minor($bill->total);$first=$capture($bill,$line-180);$second=$capture($bill,180,'b');
same('paid',$bill->fresh()->status,'Two card payments pay one renewal');
$renewal->update(['action'=>'renew','state'=>'succeeded','completed_at'=>now()]);
$bills=static fn(string $id):array=>collect(StripeGateway::disputes($user->fresh()))->firstWhere('dispute','stripe:dispute:'.$id);
$lose('du_fixtureFirst',$first,$line-180);$capture(Invoice::findOrFail($bills('du_fixtureFirst')['bill_invoice_id']),$line-180);
$refund=['id'=>'re_fixtureSecond','payment_intent'=>$second,'amount'=>180,'currency'=>'usd','status'=>'succeeded','created'=>time()];
$refunds[$refund['id']]=$refund;$deliver('refund.updated',$refund);$lose('du_fixtureSecond',$second,180);
AccountMoneyHolds::release($staff,(int)$user->id,AccountMoneyHolds::key('stripe:dispute:du_fixtureSecond'));
same([HoldingDeparture::OVERDRAWN,180,0,0],$blocks($renewal,$bill),'The second dispute still blocks while its bill is unpaid');
$capture(Invoice::findOrFail($bills('du_fixtureSecond')['bill_invoice_id']),180);
same([HoldingDeparture::STALE,180,0,0],$blocks($renewal,$bill),'Both bills paid opens the check');
$extra=App\Models\InvoiceTransaction::create(['invoice_id'=>$bill->id,'amount'=>'-0.01','status'=>App\Enums\InvoiceTransactionStatus::Succeeded,'transaction_id'=>'synthetic-cent']);
same([HoldingDeparture::OVERDRAWN,181,0,0],$blocks($renewal,$bill),'A shortfall outside the card payments blocks, however large the closed losses');
DB::table('invoice_transactions')->where('id',$extra->id)->delete();
// A renewal refunded before it was sent ends rejected and opens the same way.
$unsent=$new('refund-unsent-then-dispute-placeholder.com',false);$bill=Invoice::findOrFail($unsent->invoice_id);$line=PricingRule::minor($bill->total);
$unsent->update(['state'=>'held','safe_code'=>'staff_review']);$id=$capture($bill,$line);
$refund=['id'=>'re_fixtureUnsent','payment_intent'=>$id,'amount'=>$line,'currency'=>'usd','status'=>'succeeded','created'=>time()];
$refunds[$refund['id']]=$refund;$deliver('refund.updated',$refund);
app(Refunds::class)->refundHeld($staff,$unsent->id,'customer_cancelled');
$unsent->refresh()->update(['action'=>'renew']);$lose('du_fixtureUnsent',$id,$line);
$dispute=collect(StripeGateway::disputes($user->fresh()))->firstWhere('dispute','stripe:dispute:du_fixtureUnsent');
same(['rejected',HoldingDeparture::OWNER_HOLD],[$unsent->state,$blocks($unsent,$bill)[0]],'The unsent renewal waits for its dispute bill');
$capture(Invoice::findOrFail($dispute['bill_invoice_id']),$line);
same([HoldingDeparture::STALE,$line,0,0],$blocks($unsent,$bill),'Its paid bill opens the check');
echo "paired case: a paid dispute bill opens the departure check\n";
$nativeSuccessful=true;

$nativeSuccessful=false;
// One more state: an outside refund still on its way.
[,$bill,$id]=$prepareMoneyCase('list-pending-placeholder');
$refund=['id'=>'re_fixtureListed','payment_intent'=>$id,'amount'=>3000,'currency'=>'usd','status'=>'pending','created'=>time()];
$refunds[$refund['id']]=$refund;$deliver('refund.updated',$refund);
// Every invoice the cases above left: paid, unpaid, refunded, returned as credit, lost disputes with and without a paid bill.
$ids=Invoice::orderBy('id')->pluck('id');$queries=0;
DB::listen(static function()use(&$queries):void{$queries++;});
$alone=static fn():array=>$ids->mapWithKeys(static function(int $id):array{try{return [$id=>InvoiceMoney::project($id)];}catch(Throwable){return [$id=>null];}})->all();
$listed=static function($ids)use(&$queries):array{
    $before=$queries;$rows=App\Models\InvoiceTransaction::with('gateway')->whereIn('invoice_id',$ids)->orderBy('id')->get();
    return [InvoiceMoney::projectBatch(Invoice::whereIn('id',$ids)->orderBy('id')->get(),$rows,InvoiceMoney::peers($ids->all())),$queries-$before];
};
$plain=static fn(array $money):array=>array_map(static fn($record)=>json_encode($record,JSON_THROW_ON_ERROR),$money);
$single=$alone();[$list,$many]=$listed($ids);
$kinds=['settled'=>InvoiceMoney::settled(...),'held'=>static fn($m)=>array_sum(InvoiceMoney::heldFor($m,array_key_first($m['receipts'])))>0,'overdrawn'=>static fn($m)=>$m['deficit']>0,
    'returned'=>static fn($m)=>$m['ledger']!==[],'no Stripe payment'=>static fn($m)=>$m['receipts']===[]];
foreach($kinds as $kind=>$is){expect(array_filter($single,static fn($m)=>$m!==null&&($kind==='held'&&$m['receipts']===[]?false:$is($m)))!==[],'The list holds an invoice that is '.$kind);}
same($plain($single),$plain($list),'Every invoice reads the same alone and in a list');
[,$few]=$listed($ids->filter(static fn($id)=>($single[$id]['ledger']??[])!==[])->take(2)->values());
same($few,$many,'Reading '.count($ids).' invoices takes as many queries as reading two');
// One record AE cannot read stops the whole list read, so every other invoice must still get its own answer.
$damaged=(int)$bill->id;$entry=DB::table('ae_stripe_receipt_entries')->where('payment_intent_id',$id);$kind=$entry->value('kind');
DB::statement('PRAGMA ignore_check_constraints=ON');$entry->update(['kind'=>'damaged']);
try{$gateway->receiptLedgerProjectionFor(Invoice::all());$stopped=false;}catch(Throwable){$stopped=true;}
expect($stopped,'The damaged record stops the list read');
[$list]=$listed($ids);
same([$damaged],array_keys(array_diff_assoc($plain($list),$plain($single))),'A damaged record changes only its own invoice');
same([null,$plain($alone())],[$list[$damaged],$plain($list)],'The damaged invoice stays unknown, as it does alone');
$entry->update(['kind'=>$kind]);DB::statement('PRAGMA ignore_check_constraints=OFF');
same($plain($single),$plain($listed($ids)[0]),'The repaired record reads as before');
echo "paired case: invoices read the same alone and in a list\n";
$nativeSuccessful=true;
