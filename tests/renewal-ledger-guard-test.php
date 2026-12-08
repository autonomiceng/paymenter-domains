<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
use App\Helpers\ExtensionHelper;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use App\Models\{Gateway,Invoice,InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\{PostingSource, RenewalAllocation, RenewalReservation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationWriter, SealTerms, StepKey, Transition};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Services\{HoldingLocks,PricingRule,RenewalRetries};
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundPayment;
require __DIR__.'/Support/money-receipt.php';
class RetiredLossGateway extends MoneyReceiptGateway
{
    public static array $ledger=[]; public static int $locks=0;
    public function receiptLedgerProjection(Invoice $invoice):array {return array_values(array_filter(self::$ledger,fn($e)=>$e['invoice_id']===(int)$invoice->id));}
    public function receiptLedger(Invoice $invoice):array{self::$locks++;return array_values(array_filter(self::$ledger,fn($e)=>$e['invoice_id']===(int)$invoice->id));}
}
class_alias(RetiredLossGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');

[$reservedOp, , , $paidInvoice] = $makeRenewal(placeholderComFixtureName('allocation-rollback-placeholder.com'));
$reservation = RenewalReservation::forOperation($reservedOp, [
    new RenewalAllocation(PostingSource::Item, (int) $reservedOp->invoice_item_id, PricingRule::minor($reservedOp->amount)),
    new RenewalAllocation(PostingSource::Payment, (int) $paidInvoice->transactions()->sole()->id, PricingRule::minor($reservedOp->amount)),
]);
$writer = OperationWriter::at($clock->now()); $until = $clock->now()->modify('+360 seconds');
$token = DB::transaction(fn () => $writer->claim($reservedOp->id, StepKey::renew(), $until));
$terms = new SealTerms($reservedOp->transition_revision, str_repeat('a', 64), new Money('8.00', 'USD'), 'ordinary', $until);
$seal = fn () => $writer->seal($token, $terms, ['funding' => $reservation->seal()]);
DB::beginTransaction();
DB::beginTransaction();
try {
    // A database rollback discards both the outer transaction and its savepoint.
    DB::connection()->getPdo()->rollBack();
    same(2, DB::transactionLevel(), 'Laravel still reports the discarded savepoint');
    try { $seal(); expect(false, 'The attempt writer must refuse a discarded savepoint'); }
    catch (LogicException) {}
} finally {
    DB::rollBack(0);
}
same(null, RenewalAttempt::of($reservedOp)->reservation($reservedOp), 'No renewal postings can autocommit after an engine rollback');

DB::beginTransaction();
try {
    same(Transition::Applied, $seal(), 'The attempt seals inside a real transaction');
    $attempt = RenewalAttempt::loaded([$reservedOp])[$reservedOp->id];
    $partial = Operation::findOrFail($reservedOp->id, ['id', 'action', 'funding_basis', 'invoice_id', 'invoice_item_id']);
    expect($attempt->reservation($reservedOp) == $reservation, 'The batch retains the original attempt postings');
    same(null, $attempt->reservation($partial), 'A batch lookup without the attempt number cannot claim the original postings');
} finally {
    DB::rollBack();
}

$gateway=Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic loss','type'=>'gateway','enabled'=>true]);
// Refunds can arrive before the worker starts or after its native funding reservation commits.
$results = [];
foreach (['admission', 'reserved'] as $when) {
    RetiredLossGateway::$ledger = [];
    [$op, , $binding, $invoice] = $makeRenewal(placeholderComFixtureName("refunded-$when-placeholder.com"), false);
    $receipt = "synthetic_refunded_$when";
    ExtensionHelper::addPayment($invoice, 'AeStripe', $op->amount, '0.00', $receipt);
    $payment = $invoice->transactions()->sole()->getRawOriginal();
    $refund = static function () use ($op, $invoice, $receipt): void {
        RetiredLossGateway::$ledger = [['invoice_id' => $invoice->id, 'user_id' => $invoice->user_id, 'currency' => 'USD',
            'payment_intent_id' => $receipt, 'allocation_key' => 'stripe:refund:synthetic', 'state' => 'refunded',
            'amount_minor' => PricingRule::minor($op->amount)]];
        MoneyReceiptGateway::observe(RetiredLossGateway::$ledger[0]);
    };
    if ($when === 'admission') {
        $refund();
    } else {
        Operation::updated(static function (Operation $row) use ($op, $refund): void {
            if ($row->id === $op->id && $row->wasChanged('state') && $row->state === 'running') { DB::afterCommit($refund); }
        });
    }
    $before = $state->writes;
    $result = $runRenewal($op, $binding);
    $actual=$invoice->transactions()->sole();same(PricingRule::minor($op->amount),PricingRule::minor($actual->refunded_amount),'Exact cash refund on the original payment');
    same(array_diff_key($payment,['refunded_amount'=>true]),array_diff_key($actual->getRawOriginal(),['refunded_amount'=>true]),'Other original payment facts stay unchanged');
    $results[$when] = [$result->safe_code, $state->writes - $before];
}
same(['admission' => ['renewal_invoice_unpaid', 0], 'reserved' => ['renewal_definitely_unsent', 0]], $results,
    'A fully refunded card payment cannot fund a registrar send: '.json_encode($results));
RetiredLossGateway::$ledger=[];
[$op, , $binding,$invoice]=$makeRenewal('renewal-pending-return-placeholder.com',false);
$receipt='synthetic_pending_renewal';ExtensionHelper::addPayment($invoice,'AeStripe',$op->amount,'0.00',$receipt);
$entry=['invoice_id'=>$invoice->id,'user_id'=>$invoice->user_id,'currency'=>'USD','payment_intent_id'=>$receipt,
    'allocation_key'=>'stripe:refund:pending','state'=>'pending','amount_minor'=>100];
$staff=commerceUser();$staff->update(['role_id'=>App\Models\Role::create(['name'=>'Review renewal','permissions'=>['admin.domains.view','admin.domains.manage','admin.domains.operations.release']])->id]);auth()->login($staff);
$op->update(['state'=>'held','safe_code'=>'renewal_funding_or_authority']);
expect(HeldRelease::offered($op->fresh(),$clock->now()),'Covered renewal review offers release');
RetiredLossGateway::$ledger=[$entry];$offered=HeldRelease::offered($op->fresh(),$clock->now());
RetiredLossGateway::$ledger=[];
DB::transaction(fn()=>HeldRelease::release($op->fresh(),HoldingLocks::take($op->domain),$clock)->requireApplied());
Operation::updated(static function(Operation $row)use($op,$entry):void {
    if($row->id===$op->id&&$row->wasChanged('state')&&$row->state==='running'){DB::afterCommit(static fn()=>RetiredLossGateway::$ledger=[$entry]);}
});
$clock->instant=new DateTimeImmutable('2027-10-17T12:00:00Z');
$before=$state->writes;$result=$runRenewal($op,$binding);$clock->instant=$clock->now()->modify('+16 minutes');
$next=RenewalRetries::recover($op->id,$clock);
same([false,'renewal_definitely_unsent',0,$op->id,null],[$offered,$result->safe_code,$state->writes-$before,$next->id,RenewalRetries::successor($op)?->id],
    'Pending AE return bars both renewal release and bounded no-send successor');
expect($clock->now()<$op->base_expires_at,'Recovery is tested before the base expiry');
RetiredLossGateway::$ledger=[];$next=RenewalRetries::recover($op->id,$clock);
expect($next->id!==$op->id,'Without the pending return the same request creates a successor');
same(['queued','rejected',$op->invoice_id,$op->invoice_item_id,0],[$next->state,$op->fresh()->state,$next->invoice_id,$next->invoice_item_id,$state->writes-$before],
    'Recovery retains the same paid debt without sending');
auth()->login($user);
// Run the first-loss hold last: it deliberately blocks later checkout for this owner.
RetiredLossGateway::$ledger=[];
[$op,$d,,$invoice]=$makeRenewal('retired-loss-guard-placeholder.com',false);
$cycles->retireUnpaid($op->id);
$payment=InvoiceTransaction::create(['invoice_id'=>$invoice->id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'synthetic_retired_loss']);
$cid=MoneyReceiptGateway::local($op,'late:0',-PricingRule::minor($op->amount),[$payment->id=>PricingRule::minor($op->amount)]);
MoneyReceiptGateway::local($op,'recovery:'.hash('sha256','0:synthetic_retired_loss'),100,[$payment->id=>100],$cid);
$op->update(['funding'=>[...$op->funding,'late_credits'=>[['to'=>'account_credit','credit_id'=>$cid,'amount'=>$op->amount,'payments'=>[['id'=>(int)$payment->id,'amount_minor'=>PricingRule::minor($op->amount)]]]],
    'dispute_holds'=>[['dispute_id'=>'synthetic_retired_loss','credit_id'=>$cid,'payment_id'=>(int)$payment->id,'owed_minor'=>300,'removed_minor'=>100,'remainder_minor'=>200]]]]);
RetiredLossGateway::$ledger=[['invoice_id'=>(int)$invoice->id,'user_id'=>(int)$user->id,'currency'=>'USD','payment_intent_id'=>$payment->transaction_id,
    'allocation_key'=>'stripe:dispute:synthetic_retired_loss','state'=>'lost','amount_minor'=>300]];
MoneyReceiptGateway::observe(RetiredLossGateway::$ledger[0]);
$beforeLocks=RetiredLossGateway::$locks;
same([false,$beforeLocks],[\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::outdated((object)['code'=>'operation_review'],$op->fresh(),$d->operations()->get(),$d->fresh()),RetiredLossGateway::$locks],'An unsettled terminal renewal keeps its review alert without locking its receipt ledger');
foreach([false,true] as $advisory){
    $read=fn()=>RefundPayment::retiredSettled($op->fresh(),HoldingLocks::take($d->fresh(),advisory:$advisory));
    same(false,$advisory?$read():DB::transaction($read),'Dispute remainder blocks its retired renewal cycle');
}
// The Auto Pay equality still refuses an extra receipt, regardless of the dispute deficit.
InvoiceTransaction::create(['invoice_id'=>$invoice->id,'amount'=>'0.01','fee'=>'0.00','status'=>'succeeded']);
same(false,DB::transaction(fn()=>RefundPayment::retiredSettled($op->fresh(),HoldingLocks::take($d->fresh()))),'An unexplained extra payment cannot grant replacement authority');
$nativeSuccessful=true;
