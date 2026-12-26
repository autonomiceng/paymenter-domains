<?php
// Complimentary receipts, one reset case each: credit repair, a departed owner's credit, audited closure and refunded receipts.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/operation-fixture.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Helpers\ExtensionHelper;
use App\Models\Credit;
use App\Models\Gateway;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\Role;
use App\Models\Service;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Contracts\AdmittedRegistrarDriver;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Disposition;
use Paymenter\Extensions\Servers\Domains\Data\DriverResult;
use Paymenter\Extensions\Servers\Domains\Data\Evidence;
use Paymenter\Extensions\Servers\Domains\Data\ResultReason;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureProof;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\HoldingDeparture;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Money\Native\MoneyOutcome;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers;
use Paymenter\Extensions\Servers\Domains\Presentation\DomainPage;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
require __DIR__.'/Support/money-receipt.php';
// Each case starts from the same prepared fixture; rows, config, clock, container and fakes are restored after it.
$fixture=get_defined_vars();
$cases=[];
$cases['receipt-repair']=static function()use($fixture):void{extract($fixture);
(new NativeDomainGuard(new HolderPricing(), $clock))->boot();
app()->instance(Clock::class, $clock); $refunds = new Refunds($clock); app()->instance(Refunds::class, $refunds);
$staff = commerceUser();
$staff->update(['role_id' => Role::create(['name' => 'Complimentary repair', 'permissions' => ['admin.domains.fund']])->id]);
ComplimentaryAccounts::set($user->id, $staff, true, 'Synthetic complimentary receipt repair', $clock);
$op = $new(placeholderComFixtureName('comp-receipt-repair-placeholder.com'), false);
$invoice = Invoice::findOrFail($op->invoice_id); $account = Account::where('server_id', $op->server_id)->sole();
$cash = static fn () => PricingRule::minor((string) ($user->credits()->where('currency_code', 'USD')->value('amount') ?? '0.00'));
$state = static fn () => [$op->fresh()->state, $op->fresh()->funding_basis, Service::findOrFail($op->service_id)->status,
    $op->domain()->firstOrFail()->status, $invoice->fresh()->status, (float) $invoice->fresh()->total];
$open = static fn () => DB::table('domains_obligation_alerts')->where('domain_id', $op->domain_id)->where('operation_id', $op->id)
    ->where('code', 'refund_repair')->whereNull('resolved_at')->count();
$before = $cash(); $priorState = $state();
$failCredit = true;
Credit::saving(static function (Credit $credit) use (&$failCredit, $user): void {
    if ($failCredit && (int) $credit->user_id === (int) $user->id) { throw new DomainException('Synthetic credit store temporarily unavailable.'); }
});

// Case: a successful retry resolves the repair raised by a failed complimentary receipt credit.
InvoiceTransaction::withoutEvents(static fn () => ExtensionHelper::addPayment($invoice, null, '1.20', '0.00', 'complimentary-repair-receipt'));
Cache::flush(); $refunds->creditRetired($account);
same([1, $before, 1, $priorState], [$open(), $cash(), $invoice->transactions()->count(), $state()], 'Failed credit raises repair and preserves the receipt, money and acquisition state');
$failCredit = false; $clock->instant = $clock->now()->modify('+1 minute');
$refunds->creditRetired($account);
same($before + 120, $cash(), 'Recovered complimentary receipt credits its exact amount');
$refunds->creditRetired($account); $refunds->creditRenewalReceipts((int) $invoice->id);
same([$before + 120, 2, $priorState], [$cash(), $invoice->transactions()->count(), $state()], 'Repeated recovery cannot duplicate money or change acquisition state');
$paid=$invoice->transactions()->where('transaction_id','complimentary-repair-receipt')->sole();$creditRow=$invoice->transactions()->where('is_credit_transaction',true)->sole();
same([120,-120],[PricingRule::minor($paid->amount),PricingRule::minor($creditRow->amount)],'Recovered payment and signed credit retained once');
same(0, $open(), 'Successful complimentary receipt credit resolves refund_repair');
echo "Successful complimentary receipt recovery resolves its repair alert.\n";
};
$cases['departed-owner-credit']=static function()use($fixture):void{extract($fixture);
(new NativeDomainGuard(new HolderPricing(), $clock))->boot();
app()->instance(Clock::class, $clock); app()->instance(Refunds::class, new Refunds($clock));
$staff = commerceUser();
$staff->update(['role_id' => Role::create(['name' => 'Departed complimentary receipts', 'permissions' => [
    'admin.domains.fund', 'admin.domains.view', 'admin.domains.manage', HoldingDeparture::PERMISSION,
]])->id]);
ComplimentaryAccounts::set($user->id, $staff, true, 'Synthetic complimentary acquisitions', $clock);
$cash = static fn (int $owner) => PricingRule::minor((string) (Credit::where('user_id', $owner)->where('currency_code', 'USD')->value('amount') ?? '0.00'));
$other = commerceUser(); $otherBefore = $cash((int) $other->id);
$results = []; $expected = [];

// Case: departed complimentary acquisitions return a late receipt once to the retained owner.
foreach (['register', 'transfer'] as $action) {
    foreach (['after_commit', 'sweep'] as $path) {
        Cache::flush();
        $op = $new(placeholderComFixtureName('comp-departed-'.$action.'-'.str_replace('_', '-', $path).'-placeholder.com'), false, true, $action);
        $d = $op->domain()->firstOrFail();
        // Retained completed acquisition fixture; departure and both receipt paths run their real services.
        $op->update(['state' => 'succeeded', 'cost' => [...($op->cost ?? []), 'actual' => ['amount' => '8.95', 'currency' => 'USD']],
            'confirmed_expires_at' => '2027-10-18', 'completed_at' => $clock->now()]);
        ComplimentaryInvoices::complete($op);
        Service::withoutEvents(fn () => Service::findOrFail($op->service_id)->update(['status' => 'active']));
        $d->update(['status' => 'active', 'provider_expires_at' => '2027-10-18', 'observation' => [
            'renewal_ownership' => ['identity' => ObservationRecords::identity($d), 'owned' => false, 'at' => $clock->now()->format(DATE_ATOM)],
        ]]);
        $ticket = StaffHoldingReview::ticket((int) $staff->id, (int) $d->id, HoldingDeparture::ACTION,
            StaffHoldingReview::stamp(HoldingLocks::take($d->fresh(), advisory: true)), $clock);
        $departure = (new HoldingDeparture($clock))->confirm($staff, (int) $d->id, $ticket, 'other_registrar', 'Checked the synthetic registrar account.');
        same(MoneyOutcome::Applied, $departure->outcome, 'The completed '.$action.' confirms departure: '.$departure->error?->getMessage());
        same(true, DepartureProof::verified($d->fresh()), 'Departure releases the name with verified retained ownership');
        $record = $d->fresh()->renewal_policy['departure'];
        $invoice = Invoice::findOrFail($op->invoice_id); $items = $invoice->items()->orderBy('id')->get()->map->getAttributes()->all();
        same(['paid', 0.0, 0, 2], [$invoice->status, (float) $invoice->total, $invoice->transactions()->count(), count($items)], 'Completed complimentary receipt retains its charge and offset');
        $account = Account::where('server_id', $op->server_id)->sole(); $before = $cash((int) $user->id);
        $reference = 'departed-comp-'.$action.'-'.$path;
        $pay = static fn () => ExtensionHelper::addPayment($invoice, null, '1.00', '0.00', $reference);
        if ($path === 'sweep') {
            InvoiceTransaction::withoutEvents($pay);
            same($before, $cash((int) $user->id), 'An interrupted receipt handler has not yet credited money');
            app(Refunds::class)->creditRetired($account);
        } else {
            DB::transaction(static function () use ($pay, $cash, $user, $before): void {
                $pay(); same($before, $cash((int) $user->id), 'Credit waits for the outer receipt commit');
            });
        }
        $first = $cash((int) $user->id) - $before;
        ExtensionHelper::addPayment($invoice->fresh(), null, '1.00', '0.00', $reference);
        app(Refunds::class)->creditRetired($account); app(Refunds::class)->creditRetired($account);
        $key = $action.':'.$path;
        $results[$key] = [$first, $cash((int) $user->id) - $before, $cash((int) $other->id) - $otherBefore];
        $expected[$key] = [100, 100, 0];
        same(['succeeded', 'departed', null, 'cancelled', 'paid', 0.0, 2, (int) $user->id],
            [$op->fresh()->state, $d->fresh()->status, $d->fresh()->reservation_name, Service::findOrFail($op->service_id)->status,
                $invoice->fresh()->status, (float) $invoice->fresh()->total, $invoice->transactions()->count(), (int) $invoice->fresh()->user_id],
            'Late receipt preserves completed acquisition, departure and native invoice state: '.$key);
        $paid=$invoice->transactions()->where('transaction_id',$reference)->sole();$creditRow=$invoice->transactions()->where('is_credit_transaction',true)->sole();
        same([100,-100],[PricingRule::minor($paid->amount),PricingRule::minor($creditRow->amount)],'Original payment and signed credit are retained once');
        same($record, $d->fresh()->renewal_policy['departure'], 'Receipt recovery preserves the confirmed departure');
        same($items, $invoice->items()->orderBy('id')->get()->map->getAttributes()->all(), 'Receipt recovery preserves invoice items');
    }
}
same($expected, $results, 'Departed complimentary receipt credits original owner exactly once: '.json_encode($results));
echo "Departed complimentary receipts return once to the original owner.\n";
};
$cases['closure']=static function()use($fixture):void{extract($fixture);
// Native audited support answers must close issued zero receipts without inventing a payment.
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/owner-pages.php';
(new NativeDomainGuard(new HolderPricing(),$clock))->boot();
app()->instance(Clock::class,$clock);app()->instance(AccountBindings::class,$bindings);app()->instance(Refunds::class,new Refunds($clock));
$staff=commerceUser();$staff->update(['role_id'=>Role::create(['name'=>'Complimentary closure','permissions'=>[
    'admin.domains.view','admin.domains.manage','admin.domains.fund','admin.domains.manage-policy','admin.domains.settings.enom_answer','admin.invoices.update','admin.domains.operations.credit','admin.domains.operations.refund']])->id]);
ComplimentaryAccounts::set($user->id,$staff,true,'Audited closure account',$clock);
staffPanel();$settings=new StaffSettingsWrites($bindings);
// No money is owed on a held complimentary order: both the page and direct staff action refuse a refund.
$held=$new(placeholderComFixtureName('comp-held-refund-placeholder.com'),false);
$held->update(['state'=>'held','safe_code'=>'staff_review_required']);
$before=[$held->fresh()->getRawOriginal(),$held->domain->fresh()->getRawOriginal(),$nativeMoney()];
$expiry=DomainPage::expires($owners->present($held->domain->fresh()),null,'https://support.example.com');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$held->id])->assertActionHidden('refund');
$ticket=StaffOperationReview::ticket($staff->id,$held->domain_id,$held->id,'refund',StaffOperationReview::stamp($held,$held->domain),$clock);
$failure=null;try{(new StaffOperations($clock))->run($staff,$held->domain_id,$held->id,'refund',$ticket,'Review complimentary order cancellation');}
catch(\Paymenter\Extensions\Servers\Domains\Operations\OperationRefused $error){$failure=$error;}
same('This request has no paid invoice.',$failure?->getMessage(),'The staff refund writer refuses a complimentary order with current permission');
same($before,[$held->fresh()->getRawOriginal(),$held->domain->fresh()->getRawOriginal(),$nativeMoney()],'A refused complimentary refund changes no order or money');
same($expiry,DomainPage::expires($owners->present($held->domain->fresh()),null,'https://support.example.com'),'A refused complimentary refund leaves the customer page unchanged');
$supportWriter=new class($writer) implements AdmittedRegistrarDriver {
    public function __construct(private $inner){}
    public function register($op,$context):DriverResult{return $this->inner->register($op,$context);}
    public function renew($op,$context):DriverResult{throw new LogicException('No renewal in this fixture.');}
    public function transferIn($op,$context):DriverResult{
        $this->inner->transferIn($op,$context);
        return new DriverResult($op->binding,Disposition::Accepted,SendState::Sent,ResultReason::Acknowledged,new Evidence(transferReference:'9001'));
    }
};
$engine=new DomainOperations($claims,$preflight,$supportWriter,$clock);$writer->engine=$engine;
foreach(['register','transfer']as$action){
    $clock->instant=$now;
    $op=$new(placeholderComFixtureName('comp-support-'.$action.'-placeholder.com'),false,true,$action);
    $op=$engine->execute($op->id);same('sealed',($op->acquisitionAttempt()?->attempt() ?? [])['seal']??null,'The support fixture retains a real sealed attempt');
    if($action==='transfer'){
        // Synthetic final readback retains the reference captured by the original accepted send.
        $op->update(['policy'=>[...$op->policy,'reconciliation'=>['transfer_status'=>'rejected','reason'=>'transfer_rejection_unreconciled']]]);
    }
    $clock->instant=$now->modify('+25 hours');expect(RegistrarAnswers::eligible($op,$clock->now()),'The original attempt is eligible for an account-specific final answer');
    // Staff record an Enom answer after a read of this attempt. This fixture has no reader, so it saves that read.
    $op->update(['policy'=>[...$op->policy,'status_check'=>['outcome'=>'awaiting_answer','at'=>$clock->now()->getTimestamp(),'attempt_identity'=>RegistrarAnswers::identity($op),'read_attempted'=>true,'facts'=>[]]]]);
    $attempt=$op->acquisitionAttempt()?->attempt();$calls=$writer->calls;$money=$nativeMoney();
    $review=new Review($staff->id,$op->server_id,null,'enom_answer',Review::ticket($staff->id,$op->server_id,null,'enom_answer',Review::stamp($op->server_id,null)),'Record final complimentary order answer');
    $input=['operation_id'=>$op->id,'attempt_hash'=>RegistrarAnswers::reviewIdentity($op),'outcome'=>$action==='register'?'not_processed':'transfer_rejected',
        'order_reference'=>$action==='register'?'':'9001','case_reference'=>'synthetic-complimentary-case','evidence'=>'Registrar confirmed this account and original attempt cannot complete.',
        'confirmed'=>true,'final_confirmed'=>true,'charge'=>'0.00','registrar_refund'=>'0.00'];
    // A corrupted receipt must refuse the final answer before it can close either order.
    DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'pending']);
    $retained=$op->fresh()->getRawOriginal();$badMoney=$nativeMoney();$refusal=null;
    try{$settings->run($review,$input,$clock->now());}catch(DomainException $e){$refusal=$e;}
    same('Complimentary receipt authority changed.',$refusal?->getMessage(),'The staff answer refuses a non-Paid zero receipt: '.$action);
    same([$retained,$badMoney],[$op->fresh()->getRawOriginal(),$nativeMoney()],'A refused answer preserves its operation and every native money row: '.$action);
    DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'paid']);
    $review=new Review($staff->id,$op->server_id,null,'enom_answer',Review::ticket($staff->id,$op->server_id,null,'enom_answer',Review::stamp($op->server_id,null)),'Record final complimentary order answer');
    // Fail the native service projection after the final answer commits, once only.
    $failService=(int)$op->service_id;
    DB::listen(static function($q)use(&$failService):void {
        if($failService&&str_starts_with($q->sql,'update "services"')&&in_array('cancelled',$q->bindings,true)&&(int)end($q->bindings)===$failService){
            $failService=0;throw new RuntimeException('Synthetic transient closure failure');
        }
    });
    $failure=null;try{$settings->run($review,$input,$clock->now());}catch(RuntimeException $e){$failure=$e;}
    expect($failService===0&&$failure?->getMessage()==='Synthetic transient closure failure','The final answer reaches a transient native closure failure');
    $op->refresh();same('rejected',$op->state,'Final answer remains committed');
    expect(\Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof::purchaseReturn($op, $op->domain)['answer_id'] > 0,
        'Retry uses the retained exact final answer');
    expect(Service::findOrFail($op->service_id)->status!=='cancelled','Failed closure has not cancelled the native service');
    same($money,$nativeMoney(),'Failed complimentary closure moves no money');
    $page=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id]);
    $page->assertActionVisible('credit')->callAction('credit',['reason'=>'Complete retained complimentary order closure'])->assertHasNoActionErrors()->assertNotified('Order closed')->assertActionHidden('credit');
    $op->refresh();
    $events=array_column(\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewHistory::rows($op),'event');
    expect(in_array('Order closed',$events,true)&&!in_array('Refund checked',$events,true),'Actual complimentary Close order history never calls it a refund');
    same(0,DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','refund_repair')->whereNull('resolved_at')->count(),'Successful staff retry clears its failed-closure alert');
    same(['rejected',$action==='register'?'registration_rejected':'transfer_rejected','cancelled'],[$op->state,$op->domain->status,Service::findOrFail($op->service_id)->status],'The final answer closes the operation, domain and native service');
    same($attempt,$op->acquisitionAttempt()?->attempt(),'Support closure preserves the original sealed attempt');
    same('paid',Invoice::findOrFail($op->invoice_id)->status,'The zero receipt stays Paid');
    same(null,MoneyFacts::returnOf($op),'No refund is invented for an account-funded order');
    // The real zero-receipt closure and its rendered page must not imply a refund is owed.
    $slots=domainPage(view('domains::management.owner-slots',['domain'=>$owners->present($op->domain->fresh()),'summary'=>null,'support'=>null])->render());
    same([false,false],[isset($slots['returned']),isset($slots['expires'])],'A closed complimentary '.$action.' names no refund and no expiry');
    $closed=[$op->fresh()->getRawOriginal(),$op->domain->fresh()->getRawOriginal(),Service::findOrFail($op->service_id)->getRawOriginal()];
    refundTurn();
    same($closed,[$op->fresh()->getRawOriginal(),$op->domain->fresh()->getRawOriginal(),Service::findOrFail($op->service_id)->getRawOriginal()],'The paid refund sweep leaves a closed complimentary operation, domain and service untouched');
    same(null,app(Refunds::class)->creditRejected($op->id),'Repeated closure returns no credit');
    $ticket=StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,'credit',StaffOperationReview::stamp($op,$op->domain),$clock);
    (new StaffOperations($clock))->run($staff,$op->domain_id,$op->id,'credit',$ticket,'Recheck complimentary closure');
    same($money,$nativeMoney(),'Support, repeat closure and staff retry preserve native money history');
    same($calls,$writer->calls,'Support and retry never resend the registrar order');
}
same(0,Credit::count(),'Complimentary answers create no credit');same(0,InvoiceTransaction::count(),'Complimentary answers create no payment');
};
$cases['refunded-receipt']=static function()use($fixture):void{extract($fixture);
class ComplimentaryRefundGateway extends MoneyReceiptGateway {
    public static array $ledger = []; public static int $locks=0;
    public function receiptLedgerProjection(Invoice $invoice):array {return [...self::$ledger[$invoice->id] ?? [], ...parent::receiptLedger($invoice)];}
    public function receiptLedger(Invoice $invoice): array { self::$locks++; return $this->receiptLedgerProjection($invoice); }
}
class_alias(ComplimentaryRefundGateway::class, 'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
Gateway::create(['extension' => 'AeStripe', 'name' => 'Synthetic refunded receipt', 'type' => 'gateway', 'enabled' => true]);
(new NativeDomainGuard(new HolderPricing(), $clock))->boot();
app()->instance(Clock::class, $clock); app()->instance(Refunds::class, new Refunds($clock));
$staff = commerceUser();
$staff->update(['role_id' => Role::create(['name' => 'Complimentary refunded receipts', 'permissions' => ['admin.domains.fund']])->id]);
ComplimentaryAccounts::set($user->id, $staff, true, 'Complimentary refunded fixture', $clock);
$credit = static fn () => PricingRule::minor((string) ($user->credits()->where('currency_code', 'USD')->value('amount') ?? '0.00'));
require __DIR__.'/Support/owner-pages.php';
$presenter=new \Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter($owners,$native,new HolderPricing());
$results = []; $expected = []; MoneyReceiptGateway::$lost = false;
$returned = static fn (Invoice $invoice) => array_sum(array_column(array_filter(MoneyReceiptGateway::$returns, static fn ($r) => $r['invoice_id'] === (int) $invoice->id), 'amount_minor'));
// The gateway refunded part or all of a 10.00 payment on the zero receipt before the missed handler's sweep.
foreach ([0 => 1000, 400 => 600, 1000 => 0] as $refunded => $owed) {
    $op = $new(placeholderComFixtureName('comp-refunded-'.$refunded.'-placeholder.com'), false, true, 'register');
    $invoice = Invoice::findOrFail($op->invoice_id); $reference = 'comp-refunded-'.$refunded;
    InvoiceTransaction::withoutEvents(static fn () => ExtensionHelper::addPayment($invoice, 'AeStripe', '10.00', '0.00', $reference));
    $before = $credit();
    $refunds = app(Refunds::class); $account = Account::where('server_id', $op->server_id)->sole();
    $repair = static fn () => DB::table('domains_obligation_alerts')->where('operation_id', $op->id)->where('code', 'refund_repair')->whereNull('resolved_at')->exists();
    if ($refunded === 1000) {
        ComplimentaryRefundGateway::$ledger[$invoice->id] = [['invoice_id' => 0]];
        $refunds->creditRetired($account);
        same([true, $before], [$repair(), $credit()], 'An unreadable complimentary receipt keeps a refund repair without crediting');
    }
    ComplimentaryRefundGateway::$ledger[$invoice->id] = [['invoice_id' => (int) $invoice->id, 'user_id' => (int) $user->id,
        'currency' => 'USD', 'payment_intent_id' => $reference, 'allocation_key' => 'stripe:refund:re_'.$refunded, 'state' => $refunded===0?'failed':'refunded', 'amount_minor' => $refunded?:1000]];
    MoneyReceiptGateway::observe(ComplimentaryRefundGateway::$ledger[$invoice->id][0]);
    $refunds->creditRetired($account); $first = $credit() - $before;
    if ($refunded === 1000) {
        same(false, $repair(), 'The next sweep resolves a fully returned complimentary receipt repair');
    }
    $refunds->creditRetired($account); $refunds->creditRenewalReceipts((int) $invoice->id);
    $fresh = $op->fresh(); $invoice = $invoice->fresh(); $beforeLocks=ComplimentaryRefundGateway::$locks;
    $results[$refunded] = [$first, $credit() - $before, $invoice->status,
        isset($presenter->invoice($user,$invoice->id)[$fresh->invoice_item_id]), ComplimentaryRefundGateway::$locks-$beforeLocks];
    $expected[$refunded] = [$owed, $owed, 'paid', true, 0];
}
same($expected, $results, 'A refunded complimentary receipt credits only its unrefunded remainder, once, and the native invoice line stays valid without a ledger lock: '.json_encode($results));
// A card payment goes back to its card and the rest becomes account credit, each once. A refund that was never sent becomes credit.
foreach (['refunded', 'void'] as $end) {
    MoneyReceiptGateway::$outcome = 'pending';
    $op = $new(placeholderComFixtureName('comp-mixed-'.$end.'-placeholder.com'), false, true, 'register');
    $invoice = Invoice::findOrFail($op->invoice_id); $before = $credit(); $account = Account::where('server_id', $op->server_id)->sole();
    InvoiceTransaction::withoutEvents(static function () use ($invoice, $end): void {
        ExtensionHelper::addPayment($invoice, null, '2.00', '0.00', 'comp-bank-'.$end);
        ExtensionHelper::addPayment($invoice, 'AeStripe', '10.00', '0.00', 'comp-card-'.$end);
    });
    $sweep = static function () use ($account, $invoice): void { app(Refunds::class)->creditRetired($account); app(Refunds::class)->creditRenewalReceipts((int) $invoice->id); };
    $ready = static fn (): bool => ComplimentaryInvoices::receipt($op->fresh(), $invoice->fresh(), $invoice->items()->sole(), $invoice->items()->get(), $invoice->transactions()->get(), $user->credits()->where('currency_code', 'USD')->sole());
    $sweep(); $sweep();
    same([200, 1000, false], [$credit() - $before, $returned($invoice), $ready()], 'A pending card refund keeps the complimentary order waiting: '.$end);
    $key = array_key_last(MoneyReceiptGateway::$returns);
    if ($end === 'refunded') { MoneyReceiptGateway::complete($invoice, $key); }
    else { MoneyReceiptGateway::$returns[$key] = [...MoneyReceiptGateway::$returns[$key], 'state' => 'void', 'refund_id' => null]; }
    $sweep(); $sweep();
    same([$end === 'refunded' ? 200 : 1200, 1000, true], [$credit() - $before, $returned($invoice), $ready()], 'Everything went back once and the order can go on: '.$end);
}
echo "A complimentary receipt returns card money to its card and the rest as credit.\n"; $nativeSuccessful = true;
};
nativeFixtureCases($cases,array_intersect_key($fixture,array_flip(['clock','staff','user'])));
$nativeSuccessful=true;
