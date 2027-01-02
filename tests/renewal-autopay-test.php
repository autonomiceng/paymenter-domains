<?php
// Synthetic saved-method collection; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/reconciliation-fixture.php';
require_once __DIR__.'/Support/renewal-holding.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
use Paymenter\Extensions\Servers\Domains\Money\Allocations\{PostingSource, RenewalFunding, RenewalReservation};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Staff\Access\StaffGrants;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts;
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Credit, Gateway, Invoice, Notification, NotificationTemplate, ServiceCancellation};
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\{DB, Exceptions, Log, Mail, Queue};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalAutoPay, RenewalCycles};

require __DIR__.'/Support/money-receipt.php';
class DomainRenewalGateway extends MoneyReceiptGateway
{
    public static array $calls = [];
    public static $during = null, $beforeConfirm = null;
    public static int $generation = 0, $asked = 0;
    public static bool $generationFails = false;
    public static array $started = [];
    // Its own answer for an open invoice: false once it stopped its retries, null when it has none.
    public static bool $onDueDate = false;
    public function autoPayTiming(Invoice $invoice): ?array {
        $day = $invoice->due_at->format('Y-m-d');
        return self::$onDueDate ? ['day'=>$day, 'zone'=>'UTC', 'first_at'=>strtotime($day.' 09:00 UTC')] : null;
    }
    public static ?int $retry = null;
    public function autoPayRetryAt(Invoice $invoice): ?int { return self::$retry; }
    public static ?bool $covers = true;
    public static bool $paused = false;
    public function supportsBillingAgreements(): bool { return !self::$paused; }
    public static ?Throwable $unread = null;
    public function autoPayFirstCharge(Invoice $invoice): ?array {
        return self::$covers ? Operation::where('invoice_id',$invoice->id)->first()?->policy['renewal_auto_pay']['timing'] ?? null : null;
    }
    public function autoPayCoversInvoice(Invoice $invoice): ?bool { self::$asked++; return self::$unread ? throw self::$unread : self::$covers; }
    public function autoPayGeneration(\App\Models\User $user, bool $lock = false): int {
        if (self::$generationFails) { throw new RuntimeException('Synthetic consent read failure'); }
        return self::$generation;
    }
    // Resolve the published contract, as the payment gateway does.
    public static function authority(): \Paymenter\Extensions\Servers\Domains\Contracts\RenewalAuthority {
        return app(\Paymenter\Extensions\Servers\Domains\Contracts\RenewalAuthority::class);
    }
    public function chargeDomainsRenewal(Invoice $invoice): bool {
        if (self::$mode === 'missed') { throw new RuntimeException('Synthetic missed reservation'); }
        // The payment gateway keeps one attempt per renewal invoice, so a repeated start sends nothing.
        if (isset(self::$started[$invoice->id])) { return false; }
        $context = self::authority()->renewalAutoPayContext($invoice->id);
        if (!$context) { return false; }
        return $this->charge($invoice, $invoice->remaining, BillingAgreement::findOrFail($context['agreement_id']));
    }
    public static string $mode = 'paid';
    public static ?array $default = null;
    public function autoPayDefault(\App\Models\User $user, bool $lock = false): ?array { return self::$default; }
    public function charge(Invoice $invoice, $amount, BillingAgreement $agreement): bool
    {
        same(0, DB::transactionLevel(), 'Gateway is outside all financial locks');
        if (self::$mode === 'missed') { throw new RuntimeException('Synthetic missed reservation'); }
        $op = Operation::where('invoice_id', $invoice->id)->sole();
        $authority = self::authority(); $context = $authority->renewalAutoPayContext($invoice->id);
        if (!$context) { return false; }
        if (self::$beforeConfirm) { $hook = self::$beforeConfirm; self::$beforeConfirm = null; $hook($op); }
        if (!DB::transaction(fn () => $authority->renewalAutoPayStillAllowed($invoice->id, $context))) { return false; }
        self::$started[$invoice->id] = true; self::$calls[] = [$invoice->id, \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::decimal(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)$amount)), $agreement->id];
        if (self::$during) { $hook = self::$during; self::$during = null; $hook($op); }
        if (self::$mode === 'throws') { self::$openPayments[$invoice->id]='kept'; throw new RuntimeException('Synthetic lost response; private gateway details'); }
        if (self::$mode === 'false') {
            ExtensionHelper::addFailedPayment($invoice, 'AeStripe', $amount);
            return false;
        }
        if (self::$mode === 'pending') { self::$openPayments[$invoice->id]='kept'; }
        if (self::$mode === 'paid') { ExtensionHelper::addPayment($invoice, null, $amount); }
        return true;
    }
}
class_alias(DomainRenewalGateway::class, 'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
Queue::fake(); Mail::fake();
$guard = new NativeDomainGuard(new HolderPricing(), $clock); $guard->boot();
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);$billing = new DomainBilling($bindings, $guard, $clock,catalogue: $GLOBALS['caps']??null);
$gateway = Gateway::create(['name'=>'Synthetic saved method', 'extension'=>'AeStripe', 'type'=>'gateway', 'enabled'=>true]);
$agreement = BillingAgreement::create(['user_id'=>$user->id, 'gateway_id'=>$gateway->id, 'name'=>'Synthetic card', 'external_reference'=>'synthetic-only']);
$server = $product->server;
fixtureRules($server, ['early_renewal'=>true]);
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
app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$bindings);
// Native failure notification is exercised with its real helper and an enabled synthetic app template.
NotificationTemplate::updateOrCreate(['key'=>'invoice_payment_failed'], ['enabled'=>true,
    'subject'=>'Synthetic failure', 'body'=>'Synthetic failure', 'in_app_title'=>'Synthetic payment failed',
    'in_app_body'=>'Pay invoice manually', 'mail_enabled'=>'never', 'in_app_enabled'=>'force']);
// The same saved agreement can be selected again after consent is withdrawn. Only its epoch changes.
$beforeCharge = null;
Operation::created(static function (Operation $row) use (&$beforeCharge): void {
    if ($row->action === 'renew' && $beforeCharge) {
        DB::afterCommit(static function () use (&$beforeCharge, $row): void {
            $hook = $beforeCharge; $beforeCharge = null; $hook($row);
        });
    }
});
$reselect = static function (Operation $row): void {
    $service = $row->domain()->firstOrFail()->service;
    $id = $service->billing_agreement_id;
    $service->update(['billing_agreement_id'=>null]); DomainRenewalGateway::$generation++;
    $service->update(['billing_agreement_id'=>$id]); DomainRenewalGateway::$generation++;
};
$epochResults = [];
foreach (['reserve','confirm'] as $stage) {
    $revoked = $holder('epoch-'.$stage);
    if ($stage === 'reserve') { $beforeCharge = $reselect; }
    else { DomainRenewalGateway::$beforeConfirm = $reselect; }
    $count = count(DomainRenewalGateway::$calls); $invoice = $billing->invoice($revoked->id);
    $epochResults[$stage] = [$invoice->fresh()->status, count(DomainRenewalGateway::$calls)-$count];
}
$unreserved = $invoice;
// A start lost before AE reserves leaves the invoice payable and still sends the finalized notice. A later billing pass
// does not charge it: minute work starts it again, below.
$missed = $holder('missed'); DomainRenewalGateway::$mode='missed'; $count=count(DomainRenewalGateway::$calls);
$finalized=[]; Illuminate\Support\Facades\Event::listen(App\Events\Invoice\Finalized::class,function($e)use(&$finalized){$finalized[]=(int)$e->invoice->id;});
$missedInvoice=$billing->invoice($missed->id);
require dirname(__DIR__).'/Domains/routes/owned.php';app('router')->getRoutes()->refreshNameLookups();
// What both pages say about this renewal: whether its invoices go out by themselves, whether a saved method is set, then the customer's Auto Pay slot. Staff read the setting on their Renewal row, with the invoice page's answer after it when Auto Pay will not collect this invoice, and have no Auto Pay row.
$said=static function(\Paymenter\Extensions\Servers\Domains\Models\Domain $of)use($clock):array{
    $page=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts))->present($of->fresh());$auth=auth()->user();auth()->setUser(staffUser(['admin.domains.view']));
    $staff=\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($of->fresh());$auth?auth()->setUser($auth):auth()->forgetUser();
    $decisions=\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::class;
    $slot=\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::slots($page,null,null)['auto_pay']??[];$refused=\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::autoPayWord(false,$page->invoiceLink['auto_pay_paused']??false);
    $expected=$page->renewalPaused?$decisions::ACCOUNT_RENEWALS_OFF
        :\Paymenter\Extensions\Servers\Domains\Presentation\RenewalPayment::setting(false,$page->autoPayMethod).(($slot['value']??null)===$refused?' '.$refused.'.':'');
    // Staff read the day of the next invoice first.
    same($expected,preg_replace('/^Renewal invoice [^.]+\. /','',$staff['Renewal']['sub']),'Staff see an account pause or the renewal setting the customer sees, and the customer\'s answer when Auto Pay will not collect this invoice');
    return [!$page->renewalPaused,$page->autoPay,$slot['state']??null,!isset($staff['Auto Pay'])];
};
$says=static fn(?string $slot):array=>[true,true,$slot,true];
same($says('on'),$said($missed),'Auto Pay covers the open invoice');
$paused=static fn(\Paymenter\Extensions\Servers\Domains\Models\Domain $of):?bool=>(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts))->present($of->fresh())->invoiceLink['auto_pay_paused']??null;
DomainRenewalGateway::$covers=false;DomainRenewalGateway::$paused=true;same([true,$says('off')],[$paused($missed),$said($missed)],'A payment pause is told apart from Auto Pay that is off for the invoice');
DomainRenewalGateway::$covers=true;DomainRenewalGateway::$paused=false;
// The answer the customer's page draws.
require_once __DIR__.'/Support/storefront.php';storefrontViews();app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
app('view')->share('keys',array_fill_keys(['setup','recovery','code','renew','auto-renew',...\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController::ACTIONS],str_repeat('a',64)));
$drawn=static function(\Paymenter\Extensions\Servers\Domains\Models\Domain $of)use($clock):?string{
    $page=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts))->present($of->fresh());
    return domainPage(view('domains::show',['domain'=>$page])->render())['auto_pay']['state']??null;
};
same('on',$drawn($missed),'The page draws the covered answer');
$early=$holder('early');$orders=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$early->server_id);
same($says(null),$said($early),'Before an invoice the row reads the same');$orders->update(['processing_enabled'=>false]);
same([false,true,null,true],$said($early),'With Registrar requests off no renewal invoice is scheduled, with a method linked');$early->service->update(['billing_agreement_id'=>null]);
same([false,false,null,true],$said($early),'Scheduled renewal invoices are off');$orders->update(['processing_enabled'=>true]);
same([true,false,null,true],$said($early),'Without a saved method neither page names one');
DomainRenewalGateway::$mode='paid'; $billing->invoice($missed->id);
$epochResults['missed']=[$missedInvoice->fresh()->status,$missedInvoice->transactions()->count(),count(DomainRenewalGateway::$calls)-$count,$finalized===[(int)$missedInvoice->id]];
// The invoice is committed before its notice goes out, so a failed notice is reported and the bill still stands.
$unsent = $holder('notice-fails'); $unsent->service->update(['billing_agreement_id'=>null]);
$noticeFailures = 1; $handler = app(ExceptionHandler::class); $reports = Exceptions::fake();
Illuminate\Support\Facades\Event::listen(App\Events\Invoice\Finalized::class, static function () use (&$noticeFailures): void {
    if ($noticeFailures-- > 0) { throw new RuntimeException('Synthetic notice failure'); }
});
$unsentBill = checkedAttempt(['pending', 1, ['Synthetic notice failure']], static function () use ($billing, $unsent): ?Invoice {
    try { return $billing->invoice($unsent->id); } catch (RuntimeException) { return null; }
}, static fn (?Invoice $bill): array => [$bill?->status, Operation::where(['domain_id'=>$unsent->id, 'action'=>'renew'])->whereNotNull('invoice_id')->count(),
    array_map(static fn (Throwable $e): ?string => $e->getPrevious()?->getMessage(), $reports->reported())], 'A failed notice leaves the renewal billed');
expect(str_contains($reports->reported()[0]->getMessage(), 'invoice '.$unsentBill->id), 'The report names the invoice whose notice failed');
checkedAttempt([(int)$unsentBill->id, 1], static fn () => $billing->invoice($unsent->id),
    static fn (Invoice $bill): array => [(int)$bill->id, count($reports->reported())], 'The next pass returns the same invoice');
app()->instance(ExceptionHandler::class, $handler); Exceptions::clearResolvedInstance(ExceptionHandler::class);
$declined = $holder('declined'); DomainRenewalGateway::$mode = 'false';
$count = count(DomainRenewalGateway::$calls); $notifications = Notification::count();
$finalized = [];
$di = $billing->invoice($declined->id); $declinedOp = $operation($di);
$billing->invoice($declined->id); $billing->invoice($declined->id);
// The invoice is still payable and Domains still allows the charge, but the gateway stopped its retries.
DomainRenewalGateway::$covers=false;same($says('off'),$said($declined),'The gateway stopped its retries');same('off',$drawn($declined),'The page draws the refusal');
// The host's reason is optional: without it, or when it can't be read, the page says that the payment failed and still holds Pay.
foreach([static fn():string=>'Synthetic reason.',static fn()=>null,static fn()=>throw new RuntimeException('synthetic host failure')] as $n=>$reason){
    config(['domains.renewal_failure'=>$reason]);
    $told=array_filter(domainPage(view('domains::show',['domain'=>(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts))->present($declined->fresh())])->render())['notices']??[],static fn(array $entry):bool=>str_contains($entry['text'],$n===0?'Synthetic reason.':'failed'));
    same([1,1],[count($told),count(array_filter(reset($told)['links']??[],static fn(string $url):bool=>str_contains($url,'pay=1')))],'One notice holds Pay with host reason '.$n);
}
config(['domains.renewal_failure'=>null]);
same(false,$paused($declined),'A decline the gateway will not follow up leaves Auto Pay off for this invoice');
DomainRenewalGateway::$paused=true;same(true,$paused($declined),'A payment pause is named after a decline too');same($says('off'),$said($declined),'Staff read the same answer');same('off',$drawn($declined),'The page draws it');DomainRenewalGateway::$paused=false;
DomainRenewalGateway::$covers=null;same($says(null),$said($declined),'A gateway without an answer has no slot');DomainRenewalGateway::$covers=true;
$unread=[];Illuminate\Support\Facades\Event::listen(Illuminate\Log\Events\MessageLogged::class,static function($log)use(&$unread){$unread[]=$log->context['exception_class']??null;});
DomainRenewalGateway::$unread=new JsonException('Synthetic unreadable gateway answer');same($says(null),$said($declined),'An unreadable gateway answer has no slot');same(null,$drawn($declined),'The page draws no slot for an unread answer');DomainRenewalGateway::$unread=null;
expect(in_array(JsonException::class,$unread,true),'The unreadable answer is logged');
$epochResults['refusal']=[$di->fresh()->status,count(DomainRenewalGateway::$calls)-$count,Notification::count()-$notifications,$finalized===[(int)$di->id]];
// Only an invoice Auto Pay may collect waits for the pause to end. The customer asked for this one, so it has no permission.
$asked=$holder('asked');$askedBill=$billing->invoice($asked->id,$user);
$pausedFor=static fn()=>(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts))->present($asked->fresh());
DomainRenewalGateway::$paused=true;$page=$pausedFor();
same([(int)$askedBill->id,false,false,false],[$page->invoiceLink['id'],$page->autoPayCovers,$page->invoiceLink['auto_pay_paused'],\Paymenter\Extensions\Servers\Domains\Contracts\Reads::autoPayPaused((int)$askedBill->id)],'A renewal the customer asked for is not paused');
same($says('off'),$said($asked),'Staff read the same answer for it');DomainRenewalGateway::$paused=false;
DomainRenewalGateway::$mode='paid'; $count=count(DomainRenewalGateway::$calls);
$unsupported=$holder('unsupported'); $otherGateway=Gateway::create(['name'=>'Other','extension'=>'OtherSaved','type'=>'gateway','enabled'=>true]);
class_alias(DomainRenewalGateway::class,'Paymenter\\Extensions\\Gateways\\OtherSaved\\OtherSaved');
$otherCard=BillingAgreement::create(['user_id'=>$user->id,'gateway_id'=>$otherGateway->id,'name'=>'Other','external_reference'=>'synthetic']);
$unsupported->service->update(['billing_agreement_id'=>$otherCard->id]); $ui=$billing->invoice($unsupported->id);
$epochResults['unsupported']=[$ui->fresh()->status,count(DomainRenewalGateway::$calls)-$count,DomainRenewalGateway::authority()->renewalAutoPayContext($ui->id)];
same(['reserve'=>['pending',0],'confirm'=>['pending',0],'missed'=>['pending',0,0,true],
    'refusal'=>['pending',1,1,true],'unsupported'=>['pending',0,null]],$epochResults,
    'Consent, missed dispatch, one refusal notice and unsupported debt: '.json_encode($epochResults));
same([4,null,null],[DomainRenewalGateway::$generation,$beforeCharge,DomainRenewalGateway::$beforeConfirm],'Both revocations ran at their intended boundary');
DomainRenewalGateway::$calls=[];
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
$wire = $observation->calls; $i = $billing->invoice($d->id); $op = $operation($i);
same([2, $issueCounts[0] + 1, $issueCounts[1] + 1], [$issueAttempts, Invoice::count(), Operation::count()], 'A contended issue rolls back the first debt and retries once');
same(1, count(DomainRenewalGateway::$calls), 'Issued scheduled invoice charges once');
same('paid', $i->fresh()->status, 'Successful native payment marks renewal invoice paid'); same($says(null), $said($d), 'Paid, the row still names the method');
// Auto Pay leaves the renewal paid and unclaimed: no attempt row on any step, no registrar exchange, no terminal record.
StoredWait::paidUnclaimed($op)->check('Payment alone does not claim, seal or send the registrar renewal');
same([$wire, true], [$observation->calls, Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($op)->untouched()], 'Auto Pay makes no registrar exchange and records no terminal proof');
same($op->invoice_id, $paidProof($op)->invoiceId, 'Auto Pay uses existing paid-invoice funding path');
same($i->id, $billing->invoice($d->id)->id, 'Scheduler rerun returns existing invoice');
same($i->id, $billing->invoice($d->id, $user)->id, 'Owner existing path returns same invoice');
same(1, count(DomainRenewalGateway::$calls), 'Neither existing path charges again');
\Illuminate\Support\Facades\Auth::setUser(staffUser([\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW]));
$grants = StaffGrants::current();
same([$i->fresh()->number ?: 'Proforma #'.$op->invoice_id,'Paid'], [RequestFacts::for($op,$grants)['invoice'],RequestFacts::for($op,$grants)['invoice_state']], 'Staff retain the paid invoice identity and state');
commerceReject(fn () => operationWrite($op->fresh(), ['policy'=>[...$op->policy,'renewal_auto_pay'=>null]]));
$manual = $holder('manual'); $mi = $billing->invoice($manual->id, $user); $mo = $operation($mi);
same(null,DomainRenewalGateway::authority()->renewalAutoPayContext($mi->id),'Manual debt grants no collection authority');
same($mi->id, $billing->invoice($manual->id)->id, 'Scheduled re-fetch cannot charge a manual invoice');
ExtensionHelper::addPayment($mi, null, $mo->amount);
$manualProof = $paidProof($mo); $autoProof = $paidProof($op);
same([$manualProof->invoiceTotalMinor(), array_sum($manualProof->postings(PostingSource::Payment))],
    [$autoProof->invoiceTotalMinor(), array_sum($autoProof->postings(PostingSource::Payment))],
    'Manual and automatic payment fund the same exact total');
same(1, count(DomainRenewalGateway::$calls), 'Manual invoice paid interactively');
\Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof::requireUnsent($mo->fresh(), $manual);
\Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof::requireUnsent($op->fresh(), $d);

$full = $holder('credit'); $credit->update(['amount'=>'100.00']); $fi = $billing->invoice($full->id);
same('paid', $fi->fresh()->status, 'Full account credit settles invoice');
same(1, count(DomainRenewalGateway::$calls), 'Full credit makes no gateway call');
$credit->update(['amount'=>'0.00']); $partial = $holder('small-credit'); $credit->update(['amount'=>'2.00']); $pi = $billing->invoice($partial->id);
same(200, \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)$credit->fresh()->amount), 'Insufficient account credit is left untouched as in native cron');
same($operation($pi)->amount, DomainRenewalGateway::$calls[1][1], 'Unapplied partial credit charges full remaining balance');
$credit->update(['amount'=>'0.00']);

// Interleave native financial/preference changes between invoice commit and charge authority refresh.
$partial = $holder('remainder');
$beforeCharge = static fn ($op) => ExtensionHelper::addPayment($op->invoice_id, null, '2.00', isCreditTransaction:true);
$ri = $billing->invoice($partial->id);
same('8.40', DomainRenewalGateway::$calls[2][1], 'Native charge uses current invoice remainder after partial credit payment');
same('paid', $ri->fresh()->status, 'Remainder payment fully funds invoice');
same($ri->id, $paidProof($operation($ri))->invoiceId, 'Partial credit plus charge uses unchanged funding path');

$warnings = [];
Log::listen(static function ($event) use (&$warnings): void { if ($event->level === 'warning') { $warnings[] = [$event->message, $event->context]; } });
$failed = $holder('failure'); DomainRenewalGateway::$mode = 'throws'; $count = count(DomainRenewalGateway::$calls);
$notifications = Notification::count(); $failInvoice = $billing->invoice($failed->id); $failOp = $operation($failInvoice);
same($count+1, count(DomainRenewalGateway::$calls), 'Throwing charge attempted once');
same('pending', $failInvoice->fresh()->status, 'Failed charge leaves invoice pending');
same($notifications, Notification::count(), 'Unknown collection sends no payment-failed notification');
expect($warnings && !str_contains(serialize($warnings),'private gateway details'),'Warning does not retain exception details');
same('Unpaid',RequestFacts::for($failOp,$grants)['invoice_state'],'Unresolved payment remains unpaid to staff');
commerceReject(fn () => MoneyFacts::retireUnpaid($failOp, $clock));
same('pending', $failInvoice->fresh()->status, 'Unknown charge cannot retire unpaid debt');
ExtensionHelper::addPayment($failInvoice, null, $failOp->amount, transactionId:'late-unknown');
same($failOp->invoice_id, $paidProof($failOp)->invoiceId, 'Late lost-response settlement funds the original invoice');
unset(DomainRenewalGateway::$openPayments[$failInvoice->id]);
commerceReject(fn () => MoneyFacts::retireUnpaid($failOp, $clock));
$billing->invoice($failed->id); same($count+1, count(DomainRenewalGateway::$calls), 'Failed charge never automatically retries');
expect(!str_contains(serialize(MoneyFacts::evidence($failOp)), 'private gateway'), 'No exception text retained');

// A delayed dispatch keeps its issue-time grant across a gateway settings change.
$scheduled = $holder('due-date');
DomainRenewalGateway::$mode = 'missed';
DomainRenewalGateway::$onDueDate = true;
fixtureRules($server, ['due_days'=>14]);
$waiting = $billing->invoice($scheduled->id);
fixtureRules($server, ['due_days'=>7]);
DomainRenewalGateway::$onDueDate = false;
$authority = DomainRenewalGateway::authority();
$grant = $authority->renewalAutoPayContext($waiting->id);
$day = $waiting->due_at->format('Y-m-d');
$first = strtotime($day.' 09:00 UTC');
same($first, $grant['timing']['first_at'] ?? null, 'The due-date grant survives a missed dispatch and a settings change');
$collection = fn () => \Paymenter\Extensions\Servers\Domains\Money\StripeGateway::collection($waiting);
same($day,$collection()['day'],'A confirmed waiting charge gives the day');
// The host names the card of that charge. A warning about it is a page notice, not part of the Auto-renew row.
config(['domains.renewal_card'=>static fn():array=>['name'=>'Synthetic card','warning'=>'Synthetic card warning']]);
$cardPage=domainPage(view('domains::show',['domain'=>(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts))->present($scheduled->fresh())])->render());
$warned=static fn(array $entry):bool=>str_contains($entry['text'],'Synthetic card warning');
same([1,false,true],[count(array_filter($cardPage['notices']??[],$warned)),$warned($cardPage['auto_renew']),str_contains($cardPage['auto_renew']['text'],'Synthetic card')],'The page warns about the card once, under its head');
config(['domains.renewal_card'=>null]);
DomainRenewalGateway::$covers=false;
same(null,$collection(),'A saved grant without a schedule cannot promise a payment');
$calendar = \Paymenter\Extensions\Gateways\AeStripe\Contracts\RenewalCalendar::class;
app()->instance($calendar, new class {
    public function timeZone(Invoice $invoice): string { return 'Asia/Tokyo'; }
});
DomainRenewalGateway::$retry = strtotime('2027-01-06 21:00 UTC');
same('2027-01-07', $collection()['retry_day'] ?? null, 'The invoice owner already sees tomorrow at retry time');
same('2027-01-07 06:00', \Paymenter\Extensions\Servers\Domains\Money\StripeGateway::customerTime($waiting, DomainRenewalGateway::$retry)->format('Y-m-d H:i'), 'The payment deadline uses the same calendar');
DomainRenewalGateway::$retry = null;
app()->forgetInstance($calendar);
DomainRenewalGateway::$covers=true;
$clock->instant = new DateTimeImmutable('@'.($first + 2 * 86400));
same($grant, $authority->renewalAutoPayContext($waiting->id), 'The same grant allows a temporary refusal retry two days later');
same(true, DB::transaction(fn () => $authority->renewalAutoPayStillAllowed($waiting->id, $grant)), 'Confirmation checks the same due-date authority');
$clock->instant = new DateTimeImmutable('@'.$grant['cutoff']);
same(null, $authority->renewalAutoPayContext($waiting->id), 'The deadline excludes late dispatch');
same(\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRetries::sendUntil($operation($waiting),$scheduled)->modify('-48 hours')->getTimestamp(),
    $grant['cutoff'], 'The registrar reserve sets the collection deadline');
expect($grant['cutoff'] > $first + 10 * 86400, 'Two five-day retries fit on a bill due fourteen days before expiry');

// Gateway retries get current Domains authority, never an inferred native service reference.
app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$bindings);
$ctxDomain=$holder('retry-context');
DomainRenewalGateway::$mode='false';$ctxInvoice=$billing->invoice($ctxDomain->id);$ctxOp=$operation($ctxInvoice);
$autopay=DomainRenewalGateway::authority();$context=$autopay->renewalAutoPayContext($ctxInvoice->id);
same(['service_id'=>(int)$ctxDomain->service_id,'agreement_id'=>(int)$agreement->id,'operation_id'=>(int)$ctxOp->id,'operation_key'=>$ctxOp->operation_key,
    'generation'=>$ctxDomain->authority_generation,'cutoff'=>(new DateTimeImmutable($ctxOp->policy['calendar']['due'].'T00:00:00Z'))->getTimestamp()],$context,'Minimal current retained authority and strict cutoff');
// The existing native fixture exercises the real owner write and SQL lock modes, which model fakes cannot prove.
// A gateway freezes context before its payment transaction; owner revocation must block its retry.
\Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
$ownerAutoRenew=new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\OwnerAutoRenew($clock);
$queries=[];$capture=true;DB::listen(static function($query)use(&$queries,&$capture):void{if($capture){$queries[]=$query->sql;}});
same(true,DB::transaction(fn()=>$autopay->renewalAutoPayStillAllowed($ctxInvoice->id,$context)),'Frozen renewal context permits the payment-time read');
$capture=false;$ownerAutoRenew->set($user,$ctxDomain->id,false);$capture=true;
same(false,DB::transaction(fn()=>$autopay->renewalAutoPayStillAllowed($ctxInvoice->id,$context)),'Owner Auto-renew Off after frozen context refuses another debit');
$capture=false;
expect($queries!==[] && count(array_filter($queries,static fn($sql)=>!str_starts_with(strtolower($sql),'select ')||str_contains(strtolower($sql),'for update')))===0,'Payment-time authority adds only plain reads, with no locks or writes');
$count=count(DomainRenewalGateway::$calls);same(['cancelled',null],[$ctxInvoice->fresh()->status,$autopay->renewalAutoPayContext($ctxInvoice->id)],'Off cancels the invoice Auto Pay would charge');
(new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\AutoPayAuthorization($clock))->start($ctxOp->fresh());same($count,count(DomainRenewalGateway::$calls),'The next Auto Pay run charges nothing');
$ownerAutoRenew->set($user,$ctxDomain->id,true);
$ctxInvoice=checkedAttempt([$count+1,2],fn()=>$billing->invoice($ctxDomain->id),fn()=>[count(DomainRenewalGateway::$calls),$ctxDomain->operations()->where('action','renew')->count()],'On again issues one new invoice and charges it once');
$ctxOp=$operation($ctxInvoice);$context=$autopay->renewalAutoPayContext($ctxInvoice->id);
same((int)$ctxOp->id,$context['operation_id']??null,'On again, Auto Pay covers the new invoice');
\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server->id)->update(['processing_enabled'=>false]);
same(null,$autopay->renewalAutoPayContext($ctxInvoice->id),'Turning Registrar requests off withdraws retry authority');
\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server->id)->update(['processing_enabled'=>true]);
$read=DB::table('domains_domains')->where('id',$ctxDomain->id)->value('observation');DB::table('domains_domains')->where('id',$ctxDomain->id)->update(['observation'=>'not-encrypted']);
// Unknown is not a no: AE keeps an eligible retry on an error and ends it on false.
$stopsRead=static function(Closure $ask):bool{try{$ask();}catch(Illuminate\Contracts\Encryption\DecryptException){return true;}return false;};
same([true,true,null],[$stopsRead(fn()=>DB::transaction(fn()=>$autopay->renewalAutoPayStillAllowed($ctxInvoice->id,$context))),$stopsRead(fn()=>$autopay->renewalAutoPayContext($ctxInvoice->id)),$autopay->answer($ctxInvoice->id)['covers']],'An unreadable registrar read gives no permission to start a charge, and the final check no answer');
DB::table('domains_domains')->where('id',$ctxDomain->id)->update(['observation'=>$read]);same($context,$autopay->renewalAutoPayContext($ctxInvoice->id),'The same permission stands once it opens');
$ctxDomain->service->update(['billing_agreement_id'=>null]);same(null,$autopay->renewalAutoPayContext($ctxInvoice->id),'Changed selected method cannot reuse authority');$ctxDomain->service->update(['billing_agreement_id'=>$agreement->id]);
$contextTime=$clock->instant;$clock->instant=(new DateTimeImmutable('@'.$context['cutoff']));same(null,$autopay->renewalAutoPayContext($ctxInvoice->id),'Cutoff equality refuses collection');$clock->instant=$contextTime;
ExtensionHelper::addPayment($ctxInvoice,null,$ctxOp->amount);same(null,$autopay->renewalAutoPayContext($ctxInvoice->id),'Settled invoice withdraws collection authority');
same($says(null),$said($ctxDomain),'Paid by hand, the row reads the same');

MoneyFacts::retireUnpaid($operation($unreserved), $clock);
same('cancelled',$unreserved->fresh()->status,'No AE reservation permits unpaid retirement');

$count=count(DomainRenewalGateway::$calls);
$current = \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStates::cycle($declined->fresh(), \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs::one($declined->fresh()), $clock->now())['current'];
same(true, $current['declined'] ?? false, 'The owner page says the Auto Pay charge failed');
expect(RenewalCycles::virgin($declinedOp), 'Definite decline permits unpaid retirement');
MoneyFacts::retireUnpaid($declinedOp, $clock);
$replacement = $billing->invoice($declined->id, $user);
expect($replacement->id !== $di->id, 'Definite decline allows a distinct replacement debt');
same($replacement->id, $billing->invoice($declined->id)->id, 'Replacement reused without collection');
same($count, count(DomainRenewalGateway::$calls), 'Interactive replacement makes no second charge');

$submitted = $holder('submitted'); DomainRenewalGateway::$mode = 'pending';
$si = $billing->invoice($submitted->id); $submittedOp = $operation($si);
$count = count(DomainRenewalGateway::$calls);
staffPanel();$autoPayStaff=staffUser(['admin.domains.view']);
Livewire\Livewire::actingAs($autoPayStaff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$submittedOp->id])->assertSee($si->fresh()->number ?: 'Proforma #'.$si->id);
same('Unpaid', RequestFacts::for($submittedOp,$grants)['invoice_state'], 'Reservation is not settlement');
commerceReject(fn () => MoneyFacts::retireUnpaid($submittedOp, $clock));
ExtensionHelper::addProcessingPayment($si, null, $submittedOp->amount, transactionId:'asynchronous-charge');
$processingSays = RequestFacts::status($submittedOp->fresh(), true, $submittedOp->domain);
$domainSays = Livewire\Livewire::actingAs($autoPayStaff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$submitted->id])->html();
same(['Payment processing', 'Waiting for the payment to clear. Not sent yet.', 'Payment processing', false], [$processingSays['label'], $processingSays['reason'], RequestFacts::for($submittedOp, $grants)['invoice_state'],
    str_contains($domainSays, 'Customer has not paid the invoice')], 'A scheduled renewal with a payment on its way never reads as unpaid to staff');
ExtensionHelper::addFailedPayment($si, null, $submittedOp->amount, transactionId:'asynchronous-charge');
same('Unpaid', RequestFacts::for($submittedOp, $grants)['invoice_state'], 'Failed native transaction is not settlement');
commerceReject(fn () => MoneyFacts::retireUnpaid($submittedOp, $clock));
$restorePending=nativeFixtureCheckpoint();DB::transaction(fn()=>$si->refresh()->update(['status'=>'cancelled']));
same('Cancelled', RequestFacts::for($submittedOp, $grants)['invoice_state'], 'Cancelled invoice state is current');
commerceReject(fn () => $billing->invoice($submitted->id, $user));
$restorePending();$si->refresh(); // Continue the still-payable branch rather than reopening a cancelled invoice.
ExtensionHelper::addPayment($si, null, $submittedOp->amount, transactionId:'asynchronous-charge');
ExtensionHelper::addPayment($si, null, $submittedOp->amount, transactionId:'asynchronous-charge');
same('Paid', RequestFacts::for($submittedOp, $grants)['invoice_state'], 'Late success updates staff invoice state');
unset(DomainRenewalGateway::$openPayments[$si->id]);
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
    $billing->invoice($held->id);
    same($count, count(DomainRenewalGateway::$calls), 'Refusal makes no charge: '.$reason);
    $gateway->restore(); $gateway->update(['enabled'=>true]); $agreement->restore();
}
$cancelled = $holder('cancellation'); $count = count(DomainRenewalGateway::$calls);
$beforeCharge = static fn ($op) => ServiceCancellation::create(['service_id'=>$op->service_id,'type'=>'end_of_period','reason'=>'Synthetic cancellation']);
$ci = $billing->invoice($cancelled->id);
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
// Deferred invoice issuance remains distinct from collection; there is no charge work queue.
DomainRenewalGateway::$mode = 'paid';
// Exhausted issue contention leaves no debt or collection and is retried by the billing pass.
$deferredIssue = $holder('issue-busy'); $issueDomain = $deferredIssue->id; $issueAttempts = 0; $issueFailures = 2;
$issueCounts = [Invoice::count(), Operation::count(), count(DomainRenewalGateway::$calls)];
same(null, $billing->invoice($deferredIssue->id), 'Exhausted issue contention creates no invoice');
same([2,$issueCounts],[$issueAttempts,[Invoice::count(),Operation::count(),count(DomainRenewalGateway::$calls)]],'A deferred issue creates no debt or gateway call');
$scan = static function($domain,?int $after=null)use($billing,$clock):void{
    app()->instance(DomainBilling::class,$billing);
    fixtureScan('operation',(int)$domain->server_id,$after??(int)Operation::max('id'));fixtureScan('domain',(int)$domain->server_id,$domain->id-1);
    (new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock,app(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts::class)))->tick();
};
// The next minute starts a lost first charge again, once, and only while the customer still allows it.
$missedOp = $operation($missedInvoice); $missed->service->update(['billing_agreement_id'=>null]); $count = count(DomainRenewalGateway::$calls);
$scan($missed, $missedOp->id - 1); same([$count,'pending'],[count(DomainRenewalGateway::$calls),$missedInvoice->fresh()->status],'A withdrawn method is never charged late');
$missed->service->update(['billing_agreement_id'=>$agreement->id]); DomainRenewalGateway::$mode = 'pending';
// Staff raised the invoice since it was issued: the start and the last check under the gateway's lock both refuse. A part payment still charges the rest.
$agreed = $autopay->renewalAutoPayContext($missedInvoice->id); expect($agreed !== null, 'The open renewal can start');
$note = DB::transaction(fn () => $missedInvoice->adjustmentNotes()->create(['type'=>'debit','amount'=>'1.00','status'=>'active','description'=>'Additional charge']));
same(false, DB::transaction(fn () => $autopay->renewalAutoPayStillAllowed($missedInvoice->id, $agreed)), 'A changed total refuses the last check'); $scan($missed, $missedOp->id - 1);
same($count, count(DomainRenewalGateway::$calls), 'A changed total is never charged'); same($says('off'), $said($missed), 'A changed total is not covered');
$slot=static fn():?string=>domainPage(Livewire\Livewire::actingAs($autoPayStaff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$missed->id])->html())['auto_renew']['text']??null;$refuses=static fn():bool=>str_contains((string)$slot(),Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::autoPayWord(false));
same(true,$refuses(),'The staff Renewal row says Auto Pay will not collect the changed invoice');
DB::transaction(fn () => $note->update(['status'=>'voided'])); same($says('on'), $said($missed), 'The right total is covered again');
same(false,$refuses(),'The staff Renewal row drops that answer once the invoice is covered');
$autoPayStaff->role->update(['permissions'=>['admin.domains.view','admin.domains.manage']]);$autoPayStaff=$autoPayStaff->fresh();DomainRenewalGateway::$asked=0;
$slot();same(1,DomainRenewalGateway::$asked,'A page with edits asks for the Auto Pay answer once');
DomainRenewalGateway::$generationFails = true; same($says(null), $said($missed), 'A failed read has no slot'); DomainRenewalGateway::$generationFails = false;
checkedAttempt([8.4], fn () => ExtensionHelper::addPayment($missedInvoice->id, null, '2.00', isCreditTransaction:true), fn () => [round((float) $missedInvoice->fresh()->remaining, 2)], 'A part payment leaves the rest due');
foreach (range(1,2) as $minute) { $scan($missed, $missedOp->id - 1); same([(int)$missedInvoice->id],array_column(array_slice(DomainRenewalGateway::$calls,$count),0),'Minute '.$minute.': the lost first charge has started once'); }
same('8.40', DomainRenewalGateway::$calls[$count][1], 'The late charge asks only for the rest');
unset(DomainRenewalGateway::$openPayments[$missedInvoice->id]); DomainRenewalGateway::$mode = 'paid';
// An error while reading permission is not a "no": the invoice is not issued without Auto Pay, and an open one keeps its authority.
$readable = $holder('consent-read'); $issueCounts = [Invoice::count(), Operation::count()]; DomainRenewalGateway::$generationFails = true;
$failure = static function (Closure $read): ?string { try { $read(); } catch (RuntimeException $error) { return $error->getMessage(); } return null; };
checkedAttempt(array_fill(0, 2, 'Synthetic consent read failure'), fn () => [$failure(fn () => $billing->invoice($readable->id)), $failure(fn () => $autopay->renewalAutoPayContext($missedInvoice->id))],
    fn (array $thrown) => $thrown, 'A failed permission read is an error, not a refusal'); DomainRenewalGateway::$generationFails = false;
same($issueCounts, [Invoice::count(), Operation::count()], 'No invoice is saved without its permission'); $count = count(DomainRenewalGateway::$calls);
checkedAttempt(['paid', $count + 1], fn () => $billing->invoice($readable->id), fn ($issued) => [$issued->fresh()->status, count(DomainRenewalGateway::$calls)], 'The next pass issues the invoice and charges it');
$issueCounts = [Invoice::count(), Operation::count(), count(DomainRenewalGateway::$calls)];
$issueFailures = 2; $scan($deferredIssue);
same($issueCounts,[Invoice::count(),Operation::count(),count(DomainRenewalGateway::$calls)],'A second deferral creates no effects');
$scan($deferredIssue);
same([$issueCounts[0] + 1, $issueCounts[1] + 1, $issueCounts[2] + 1], [Invoice::count(), Operation::count(), count(DomainRenewalGateway::$calls)], 'The next sweep issues one debt and charges once');
$scan($deferredIssue);
$billing->invoice($deferredIssue->id);
same($issueCounts[2] + 1, count(DomainRenewalGateway::$calls), 'Finished issue work and repeated billing never charge again');
// Finished refusals leave the retry budget for other domains; the ordinary billing cursor revisits these later.
foreach (['outside_calendar', 'requests_off'] as $refusal) {
    $stoppedIssue = $holder('issue-'.str_replace('_', '-', $refusal)); $issueDomain = $stoppedIssue->id; $issueFailures = 2;
    $issueCounts = [Invoice::count(), Operation::count(), count(DomainRenewalGateway::$calls)];
    same(null, $billing->invoice($stoppedIssue->id), 'The contended issue starts with no debt');
    if ($refusal === 'outside_calendar') { $clock->instant = new DateTimeImmutable('2027-06-01T12:00:00Z'); }
    else { \Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server->id)->update(['processing_enabled'=>false]); }
    $scan($stoppedIssue);
    same($issueCounts,[Invoice::count(),Operation::count(),count(DomainRenewalGateway::$calls)],'A later issue refusal creates no debt or collection');
    \Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server->id)->update(['processing_enabled'=>true]);
}
echo "Scheduled renewal Auto Pay: consent, credits, gateway collection and native funding passed.\n";
$nativeSuccessful = true;
