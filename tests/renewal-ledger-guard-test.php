<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
require_once __DIR__.'/Support/attempt-phase.php';
require_once __DIR__.'/Support/stored-waits.php';
use App\Helpers\ExtensionHelper;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use App\Models\{Gateway,Invoice,InvoiceTransaction};
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\{PostingSource, RenewalAllocation, RenewalReservation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, OperationEvent, Operations, OperationWriter, SealTerms, StepKey, Transition, WireOutcome};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Data\{Money, SendState};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\HistoryRecovery;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRetries;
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
    expect($attempt->reservation($reservedOp) == $reservation, 'The batch retains the original attempt postings');
} finally {
    DB::rollBack();
}

$gateway=Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic loss','type'=>'gateway','enabled'=>true]);
// An unrelated live account hold stops new orders, not a fully funded existing renewal.
[$renewal, , $binding] = $makeRenewal('renewal-account-hold-placeholder.com');
MoneyReceiptGateway::disputeObservation(['invoice_id'=>$paidInvoice->id,'allocation_key'=>'stripe:dispute:synthetic_unrelated','state'=>'open','amount_minor'=>100]);
$before=$state->writes;
$runRenewal($renewal,$binding);
same(1,$state->writes-$before,'An unrelated dispute does not block a funded renewal');
MoneyReceiptGateway::$disputes=[];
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
    // The refund lands before the worker starts, or once this attempt's seal commits.
    $atSeal = $when === 'admission' ? null : AttemptPhase::arm($op->id, StepKey::renew(), 'seal', $refund);
    if ($when === 'admission') { $refund(); }
    $before = $state->writes;
    $result = $runRenewal($op, $binding);
    same($atSeal ? get_object_vars($atSeal->fired('The refund lands on '.$when)) : [], $atSeal ? get_object_vars(renewalAttempt($op)->attempt()->token) : retainedLedger($op->id)['attempts'],
        'The refund lands on '.$when.': before any attempt, or on the attempt that sealed');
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
$pendingReturn=AttemptPhase::arm($op->id,StepKey::renew(),'seal',static function()use($entry):void{RetiredLossGateway::$ledger=[$entry];});
$clock->instant=new DateTimeImmutable('2027-10-17T12:00:00Z');
$before=$state->writes;$result=$runRenewal($op,$binding);same(get_object_vars($pendingReturn->fired('The pending return lands after the seal')),get_object_vars(renewalAttempt($op)->attempt()->token),'The refusal is on the attempt whose seal saw the pending return');$clock->instant=$clock->now()->modify('+16 minutes');
$next=RenewalRetries::recover($op->id,$clock);
same([false,'renewal_definitely_unsent',0,'held',1],[$offered,$result->safe_code,$state->writes-$before,$next->state,count(renewalSeals($op))],
    'Pending AE return bars both renewal release and a same-line retry');
expect($clock->now()<$op->base_expires_at,'Recovery is tested before the base expiry');
RetiredLossGateway::$ledger=[];$money=nativeFinancialSnapshot($op->fresh());$seals=renewalSeals($op);
$refused=OperationAttempts::sealed((int)$op->id,StepKey::renew());$next=RenewalRetries::recover($op->id,$clock);
same([$op->id,'queued',null,$op->invoice_id,$op->invoice_item_id,0],[$next->id,$next->state,$next->safe_code,$next->invoice_id,$next->invoice_item_id,$state->writes-$before],
    'Without the pending return the same request queues a new attempt without sending');
same([[...$seals[0],'released'=>true]],renewalSeals($op),'The refused attempt keeps its seal, local refusal and frozen funding');
same([$money,1],[nativeFinancialSnapshot($next->fresh()),Operation::where('invoice_item_id',$op->invoice_item_id)->count()],'The retry moves no money and adds no request');
$stale=static fn()=>DB::transaction(fn()=>[OperationWriter::at($clock->now())->recordReply($refused->token,WireOutcome::reply(SendState::Sent,'accepted',[])),
    OperationWriter::at($clock->now())->consumeGrant($refused->token)]);
same([Transition::Stale,Transition::Stale],$stale(),'The refused attempt can take no reply or send once released');
// A worker claims the queued retry, then stops before its seal. Once the claim runs out, dispatch sends the request
// back to renewal execution, which claims again and sends once (checked below).
DB::transaction(function()use($op,$clock):void{
    OperationWriter::at($clock->now())->claim((int)$op->id,StepKey::renew(),$clock->now()->modify('+360 seconds'));
    $row=Operation::lockForUpdate()->findOrFail($op->id);Operations::apply($row,OperationEvent::Claim,to:$row->state);});
$clock->instant=$clock->now()->modify('+361 seconds');
same(['queued','renewal'],[$op->fresh()->state,(new RuntimeDispatch($clock))->route($op->fresh(),true)[2]??null],
    'A queued renewal whose claim ran out before its seal goes back to renewal execution');
Cache::flush();$retried=$runRenewal($op,$binding);$after=renewalSeals($op);
same([1,'pending',2,false,'accepted',$seals[0]['funding']],[$state->writes-$before,$retried->state,count($after),$after[1]['released'],$after[1]['reply'],$after[1]['funding']],
    'The retry sends once and freezes the same native postings in its own seal');
same([[...$seals[0],'released'=>true],[Transition::Stale,Transition::Stale],$after],[$after[0],$stale(),renewalSeals($op)],
    'A late reply to the refused attempt changes neither attempt');
Cache::flush();$runRenewal($op,$binding);same([1,$money],[$state->writes-$before,nativeFinancialSnapshot($op->fresh())],'No second registrar renewal and no money change');
auth()->login($user);
// Run the first-loss hold last: it deliberately blocks later checkout for this owner.
RetiredLossGateway::$ledger=[];
// A worker sealed this paid renewal and is on the wire when its claim runs out and the holding turns into a pending
// import, by either independent marker. Neither a hold nor a new claim resolves the interrupted renewal: its row, every
// ledger row and its sealed token stay as they are, and nothing is sent again. Each marker gets its own renewal.
foreach (['status'=>['status'=>'adoption_pending','provenance'=>null],'provenance'=>['status'=>'active','provenance'=>'adoption_pending']] as $marker=>$pending) {
    [$op,$d,$binding]=$makeRenewal(placeholderComFixtureName('renewal-lapsed-'.$marker.'-placeholder.com'));
    [$engine,$writer]=$compose($binding);$interrupted=null;$original=null;$writes=$state->writes;
    $state->afterWrite=static function()use($op,$d,$claims,$clock,$pending,&$interrupted,&$original):void{
        $clock->instant=$clock->now()->modify('+361 seconds');$holding=$d->fresh()->only(['status','provenance','billing_managed']);
        DB::table('domains_domains')->where('id',$d->id)->update([...$pending,'billing_managed'=>true]);
        $row=(array)DB::table('domains_operations')->where('id',$op->id)->first();$sealed=OperationAttempts::sealed((int)$op->id,StepKey::renew());
        $ledger=retainedLedger((int)$op->id);$original=get_object_vars($sealed->token);$expired=['pending',true]===[$row['state'],$sealed->dispatchUntil<$clock->now()];
        $claims->holdUnclaimed($op->id,'gate_off');$reclaimed=$claims->claim($op->id);
        $interrupted=[$d->fresh()->adoptionPending(),$expired,$reclaimed,$row===(array)DB::table('domains_operations')->where('id',$op->id)->first(),
            $ledger===retainedLedger((int)$op->id),$original===get_object_vars(OperationAttempts::sealed((int)$op->id,StepKey::renew())->token)];
        DB::table('domains_domains')->where('id',$d->id)->update($holding);};
    try{$engine->run($op->id,$writer);}finally{$state->afterWrite=null;}
    same([$original,1,1],[get_object_vars(renewalAttempt($op)->attempt()->token),count(renewalSeals($op)),$state->writes-$writes],
        'Pending '.$marker.': the interrupted renewal keeps its one sealed attempt, sends once and goes on to its reply');
    same([true,true,null,true,true,true],$interrupted,'Pending '.$marker.': a pending import never holds, reclaims or changes a renewal whose claim lapsed on the wire');
}
// A sealed renewal is on the wire, with no reply yet, a day after its seal. Its worker still holds it, so staff history
// recovery does not read it as a lost reply.
[$op,,$binding]=$makeRenewal(placeholderComFixtureName('renewal-on-wire-history-placeholder.com'));
[$engine,$writer]=$compose($binding);$onWire=null;
$state->afterWrite=static function()use($op,$clock,&$onWire):void{
    $at=$clock->instant;$clock->instant=$clock->now()->modify('+86401 seconds');
    try{$row=$op->fresh();$onWire=[$row->state,Operations::worker($row)!==null,HistoryRecovery::tooOld($row)];}finally{$clock->instant=$at;}};
try{$engine->run($op->id,$writer);}finally{$state->afterWrite=null;}
same(['pending',true,false],$onWire,'A sealed renewal its worker holds is not a lost reply for history recovery');
[$op,$d,,$invoice]=$makeRenewal('retired-loss-guard-placeholder.com',false);
$cycles->retireUnpaid($op->id);
$payment=InvoiceTransaction::create(['invoice_id'=>$invoice->id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'synthetic_retired_loss']);
$cid=MoneyFacts::creditOf($op);
MoneyFacts::retainLate($op,MoneyFacts::credit($cid,[(int)$payment->id=>PricingRule::minor($op->amount)]));
MoneyFacts::hold($op,MoneyFacts::loss('synthetic_retired_loss',(int)$payment->id,300,300,100,$cid,$clock->now()->format(DATE_ATOM)));
RetiredLossGateway::$ledger=[['invoice_id'=>(int)$invoice->id,'user_id'=>(int)$user->id,'currency'=>'USD','payment_intent_id'=>$payment->transaction_id,
    'allocation_key'=>'stripe:dispute:synthetic_retired_loss','state'=>'lost','amount_minor'=>300]];
MoneyReceiptGateway::observe(RetiredLossGateway::$ledger[0]);
$beforeLocks=RetiredLossGateway::$locks;
same([false,$beforeLocks],[\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::outdated((object)['code'=>'operation_review'],$op->fresh(),$d->operations()->get(),$d->fresh()),RetiredLossGateway::$locks],'An unsettled terminal renewal keeps its review alert without locking its receipt ledger');
foreach([false,true] as $advisory){
    $read=fn()=>RefundPayment::retiredSettled($op->fresh(),HoldingLocks::take($d->fresh(),advisory:$advisory));
    same(false,$advisory?$read():DB::transaction($read),'Dispute remainder blocks its retired renewal cycle');
}
// The Auto Pay equality still refuses an extra receipt, regardless of the dispute deficit.
InvoiceTransaction::create(['invoice_id'=>$invoice->id,'amount'=>'0.01','fee'=>'0.00','status'=>'succeeded']);
same(false,DB::transaction(fn()=>RefundPayment::retiredSettled($op->fresh(),HoldingLocks::take($d->fresh()))),'An unexplained extra payment cannot grant replacement authority');
$nativeSuccessful=true;
