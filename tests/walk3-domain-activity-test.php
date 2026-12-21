<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
require __DIR__.'/Support/staff-operation-fixture.php';
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns;
$op=$held('walk3-activity-placeholder.com');$run($op,'refund');
$events=array_column(array_filter(DomainHistory::entries($op->domain->fresh()),'is_array'),'event');
expect(in_array(\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewHistory::EVENTS['refund'],$events,true),'Activity retains the cancellation');
expect(in_array('Added to account credit',$events,true),'Activity retains the completed payment return');
// The walked order returned to its original payment, so retain that outcome too.
$card=$held('walk3-card-activity-placeholder.com');
$gateway=App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Receipt fixture','type'=>'gateway','enabled'=>true]);
App\Models\InvoiceTransaction::where('invoice_id',$card->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-activity-receipt']);
MoneyReceiptGateway::$lost=false;$run($card,'refund');
$events=array_column(array_filter(DomainHistory::entries($card->domain->fresh()),'is_array'),'event');
expect(in_array(\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewHistory::EVENTS['refund'],$events,true)&&in_array('Refunded',$events,true),'Activity retains cancellation and the original payment refund');
$refundEvent=static fn($op)=>array_values(array_filter(DomainHistory::entries($op->domain->fresh()),
    static fn($row)=>is_array($row)&&($row['__key']??null)==='refund-'.$op->id));
same('Refunded',$refundEvent($card)[0]['event']??null,'The original completed refund has its original-payment label');
// A pending original return must still have no completed money event.
$pending=$held('walk3-pending-activity-placeholder.com');
App\Models\InvoiceTransaction::where('invoice_id',$pending->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-pending-activity']);
MoneyReceiptGateway::$outcome='pending';$run($pending,'refund');MoneyReceiptGateway::$outcome='refunded';
same([],$refundEvent($pending),'A pending original refund has no completed payment event');
// A delayed card refund is timed when Stripe made it, not by the staff close a day earlier.
$refundedAt=$clock->now()->getTimestamp()+86400;$pendingKey='domains:operation:'.$pending->id.':refund:receipt:'.hash('sha256','synthetic-pending-activity');
MoneyReceiptGateway::$returns[$pendingKey]['provider_created_at']=$refundedAt;MoneyReceiptGateway::complete(App\Models\Invoice::findOrFail($pending->invoice_id),$pendingKey);
same($refundedAt,$refundEvent($pending)[0]['time']?->getTimestamp(),'A delayed refund is timed when the money moved');
// A registrar refusal returns the money with no staff close; its row is timed by its native credit.
$auto=$held('walk3-auto-activity-placeholder.com');$auto->update(['safe_code'=>'name_unavailable']);
app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class)->closeRefused(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$auto->server_id)->sole(),false);
$autoCredit=App\Models\InvoiceTransaction::where('invoice_id',$auto->invoice_id)->where('transaction_id','like','domains-credit:'.$auto->id.':refund:%')->sole();
same($autoCredit->created_at->getTimestamp(),$refundEvent($auto)[0]['time']?->getTimestamp(),'An automatic return is timed by its native credit');
// A later closed-invoice receipt has its own gateway-owned return and cannot erase the earlier refund.
$invoice=App\Models\Invoice::findOrFail($card->invoice_id);
App\Models\InvoiceTransaction::create(['invoice_id'=>$invoice->id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-late-activity']);
MoneyReceiptGateway::automatic($invoice,'synthetic-late-activity',100,'pending');
Illuminate\Support\Facades\DB::transaction(function()use($card,$clock):void {
    $domain=$card->domain->fresh();$l=HoldingLocks::take($domain,released:$domain->reservation_name===null);
    expect(ReceiptReturns::adoptClosed($l['operations']->firstWhere('id',$card->id),$l,$clock->now()),'The late receipt gets its own retained return plan');
});
app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class)->creditRejected($card->id);
same(false,ReceiptReturns::settled($card->fresh()),'The late return is still pending for retry settlement');
same('Refunded',$refundEvent($card)[0]['event']??null,'A pending late return retains the earlier completed refund');
// Settle the later receipt as credit to prove it cannot change the earlier refund destination label.
MoneyReceiptGateway::credit($invoice,'synthetic-late-activity:excess');
app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class)->creditRejected($card->id);
same(true,ReceiptReturns::settled($card->fresh()),'The later return has settled');
same('Refunded',$refundEvent($card)[0]['event']??null,'Later account credit cannot relabel the original payment refund');
$nativeSuccessful=true;
