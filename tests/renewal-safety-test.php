<?php
// Enom d1392a8 stale/overrun/ambiguous renewal scenarios; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
// These cases exercise only Enom; cross-registrar fencing has its own renewal tests.
$reuseRenewalHolding = true;
$fixtureRegistrars = ['enom'];
require __DIR__.'/Support/renewal-execution.php';
use App\Models\{InvoiceTransaction, ServiceCancellation};
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Data\{
    Action, DateEvidence, ExpiryPrecision, Money, Query, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand;
\Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema::install();
$invoicePresenter=new \Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts),$native,new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing());
$admissionReads = [ReadCommand::Info, ReadCommand::RenewalInfo, ReadCommand::Check, ReadCommand::Info, ReadCommand::Renewal, ReadCommand::Balance];
$confirmationReads = [ReadCommand::Info, ReadCommand::Renewal, ReadCommand::Info, ReadCommand::Expiry, ReadCommand::Order];
// Funds can arrive days after the first hold, up to the existing provider-safe boundary.
require __DIR__.'/Support/reminder-mail.php';
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
foreach(['topup','return','unknown'] as $case){
    [$op,$d,$b,$invoice]=$makeRenewal(placeholderComFixtureName('funds-end-'.$case.'-placeholder.com'));[$engine,$writer,$completion]=$compose($b,true,false);
    $account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->sole();
    $clock->instant=new DateTimeImmutable('2027-10-12T12:00:00Z');$state->balance='0.00';$writes=$state->writes;
    same('queued',$engine->run($op->id,$writer)->state,'Paid funds-short renewal waits without sending');
    $until=new DateTimeImmutable('@'.\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::renewalDeadline($op->fresh()));same('2027-10-18T12:00:00+00:00',$until->format(DATE_ATOM),'Funds wait retains the exact existing ordinary expiry');
    $clock->instant=$clock->now()->modify('+1 day');Cache::flush();same('queued',$engine->run($op->id,$writer)->state,'Funds-short renewal retries on the same obligation');
    $clock->instant=new DateTimeImmutable('2027-10-16T12:00:00Z');Cache::flush(); // Native cache TTL uses wall time; these jumps stand for separate daily ticks.
    \Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account,$clock->now());same('queued',$op->fresh()->state,'No three-day renewal cutoff');
    if($case==='topup'){
        $state->balance='100.00';$topped=$engine->run($op->id,$writer);same('pending',$topped->state,'Top-up two days before expiry still renews: '.($topped->safe_code??'none'));
        $state->expiry='2028-10-18';$state->charge='8.00';$state->billDate='10/16/2027 5:00:01 AM';same('succeeded',$completion->run($op->id)->state,'Topped-up renewal finishes');
        same($writes+1,$state->writes,'Top-up sends once');continue;
    }
    $clock->instant=$until->modify('-1 second');\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account,$clock->now());same('queued',$op->fresh()->state,'Wait remains open immediately before the boundary');
    if($case==='unknown'){sealRenewal($op,at:$clock->now());}
    $credit=fn()=>\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)(App\Models\Credit::where('user_id',$d->user_id)->where('currency_code','USD')->value('amount')??'0.00'));$before=$credit();
    $clock->instant=$until;$reads=count($state->calls);$engine->run($op->id,$writer);same($reads,count($state->calls),'Elapsed funds wait cannot start another admission');
    \Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account,$clock->now());
    if($case==='unknown'){
        same('queued',$op->fresh()->state,'Possible send remains unresolved');same($before,$credit(),'Uncertain attempt receives no return');
        expect(DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','funds_wait_review')->whereNull('resolved_at')->exists(),'Uncertain elapsed renewal retains review');continue;
    }
    same(['rejected','renewal_funds_expired'],[$op->fresh()->state,$op->fresh()->safe_code],'Definitely-unsent paid renewal closes at the boundary');
    same('cancelled',$invoice->fresh()->status,'Closed cycle invoice fences further collection');
    same('renewal_funds_expired',$invoicePresenter->invoiceOutcome($user,(int)$invoice->id)->kind,'Funds-expired closure is distinct from unpaid cancellation');
    same($before+\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($op->amount),$credit(),'Unsupported gateway returns the payment once as bridge credit');
    \Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account,$clock->now());app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class)->creditRejected($op->id);$engine->run($op->id,$writer);
    same($before+\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($op->amount),$credit(),'Repeated sweeps and return retries cannot duplicate money');same($writes,$state->writes,'Closed renewal never sends');
    commerceReject(fn()=>$billing->invoice($d->id,$d->service->user,1));
    commerceReject(fn()=>DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles::next(\Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($d))));
    \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules::enroll($op->server_id);$notices=new \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders($clock,$renewBindings);
    expect($notices->remind($d->id),'Customer receives the actual payment-return notice');same(false,$notices->remind($d->id),'Return notice keeps its one delivery identity');
    same('domains_domain_order_refunded',Illuminate\Support\Facades\Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last()->emailTemplate->key,'Boundary uses the existing return notice');
    // A stale payment form can settle this cancelled invoice; reuse incremental returns after the first refund.
    $refunds=app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class);$before=$credit();
    InvoiceTransaction::create(['invoice_id'=>$invoice->id,'amount'=>'0.50','fee'=>'0.00','status'=>'succeeded']);
    same('cancelled',$invoice->fresh()->status,'Native late settlement leaves the closed renewal invoice cancelled');
    same(1,$refunds->retryPending(),'Ordinary refund sweep returns late money on the funds-closed renewal');
    same($before+50,$credit(),'Only the new unsupported payment reaches account credit');
    same(null,$refunds->creditRejected($op->id),'Late bridge return retries once');
    expect($notices->remind($d->id),'Late bridge return receives its own customer notice');
    same(false,$notices->remind($d->id),'Late notice preserves its original delivery identity');
    require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');MoneyReceiptGateway::$lost=false;
    $gateway=\App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Money receipt fixture','type'=>'gateway','enabled'=>true]);
    InvoiceTransaction::create(['invoice_id'=>$invoice->id,'amount'=>'0.75','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'receipt_funds_closed']);
    $plan=static fn()=>array_map(fn($a)=>[$a['receipt'],$a['amount_minor']],\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::plans($op->fresh())[0]['allocations']??[]);$refunds->creditRejected($op->id);
    same([[['receipt_funds_closed',75]],1,$before+50],[$plan(),MoneyReceiptGateway::$sends,$credit()],'The first attempt retains and sends the exact late receipt return');$refunds->creditRejected($op->id);
    $money=\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$invoice->id);$own=array_values(array_filter($money['ledger'],fn($r)=>$r['payment_intent_id']==='receipt_funds_closed'));
    same([true,[[75,'refunded']],[['receipt_funds_closed',75]]],[$money['settled'],array_map(fn($r)=>[$r['amount_minor'],$r['state']],$own),$plan()],'The closed receipt completes its own allocation; the repeat keeps the exact plan');
    same([1,$before+50],[MoneyReceiptGateway::$sends,$credit()],'Only the original payment returned this late receipt, with no second account credit');
    expect(!DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','refund_repair')->whereNull('resolved_at')->exists(),'The own return leaves no repair alert');

}
$state->balance='100.00';
// Admission and completion faults branch from two points on the same ordinary renewal.
$checkpoint = static function ($op, $d, $binding, $invoice) use ($state, $clock): Closure {
    $restore = nativeRegistrarCheckpoint($clock, $state);
    return static function () use ($restore, $op, $d, $binding, $invoice): array {
        $restore();
        return [$op->fresh(), $d->fresh(), $binding, $invoice->fresh()];
    };
};
[$op, $d, $b, $invoice] = $makeRenewal(placeholderComFixtureName('renew-eighteen-placeholder.com'));
$paid = $checkpoint($op, $d, $b, $invoice);
[$engine, $writer, $completion] = $compose($b); $writes = $state->writes;
same('pending', $engine->run($op->id, $writer)->state, 'Ordinary renewal acknowledges once');
same([...$admissionReads, ...$admissionReads], $state->calls, 'Two independent six-read admissions preserve exact order');
same($writes + 1, $state->writes, 'Exactly one Extend between admission and confirmation');
$pending = $checkpoint($op, $d, $b, $invoice);
$state->expiry = '2028-10-18'; $state->charge = '8.00';
same('succeeded', $completion->run($op->id)->state, 'Ordinary renewal requires actual charge and full-year expiry');
same([...$admissionReads, ...$admissionReads, ...$confirmationReads], $state->calls, 'Captured renewal confirmation retains both fresh identities, dedicated expiry and order');
same(18, count($state->calls) + $state->writes - $writes, 'Ordinary success uses 12 admission + 1 Extend + 5 confirmation calls');
$completion->run($op->id); $engine->run($op->id, $writer);
same(18, count($state->calls) + $state->writes - $writes, 'Completed workers remain silent');
foreach (['unpaid', 'cancelled', 'paused', 'cost', 'unknown', 'disabled', 'authority', 'boundary', 'rate', 'second_flags', 'second_cost', 'balance', 'balance_unknown', 'second_balance', 'second_balance_unknown', 'quote_deadline', 'seal_reversal'] as $case) {
    [$op, $d, $b, $invoice] = $case === 'unpaid'
        ? $makeRenewal(placeholderComFixtureName('safety-unpaid-placeholder.com'), false)
        : $paid();
    [$engine, $writer] = $compose($b, $case !== 'disabled'); $writes = $state->writes;
    if ($case === 'cancelled') { ServiceCancellation::create(['service_id' => $d->service_id, 'type' => 'immediate', 'reason' => 'Synthetic']); }
    if ($case === 'paused') { $d->refresh()->update(['renewal_policy' => [...$d->renewal_policy, 'automatic_spend_paused' => true]]); }
    if ($case === 'cost') { $state->price = '8.01'; }
    if ($case === 'unknown') { $state->price = '?'; }
    if (in_array($case, ['balance', 'balance_unknown'], true)) { $state->balance = $case === 'balance' ? '7.99' : '?'; }
    if ($case === 'quote_deadline') { $state->duringCommand = ReadCommand::Renewal; $state->during = static fn () => $clock->instant = $clock->now()->modify('+121 seconds'); }
    if ($case === 'seal_reversal') {
        $state->duringCommand = ReadCommand::Balance;
        $state->during = static function () use ($state, $invoice) {
            $state->during = static fn () => InvoiceTransaction::create(['invoice_id' => $invoice->id, 'amount' => '-0.01', 'fee' => '0.00', 'status' => 'succeeded']);
        };
    }
    if ($case === 'authority') { $state->during = static fn () => $d->update(['confirmed_revision' => 2]); }
    if ($case === 'boundary') { $state->duringCommand = ReadCommand::Renewal; $state->during = static fn () => $clock->instant = new DateTimeImmutable('2027-10-18T12:00:01Z'); }
    if ($case === 'rate') { $accepted = new Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance($b, true, true, 25, true); $accepted->reserve($b); }
    if (str_starts_with($case, 'second_')) {
        $state->duringCommand = ReadCommand::Balance;
        $state->during = static function () use ($state, $case) { $state->duringCommand = ReadCommand::RenewalInfo; $state->during = static function () use ($state, $case) { if ($case === 'second_flags') { $state->auto = '1'; } elseif ($case === 'second_cost') { $state->price = '9.00'; } else { $state->balance = $case === 'second_balance' ? '7.99' : '?'; } }; };
    }
    if ($case === 'unpaid') { checkedWait(StoredWait::unpaid($op,'pending'),fn()=>$engine->run($op->id, $writer),fn()=>$state->writes,'Unsafe unpaid retained'); }
    else { $retained = $engine->run($op->id, $writer); same([$op->id, in_array($case,['rate','boundary','disabled','balance','balance_unknown','second_balance','second_balance_unknown','quote_deadline','seal_reversal'],true)?'queued':'held'], [$retained->id, $retained->state], 'Unsafe '.$case.' retained'); }
    same($writes, $state->writes, 'Unsafe '.$case.' sends nothing'); $held = $op->fresh();
    if ($cause = ['paused' => 'renewal_spend_paused', 'cancelled' => 'renewal_funding_or_authority'][$case] ?? null) { same($cause, $held->safe_code, 'Renewal hold keeps its cause: '.$case); }
    same(null, renewalAttempt($held), 'Refusal precedes seal'); if ($case !== 'unpaid') { same(!in_array($case,['rate','boundary','disabled','balance','balance_unknown','second_balance','second_balance_unknown','quote_deadline','seal_reversal'],true), $held->policy['renewal_execution']['refundable_later'], 'Paid debt retained for26'); }
    else { App\Helpers\ExtensionHelper::addPayment($invoice, null, $op->amount); same('pending', $engine->run($op->id,$writer)->state, 'Late native settlement executes after an early unpaid check'); }
    if ($case === 'disabled') { same('pending', $runRenewal($held,$b)->state, 'Enabling execution recovers the same paid obligation'); }
    $expectedReads = match ($case) {
        'cost', 'second_cost', 'second_balance', 'second_balance_unknown', 'seal_reversal' => [...$admissionReads, ...$admissionReads],
        'second_flags' => [...$admissionReads, ...array_slice($admissionReads, 0, 5)],
        'balance', 'balance_unknown', 'boundary', 'quote_deadline' => $admissionReads,
        'unknown' => array_slice($admissionReads, 0, 3),
        'authority' => $admissionReads,
        default => null,
    };
    if ($expectedReads !== null) { same($expectedReads, $state->calls, 'Exact fresh refusal sequence '.$case); }
    if(in_array($case,['balance','balance_unknown','second_balance','second_balance_unknown'],true)){
        same(str_ends_with($case,'unknown')?0:1,DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','renewal_funds')->whereNull('resolved_at')->count(),'Only a balance read as too low has a durable funds alert: '.$case);
    }
    $state->balance = '100.00';
    same('2027-10-18', $d->fresh()->provider_expires_at->format('Y-m-d'), 'No fabricated expiry');
    if (in_array($case, ['cost', 'second_cost'], true)) { same(true, $d->fresh()->renewal_policy['automatic_spend_paused'], 'Overrun pauses spending'); }
    $state->duringCommand = null;
}
[$op, $d, $b] = $makeRenewal(placeholderComFixtureName('safety-forged-placeholder.com')); [$engine, $writer] = $compose($b);
$descriptor = new AdmittedOperation($b, new Query($d->domain, Action::Renew, 1), $op->operation_key, 'fake', 1, 'fake', str_repeat('a',64), new Money('8.00','USD'), new DateEvidence('2027-10-18',ExpiryPrecision::Date,'synthetic'));
$ctx = new RequestContext($b, RequestOrigin::Background, $clock->now()->modify('+120 seconds'), new RequestBudget(1), $clock);
commerceReject(fn () => $writer->renew($descriptor, $ctx)); commerceReject(fn () => $writer->renew(clone $descriptor, $ctx));
foreach (['term', 'wrong_term', 'order_expiry', 'charge', 'owner', 'id', 'second_owner', 'second_id', 'drift', 'auto_drift', 'expiry_race'] as $case) {
    [$op, $d, $b] = $pending();
    [, , $completion] = $compose($b);
    same('pending', $op->state, 'Original acknowledged'); $state->expiry = '2028-10-18';
    if ($case === 'term') { $state->after = '2027-10-18'; }
    if ($case === 'charge') { $state->charge = '?'; }
    if ($case === 'owner') { $state->owner = 'foreign'; }
    if ($case === 'id') { $state->id = '999'; }
    if ($case === 'expiry_race') { $state->during = static fn () => $d->update(['confirmed_revision' => 2]); }
    if ($case === 'drift') { $state->charge = '9.00'; }
    if ($case === 'wrong_term') { $state->years = 2; }
    if ($case === 'order_expiry') { $state->orderExpiry = '2028-10-19'; }
    if ($case === 'auto_drift') { $state->auto = '1'; $state->charge = '8.00'; }
    if (in_array($case, ['second_owner', 'second_id'], true)) {
        $state->duringCommand = ReadCommand::Renewal;
        $state->during = static function () use ($state, $case) { if ($case === 'second_owner') { $state->owner = 'foreign'; } else { $state->id = '999'; } };
    }
    $state->calls = [];
    $done = $completion->run($op->id);
    $expectedReads = match ($case) {
        'owner' => [ReadCommand::Info, ReadCommand::Order],
        'second_owner' => [ReadCommand::Info, ReadCommand::Renewal, ReadCommand::Info, ReadCommand::Order],
        default => $confirmationReads,
    };
    same($expectedReads, $state->calls, 'Reconciliation refusal retains exact identity/expiry/order sequence '.$case);
    $state->duringCommand = null; $state->orderExpiry = null;
    same(in_array($case, ['drift', 'auto_drift'], true) ? 'succeeded' : 'pending', $done->state, 'Completion '.$case.' proof policy');
    if ($case === 'drift') { same(true, $d->fresh()->renewal_policy['automatic_spend_paused'], 'Incurred actual overrun pauses future spending'); same('9.00', $done->cost['actual']['amount'], 'Actual charge retained'); }
    elseif ($case === 'auto_drift') {
        same(['auto_renew'], \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($done)->settlement()['evidence']['observed_corrections'], 'Enom auto-renew drift is correction evidence, not a completion veto');
        // The settled renewal's read proof schedules its own auto-renew correction; scheduling makes no registrar call.
        $scheduled = \Paymenter\Extensions\Servers\Domains\Management\Changes\CorrectionWork::produce($d->fresh(),
            new \Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement($bindings, $clock, new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures(management: true), true),
            new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($b, static fn () => throw new LogicException('Scheduling makes no management exchange')));
        same(['auto_renew_off', 'queued', $op->operation_key], [$scheduled?->action, $scheduled?->state, $scheduled?->policy['management']['correction'] ?? null],
            'A settled Enom renewal with auto-renew on schedules its auto-renew correction');
    }
    else { same('2027-10-18', $d->fresh()->provider_expires_at->format('Y-m-d'), 'Ambiguous proof never stamps expiry'); }
}
echo "Renewal refusal, one-attempt grants, fresh rechecks and completion safety passed\n"; $nativeSuccessful = true;
