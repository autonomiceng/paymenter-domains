<?php
// Synthetic saved-method collection; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/reconciliation-fixture.php';
require_once __DIR__.'/Support/renewal-holding.php';
require __DIR__.'/Support/staff-panel.php';
use Paymenter\Extensions\Servers\Domains\Money\Allocations\{PostingSource, RenewalReservation};
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Credit, Gateway, Invoice, Notification, NotificationTemplate, ServiceCancellation};
use Illuminate\Support\Facades\{DB, Log, Mail, Queue};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{Labels, RequestFacts, StaffGrants};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Services\{DomainBilling, HoldingLocks, HolderPricing, NativeDomainGuard, RenewalAutoPay, RenewalCycles, RenewalFunding, FinancialAdjustments};

require __DIR__.'/Support/money-receipt.php';
class DomainRenewalGateway extends MoneyReceiptGateway
{
    public static array $calls = [];
    public static $during = null;
    public static string $mode = 'paid';
    public static ?array $default = null;
    public function autoPayDefault(\App\Models\User $user, bool $lock = false): ?array { return self::$default; }
    public function charge(Invoice $invoice, $amount, BillingAgreement $agreement): bool
    {
        same(0, DB::transactionLevel(), 'Gateway is outside all financial locks');
        $op = Operation::where('invoice_id', $invoice->id)->sole();
        same('uncertain', $op->funding['auto_pay']['status'], 'Attempt committed before gateway call');
        same(null, $op->funding['auto_pay_result'] ?? null, 'No outcome invented before charge');
        self::$calls[] = [$invoice->id, \Paymenter\Extensions\Servers\Domains\Services\PricingRule::decimal(\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)$amount)), $agreement->id];
        if (self::$during) { $hook = self::$during; self::$during = null; $hook($op); }
        if (self::$mode === 'throws') { throw new RuntimeException('Synthetic lost response; private gateway details'); }
        if (self::$mode === 'false') { return false; }
        if (self::$mode === 'paid') { ExtensionHelper::addPayment($invoice, null, $amount); }
        return true;
    }
}
class_alias(DomainRenewalGateway::class, 'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
Queue::fake(); Mail::fake();
$guard = new NativeDomainGuard(new HolderPricing($prices), $clock); $guard->boot();
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);$billing = new DomainBilling($bindings, $guard, $clock,catalogue: $GLOBALS['caps']??null);
$gateway = Gateway::create(['name'=>'Synthetic saved method', 'extension'=>'AeStripe', 'type'=>'gateway', 'enabled'=>true]);
$agreement = BillingAgreement::create(['user_id'=>$user->id, 'gateway_id'=>$gateway->id, 'name'=>'Synthetic card', 'external_reference'=>'synthetic-only']);
$server = $product->server;
foreach (['domains_billing_enabled', 'domains_manual_renewals_enabled'] as $key) {
    $server->settings()->updateOrCreate(['key'=>$key], ['value'=>true, 'type'=>'boolean']);
}
// Each saved-method case needs its own service, invoice history and confirmed registration.
$acquire = reusableRenewalHolding(static function (string $name) use ($prepare, $reconcile): array {
    [$purchase, $binding] = $prepare($name);
    return [$reconcile->run($purchase->id), $binding];
}, $clock, $ports, $offers, $prices, $user);
$holder = static function (string $suffix) use ($acquire, $clock, $agreement) {
    [$original] = $acquire(placeholderComFixtureName('auto-'.$suffix.'-placeholder.com'));
    same('succeeded', $original->state, 'Registration anchor confirmed');
    $d = $original->domain()->firstOrFail();
    $d->service->update(['billing_agreement_id'=>$agreement->id]);
    $clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
    return $d;
};
$operation = static fn (Invoice $i) => Operation::where('invoice_id', $i->id)->sole();
$paidProof = static function (Operation $op): RenewalReservation {
    return DB::transaction(fn () => RenewalFunding::requireCurrent($op->fresh(), HoldingLocks::take($op->domain()->firstOrFail())));
};
$credit = Credit::create(['user_id'=>$user->id, 'currency_code'=>'USD', 'amount'=>'0.00']);
$d = $holder('once');
$issueAttempts = 0; $issueFailures = 1; $issueDomain = $d->id;
Operation::created(static function(Operation $row) use (&$issueAttempts, &$issueFailures, &$issueDomain): void {
    if ($row->action !== 'renew' || $row->domain_id !== $issueDomain) { return; }
    $issueAttempts++; same(1, DB::transactionLevel(), 'Renewal issue owns one outer transaction');
    if ($issueFailures-- > 0) {
        $cause = new PDOException('Synthetic issue deadlock'); $cause->errorInfo = ['40001', 1213, 'Synthetic'];
        throw new Illuminate\Database\QueryException('sqlite', 'synthetic renewal issue', [], $cause);
    }
});
$issueCounts = [Invoice::count(), Operation::count()];
DomainRenewalGateway::$during = static function ($op) use ($billing): void {
    same($op->invoice_id, $billing->invoice($op->domain_id)->id, 'Concurrent-style re-fetch while outcome uncertain reuses invoice');
};
$i = $billing->invoice($d->id); $op = $operation($i);
same([2, $issueCounts[0] + 1, $issueCounts[1] + 1], [$issueAttempts, Invoice::count(), Operation::count()], 'A contended issue rolls back the first debt and retries once');
same(1, count(DomainRenewalGateway::$calls), 'Issued scheduled invoice charges once');
same('paid', $i->fresh()->status, 'Successful native payment marks renewal invoice paid');
same('submitted', $op->funding['auto_pay_result']['status'], 'Gateway acceptance is only submission');
same('awaiting_payment', $op->state, 'Payment alone does not dispatch registrar renewal');
same($op->invoice_id, $paidProof($op)->invoiceId, 'Auto Pay uses existing paid-invoice funding path');
same($i->id, $billing->invoice($d->id)->id, 'Scheduler rerun returns existing invoice');
same($i->id, $billing->invoice($d->id, $user)->id, 'Owner existing path returns same invoice');
same(1, count(DomainRenewalGateway::$calls), 'Neither existing path charges again');
\Illuminate\Support\Facades\Auth::setUser(staffUser([\Paymenter\Extensions\Servers\Domains\Admin\Support\Staff::VIEW]));
$grants = StaffGrants::current();
same(['Auto Pay: submitted', $i->fresh()->number ?: 'Proforma #'.$op->invoice_id, 'Auto Pay: submitted', 'paid'], [RequestFacts::for($op, $grants)['auto_pay'], RequestFacts::for($op, $grants)['invoice'], RequestFacts::for($op, $grants)['invoice_sub'], $i->fresh()->status], 'Staff facts expose charge as the Invoice sub-line');
commerceReject(fn () => $op->update(['funding'=>[]]));
$op->refresh();
commerceReject(fn () => $op->fresh()->update(['funding'=>['auto_pay'=>$op->funding['auto_pay']]]));
$manual = $holder('manual'); $mi = $billing->invoice($manual->id, $user); $mo = $operation($mi);
same('manual_renewal', $mo->funding['auto_pay']['reason'], 'Manual renewal never auto charges');
same($mi->id, $billing->invoice($manual->id)->id, 'Scheduled re-fetch cannot charge a manual invoice');
ExtensionHelper::addPayment($mi, null, $mo->amount);
$manualProof = $paidProof($mo); $autoProof = $paidProof($op);
same([$manualProof->invoiceTotalMinor(), array_sum($manualProof->postings(PostingSource::Payment))],
    [$autoProof->invoiceTotalMinor(), array_sum($autoProof->postings(PostingSource::Payment))],
    'Manual and automatic payment fund the same exact total');
same(1, count(DomainRenewalGateway::$calls), 'Manual invoice paid interactively');
\Paymenter\Extensions\Servers\Domains\Services\RefundProof::requireUnsent($mo->fresh(), $manual);
\Paymenter\Extensions\Servers\Domains\Services\RefundProof::requireUnsent($op->fresh(), $d);

$full = $holder('credit'); $credit->update(['amount'=>'100.00']); $fi = $billing->invoice($full->id);
same('paid', $fi->fresh()->status, 'Full account credit settles invoice');
same('invoice_settled', $operation($fi)->funding['auto_pay']['reason'], 'Credit settlement skips Auto Pay');
same(1, count(DomainRenewalGateway::$calls), 'Full credit makes no gateway call');
$credit->update(['amount'=>'0.00']); $partial = $holder('small-credit'); $credit->update(['amount'=>'2.00']); $pi = $billing->invoice($partial->id);
same(200, \Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)$credit->fresh()->amount), 'Insufficient account credit is left untouched as in native cron');
same($operation($pi)->amount, DomainRenewalGateway::$calls[1][1], 'Unapplied partial credit charges full remaining balance');
$credit->update(['amount'=>'0.00']);

// Interleave native financial/preference changes between invoice commit and charge authority refresh.
$beforeCharge = null;
Operation::updated(static function (Operation $row) use (&$beforeCharge): void {
    if ($beforeCharge && $row->wasChanged('funding') && isset($row->funding['auto_pay']) && !isset($row->funding['auto_pay_result'])) {
        $hook = $beforeCharge; $beforeCharge = null;
        DB::afterCommit(static fn () => $hook($row));
    }
});
$partial = $holder('remainder');
$beforeCharge = static fn ($op) => ExtensionHelper::addPayment($op->invoice_id, null, '2.00', isCreditTransaction:true);
$ri = $billing->invoice($partial->id);
same('8.40', DomainRenewalGateway::$calls[2][1], 'Native charge uses current invoice remainder after partial credit payment');
same('paid', $ri->fresh()->status, 'Remainder payment fully funds invoice');
same($ri->id, $paidProof($operation($ri))->invoiceId, 'Partial credit plus charge uses unchanged funding path');

// Native failure notification is exercised with its real helper and an enabled synthetic app template.
NotificationTemplate::updateOrCreate(['key'=>'invoice_payment_failed'], ['enabled'=>true,
    'subject'=>'Synthetic failure', 'body'=>'Synthetic failure', 'in_app_title'=>'Synthetic payment failed',
    'in_app_body'=>'Pay invoice manually', 'mail_enabled'=>'never', 'in_app_enabled'=>'force']);
$warnings = [];
Log::listen(static function ($event) use (&$warnings): void { if ($event->level === 'warning') { $warnings[] = [$event->message, $event->context]; } });
$cycles = new RenewalCycles($bindings, $clock);
$failed = $holder('failure'); DomainRenewalGateway::$mode = 'throws'; $count = count(DomainRenewalGateway::$calls);
$notifications = Notification::count(); $failInvoice = $billing->invoice($failed->id); $failOp = $operation($failInvoice);
same($count+1, count(DomainRenewalGateway::$calls), 'Throwing charge attempted once');
same('pending', $failInvoice->fresh()->status, 'Failed charge leaves invoice pending');
same(['status'=>'unknown'], array_diff_key($failOp->funding['auto_pay_result'], ['at'=>true]), 'Lost response remains unknown');
same($notifications, Notification::count(), 'Unknown collection sends no payment-failed notification');
same([['Domains renewal Auto Pay outcome unknown; staff review required.', []]], $warnings, 'Warning contains no customer data or exception details');
same(['Auto Pay: result missing. Check your payment gateway for this charge before taking payment again.', 'pending'], [RequestFacts::for($failOp, $grants)['auto_pay'], $failInvoice->fresh()->status], 'Unknown collection visible to staff');
commerceReject(fn () => $cycles->retireUnpaid($failOp->id));
commerceReject(fn () => $cycles->retireUnpaid($failOp->id));
same('pending', $failInvoice->fresh()->status, 'Unknown charge cannot retire unpaid debt');
ExtensionHelper::addPayment($failInvoice, null, $failOp->amount, transactionId:'late-unknown');
same($failOp->invoice_id, $paidProof($failOp)->invoiceId, 'Late lost-response settlement funds the original invoice');
same('unknown', $failOp->fresh()->funding['auto_pay_result']['status'], 'Late settlement preserves synchronous result');
commerceReject(fn () => $cycles->retireUnpaid($failOp->id));
$billing->invoice($failed->id); same($count+1, count(DomainRenewalGateway::$calls), 'Failed charge never automatically retries');
expect(!str_contains(serialize($failOp->funding), 'private gateway'), 'No exception text retained');

// Gateway retries get current Domains authority, never an inferred native service reference.
app()->instance(\Paymenter\Extensions\Servers\Domains\Services\AccountBindings::class,$bindings);
$ctxDomain=$holder('retry-context');DomainRenewalGateway::$mode='false';$ctxInvoice=$billing->invoice($ctxDomain->id);$ctxOp=$operation($ctxInvoice);
$autopay=new RenewalAutoPay($clock);$context=$autopay->renewalAutoPayContext($ctxInvoice->id);
same(['service_id'=>(int)$ctxDomain->service_id,'agreement_id'=>(int)$agreement->id,'operation_id'=>(int)$ctxOp->id,'operation_key'=>$ctxOp->operation_key,
    'generation'=>$ctxDomain->authority_generation,'cutoff'=>(new DateTimeImmutable($ctxOp->policy['calendar']['due'].'T00:00:00Z'))->getTimestamp()],$context,'Minimal current retained authority and strict cutoff');
// The existing native fixture exercises the real owner write and SQL lock modes, which model fakes cannot prove.
// A gateway freezes context before its payment transaction; owner revocation must block its retry.
\Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
$ownerAutoRenew=new \Paymenter\Extensions\Servers\Domains\Services\OwnerAutoRenew($clock);
$queries=[];$capture=true;DB::listen(static function($query)use(&$queries,&$capture):void{if($capture){$queries[]=$query->sql;}});
same(true,DB::transaction(fn()=>$autopay->renewalAutoPayStillAllowed($ctxInvoice->id,$context)),'Frozen renewal context permits the payment-time read');
$capture=false;$ownerAutoRenew->set($user,$ctxDomain->id,false);$capture=true;
same(false,DB::transaction(fn()=>$autopay->renewalAutoPayStillAllowed($ctxInvoice->id,$context)),'Owner Auto-renew Off after frozen context refuses another debit');
$capture=false;
expect($queries!==[] && count(array_filter($queries,static fn($sql)=>!str_starts_with(strtolower($sql),'select ')||str_contains(strtolower($sql),'for update')))===0,'Payment-time authority adds only plain reads, with no locks or writes');
$ownerAutoRenew->set($user,$ctxDomain->id,true);
$outcomeContexts=[];
foreach(['unknown','submitted'] as $status){
    DB::table('domains_operations')->where('id',$ctxOp->id)->update(['funding'=>encrypt(json_encode([...$ctxOp->funding,'auto_pay_result'=>['status'=>$status]]),false)]);
    $outcomeContexts[$status]=$autopay->renewalAutoPayContext($ctxInvoice->id);
}
same(['unknown'=>null,'submitted'=>null],$outcomeContexts,'Unresolved or submitted collection withdraws automatic collection authority');
$inFlightFunding=$ctxOp->funding;unset($inFlightFunding['auto_pay_result']);
DB::table('domains_operations')->where('id',$ctxOp->id)->update(['funding'=>encrypt(json_encode($inFlightFunding),false)]);
same($context,$autopay->renewalAutoPayContext($ctxInvoice->id),'First confirmation without a result retains context; gateway owns attempt proof');
DB::table('domains_operations')->where('id',$ctxOp->id)->update(['funding'=>encrypt(json_encode($ctxOp->funding),false)]);
$server->settings()->updateOrCreate(['key'=>'domains_billing_enabled'],['value'=>false,'type'=>'boolean']);
same(null,$autopay->renewalAutoPayContext($ctxInvoice->id),'Turning off scheduled renewals withdraws retry authority');
$server->settings()->updateOrCreate(['key'=>'domains_billing_enabled'],['value'=>true,'type'=>'boolean']);
$ctxDomain->service->update(['billing_agreement_id'=>null]);same(null,$autopay->renewalAutoPayContext($ctxInvoice->id),'Changed selected method cannot reuse authority');$ctxDomain->service->update(['billing_agreement_id'=>$agreement->id]);
$contextTime=$clock->instant;$clock->instant=(new DateTimeImmutable('@'.$context['cutoff']));same(null,$autopay->renewalAutoPayContext($ctxInvoice->id),'Cutoff equality refuses collection');$clock->instant=$contextTime;
ExtensionHelper::addPayment($ctxInvoice,null,$ctxOp->amount);same(null,$autopay->renewalAutoPayContext($ctxInvoice->id),'Settled invoice withdraws collection authority');

// Crash after accepted charge but before result persistence leaves uncertainty, never a retry.
$uncertain = $holder('uncertain'); DomainRenewalGateway::$mode = 'pending'; $rejectResult = true;
Operation::updating(static function (Operation $row) use (&$rejectResult): void {
    if ($rejectResult && isset($row->funding['auto_pay_result']) && ($row->funding['auto_pay_result']['status']??null)==='submitted') {
        $rejectResult = false; throw new RuntimeException('Synthetic persistence interruption');
    }
});
try { $billing->invoice($uncertain->id); throw new LogicException('Expected persistence failure'); }
catch (RuntimeException $e) { same('Synthetic persistence interruption', $e->getMessage(), 'Failure occurred after gateway return'); }
$uncertainOp = $uncertain->operations()->where('action','renew')->sole();
same('uncertain', $uncertainOp->funding['auto_pay']['status'], 'Precharge marker survives interrupted result write');
same(null, $uncertainOp->funding['auto_pay_result']??null, 'Uncertain outcome is not manufactured');
$count = count(DomainRenewalGateway::$calls); $billing->invoice($uncertain->id);
same($count, count(DomainRenewalGateway::$calls), 'Uncertain marker blocks scheduler retry');
same('Auto Pay: result missing. Check your payment gateway for this charge before taking payment again.', Labels::autoPay($uncertainOp->funding['auto_pay']), 'Staff sees the uncertain charge as Missing');
expect(!RenewalCycles::virgin($uncertainOp), 'Unresolved collection is not unattempted');
expect(!FinancialAdjustments::unattemptedFunding($uncertainOp), 'Unresolved funding blocks unpaid retirement');
commerceReject(fn () => $cycles->retireUnpaid($uncertainOp->id));
commerceReject(fn () => $cycles->retireUnpaid($uncertainOp->id));
same('pending', Invoice::findOrFail($uncertainOp->invoice_id)->status, 'Interrupted result keeps original debt active');
// Retained cancelled debt from the prior release still cannot create another collection.
$old = clone $uncertainOp;
$old->state = 'rejected'; $old->safe_code = 'renewal_cancelled_unpaid';
$old->attempt = ['seal'=>'absent', 'send_state'=>'definitely_unsent', 'disposition'=>'rejected', 'rejection_basis'=>'definitely_unsent',
    'terminal'=>['operation_key'=>$old->operation_key, 'generation'=>$old->authority_generation, 'invoice_id'=>$old->invoice_id, 'transactions'=>[]]];
$old->completed_at = $clock->now();
$l = DB::transaction(fn () => HoldingLocks::take($uncertain));
$l['operations'] = $l['operations']->map(fn ($row) => $row->id === $old->id ? $old : $row);
$l['invoices']->firstWhere('id', $old->invoice_id)->status = 'cancelled';
commerceReject(fn () => RenewalCycles::next($l));

$declined = $holder('declined'); DomainRenewalGateway::$mode = 'false';
$count = count(DomainRenewalGateway::$calls); $notifications = Notification::count();
$finalized = []; Illuminate\Support\Facades\Event::listen(App\Events\Invoice\Finalized::class, function ($e) use (&$finalized) { $finalized[] = (int) $e->invoice->id; });
$di = $billing->invoice($declined->id); $declinedOp = $operation($di);
same([(int) $di->id], $finalized, 'An open renewal invoice sends the new invoice mail and bell row once');
$current = Paymenter\Extensions\Servers\Domains\Services\DomainStates::cycle($declined->fresh(), Paymenter\Extensions\Servers\Domains\Services\DomainStateInputs::one($declined->fresh()), $clock->now())['current'];
same(true, $current['declined'] ?? false, 'The owner page says the Auto Pay charge failed');
same(['status'=>'declined','notification'=>'requested'], array_diff_key($declinedOp->funding['auto_pay_result'], ['at'=>true]), 'False return is a definite decline');
same($notifications+1, Notification::count(), 'Decline requests the native payment-failed notification');
same('pending', $di->fresh()->status, 'Declined invoice stays pending');
$billing->invoice($declined->id); $billing->invoice($declined->id);
same($count+1, count(DomainRenewalGateway::$calls), 'Declined method never retries automatically');
expect(RenewalCycles::virgin($declinedOp), 'Definite decline permits unpaid retirement');
$cycles->retireUnpaid($declinedOp->id);
$replacement = $billing->invoice($declined->id, $user);
expect($replacement->id !== $di->id, 'Definite decline allows a distinct replacement debt');
same($replacement->id, $billing->invoice($declined->id)->id, 'Replacement reused without collection');
same($count+1, count(DomainRenewalGateway::$calls), 'Interactive replacement makes no second charge');

foreach (['failed', 'charged', 'unknown', 'submitted', 'unexpected'] as $status) {
    $legacy = clone $uncertainOp; $legacy->funding = [...$legacy->funding, 'auto_pay_result'=>['status'=>$status]];
    expect(!RenewalCycles::virgin($legacy), 'Unresolved or legacy result refuses retirement: '.$status);
}

$submitted = $holder('submitted'); DomainRenewalGateway::$mode = 'pending';
$si = $billing->invoice($submitted->id); $submittedOp = $operation($si); $result = $submittedOp->funding['auto_pay_result'];
$count = count(DomainRenewalGateway::$calls);
same(['Auto Pay: submitted','Auto Pay: submitted'],[RequestFacts::for($submittedOp,$grants)['auto_pay'],RequestFacts::for($submittedOp,$grants)['invoice_sub']],'Submitted Auto Pay labels agree');
same('Auto Pay: charged',Labels::autoPay(['status'=>'charged']),'Legacy charged label remains supported');
staffPanel();$autoPayStaff=staffUser(['admin.domains.view']);
Livewire\Livewire::actingAs($autoPayStaff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$submittedOp->id])->assertSee('Auto Pay: submitted')->assertSee($si->fresh()->number ?: 'Proforma #'.$si->id);

same('submitted', $result['status'], 'Accepted payment can still be pending');
same(['Auto Pay: submitted', 'pending'], [RequestFacts::for($submittedOp, $grants)['auto_pay'], $si->fresh()->status], 'Submission is not shown as paid');
commerceReject(fn () => $cycles->retireUnpaid($submittedOp->id));
ExtensionHelper::addProcessingPayment($si, null, $submittedOp->amount, transactionId:'asynchronous-charge');
same(['Auto Pay: submitted', 'pending'], [RequestFacts::for($submittedOp, $grants)['auto_pay'], $si->fresh()->status], 'Processing remains pending');
ExtensionHelper::addFailedPayment($si, null, $submittedOp->amount, transactionId:'asynchronous-charge');
same(['Auto Pay: submitted', 'pending'], [RequestFacts::for($submittedOp, $grants)['auto_pay'], $si->fresh()->status], 'Later failure is never labelled charged');
commerceReject(fn () => $cycles->retireUnpaid($submittedOp->id));
$si->refresh()->update(['status'=>'cancelled']);
same(['Auto Pay: submitted', 'cancelled'], [RequestFacts::for($submittedOp, $grants)['auto_pay'], $si->fresh()->status], 'Cancelled invoice state is current');
commerceReject(fn () => $billing->invoice($submitted->id, $user));
$si->refresh()->update(['status'=>'pending']);
ExtensionHelper::addPayment($si, null, $submittedOp->amount, transactionId:'asynchronous-charge');
ExtensionHelper::addPayment($si, null, $submittedOp->amount, transactionId:'asynchronous-charge');
same(['Auto Pay: submitted', 'paid'], [RequestFacts::for($submittedOp, $grants)['auto_pay'], $si->fresh()->status], 'Late success updates staff invoice state');
same($result, $submittedOp->fresh()->funding['auto_pay_result'], 'Submission result remains write-once through settlement');
same($submittedOp->invoice_id, $paidProof($submittedOp)->invoiceId, 'Asynchronous payment reaches native funding');
$billing->invoice($submitted->id); $billing->invoice($submitted->id);
same($count, count(DomainRenewalGateway::$calls), 'Repeated settlement and scheduler delivery never recollect');

DomainRenewalGateway::$mode = 'paid';
$second = BillingAgreement::create(['user_id'=>$user->id,'gateway_id'=>$gateway->id,'name'=>'Second card','external_reference'=>'second']);
foreach (['no_agreement','foreign_agreement','gateway_disabled','gateway_missing','agreement_changed','service_inactive','renewal_off','owner_auto_renew_off','currency','invoice_settled'] as $reason) {
    $held = $holder(str_replace('_','-',$reason)); $count = count(DomainRenewalGateway::$calls);
    $foreign = null;
    if ($reason==='no_agreement') { $held->service->update(['billing_agreement_id'=>null]); }
    elseif ($reason==='foreign_agreement') {
        $foreign = BillingAgreement::create(['user_id'=>commerceUser()->id,'gateway_id'=>$gateway->id,'name'=>'Other owner','external_reference'=>'other']);
        $held->service->update(['billing_agreement_id'=>$foreign->id]);
    } elseif ($reason==='gateway_disabled') { $gateway->update(['enabled'=>false]); }
    elseif ($reason==='gateway_missing') { $gateway->delete(); }
    else {
        $beforeCharge = static function ($op) use ($reason, $held, $second): void {
            match ($reason) {
                'agreement_changed' => $held->service->update(['billing_agreement_id'=>$second->id]),
                'service_inactive' => DB::table('services')->where('id',$held->service_id)->update(['status'=>'cancelled']),
                'renewal_off' => $held->update(['renewal_policy'=>[...$held->renewal_policy,'renewals_stopped'=>true]]),
                'owner_auto_renew_off' => $held->update(['renewal_policy'=>[...$held->renewal_policy,'owner_auto_renew'=>false]]),
                'currency' => DB::table('invoices')->where('id',$op->invoice_id)->update(['currency_code'=>'EUR']),
                'invoice_settled' => ExtensionHelper::addPayment($op->invoice_id,null,$op->amount),
            };
        };
    }
    $invoice = $billing->invoice($held->id); $row = $operation($invoice);
    $decision = $row->funding['auto_pay_result']??$row->funding['auto_pay'];
    same($reason, $decision['reason']??null, 'Saved-method refusal: '.$reason);
    same('skipped', $decision['status'], 'Refusal retained');
    same($count, count(DomainRenewalGateway::$calls), 'Refusal makes no charge: '.$reason);
    $gateway->restore(); $gateway->update(['enabled'=>true]); $agreement->restore();
}
$cancelled = $holder('cancellation'); $count = count(DomainRenewalGateway::$calls);
$beforeCharge = static fn ($op) => ServiceCancellation::create(['service_id'=>$op->service_id,'type'=>'end_of_period','reason'=>'Synthetic cancellation']);
$ci = $billing->invoice($cancelled->id);
same('renewal_off', $operation($ci)->funding['auto_pay_result']['reason'], 'Pending native cancellation blocks postcommit collection');
same($count, count(DomainRenewalGateway::$calls), 'Cancellation never charges');
$off = $holder('off'); $off->update(['renewal_policy'=>[...$off->renewal_policy,'renewals_stopped'=>true]]);
same(null, $billing->invoice($off->id), 'Renewal Off creates no invoice or charge');
same($count, count(DomainRenewalGateway::$calls), 'Renewal Off makes no gateway call');
// The account switch reads On from a linked renewing service or a gateway's account default, and Off when neither can charge.
App\Models\Service::where('user_id',$user->id)->update(['billing_agreement_id'=>null]);
same(false, RenewalAutoPay::account($user), 'No linked service and no default: account Off');
$linked = $holder('account');
same(true, RenewalAutoPay::account($user), 'A renewing service on a saved method: account On');
$gateway->update(['enabled'=>false]);
same(false, RenewalAutoPay::account($user), 'A disabled gateway charges nothing: account Off');
$gateway->update(['enabled'=>true]); $linked->service->update(['billing_agreement_id'=>null]);
DomainRenewalGateway::$default = ['agreement_id'=>$agreement->id];
same(true, RenewalAutoPay::account($user), 'An account default with no linked service: account On');
DomainRenewalGateway::$default = null;
same(false, RenewalAutoPay::account(null), 'No owner: account Off');
// Two deadlocks in the charge check change nothing and queue the charge; the next sweep charges once and finishes the work.
\Paymenter\Extensions\Servers\Domains\Services\MoneyWorkSchema::install(); DomainRenewalGateway::$mode = 'paid';
$busy = $holder('busy'); $count = count(DomainRenewalGateway::$calls); $fails = 2;
BillingAgreement::retrieved(static function () use (&$fails, $busy): void {
    if ($fails < 1 || DB::transactionLevel() !== 1
        || !isset(Operation::where('domain_id', $busy->id)->where('action', 'renew')->first()?->funding['auto_pay'])) { return; }
    $fails--; $cause = new PDOException('Synthetic deadlock'); $cause->errorInfo = ['40001', 1213, 'Synthetic'];
    throw new Illuminate\Database\QueryException('sqlite', 'synthetic charge check', [], $cause);
});
$busyOp = $operation($billing->invoice($busy->id));
same([0, null, $count, [['kind'=>'auto_pay', 'subject_id'=>$busyOp->id]]], [$fails, $busyOp->funding['auto_pay_result'] ?? null, count(DomainRenewalGateway::$calls),
    DB::table('domains_money_work')->get(['kind', 'subject_id'])->map(fn ($r) => (array) $r)->all()], 'Contention twice records no result, charges nothing and queues the charge');
$autopay->sweep(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $busy->server_id)->sole());
same(['submitted', $count + 1, 0], [$busyOp->fresh()->funding['auto_pay_result']['status'] ?? null, count(DomainRenewalGateway::$calls), DB::table('domains_money_work')->count()], 'The next sweep charges the queued renewal once');
$autopay->sweep(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $busy->server_id)->sole());
same($count + 1, count(DomainRenewalGateway::$calls), 'A finished charge is never repeated');
// Exhausted issue contention leaves no debt or collection and is retried from durable work.
$deferredIssue = $holder('issue-busy'); $issueDomain = $deferredIssue->id; $issueAttempts = 0; $issueFailures = 2;
$issueCounts = [Invoice::count(), Operation::count(), count(DomainRenewalGateway::$calls)];
same(null, $billing->invoice($deferredIssue->id), 'Exhausted issue contention creates no invoice');
same([2, $issueCounts, [['kind'=>'renewal_issue', 'subject_id'=>$deferredIssue->id]]], [$issueAttempts, [Invoice::count(), Operation::count(), count(DomainRenewalGateway::$calls)],
    DB::table('domains_money_work')->get(['kind', 'subject_id'])->map(fn($r)=>(array)$r)->all()], 'A deferred issue queues its domain with no debt or gateway call');
$issueFailures = 2; $billing->sweep(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $deferredIssue->server_id)->sole());
same([2, $issueCounts], [(int)DB::table('domains_money_work')->sole()->revision, [Invoice::count(), Operation::count(), count(DomainRenewalGateway::$calls)]], 'A second deferral keeps newer work queued with no effects');
$billing->sweep(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $deferredIssue->server_id)->sole());
same([$issueCounts[0] + 1, $issueCounts[1] + 1, $issueCounts[2] + 1, 0], [Invoice::count(), Operation::count(), count(DomainRenewalGateway::$calls), DB::table('domains_money_work')->count()], 'The next sweep issues one debt and charges once');
$billing->sweep(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $deferredIssue->server_id)->sole());
$billing->invoice($deferredIssue->id);
same($issueCounts[2] + 1, count(DomainRenewalGateway::$calls), 'Finished issue work and repeated billing never charge again');
// Finished refusals leave the retry budget for other domains; the ordinary billing cursor revisits these later.
foreach (['outside_calendar', 'billing_off'] as $refusal) {
    $stoppedIssue = $holder('issue-'.str_replace('_', '-', $refusal)); $issueDomain = $stoppedIssue->id; $issueFailures = 2;
    $issueCounts = [Invoice::count(), Operation::count(), count(DomainRenewalGateway::$calls)];
    same(null, $billing->invoice($stoppedIssue->id), 'The contended issue starts with no debt');
    same(1, DB::table('domains_money_work')->count(), 'The issue waits in durable work');
    if ($refusal === 'outside_calendar') { $clock->instant = new DateTimeImmutable('2027-06-01T12:00:00Z'); }
    else { $server->settings()->updateOrCreate(['key'=>'domains_billing_enabled'], ['value'=>false, 'type'=>'boolean']); }
    $billing->sweep(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $stoppedIssue->server_id)->sole());
    same([0, $issueCounts], [DB::table('domains_money_work')->count(), [Invoice::count(), Operation::count(), count(DomainRenewalGateway::$calls)]], 'A finished issue refusal clears its old work without debt or collection');
    $server->settings()->updateOrCreate(['key'=>'domains_billing_enabled'], ['value'=>true, 'type'=>'boolean']);
}
echo "Scheduled renewal Auto Pay: committed once-only attempts, credits, failures, skips, staff facts and native funding passed.\n";
$nativeSuccessful = true;
