<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
require __DIR__.'/Support/staff-card.php';
require_once __DIR__.'/Support/attempt-phase.php';

use App\Models\{Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Data\{DriverResult, ResultReason};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns, RefundCandidates, Refunds, StaffRefund};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, StepKey};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RefusalKind;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, RequestOffers, StaffOperationReview, StaffReviewRefused};

// A credit note ties the smaller lines. A debit note gives the larger line the only remaining cent.
$prices = [30 => 2000, 20 => 1000, 10 => 1000];
$items = collect($prices)->map(fn (int $price, int $id) => (object) ['id' => $id, 'price' => PricingRule::decimal($price), 'quantity' => 1]);
$adjusted = (new Invoice)->setRelation('items', $items);
foreach ([-2 => [10 => 1000, 20 => 999, 30 => 1999], 1 => [10 => 1000, 20 => 1000, 30 => 2001]] as $note => $expected) {
    same($expected, InvoiceMoney::lineShares($adjusted, array_sum($prices) + $note, []), 'Adjusted debt goes by largest remainder, then lower line ID.');
}

$rights=[...$all,'admin.invoices.view','admin.invoice_transactions.update',Staff::COSTS,StaffHoldingReview::permission('stop')];
$grant=fn(array $permissions)=>$staff->role->update(['permissions'=>$permissions]);
$grant($rights);
$refused=static function(Closure $call):void {
    try { $call(); } catch (StaffReviewRefused) { return; }
    throw new RuntimeException('Unexpected refund authority');
};
$cardFor=static function(Invoice $bill)use($card,$staff):InvoiceTransaction {
    $row=$bill->transactions()->sole();
    DB::table('invoice_transactions')->where('id',$row->id)->update(['gateway_id'=>$card->id,'transaction_id'=>'synthetic_staff_'.$bill->id]);
    Auth::setUser($staff);
    return $row->fresh();
};
$review=fn($row)=>StaffRefund::quote($staff,$row->invoice_id,$row->id,'staff:'.Illuminate\Support\Str::uuid());
$decide=fn($row,$q,$lines)=>StaffRefund::decide($staff,$row->invoice_id,$row->id,$q['ticket'],$lines,'Customer requested a partial refund');
$refunds=app(Refunds::class);
$processing=static fn(bool $on)=>DB::table('domains_accounts')->where('server_id',$product->server_id)->update(['processing_enabled'=>$on]);
$noRetry=static function(Operation $op)use($refunds,$run,$refused):void {
    $op->refresh();
    same([false,false,false],[RefundCandidates::matches($op),RefundCandidates::automatic($op),ReceiptReturns::retryableLine($op)],'No automatic or staff retry candidate');
    $before=[StaffCard::$requests,StaffCard::$sends,nativeFinancialSnapshot($op)];
    $refunds->retryPending($op->id-1,1);
    $refunds->creditRejected($op->id);
    $refused(fn()=>$run($op,'credit'));
    same($before,[StaffCard::$requests,StaffCard::$sends,nativeFinancialSnapshot($op->fresh())],'No waiver, payout or credit after retry');
};

// Two orders and hosting share the original payment. A prior local credit consumes that card even though AE has no row for it.
$cart=commerceCart($user);
commerceAdd($cart,$product,placeholderComFixtureName('staff-peer-placeholder.com'),3);
commerceAdd($cart,$product,placeholderComFixtureName('staff-selected-placeholder.com'));
commerceCheckout($user,$cart)->assertHasNoErrors();
$peer=Domain::where('domain','staff-peer-placeholder.com')->sole()->operations()->sole();
$selected=Domain::where('domain','staff-selected-placeholder.com')->sole()->operations()->sole();
$bill=Invoice::findOrFail($selected->invoice_id);
$hosting=DB::transaction(fn()=>$bill->items()->create(['quantity'=>1,'description'=>'Hosting','price'=>PricingRule::decimal(10000-PricingRule::minor($bill->total))]));
App\Helpers\ExtensionHelper::addPayment($bill->fresh(),null,'100.00');
$row=$cardFor($bill);
$peer->update(['state'=>'rejected']);
MoneyFacts::retain($peer,MoneyFacts::credit(MoneyFacts::creditOf($peer),[$row->id=>1500]));
$id=$selected->invoice_item_id;
$split=[$id=>300,$hosting->id=>700];
$money=InvoiceMoney::project($bill->id);
same([10000,8500,0,0],[$money['T'],$money['held'],$money['returnable'],InvoiceMoney::heldFor($money,$row->id)['card']],'Debt consumes the entire automatic budget');
$before=static fn()=>[nativeFinancialSnapshot($selected->fresh()),$selected->fresh()->getRawOriginal(),$selected->domain->fresh()->getRawOriginal(),
    $selected->domain->service->fresh()->status,OperationAttempts::moneyDecisions([$peer->id,$selected->id]),DB::table(Audit::TABLE)->count(),StaffCard::$sends];
$original=$before();
$q=$review($row);
same([8500,null,'close_unsent','none'],[$q['refundable_minor'],$q['lines'][$id]['cost'],$q['lines'][$id]['effect'],$q['lines'][$hosting->id]['effect']],'Only saved charges are shown and unsent work will close');
same($original,$before(),'Review changes neither request nor payment');
$grant(array_diff($rights,[Staff::COSTS]));
$refused(fn()=>$review($row));
$refused(fn()=>$decide($row,$q,$split));
$withoutStop=array_diff($rights,[StaffHoldingReview::permission('stop')]);
$grant($withoutStop);
$restricted=$review($row)['lines'];
same(['wait',true,0,null,true],[$restricted[$id]['effect'],$restricted[$id]['refusal']!==null,$restricted[$id]['suggested_minor'],
    $restricted[$hosting->id]['refusal'],$restricted[$hosting->id]['suggested_minor']>0],'Missing stop permission disables only the line that would change auto-renew');
$refused(fn()=>$decide($row,$q,$split));
$grant($rights);
StaffCard::$wrongAmount=true;
$refused(fn()=>$decide($row,$q,$split));
same(1,StaffCard::$requests,'Only the authorized decision reached reservation');
same($original,$before(),'Bad gateway proof rolls back closure, service, preference, evidence, audit and reservation');
StaffCard::$wrongAmount=false;
$result=$decide($row,$q,$split);
same([1000,[$id],[$id],1],[$result['amount_minor'],$result['closed_item_ids'],$result['auto_renew_off_item_ids'],StaffCard::$sends],'One summed reservation closes the whole selected request');
same(['rejected','cancelled',false,true],[$selected->fresh()->state,$selected->domain->service->fresh()->status,
    $selected->domain->fresh()->renewal_policy['owner_auto_renew'],$peer->domain->fresh()->renewal_policy['owner_auto_renew']??true],'Other domain keeps its renewal preference');
same($staff->id,DB::table(Audit::TABLE)->where('kind','owner_auto_renew')->value('actor_id'),'Real staff actor changed auto-renew');
$after=$before();
same($result,$decide($row,$q,$split),'Same review replays the original result');
$refused(fn()=>$decide($row,$q,[$id=>400,$hosting->id=>600]));
same([$after,2],[$before(),StaffCard::$requests],'Replay and changed split never call the gateway again');
$grant($withoutStop);
$next=$review($row);
same(null,$next['lines'][$id]['refusal'],'A domain already off needs no stop permission');
$grant($rights);
same([7500,300,700,10000,0],[$next['refundable_minor'],$next['lines'][$id]['returned_minor'],$next['lines'][$hosting->id]['returned_minor'],
    PricingRule::minor($bill->fresh()->total),$bill->adjustmentNotes()->count()],'The prior local credit and each staff share count once while the debt remains');
$noRetry($selected);

// A queued registration still looks unsent on the request row after its worker takes the claim.
$claimed=$new(placeholderComFixtureName('staff-claimed-placeholder.com'));
$payment=$cardFor($claimed->invoice);
$beforeClaim=$review($payment);
expect($claims->claim($claimed->id)!==null,'Worker claimed the unsubmitted request');
same(['queued','wait'],[$claimed->fresh()->state,$review($payment)['lines'][$claimed->invoice_item_id]['effect']],'A claim on the attempt blocks a queued request');
$refused(fn()=>$decide($payment,$beforeClaim,[$claimed->invoice_item_id=>200]));

// The registrar refused this registration or transfer, so the invoice names the refusal and sends staff to the request, and never closes the order itself. A lost
// reply still waits. Renewals move the shared clock, so these orders come first.
foreach(['register','transfer'] as $action){foreach(['refused'=>['held',ResultReason::AccountRefused->value],'lost'=>['uncertain',null]] as $case=>[$outcome,$code]){
    $op=$new(placeholderComFixtureName('staff-'.$action.'-'.$case.'-placeholder.com'),action:$action);$payment=$cardFor($op->invoice);
    $writer->during=$case==='refused'?static fn()=>DriverResult::refused($writer->last->binding,RefusalKind::Account):static fn()=>throw new RuntimeException('Synthetic lost reply');
    $engine->execute($op->id);$writer->during=null;$op=$op->fresh();
    same([$outcome,$code??$op->safe_code],[$op->state,$op->safe_code],'Registrar outcome: '.$action.' '.$case);
    $shown=$review($payment)['lines'][$op->invoice_item_id];$cancel=$case==='refused';
    same(['wait',0,$cancel,$cancel,$cancel],[$shown['effect'],$shown['suggested_minor'],str_contains($shown['refusal']??'',Labels::reason(ResultReason::AccountRefused->value)),
        str_contains($shown['refusal']??'',StaffOperationReview::ACTIONS['refund']),RequestOffers::relevant('refund',$op)],'Invoice Refund says what the registrar answered: '.$action.' '.$case);
}}

// The same paid renewal must wait after send and can be kept once confirmed.
[$op,$domain,$binding,$invoice]=$makeRenewal(placeholderComFixtureName('staff-renew-placeholder.com'));
$payment=$cardFor($invoice);
$line=$op->invoice_item_id;
$old=$review($payment);
$unsent=$old['lines'][$line];
same(['wait',0,true],[$unsent['effect'],$unsent['suggested_minor'],str_contains($unsent['refusal']??'',StaffOperationReview::ACTIONS['refund'])],'An unsent renewal requires cancellation through the request');
$refused(fn()=>$decide($payment,$old,[$line=>200]));
[$renew,$wire,$completion]=$compose($binding);
same('pending',$renew->run($op->id,$wire)->state,'Registrar has accepted the request');
same('wait',$review($payment)['lines'][$line]['effect'],'An unconfirmed term cannot be refunded');
$refused(fn()=>$decide($payment,$old,[$line=>200]));
$state->expiry='2028-10-18'; $state->charge='8.00';
$done=$completion->run($op->id);
same('succeeded',$done->state,'The actual renewal charge and term were confirmed');
$refused(fn()=>$decide($payment,$old,[$line=>200]));
$keep=$review($payment);
same(['keep',$done->cost['actual']],[$keep['lines'][$line]['effect'],$keep['lines'][$line]['cost']],'Show the confirmed renewal charge');
$decide($payment,$keep,[$line=>200]);
$policy=RenewalStop::read($domain->fresh());
same([true,false,'2028-10-18'],[RenewalStop::ownerOff($policy),RenewalStop::blocked($policy),$domain->fresh()->provider_expires_at->format('Y-m-d')],'Keep current term and permit manual renewal');
DB::transaction(fn()=>$invoice->adjustmentNotes()->create(['type'=>'credit','amount'=>'-2.00','description'=>'Separate adjustment','status'=>App\Enums\AdjustmentNoteStatus::Active]));
same($keep['lines'][$line]['share_minor']-200,$review($payment)['lines'][$line]['remaining_minor'],'The later note does not deduct the same refund again');

// A renewal the registrar refused, or one stopped before it was sent, was not bought: staff cancel it through the request. One with a lost reply still waits.
require __DIR__.'/Support/registration-refusal-reply.php';
foreach(['refused'=>[['held','registrar_refused_account'],true],'unsent'=>[['held','renewal_definitely_unsent'],true],'lost'=>[['uncertain','renewal_confirmation_required'],false]] as $case=>[$outcome,$cancel]){
    [$op,,$binding,$invoice]=$makeRenewal(placeholderComFixtureName('staff-renew-'.$case.'-placeholder.com'));$payment=$cardFor($invoice);
    $state->writeReply=$case==='refused'?$accountRefusal('Extend'):null;$state->lost=$case==='lost';
    $stop=$case==='unsent'?AttemptPhase::arm((int)$op->id,StepKey::renew(),'seal',static fn()=>$processing(false)):null;
    [$renew,$wire]=$compose($binding);$renew->run($op->id,$wire);$stop?->fired('Orders go off after the seal');$processing(true);$state->writeReply=null;$state->lost=false;
    same($outcome,[$op->fresh()->state,$op->fresh()->safe_code],'Registrar outcome: '.$case);
    $shown=$review($payment)['lines'][$op->invoice_item_id];
    same(['wait',0,$cancel,$cancel],[$shown['effect'],$shown['suggested_minor'],str_contains($shown['refusal']??'',StaffOperationReview::ACTIONS['refund']),
        RequestOffers::relevant('refund',$op->fresh())],'Invoice Refund sends staff to a step the request offers: '.$case);
}

// A separate, unpaid renewal cannot spend the completed registration's payment. It closes once staff turn Auto-renew off.
[$pending,$domain,,$unpaid]=$makeRenewal(placeholderComFixtureName('staff-unpaid-placeholder.com'),false);
$purchase=$domain->operations()->where('action','register')->sole();
$payment=$cardFor($purchase->invoice);
$quote=$review($payment);
same('keep',$quote['lines'][$purchase->invoice_item_id]['effect'],'An unpaid renewal permits refunding the completed term');
$decide($payment,$quote,[$purchase->invoice_item_id=>200]);
same([true,'cancelled','rejected',0,'Auto-renew turned off'],[RenewalStop::ownerOff(RenewalStop::read($domain->fresh())),$unpaid->fresh()->status,$pending->fresh()->state,$unpaid->transactions()->count(),$pending->fresh()->policy['unpaid_retirement']['reason']??null],
    'Turning Auto-renew off cancels the unpaid renewal and moves none of its money');
$nativeSuccessful=true;
