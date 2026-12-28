<?php
// Enom d1392a8 complimentary/cancelled-unpaid cycles; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require_once __DIR__.'/Support/domain-page.php';
require_once __DIR__.'/Support/attempt-phase.php';
require __DIR__.'/Support/renewal-cycle-fixture.php';
require_once __DIR__.'/Support/fixture-cases.php';
require __DIR__.'/Support/money-receipt.php';
class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
use App\Models\{InvoiceTransaction, Role};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting, Capabilities};
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{HolderPricing, PricingRule};
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
// Every case starts from the same batch of paid, registered and unsent original holdings and buys its renewals from
// its own group of them. Shared routes are registered before the checkpoint; the late case reads them.
require_once dirname(__DIR__).'/Domains/routes/owned.php';require_once dirname(__DIR__).'/Domains/routes/web.php';app('router')->getRoutes()->refreshNameLookups();
$consumed=static function(string $group)use($cycleGroups):void{same([],array_values(array_diff($cycleGroups[$group],array_keys($GLOBALS['cycleConsumed']))),'All independent acquisition scenarios ran');};
// Pin each case to the prepared read and Carbon clocks explicitly, whatever a reset restores.
$pinned=[$clock->now(),Carbon\Carbon::getTestNow(),Carbon\CarbonImmutable::getTestNow()];
$pin=static function()use($clock,$pinned):void{[$clock->instant,$carbon,$immutable]=$pinned;Carbon\Carbon::setTestNow($carbon);Carbon\CarbonImmutable::setTestNow($immutable);};
$fixed=compact('makeRenewal','runRenewal','earlyRenewal','compose','clock','at','billing','cycles','user','product','state','native','prices','bindings','consumed','pin');

// Cancelled unpaid debt gets one replacement, and expiry cancels only provably unsent unpaid renewals.
$cases['unpaid']=static function()use($fixed):void {extract($fixed);
    $pin();
    [$op, $d, $b, $invoice] = $makeRenewal(placeholderComFixtureName('renew-replacement-placeholder.com'), false);
    $clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
    DB::transaction(fn()=>$invoice->update(['status' => 'cancelled'])); commerceReject(fn () => $billing->invoice($d->id, $user));
    MoneyFacts::retireUnpaid($op, $clock); $retired = $op->fresh()->getRawOriginal(); $debt = $invoice->fresh()->getRawOriginal();
    $replacementInvoice = $billing->invoice($d->id, $user); $replacement = Operation::where('invoice_id', $replacementInvoice->id)->sole();
    same($op->operation_key.':replacement:1', $replacement->operation_key, 'Terminal unpaid debt receives distinct replacement key');
    same($replacementInvoice->id, $billing->invoice($d->id, $user)->id, 'Exactly one current debt');
    same($retired, $op->fresh()->getRawOriginal(), 'Original cycle evidence retained'); same($debt, $invoice->fresh()->getRawOriginal(), 'Original debt retained');
    \App\Helpers\ExtensionHelper::addPayment($replacementInvoice,null,$replacement->amount,'0.00');
    commerceReject(fn () => MoneyFacts::retireUnpaid($replacement, $clock));
    $clock->instant = new DateTimeImmutable('2027-10-18T11:59:00Z');
    same('pending', $runRenewal($replacement, $b)->state, 'Replacement paid obligation executes once');
    // Expiry cleanup uses the staff proof, regardless of owner preference or billing switches.
    foreach (['manual_on','manual_off','scheduled_on','scheduled_off','transaction','sent','collecting','pending','uncertain'] as $case) {
        [$unpaid,$expiredDomain,,$unpaidInvoice]=$makeRenewal(placeholderComFixtureName('expiry-cancel-'.str_replace('_','-',$case).'-placeholder.com'),false,1,false,static function($domain)use($case,$billing):void {
            if(str_starts_with($case,'scheduled_')){
                $billing->invoice($domain->id);
            }
        });
        $expiredDomain->update(['renewal_policy'=>[...($expiredDomain->renewal_policy??[]),'owner_auto_renew'=>!str_ends_with($case,'_off')]]);
        if($case==='transaction'){InvoiceTransaction::create(['invoice_id'=>$unpaidInvoice->id,'amount'=>'0.01','fee'=>'0.00','status'=>'processing']);}
        if($case==='sent'){sealRenewal($unpaid,at:$clock->now());}
        if($case==='collecting'){
            \App\Models\Gateway::create(['name'=>'Synthetic','extension'=>'AeStripe','type'=>'gateway','enabled'=>true]);
            MoneyReceiptGateway::$openPayments[$unpaidInvoice->id]='kept';
        }
        if(in_array($case,['pending','uncertain'],true)){$unpaid->update(['state'=>$case]);}
        $snapshot=static fn()=>serialize([$unpaid->fresh()->getRawOriginal(),$unpaidInvoice->fresh()->getRawOriginal()]);
        $clock->instant=new DateTimeImmutable('2027-10-17T23:59:59Z');$before=$snapshot();
        $cycles->expireUnpaid($expiredDomain->id);same($before,$snapshot(),'Day before expiry preserves '.$case);
        // One cleanup runs late, the day after expiry.
        $clock->instant=new DateTimeImmutable($case==='manual_off'?'2027-10-19T00:00:00Z':'2027-10-18T00:00:00Z');$calls=$state->calls;$writes=$state->writes;
        $cycles->expireUnpaid($expiredDomain->id);
        if(in_array($case,['manual_on','manual_off','scheduled_on','scheduled_off'],true)){
            same(['cancelled','rejected','renewal_cancelled_unpaid'],[$unpaidInvoice->fresh()->status,$unpaid->fresh()->state,$unpaid->fresh()->safe_code],'Expiry cancels unpaid '.$case);
            $audit=$unpaid->fresh()->policy['unpaid_retirement'];
            same([$case==='manual_off'?'Domain expired':'Unpaid on expiry day',$unpaidInvoice->id,['invoice'=>'pending','operation'=>'waiting'],['invoice'=>'cancelled','operation'=>'rejected']],
                [$audit['reason'],$audit['invoice_id'],$audit['before'],$audit['after']],'Cancellation retains financial audit');
        }else{same($before,$snapshot(),'Expiry skips '.$case);}
        $after=$snapshot();$cycles->expireUnpaid($expiredDomain->id);same($after,$snapshot(),'Repeated expiry cleanup is a no-op: '.$case);
        same([$calls,$writes],[$state->calls,$state->writes],'Cancellation makes no registrar calls');
        if($case==='collecting'){unset(MoneyReceiptGateway::$openPayments[$unpaidInvoice->id]);}
        if($case==='manual_on'){
            $expiredDomain->update(['provider_expires_at'=>'2027-11-18']);$clock->instant=new DateTimeImmutable('2027-10-19T12:00:00Z');
            foreach([1,2] as $pass){
                $key=DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles::next(HoldingLocks::take($expiredDomain->fresh())));
                same('renew:'.$expiredDomain->id.':g'.$expiredDomain->authority_generation.':2027-11-18',$key,'Moved expiry permits a later cycle key: '.$pass);
            }
            $cycles->expireUnpaid($expiredDomain->id);same($after,$snapshot(),'Future expiry preserves cancelled history');
        }
    }
    $consumed('unpaid');
};

// Native credit auto-use follows the global setting and pays only the remaining balance.
$cases['credit']=static function()use($fixed):void {extract($fixed);
    $pin();
    // Retained server rows are ignored: true cannot override global off, false cannot block global on/unset.
    $product->server->settings()->updateOrCreate(['key'=>'credits_auto_use'],['value'=>true,'type'=>'boolean']);
    config(['settings.credits_auto_use'=>false]);
    [$op, $d, $b, $offBill] = $makeRenewal(placeholderComFixtureName('renew-credit-global-off-placeholder.com'),false, 1, true, static fn () => config(['settings.credits_auto_use'=>false]));
    same('pending',$offBill->status,'Native global credit opt-out respected'); same(0,$offBill->transactions()->count(),'No global opt-out settlement');
    same(10000,\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)$user->credits()->where('currency_code','USD')->sole()->amount),'Global opt-out credit untouched');
    $product->server->settings()->where('key','credits_auto_use')->sole()->update(['value'=>false]);
    $creditBalance = static fn (): int => PricingRule::minor((string) $user->credits()->where('currency_code', 'USD')->sole()->amount);
    $creditBefore = $creditBalance();
    config(['settings.credits_auto_use'=>false]);
    [$op, $d, $b, $creditBill] = $makeRenewal(placeholderComFixtureName('renew-credit-placeholder.com'), false, 1, false, static fn () => config(['settings.credits_auto_use'=>true]));
    same('paid', $creditBill->status, 'Global opt-in pays renewal despite stale server opt-out');
    same(1, (int) $creditBill->transactions()->sole()->is_credit_transaction, 'Native credit settlement retained');
    same($creditBefore - PricingRule::minor((string) $creditBill->total), $creditBalance(), 'Full credit deducts exactly the invoice amount in minor units');
    same('pending', $runRenewal($op, $b)->state, 'Native credit is current paid funding');
    config(['settings.credits_auto_use'=>false]);
    $creditBefore = $creditBalance();
    [$op, $d, $b, $defaultBill] = $makeRenewal(placeholderComFixtureName('renew-credit-default-placeholder.com'), false, 1, false, static function (): void {
        config(['settings'=>collect(config('settings'))->except('credits_auto_use')->all()]);
        expect(!config()->has('settings.credits_auto_use'), 'Global credit setting is absent');
    });
    same('paid', $defaultBill->status, 'Unset global setting uses native default-on');
    same(1, $defaultBill->transactions()->count(), 'Default-on creates one native credit settlement');
    same(1, (int) $defaultBill->transactions()->sole()->is_credit_transaction, 'Default-on settlement is credit');
    same($creditBefore - PricingRule::minor($defaultBill->total), $creditBalance(), 'Default-on deducts exactly the invoice amount');
    same(false, $product->server->settings()->where('key','credits_auto_use')->sole()->value, 'Stale server row is retained unchanged');
    config(['settings.credits_auto_use'=>false]); $creditBefore = $creditBalance();
    [$op, $d, $b, $scheduledBill] = $makeRenewal(placeholderComFixtureName('renew-credit-scheduled-placeholder.com'), false, 1, false, static function ($d) use ($billing): void {
        config(['settings.credits_auto_use'=>true]);
        same('paid', $billing->invoice($d->id)->status, 'Scheduled renewal follows global credit opt-in');
    });
    same(1, (int) $scheduledBill->transactions()->sole()->is_credit_transaction, 'Scheduled renewal uses one native credit payment');
    same($creditBefore - PricingRule::minor($scheduledBill->total), $creditBalance(), 'Scheduled billing deducts credit once');
    foreach (['insufficient' => -1, 'exact' => 0] as $case => $delta) {
        config(['settings.credits_auto_use' => false]); // Acquisition stays outside the renewal credit scenario.
        $balanceBefore = null;
        [$op, $d, $b, $bill] = $makeRenewal(placeholderComFixtureName('renew-credit-'.$case.'-placeholder.com'), false, 1, false,
            static function ($domain) use ($user, $delta, &$balanceBefore): void {
                $balanceBefore = PricingRule::minor((string) $domain->service->fresh()->price) + $delta;
                $user->credits()->where('currency_code', 'USD')->sole()->update(['amount' => PricingRule::decimal($balanceBefore)]);
                config(['settings.credits_auto_use' => true]);
            });
        same(PricingRule::minor((string) $bill->total) + $delta, $balanceBefore, 'Credit '.$case.' boundary is relative to actual invoice total');
        same($delta === 0 ? 'paid' : 'pending', $bill->status, 'Auto-use '.$case.' credit invoice status');
        same($delta === 0 ? 1 : 0, $bill->transactions()->count(), 'Auto-use '.$case.' credit transaction count');
        same($delta === 0 ? 0 : $balanceBefore, $creditBalance(), 'Auto-use '.$case.' credit balance');
        if ($delta === 0) { same(1, (int) $bill->transactions()->sole()->is_credit_transaction, 'Exact credit uses native settlement'); }
    }
    // An earlier synchronous payment during invoice creation changes the native remaining balance.
    $prepaidRemaining = null;
    Operation::created(static function ($operation) use (&$prepaidRemaining): void {
        if ($operation->action !== 'renew' || $prepaidRemaining === null) { return; }
        $amount = PricingRule::minor($operation->amount) - $prepaidRemaining;
        \App\Helpers\ExtensionHelper::addPayment($operation->invoice_id, null, PricingRule::decimal($amount));
    });
    foreach (['partial' => 100, 'settled' => 0, 'overpaid' => -1] as $case => $remaining) {
        config(['settings.credits_auto_use'=>false]); $prepaidRemaining = null;
        [$op, $d, $b, $bill] = $makeRenewal(placeholderComFixtureName('renew-credit-'.$case.'-placeholder.com'), false, 1, false, static function () use ($user, $remaining, &$prepaidRemaining): void {
            $user->credits()->where('currency_code','USD')->sole()->update(['amount'=>'100.00']);
            $prepaidRemaining = $remaining; config(['settings.credits_auto_use'=>true]);
        });
        same('paid', $bill->status, 'Already funded '.$case.' invoice stays paid');
        $creditPayments = $bill->transactions()->where('is_credit_transaction',true)->get();
        same($case === 'partial' ? 1 : 0, $creditPayments->count(), 'Only positive remaining balance uses credit');
        same(10000 - max(0, $remaining), $creditBalance(), 'Credit deducts only the remaining balance');
        if ($case === 'partial') { same($remaining, PricingRule::minor($creditPayments->sole()->amount), 'Credit transaction records remaining, not total'); }
    }
    $prepaidRemaining = null;
    $consumed('credit');
};

// Early renewals nobody pays close after a week; the scheduled invoice still issues.
$cases['early']=static function()use($fixed):void {extract($fixed);
    $pin();
    // An early renewal nobody pays closes after a week with nothing sent, and the scheduled invoice still comes.
    [$early,$earlyDomain,,$earlyInvoice]=$earlyRenewal('renew-early-placeholder.com','2027-08-01T12:00:00Z');$sent=[$state->calls,$state->writes];
    // Only this domain's own renewal, on its registrar account, can be cancelled unpaid.
    $held=\Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::page($earlyDomain->fresh());
    $retires=static function(array $change)use($early,$held):bool { $op=$early->fresh();foreach($change as $field=>$value){$op->$field=$value;}
        return \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles::canRetireUnpaid($op,$held); };
    same([true,false,false,false],array_map($retires,[[],['server_id'=>$early->server_id+1],['registrar_key'=>'other'],['account_fingerprint'=>str_repeat('e',64)]]),'A renewal of another registrar account is not this one to cancel');
    $clock->instant=$at('2027-08-08T11:59:00Z');$cycles->closeEarlyUnpaid($earlyDomain->id);same('pending',$earlyInvoice->fresh()->status,'The week is not up yet');
    $clock->instant=$at('2027-08-08T12:00:00Z');$cycles->closeEarlyUnpaid($earlyDomain->id);$early=$early->fresh();
    same(['cancelled','rejected','renewal_cancelled_unpaid','Early renewal not paid'],[$earlyInvoice->fresh()->status,$early->state,$early->safe_code,$early->policy['unpaid_retirement']['reason']],'Unpaid early renewal closes');
    same($sent,[$state->calls,$state->writes],'Closing an early renewal sends nothing to the registrar');
    $invoicePresenter=new \Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts),$native,new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing());
    same('renewal_cancelled_unpaid',$invoicePresenter->invoiceOutcome($user,(int)$earlyInvoice->id)->kind,'Closed early renewal is available without a late-credit note');
    same(null,\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::renewalCycle($earlyDomain->fresh(),true),'The customer sees no closed invoice and can renew again');
    [$dropped,$droppedDomain,,$droppedInvoice]=$earlyRenewal('renew-dropped-placeholder.com','2027-08-09T12:00:00Z');$clock->instant=$at('2027-08-09T12:00:00Z');
    app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);\Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionRetirement::boot();
    $readEarly=fn()=>\Paymenter\Extensions\Servers\Domains\Contracts\Reads::earlyRenewal((int)$droppedInvoice->id);
    same(['domain'=>'renew-dropped-placeholder.com','expires'=>$dropped->base_expires_at->format('Y-m-d')],$readEarly(),'An unpaid early renewal names its domain and the expiry it keeps');
    $earlyRow=DB::table('invoices')->where('id',$droppedInvoice->id);$earlyRow->update(['status'=>'paid']);
    same(null,$readEarly(),'Its paid invoice is no unpaid renewal, even before the payment is recorded on it');$earlyRow->update(['status'=>'pending']);
    DB::transaction(fn()=>$droppedInvoice->update(['status'=>'cancelled']));
    same(['rejected','renewal_cancelled_unpaid',null],[$dropped->fresh()->state,$dropped->fresh()->safe_code,$readEarly()],'Cancelling an early invoice closes its renewal at once');
    same(null,\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::renewalCycle($droppedDomain->fresh(),true),'and its owner can renew again');
    $clock->instant=$at('2027-08-10T12:00:00Z');$again=$billing->invoice($earlyDomain->id,$user);$againOp=Operation::where('invoice_id',$again->id)->sole();
    expect(str_ends_with($againOp->operation_key,':replacement:1'),'Renew now after closing makes a new invoice');
    DB::table('domains_operations')->where('id',$againOp->id)->update(['created_at'=>'2027-08-10 12:00:00']);$clock->instant=$at('2027-08-17T12:00:00Z');$cycles->closeEarlyUnpaid($earlyDomain->id);same('cancelled',$again->fresh()->status,'A second unpaid early renewal closes too');
    $clock->instant=$at('2027-09-27T12:00:00Z');$scheduled=$billing->invoice($earlyDomain->id);$scheduledOp=Operation::where('invoice_id',$scheduled->id)->sole();
    same(['2027-10-11','pending',true],[$scheduled->due_at->format('Y-m-d'),$scheduled->status,str_ends_with($scheduledOp->operation_key,':replacement:2')],'The scheduled invoice issues on its usual day');
    same(null,\Paymenter\Extensions\Servers\Domains\Contracts\Reads::earlyRenewal((int)$scheduled->id),'A scheduled renewal is not an early one');
    $clock->instant=$at('2027-10-05T12:00:00Z');$cycles->closeEarlyUnpaid($earlyDomain->id);same('pending',$scheduled->fresh()->status,'The scheduled invoice is never closed as early');
    // Once the billing window opens the invoice is the normal one, and money on the way keeps it open.
    [,$windowDomain,,$windowInvoice]=$earlyRenewal('renew-early-window-placeholder.com','2027-09-25T12:00:00Z');
    $clock->instant=$at('2027-10-03T12:00:00Z');$cycles->closeEarlyUnpaid($windowDomain->id);same('pending',$windowInvoice->fresh()->status,'An invoice that reached the billing window stays');
    foreach (['processing','succeeded'] as $status) {
        [$paying,$payingDomain,,$payingInvoice]=$earlyRenewal('renew-early-'.$status.'-placeholder.com','2027-08-01T12:00:00Z');
        InvoiceTransaction::create(['invoice_id'=>$payingInvoice->id,'amount'=>'1.00','fee'=>'0.00','status'=>$status]);
        same('pending',$payingInvoice->fresh()->status,'Partial '.$status.' receipt has not paid the invoice');
        $clock->instant=$at('2027-08-09T12:00:00Z');$cycles->closeEarlyUnpaid($payingDomain->id);
        same($payingDomain->domain,\Paymenter\Extensions\Servers\Domains\Contracts\Reads::earlyRenewal((int)$payingInvoice->id)['domain']??null,'A part payment leaves it an unpaid early renewal: '.$status);
        same(['pending','waiting'],[$payingInvoice->fresh()->status,$paying->fresh()->state],$status.' receipt keeps renewal authority open');
    }
    // A declined card leaves evidence but no money: close the early invoice and issue its scheduled replacement.
    [$failed,$failedDomain,,$failedInvoice]=$earlyRenewal('renew-early-failed-placeholder.com','2027-08-01T12:00:00Z');
    $failedReceipt=InvoiceTransaction::create(['invoice_id'=>$failedInvoice->id,'amount'=>$failed->amount,'fee'=>'0.00','status'=>'failed']);$failedEvidence=$failedReceipt->fresh()->getRawOriginal();
    $clock->instant=$at('2027-08-08T12:00:00Z');$cycles->closeEarlyUnpaid($failedDomain->id);
    same(['cancelled','rejected','renewal_cancelled_unpaid'],[$failedInvoice->fresh()->status,$failed->fresh()->state,$failed->fresh()->safe_code],'Failed-only early renewal closes after seven days');
    same($failedEvidence,$failedReceipt->fresh()->getRawOriginal(),'Retain the failed receipt unchanged');
    $clock->instant=$at('2027-09-27T12:00:00Z');$failedReplacement=$billing->invoice($failedDomain->id);$failedNext=Operation::where('invoice_id',$failedReplacement->id)->sole();
    expect($failedReplacement->id!==$failedInvoice->id,'Scheduled billing replaces the cancelled failed-only invoice');
    same(['pending',$failed->operation_key.':replacement:1'],[$failedReplacement->status,$failedNext->operation_key],'Scheduled replacement has one new cycle obligation');
    same($failedReplacement->id,$billing->invoice($failedDomain->id)->id,'Repeated scheduled billing retains one replacement');
    // Staff and customer read the same billing date: at the issue date the invoice is the normal one for both.
    [$edge]=$earlyRenewal('renew-early-edge-placeholder.com','2027-09-20T12:00:00Z');app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);$edgeLabel=static fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels::requestStatus($edge->fresh())['reason'];
    $clock->instant=$at('2027-09-20T12:00:00Z');same(RequestStatus::earlyRenewal($edge->policy['calendar']['due']),$edgeLabel(),'Before the issue date staff read the early words');
    $clock->instant=$at($edge->policy['calendar']['issue'].'T00:00:00Z');same(null,\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles::early($edge->fresh(),$clock->now()),'On the issue date it is the normal invoice');
    expect($edgeLabel()!==RequestStatus::earlyRenewal($edge->policy['calendar']['due']),'Staff stop saying early on the same date');
    $consumed('early');
};

// Money landing on a closed renewal invoice becomes account credit once.
$cases['late']=static function()use($fixed):void {extract($fixed);
    $pin();
    // Money can land after the week: Stripe writes no local row until its first webhook, so a closed invoice can still be paid. It all becomes credit.
    config(['settings.credits_auto_use'=>true]);$cash=static fn()=>PricingRule::minor((string)($user->credits()->first()?->amount??'0.00'));$pay=App\Helpers\ExtensionHelper::class;
    $closed=static function(string $name)use($earlyRenewal,$cycles,$clock,$at,$user):array {
        $user->credits()->update(['amount'=>'0.00']);$made=$earlyRenewal($name,'2027-08-01T12:00:00Z');config(['settings.credits_auto_use'=>true]);$clock->instant=$at('2027-08-08T12:00:00Z');$cycles->closeEarlyUnpaid($made[1]->id);same('cancelled',$made[3]->fresh()->status,'The week closes the invoice');
        $clock->instant=$at('2027-08-09T12:00:00Z');return $made;
    };
    $notes=static fn($domain)=>Operation::where('domain_id',$domain->id)->get()->map(fn($op)=>\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles::lateNote($op))->filter()->values()->all();
    $words=static fn(string $amount)=>'Paid after this invoice closed. We added '.$amount.' to account credit.';
    [$late,$lateDomain,,$lateInvoice]=$closed('renew-late-partial-placeholder.com');
    $pay::addPayment($lateInvoice->id,null,'1.00');refundTurn();
    same(100,$cash(),'A $1 payment on a closed invoice becomes $1 of credit');
    same([$words('$1.00')],$notes($lateDomain),'The closed request shows the amount and where it goes');
    same($words('$1.00'),\Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels::requestStatus($late->fresh())['reason'],'Staff read the same words');
    refundTurn();same(100,$cash(),'A payment is credited once: the next sweep changes nothing');
    same(1,Operation::where('domain_id',$lateDomain->id)->where('action','renew')->count(),'Late money starts no renewal');
    // A late credit row that names an unknown payment, or whose amount differs from its shares, reads as a check on every page, with nothing written.
    $reader=commerceUser();$reader->update(['role_id'=>Role::create(['name'=>'Late credit reader','permissions'=>['admin.domains.view']])->id]);Illuminate\Support\Facades\Auth::login($reader);
    $review='Our team is checking the payment return. Contact support with the invoice number.';$validLate=MoneyFacts::stored($late);
    $rows=static fn()=>serialize([DB::table('invoices')->orderBy('id')->get(),DB::table('invoice_transactions')->orderBy('id')->get(),DB::table('credits')->orderBy('id')->get(),DB::table('domains_operations')->orderBy('id')->get()]);
    foreach(['unknown payment'=>['late-payment',[999999=>100]],'unbalanced'=>['late-amount',150]] as $kind=>$fault){
        MoneyFacts::restore($late,$validLate);MoneyFacts::forge($late,...$fault);
        $before=$rows();
        same([$review],$notes($lateDomain),'A closed renewal with '.$kind.' credit coverage shows the check note');
        same($review,\Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels::requestStatus($late->fresh())['reason'],'Staff lists read the check note for '.$kind.' coverage');
        same($review,\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::for($late->fresh())['reason'],'The staff request page reads the check note for '.$kind.' coverage');
        same([],domainHistory($lateDomain,kind:'refund'),'History claims no refund with '.$kind.' coverage');
        same($before,$rows(),'Reading '.$kind.' credit coverage writes no money or request row');
    }
    MoneyFacts::restore($late,$validLate);Illuminate\Support\Facades\Auth::logout();
    same([$words('$1.00')],$notes($lateDomain),'Readable coverage restores the credited amount');
    [$twice,$twiceDomain,,$twiceInvoice]=$closed('renew-late-twice-placeholder.com');$amount=PricingRule::minor($twice->amount);
    foreach([1,2] as $n){$pay::addPayment($twiceInvoice->id,null,$twice->amount);refundTurn();same($n*$amount,$cash(),'Full payment '.$n.' on a closed invoice becomes credit');}
    same([$words(\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::notice(PricingRule::decimal(2*$amount)))],$notes($twiceDomain),'The note adds up what was credited');
    // A retained refund record already covers the first payment; its after-commit credit never ran.
    [$frozen,,,$frozenInvoice]=$closed('renew-late-frozen-placeholder.com');app()->bind(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class,static fn()=>throw new RuntimeException('Synthetic lost worker'));
    $first=$pay::addPayment($frozenInvoice->id,null,$frozen->amount);app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class);
    $paid=[(int)$first->id=>PricingRule::minor($frozen->amount)];
    $credit=App\Models\Credit::firstOrCreate(['user_id'=>$frozen->domain->user_id,'currency_code'=>'USD'],['amount'=>'0.00']);
    $credit->update(['amount'=>$frozen->amount]);
    MoneyFacts::retain($frozen,MoneyFacts::credit($credit->id,$paid));$refund=MoneyFacts::returnRecords($frozen->fresh())['refund'];
    $pay::addPayment($frozenInvoice->id,null,'2.00');refundTurn();
    same([200+PricingRule::minor($frozen->amount),$refund],[$cash(),MoneyFacts::returnRecords($frozen->fresh())['refund']],'A later payment is credited and the frozen credit stays as it was');
    // A card declined after the close leaves the scheduled renewal free to issue.
    [$declined,$declinedDomain,,$declinedInvoice]=$closed('renew-late-declined-placeholder.com');
    $pay::addFailedPayment($declinedInvoice->id,null,$declined->amount);same('cancelled',$declinedInvoice->fresh()->status,'A failed payment keeps the invoice closed');
    $clock->instant=$at('2027-09-27T12:00:00Z');$next=$billing->invoice($declinedDomain->id);same(['pending',true],[$next->status,str_ends_with(Operation::where('invoice_id',$next->id)->sole()->operation_key,':replacement:1')],'A declined card does not block the scheduled renewal');
    // A declined card is not money, so it does not stop a good payment after it. That credit then pays the scheduled invoice.
    [$good,$goodDomain,,$goodInvoice]=$closed('renew-late-good-placeholder.com');
    $pay::addFailedPayment($goodInvoice->id,null,$good->amount);$pay::addPayment($goodInvoice->id,null,$good->amount);refundTurn();same(PricingRule::minor($good->amount),$cash(),'The good payment becomes credit');
    $clock->instant=$at('2027-09-27T12:00:00Z');$next=$billing->invoice($goodDomain->id);same(['paid',0],[$next->status,$cash()],'The next renewal invoice uses the credit');
    same([], \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($good)->terminal()['evidence']['transactions'], 'Recorded unpaid retirement keeps its empty evidence after the late return');
    same($next->id, $billing->invoice($goodDomain->id)->id, 'The scheduled replacement of an unpaid retirement is idempotent');
    // The replacement invoice was already open when the money landed. A checkout could be open on it, so the sweep leaves the credit to the customer.
    [$first,$openDomain,,$firstInvoice]=$closed('renew-late-open-placeholder.com');$open=$billing->invoice($openDomain->id,$user);same('pending',$open->status,'The replacement waits for payment');
    $pay::addPayment($firstInvoice->id,null,$first->amount);refundTurn();$kept=PricingRule::minor($first->amount);same($kept,$cash(),'The late money is credit');
    $billing->invoice($openDomain->id);same(['pending',$kept,0],[$open->fresh()->status,$cash(),$open->transactions()->count()],'A sweep leaves an open invoice and the credit alone');
    Livewire\Livewire::actingAs($user)->test(App\Livewire\Invoices\Show::class,['invoice'=>$open->fresh()])->set('selectedMethod','credit')->call('processPayment');
    same(['paid',0,1],[$open->fresh()->status,$cash(),$open->transactions()->count()],'The customer applies the credit on the invoice');
    // The check the registrar step runs before it sends the renewal.
    Illuminate\Support\Facades\DB::transaction(function()use($open,$openDomain){$l=Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($openDomain->fresh());\Paymenter\Extensions\Servers\Domains\Money\Allocations\RenewalFunding::requireCurrent($l['operations']->firstWhere('invoice_id',$open->id),$l);});
    $consumed('late');
};

// Staff complimentary renewal of a retired unpaid cycle: audited authority and each refusal.
$cases['complimentary']=static function()use($fixed):void {extract($fixed);
    $pin();
    $staff = commerceUser(); $role = Role::create(['name'=>'Renewal funding','permissions'=>['admin.domains.manage','admin.domains.fund']]); $staff->update(['role_id'=>$role->id]);
    foreach (['complete', 'revoked', 'unknown', 'over', 'exact', 'term', 'unauthorized'] as $case) {
        [$unpaid, $d, $b, $invoice] = $makeRenewal(placeholderComFixtureName('complimentary-'.$case.'-placeholder.com'), false);
        $years = 1;
        if ($case === 'term') {
            $clock->instant = $at('2027-09-27T12:00:00Z');
            $caps = Capabilities::routed();
            $capabilitiesRoute = new ReflectionProperty(CallerRouting::class, 'active');
            $routes = $capabilitiesRoute->getValue();
            // Keep the installed gate and annual pricing; simulate the nullable capabilities route.
            $withoutRoute = new DomainBilling($bindings, new NativeDomainGuard(new HolderPricing($caps), $clock), $clock);
            $capabilitiesRoute->setValue(null, array_diff_key($routes, [Capabilities::class => true]));
            try {
                $snapshot = static fn () => serialize([$d->fresh()->getRawOriginal(), $d->service->fresh()->getRawOriginal(),
                    $invoice->fresh()->getRawOriginal(), Operation::where('domain_id',$d->id)->get()->map->getRawOriginal()->all()]);
                $before = $snapshot();
                same($invoice->id, $withoutRoute->invoice($d->id, $user, 1)->id, 'Missing capability route keeps the existing invoice');
                same($before, $snapshot(), 'Retained debt keeps its term, amount and dates');
                MoneyFacts::retireUnpaid($unpaid, $clock);
                same([1], $withoutRoute->renewalChoices($d)['terms'], 'Missing capability route offers only annual owner renewal');
                same([1], array_keys($cycles->complimentaryOptions($d->id, $staff)['terms']), 'Missing capability route offers only annual staff renewal');
                $before = $snapshot();
                commerceReject(fn () => $withoutRoute->invoice($d->id, $user, 2));
                commerceReject(fn () => $cycles->complimentary($d->id, $staff, 3, new Money('24.00','USD'), 'staff_reviewed'));
                same($before, $snapshot(), 'Refused longer terms leave authority and debt intact');
            } finally { $capabilitiesRoute->setValue(null, $routes); }
        } else { MoneyFacts::retireUnpaid($unpaid, $clock); }
        $clock->instant = $at('2027-10-17T11:59:00Z'); // The last day staff can give one.
        commerceReject(fn () => $cycles->complimentary($d->id, $user, $years, new Money('8.00','USD'), 'staff_reviewed'));
        $nativePrice = $d->service->fresh()->price; $nativeMode = $d->fresh()->price_mode;
        $comp = $cycles->complimentary($d->id, $staff, $years, new Money('8.00','USD'), 'staff_reviewed');
        same('complimentary', $comp->funding_basis, 'Independent audited authority'); same($years, (int)$comp->term, 'Explicit fixed complimentary term');
        same(null, $comp->invoice_id, 'No complimentary invoice'); same($nativePrice, $d->service->fresh()->price, 'One-cycle gift preserves paid native retail');
        same($nativeMode,$d->fresh()->price_mode,'One-cycle gift preserves future paid mode');
        same($comp->id, $cycles->complimentary($d->id, $staff, $years, new Money('8.00','USD'), 'staff_reviewed')->id, 'Cycle idempotent');
        commerceReject(fn () => $cycles->complimentary($d->id, $staff, 2, new Money('16.00','USD'), 'staff_reviewed'));
        $clock->instant = $at('2027-10-18T11:59:00Z');
        commerceReject(fn () => operationWrite($comp->fresh(), ['authorized_by'=>$user->id])); commerceReject(fn () => operationWrite($comp->fresh(), ['funding_reason'=>'other']));
        [$engine,$writer,$completion] = $compose($b); $writes = $state->writes;
        $revoke = $case === 'revoked' ? AttemptPhase::arm($comp->id, \Paymenter\Extensions\Servers\Domains\Operations\Authority\StepKey::renew(), 'seal',
            static function () use ($d): void { $d->refresh()->update(['renewal_policy' => array_diff_key($d->renewal_policy, ['complimentary' => true])]); }) : null;
        if ($case === 'unknown') { $state->price='?'; }
        if ($case === 'over') { $state->price='8.01'; }
        if ($case === 'unauthorized') { $role->update(['permissions'=>[]]); }
        // Role authorization is audited at issuance; revocation of the exact cycle is separate.
        $state->years = $years;
        $sent = $engine->run($comp->id,$writer);
        $refused = in_array($case,['revoked','unknown','over'],true);
        same([$case === 'revoked' ? get_object_vars($revoke->fired('Complimentary revoked after the seal')) : null, !in_array($case, ['unknown','over'], true)],
            [$case === 'revoked' ? get_object_vars(renewalAttempt($comp)?->attempt()->token) : null, renewalAttempt($comp) !== null], 'Complimentary '.$case.' attempt: sealed only past admission, and refused on the attempt whose seal saw the revocation');
        same($refused ? 'held':'pending', $sent->state, 'Complimentary '.$case.' disposition');
        same($writes+($refused?0:1),$state->writes,'Complimentary bounded send');
        if ($case === 'revoked') {
            $attempt = RenewalAttempt::of($sent);
            expect($attempt->sealedRefusal(), 'Revocation after seal records a typed prewire refusal');
            $issued = ['basis' => 'complimentary', 'authorization' => $comp->policy['complimentary']];
            same([], MoneyFacts::evidence($sent), 'The operation keeps no copy of the sealed funding');
            same($issued, $attempt->sealedFunding($sent), 'The sealed attempt keeps the funding it froze');

            $proveUnsent = static fn () => RefundProof::requireUnsent($sent->fresh(), $d->fresh());
            $proveUnsent();
            // Substitute the authority on the same real refusal; the sealed attempt's frozen copy no longer matches it.
            $policy = $sent->fresh()->policy;
            $retain = static fn (array $authorization) => Operation::withoutEvents(fn () => $sent->fresh()->update(['policy' => [...$policy, 'complimentary' => $authorization]]));
            foreach ([[], [...$issued['authorization'], 'cap' => null]] as $authorization) {
                $retain($authorization);
                commerceReject($proveUnsent);
            }
            $retain($issued['authorization']);
            $proveUnsent();
        }
        if (in_array($case, ['complete', 'exact', 'term'], true)) {
            $d->refresh()->update(['renewal_policy'=>array_diff_key($d->renewal_policy,['complimentary'=>true])]);
            $state->expiry=(2027+$years).'-10-18'; $state->after=$state->expiry; $state->charge='8.00';
            same('succeeded',$completion->run($comp->id)->state,'Revocation after send retains incurred completion');
            $clock->instant=new DateTimeImmutable((2027+$years).'-09-27T12:00:00Z');
            same('pending',$billing->invoice($d->id,$user)->status,'Next cycle bills normally after one-cycle gift');
        }
        if ($case === 'unauthorized') { $role->update(['permissions'=>['admin.domains.manage','admin.domains.fund']]); }
    }
    $consumed('complimentary');
};

nativeFixtureCases($cases,compact('clock','state','observation','preflight','user','product','billing','cycles'));
echo "Native renewal cycle matrix passed\n"; $nativeSuccessful=true;
