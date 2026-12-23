<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native billing with synthetic registrar evidence.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;
[$op]=$prepare(placeholderComFixtureName('owner-calendar-placeholder.com'));
$d=$op->domain()->firstOrFail();
same('succeeded',$reconcile->run($op->id)->state,'Registration confirms the registrar expiry');
$d=$d->fresh();$server=$d->service->product->server;
foreach(['domains_issue_days'=>30,'domains_due_days'=>7] as $key=>$days){$server->settings()->updateOrCreate(['key'=>$key],['value'=>$days,'type'=>'integer']);}
$clock->instant=new DateTimeImmutable('2027-09-01T12:00:00Z');
$expected=['expiry'=>'2027-10-18','issue'=>'2027-09-18','due'=>'2027-10-11'];
same(null,$owners->present($d->fresh())->renewalDue,'No due date before an invoice is issued');
$summary=(new DomainSummaries())->one($user,$d->id,$clock->now()->getTimestamp());
same([$expected['issue'],$expected['due']],[$summary->renewalIssueAt,$summary->renewalDueAt],'Summary shares billing calendar dates');
// An early invoice is due on the date the calendar gives.
$invoice=$billing->invoice($d->id,$user,1);
same($expected['due'],$invoice->due_at->format('Y-m-d'),'Writer shares the displayed due date');
$renewal=Operation::where('invoice_id',$invoice->id)->sole();
same($invoice->due_at->format('Y-m-d'),$owners->present($d->fresh())->renewalDue,'Exact retained pending invoice owns its due date');
DB::table('domains_operations')->where('id',$renewal->id)->update(['state'=>'held']);
// Staff see no other invoice for a cycle that has one.
Illuminate\Support\Facades\Auth::setUser(staffUser([Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW]));
$staff=static fn():array=>Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($d->fresh());
same(Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::INVOICE['review'],$staff()['Open invoice']['sub']??null,'A held renewal keeps its invoice, under review');
DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'paid']);
foreach(['queued','succeeded'] as $state){
    $renewal->update(['state'=>$state]);
    expect(!array_key_exists('Next invoice',$staff()),'A paid '.$state.' renewal leaves no invoice to chase');
}
DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'cancelled']);
// A paid older cycle does not settle this one.
$renewal->update(['state'=>'rejected','safe_code'=>'renewal_cancelled_unpaid']);
DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'paid']);
$older=$d->fresh();$older->provider_expires_at=$d->provider_expires_at->subYear();
DB::table('domains_operations')->where('id',$renewal->id)->update(['base_expires_at'=>$older->provider_expires_at,'operation_key'=>RenewalCycles::key($older),'safe_code'=>null]);
expect(!isset($staff()['Open invoice']),'A paid older cycle is not the invoice of this one');
// Fully returned funding with replacement authority no longer pays for the current cycle.
DB::table('domains_operations')->where('id',$renewal->id)->update(['base_expires_at'=>$d->provider_expires_at,'operation_key'=>RenewalCycles::key($d)]);
$renewal->refresh()->update(['state'=>'held','safe_code'=>'renewal_funding_or_authority']);
DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'pending']);
App\Helpers\ExtensionHelper::addPayment($invoice->fresh(),null,$renewal->amount);
$refundStaff=staffUser(['admin.domains.manage','admin.invoices.update']);
(new \Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock))->refundHeld($refundStaff,$renewal->id,'service_cancelled');
Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements::recoverDomain($d->fresh(),$clock);
same('paid',$invoice->fresh()->status,'A refunded invoice retains its native paid status');
expect(Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements::reviewed($renewal->fresh(),$d->fresh()),'Returned funding releases this cycle for replacement');
// A late payment on an early renewal closed unpaid becomes credit, not funding for this cycle.
$closedInvoice=$billing->invoice($d->id,$user,1);
$closedRenewal=Operation::where('invoice_id',$closedInvoice->id)->sole();
DB::transaction(fn()=>$closedInvoice->update(['status'=>'cancelled']));$cycles->closeEarlyUnpaid($d->id);
same('renewal_cancelled_unpaid',$closedRenewal->fresh()->safe_code,'The cancelled early renewal closes unpaid');
App\Helpers\ExtensionHelper::addPayment($closedInvoice->id,null,$closedRenewal->amount);
(new \Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock))->creditRejected($closedRenewal->id);
same('cancelled',$closedInvoice->fresh()->status,'A late receipt leaves the closed invoice cancelled');
expect(MoneyFacts::lateReturns($closedRenewal->fresh())!==[],'The closed renewal payment is returned as account credit');
$nativeSuccessful=true;echo "Owner renewal schedule passed.\n";
