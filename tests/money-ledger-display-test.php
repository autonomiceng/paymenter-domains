<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/operation-fixture.php';
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
use App\Models\{Gateway,Invoice,InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\PendingOrder;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns, Refunds};
$gateway=Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic receipt','type'=>'gateway','enabled'=>true]);
$op=$new('ledger-display-placeholder.com');$op->update(['state'=>'held','safe_code'=>'staff_review']);
DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic_display']);
MoneyReceiptGateway::$lost=false;MoneyReceiptGateway::$outcome='refunded';
$refunds=new Refunds($clock);$staff=commerceUser();$staff->update(['role_id'=>\App\Models\Role::create(['name'=>'Display fixture','permissions'=>['admin.domains.view','admin.domains.manage','admin.invoices.update']])->id]);
$refunds->refundHeld($staff,$op->id,'customer_cancelled');$op->refresh();
$before=$nativeMoney();
expect(InvoiceMoney::project((int)$op->invoice_id)['settled'],'Completed refund is settled');
same(null,OperationActions::refundPending($op,'guard_refused'),'Settled refund has no unfinished warning');
same($before,$nativeMoney(),'Display reads write no native money');
// An unmatched native reversal invalidates a completed local result. Display must keep this check visible.
InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>'-0.01','fee'=>'0.00','status'=>'succeeded','transaction_id'=>'synthetic_unmatched']);
$before=$nativeMoney();
same(ReceiptReturns::REVIEW,ReceiptReturns::summary($op),'A completed result cannot hide an invoice deficit');
same('review',PendingOrder::order($op->domain->fresh(),$op,Invoice::find($op->invoice_id))['money'][0]??null,'Customer projection does not claim a deficit is fully returned');
expect(OperationActions::refundPending($op,'guard_refused')!==null,'A deficit retains the staff refund check');
same($before,$nativeMoney(),'Deficit display reads write no native money');
// A kept peer leaves money on the invoice after this operation's refund finishes.
$kept=$new('ledger-kept-placeholder.com');$kept->update(['state'=>'succeeded']);
$peer=$new('ledger-returned-placeholder.com');
DB::table('domains_operations')->where('id',$peer->id)->update(['invoice_id'=>$kept->invoice_id]);$peer->refresh();
$payment=InvoiceTransaction::where('invoice_id',$kept->invoice_id)->sole();
DB::table('invoice_transactions')->where('id',$payment->id)->update(['amount'=>'5.00','gateway_id'=>$gateway->id,'transaction_id'=>'synthetic_kept']);
$peer->update(['state'=>'rejected']);MoneyFacts::authorize($peer,(int)$staff->id,'customer_cancelled');$creditId=MoneyFacts::creditOf($peer);
// The peer's card return of $3.00 completed as gateway account credit.
$returnKey='domains:operation:'.$peer->id.':refund:receipt:'.hash('sha256','synthetic_kept');
MoneyReceiptGateway::$returns[$returnKey]=['state'=>'pending','amount_minor'=>300,'refund_id'=>null,'key'=>'fixture-return:'.$returnKey,'receipt'=>'synthetic_kept'];
MoneyReceiptGateway::credit(Invoice::findOrFail($kept->invoice_id),$returnKey);MoneyFacts::retainQuietly($peer,'original_payment');
$record=InvoiceMoney::project((int)$peer->invoice_id);
same([200,false],[$record['pool'],$record['settled']],'Kept peer retains its share of the invoice');
$before=$nativeMoney();
$order=PendingOrder::order($peer->domain->fresh(),$peer,Invoice::find($peer->invoice_id));
same('credited',$order['money'][0],'Completed peer credit stays returned with kept invoice money');
same('cancelled',PendingOrder::orderStatus(['registration_rejected',null],$peer->domain,$order)[0],'Completed peer refund stays cancelled');
same(null,OperationActions::refundPending($peer,'guard_refused'),'Kept peer causes no unfinished refund warning');
\Illuminate\Support\Facades\Auth::login($staff);
$grants=\Paymenter\Extensions\Servers\Domains\Staff\Access\StaffGrants::current();
$facts=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::for($peer->fresh(),$grants);
expect(($facts['refund']??null)!==null&&$facts['refund']!==ReceiptReturns::REVIEW[0],'Staff facts retain the completed credited return');
same($before,$nativeMoney(),'Shared-invoice display remains read only');
// A lost dispute removed the returned credit; the removal is recorded on the kept peer, not on the returned order.
MoneyFacts::hold($kept,MoneyFacts::loss('synthetic_display_removed',(int)$payment->id,300,300,300,$creditId,$clock->now()->format(DATE_ATOM)));
$order=PendingOrder::order($peer->domain->fresh(),$peer->fresh(),Invoice::find($peer->invoice_id));
same([ReceiptReturns::REVIEW,'review'],[ReceiptReturns::summary($peer->fresh()),$order['money'][0]],'Credit removed on a peer is not shown as spendable credit');
// G8: a pure account-credit return stays in review while invoice money is blocked.
$credited=$new('ledger-credit-placeholder.com');$creditPayment=InvoiceTransaction::where('invoice_id',$credited->invoice_id)->sole();
$creditMinor=\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($credited->amount);
$credited->update(['state'=>'rejected','safe_code'=>'refund_approved']);
MoneyFacts::retain($credited,MoneyFacts::credit(MoneyFacts::creditOf($credited),[(int)$creditPayment->id=>$creditMinor]));
$creditOrder=static fn()=>PendingOrder::order($credited->domain->fresh(),$credited->fresh(),Invoice::find($credited->invoice_id));
same(['credited','cancelled'],[$creditOrder()['money'][0],PendingOrder::orderStatus(['registration_rejected',null],$credited->domain,$creditOrder())[0]],'Safe account credit stays an ordinary cancellation');
$stored=MoneyFacts::stored($credited);
MoneyFacts::hold($credited,MoneyFacts::loss('synthetic_credit_removed',(int)$creditPayment->id,$creditMinor,$creditMinor,$creditMinor,null,$clock->now()->format(DATE_ATOM)));
same(['review','needs_review'],[$creditOrder()['money'][0],PendingOrder::orderStatus(['registration_rejected',null],$credited->domain,$creditOrder())[0]],'Removed account credit is not offered as spendable');
MoneyFacts::restore($credited,$stored); // Decision rows are append-only; restore the stored facts.
InvoiceTransaction::create(['invoice_id'=>$credited->invoice_id,'amount'=>'-0.01','fee'=>'0.00','status'=>'succeeded','transaction_id'=>'synthetic_credit_unmatched']);
same(['review','needs_review'],[$creditOrder()['money'][0],PendingOrder::orderStatus(['registration_rejected',null],$credited->domain,$creditOrder())[0]],'Blocked invoice money keeps account credit in review');
$nativeSuccessful=true;
