<?php
// Unpaid acquisition retirement guards: payment review, gateway returns, read faults and the cancellation reason; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require __DIR__.'/Support/acquisition-retirement.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\InvoiceTransaction;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceCancellation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\AcquisitionActions;
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\Capabilities;
use Paymenter\Extensions\Servers\Domains\Data\DateEvidence;
use Paymenter\Extensions\Servers\Domains\Data\Disposition;
use Paymenter\Extensions\Servers\Domains\Data\DomainSnapshot;
use Paymenter\Extensions\Servers\Domains\Data\DriverResult;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Data\Evidence;
use Paymenter\Extensions\Servers\Domains\Data\ExpiryPrecision;
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Data\OrderEvidence;
use Paymenter\Extensions\Servers\Domains\Data\RegistrationEvidence;
use Paymenter\Extensions\Servers\Domains\Data\RequestBudget;
use Paymenter\Extensions\Servers\Domains\Data\RequestContext;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Data\ResultReason;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Data\TransferStatus;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeCancellation;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIdentity;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIntentSchema;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Operations\DispatchReadiness;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionRetirement;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar;
$cases = [];
$cases['review'] = static function () use (&$failures, &$check, &$assert, &$e, &$open, &$op, &$raise, &$clock, &$pay, &$transfers, &$user, &$request, &$race, &$query, &$run, &$action, &$now, &$new, &$account, &$retirement, &$money, &$nativeMoney, &$staff, &$ticket, &$claim, &$claims, &$claimed, &$domain, &$binding, &$context, &$r, &$preflight, &$ready, &$sealed, &$reply, &$expiry, &$facts, &$reader, &$registry, &$c, &$completed, &$baseline, &$restore, &$fault, &$bad, &$token): void {
    $failures=[];
    $check=static function(Closure $assert)use(&$failures):void {try{$assert();}catch(RuntimeException $e){$failures[]=$e->getMessage();}};
    $open=static fn($op)=>DB::table('domains_obligation_alerts')->where('domain_id',$op->domain_id)->where('code','acquisition_retirement_review')->whereNull('resolved_at')->count();
    $raise=static fn($op)=>ObligationAlerts::record($op->domain,'acquisition_retirement_review',$clock->now()->getTimestamp());
    $pay=static function($op)use($transfers,$user):void {
        DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'paid']);
        InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'succeeded']);
        if($op->action==='transfer'){
            $request=Illuminate\Http\Request::create('/internal-transfer-input','POST',['transfer_code'=>'SyntheticOnly']);
            $request->setUserResolver(static fn()=>$user);$transfers->submitCode($request,$op->id);
        }
    };
    $race=null;
    DB::listen(static function($query)use(&$race):void {
        if($race&&str_contains($query->sql,' from "domains_operations" where ')&&str_contains($query->sql,'"created_at" <')){
            $run=$race;$race=null;same(0,DB::transactionLevel(),'Payment wins before retirement takes locks');$run();
        }
    });
    foreach(['register','transfer'] as $action){
        $clock->instant=$now;
        $op=$new(placeholderComFixtureName('retirement-race-'.$action.'-placeholder.com'),paid:false,action:$action);
        $account=Account::where('server_id',$op->server_id)->sole();
        DB::table('domains_operations')->where('id',$op->id)->update(['created_at'=>$clock->now()->modify('-2 hours')]);
        $race=static fn()=>$pay($op);$retirement->expireUnpaid($account);
        expect($race===null,'Expiry preselection exercised the payment race');
        $check(fn()=>same(0,$open($op),$action.' paid race raises no unpaid review'));
        $raise($op);$money=$nativeMoney();$retirement->inspect($op->domain_id);
        $check(fn()=>same(0,$open($op),$action.' payment clears an existing review before send'));
        same($money,$nativeMoney(),'Review cleanup preserves native money and jobs');
        commerceReject(fn()=>$retirement->retire($op->domain_id,$staff,$ticket($op),'Paid retirement still refuses'));

        // Exercise original claim, seal and finish; only synthetic ports run.
        $claim=$claims->claim($op->id);expect($claim!==null,'Paid '.$action.' claims: '.$op->fresh()->safe_code);[$claimed,$domain,$binding]=$claim;
        $context=new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+300 seconds'),new RequestBudget(10),$clock);
        $r=$preflight->inspect($claimed,$domain,$context);
        $ready=new DispatchReadiness($r->binding,$r->query,$r->capabilities,$r->cost,$r->eligible,$r->premium,$r->observedAt,$r->validUntil,$r->payloadDigest,
            $action==='transfer'?['base_expiry'=>'2027-10-18','privacy'=>false]:null);
        $sealed=$claims->seal($claimed,$ready,$clock->now());expect($sealed!==null,'Funded acquisition seals');
        $reply=new DriverResult($binding,Disposition::Pending,SendState::Sent,ResultReason::Processing,
            $action==='register'?new Evidence(registration:new RegistrationEvidence($r->query,'9001',null,null,[])):new Evidence(transfer:TransferStatus::Pending,transferReference:'7001'));
        $claims->finish($sealed,$reply);$op->refresh();
        $retirement->closeUnpaid((int)$op->invoice_id,PayCheck::notice('expired'));
        $check(fn()=>same(0,$open($op),$action.' paid acquisition after send raises no unpaid review'));
        $raise($op);$money=$nativeMoney();$retirement->expireUnpaid($account);$retirement->expireUnpaid($account);
        $check(fn()=>same(0,$open($op),$action.' repeated expiry sweeps clear sent paid review'));
        same($money,$nativeMoney(),'Expiry rechecks preserve money and jobs');

        // Complete through the real reconciliation writer with normalized synthetic observations.
        $expiry=new DateEvidence($action==='transfer'?'2028-10-18':'2027-10-18',ExpiryPrecision::Date,'synthetic');
        $facts=new Evidence(domain:new DomainSnapshot($binding,$domain->domain,true,$expiry,false,providerReference:'456'),
            candidates:[new OrderEvidence($binding,$r->query,new Money('99.00','USD'),'9001',new DateEvidence($now->format(DATE_ATOM),ExpiryPrecision::Instant,'synthetic','UTC'),$expiry)],
            historyComplete:true,transfer:$action==='transfer'?TransferStatus::Completed:TransferStatus::Unknown,transferReference:$action==='transfer'?'7001':null);
        $reader=new FakeRegistrar($binding,new Capabilities($binding,[]),new DriverResult($binding,Disposition::Accepted,SendState::Sent,ResultReason::Acknowledged,$facts));
        $registry=new Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
        $registry->register('enom',['token'],new class implements AccountVerifier {public function verify(Environment $e,array $c):string{return $c['token'];}},static fn()=>$reader);
        HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,86400,$action==='transfer'?'enom_transfer_v1':'enom_registration_v1'));
        $clock->instant=$now->modify('+6 minutes');$raise($op);
        $completed=(new OperationReconciliation($claims,new AccountBindings($registry),$clock))->run($op->id);
        same('succeeded',$completed->state,'Synthetic original acquisition completes');
        $money=$nativeMoney();$retirement->inspect($op->domain_id);$retirement->expireUnpaid($account);
        $check(fn()=>same(0,$open($op),$action.' completed acquisition clears old review'));
        same($money,$nativeMoney(),'Completed review cleanup preserves money and jobs');
        same($domain->domain,$completed->domain->reservation_name,'Paid acquisition keeps its name');
        $completed->domain->operations()->create(['service_id'=>$completed->service_id,'server_id'=>$completed->server_id,'registrar_key'=>$completed->registrar_key,
            'account_fingerprint'=>$completed->account_fingerprint,'authority_generation'=>$completed->authority_generation,'operation_key'=>'synthetic-correction:'.$completed->id,
            'action'=>'nameservers','term'=>1,'state'=>'queued','funding_basis'=>'non_billable_management']);
        $raise($op);$retirement->inspect($op->domain_id);
        $check(fn()=>same(0,$open($op),$action.' completed acquisition remains valid with follow-up work'));

        $clock->instant=$now;
        $baseline=$new(placeholderComFixtureName('retirement-'.$action.'-conflict-placeholder.com'),action:$action);
        $restore=nativeFixtureCheckpoint();
        foreach(['identity','mixed','processing','partial','send','money'] as $fault){
            $restore();
            $bad=$baseline->fresh();
            if($fault==='identity'){DB::table('invoice_items')->where('id',$bad->invoice_item_id)->update(['quantity'=>2]);}
            if($fault==='mixed'){App\Models\Invoice::find($bad->invoice_id)->items()->create(['reference_type'=>'synthetic','price'=>'1.00','quantity'=>1,'description'=>'Synthetic additional line']);}
            if($fault==='processing'){InvoiceTransaction::create(['invoice_id'=>$bad->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'processing']);}
            if($fault==='partial'){DB::table('invoice_transactions')->where('invoice_id',$bad->invoice_id)->update(['amount'=>'1.00']);}
            if($fault==='send'){
                $token=fixturePurchaseAttempt($bad,$clock->now());
                DB::table(OperationSchema::ATTEMPTS)->where('id',$token->attemptId)->update(['send_state'=>SendState::DefinitelyUnsent->value]);
            }
            if($fault==='money'){$bad->update(MoneyFacts::changes($bad,'unknown-record'));}
            $money=$nativeMoney();$retirement->closeUnpaid((int)$bad->invoice_id,PayCheck::notice('expired'));
            $retirement->inspect($bad->domain_id);$retirement->expireUnpaid($account);$retirement->expireUnpaid($account);
            same(1,$open($bad),$action.' '.$fault.' retains a real review after repeated sweeps');
            same($bad->domain->domain,$bad->domain->fresh()->reservation_name,'Conflict retains reservation');
            same($money,$nativeMoney(),'Conflict changes no money or jobs');
        }
    }
    expect($failures===[],implode("\n",$failures));
    echo "Unpaid retirement review payment races, completion and conflicts passed.\n";
};
$cases['gateway-returns'] = static function () use (&$lost, &$gateway, &$automatic, &$new, &$cancel, &$retirement, &$bill, &$returns, &$account, &$adopted, &$a, &$state, &$sends, &$first, &$record, &$staysLogs, &$event, &$validRaw, &$rows, &$table, &$row, &$money, &$l, &$conflict, &$terminal, &$source, &$before, &$repair, &$balance, &$prior, &$recovered, &$aeContract, &$onAllocated, &$outcome, &$ledgerCalls, &$projectionCalls, &$claimed, &$scope, &$openPayments, &$cancelledInvoices, &$openChecks, &$afterCancel, &$invoice, &$total, &$ledger, &$key, &$result, &$excess, &$receipt, &$locked, &$facts, &$f, &$byKey, &$gross, &$intent, &$refunded, &$credit, &$loss, &$reservation, &$hold, &$invalid, &$movements, &$confirmed_refunds, &$dispute_losses, &$credit_allocations, &$entry, &$minor, &$refund, &$movement, &$posted, &$actual, &$id, &$op, &$increment, &$split, &$creditId, &$plan, &$renewalDispatches, &$user, &$lock, &$disputes, &$billId, &$afterAt, &$afterKey, &$limit, &$owner, &$callback, &$committed, &$value, &$e, &$cleared, &$next, &$transactionId, &$reason, &$used, &$r, &$k, &$observations, &$requests, &$unreadable, &$ledgerLocks, &$conflicts, &$lostRows, &$o, &$paid, &$at, &$allocations, &$dispute, &$payment, &$owed, &$removed, &$return, &$to, &$losses, &$h, &$actor, &$authority, &$mine, &$stored, &$fault, &$late, &$rekey, &$was, &$shares, &$note): void {
    AcquisitionRetirement::boot();
    // Native gateway reversals are expected closure activity, not new late money or a second Domains return.
    require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');MoneyReceiptGateway::$lost=false;
    $gateway=App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Money receipt fixture','type'=>'gateway','enabled'=>true]);
    $automatic=$new(placeholderComFixtureName('closed-auto-return-placeholder.com'),paid:false);$cancel($automatic);$retirement->inspect($automatic->domain_id);
    $bill=App\Models\Invoice::findOrFail($automatic->invoice_id);
    App\Models\InvoiceTransaction::withoutEvents(fn()=>App\Models\InvoiceTransaction::create(['invoice_id'=>$bill->id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'receipt_closed_auto']));
    MoneyReceiptGateway::automatic($bill,'receipt_closed_auto',100);
    $returns=app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class);$account=Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$automatic->server_id)->firstOrFail();
    $adopted=static fn()=>array_map(fn($a)=>[$a['receipt'],$a['amount_minor'],$a['gateway_key']],MoneyFacts::lateReturns($automatic->fresh())[0]['allocations']??[]);$state=static fn()=>[$adopted(),MoneyReceiptGateway::$sends,DB::table('credits')->orderBy('id')->get()->all()];
    $returns->creditRetired($account);same([[['receipt_closed_auto',100,'excess']],1],[$adopted(),MoneyReceiptGateway::$sends],'The first attempt adopts one exact gateway return');
    $first=$state();$returns->creditRetired($account);$retirement->inspect($automatic->domain_id);same($first,$state(),'Repeating adopts and sends nothing new and adds no account credit');
    $record=\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$bill->id);
    same([0,true],[$record['pool'],$record['settled']],'Closed receipt and native reversal settle together');
    expect(UnpaidAcquisitionProof::terminal($automatic->fresh(),$automatic->domain->fresh()),'Return results preserve retained no-send proof');
    same(0,DB::table('domains_obligation_alerts')->where('domain_id',$automatic->domain_id)->whereIn('code',['refund_repair','acquisition_late_money'])->whereNull('resolved_at')->count(),'Expected gateway reversal creates no new repair step');
    same(1,MoneyReceiptGateway::$sends,'Gateway owns the only closed acquisition return');
    // The closed-order sweep refuses a return field no reader accepts: a review refusal with a staff repair, no money or gateway call.
    $staysLogs=[];\Illuminate\Support\Facades\Log::listen(static function($event)use(&$staysLogs,$automatic):void {if($event->message==='Domains late payment stays with staff.'&&($event->context['operation_id']??null)===(int)$automatic->id){$staysLogs[]=$event->context;}});
    $validRaw=MoneyFacts::stored($automatic);MoneyFacts::forge($automatic,'unreadable');
    $rows=static fn(string $table)=>DB::table($table)->orderBy('id')->get()->map(static fn($row)=>(array)$row)->all();$money=[$rows('credits'),$rows('invoice_transactions')];$sends=MoneyReceiptGateway::$sends;
    same([],$returns->creditRetired($account),'An unreadable closed-order return is not reported as credited');
    same([true],array_map(static fn($l)=>is_a($l['exception_class'],DomainException::class,true),$staysLogs),'An unreadable closed-order return is a review refusal, not an error: '.json_encode(array_column($staysLogs,'exception_class')));
    expect(DB::table('domains_obligation_alerts')->where('operation_id',$automatic->id)->where('code','refund_repair')->whereNull('resolved_at')->exists(),'An unreadable closed-order return keeps a staff repair');
    same($money,[$rows('credits'),$rows('invoice_transactions')],'An unreadable closed-order return moves no money');
    same($sends,MoneyReceiptGateway::$sends,'An unreadable closed-order return sends no gateway return');
    MoneyFacts::restore($automatic,$validRaw);

    $conflict = $new(placeholderComFixtureName('closed-foreign-terminal-placeholder.com'), paid: false);
    $cancel($conflict);
    $retirement->inspect($conflict->domain_id);
    expect(UnpaidAcquisitionProof::terminal($conflict->fresh(), $conflict->domain->fresh()), 'The fixture recorded an unpaid closure');
    $terminal=DB::table('domains_operation_evidence')->where('operation_id', $conflict->id)->where('kind', 'terminal');$source=$terminal->value('source');$terminal->update(['source' => 'reply']);
    App\Models\InvoiceTransaction::withoutEvents(fn () => App\Models\InvoiceTransaction::create([
        'invoice_id' => $conflict->invoice_id, 'amount' => '1.00', 'fee' => '0.00', 'status' => 'succeeded',
    ]));
    $before = [$rows('credits'), $rows('invoice_transactions'), MoneyReceiptGateway::$sends];
    expect(!in_array($conflict->domain_id, $returns->creditRetired($account), true), 'A conflicting terminal audit cannot credit a late payment');
    same($before, [$rows('credits'), $rows('invoice_transactions'), MoneyReceiptGateway::$sends], 'A conflicting terminal audit moves no money');
    same([], MoneyFacts::lateReturns($conflict->fresh()), 'The sweep does not open a return for a conflicting terminal audit');
    $repair=fn()=>DB::table('domains_obligation_alerts')->where('operation_id',$conflict->id)->where('code','refund_repair')->whereNull('resolved_at')->exists();
    expect($repair(),'Failed terminal proof records repair');
    $terminal->update(['source'=>$source]);
    $balance=fn()=>\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)(App\Models\Credit::where('user_id',$conflict->domain->user_id)->where('currency_code','USD')->value('amount')??'0.00'));
    $prior=$balance();$returns->creditRetired($account);$returns->creditRetired($account);
    $recovered=[$repair(),$balance(),MoneyReceiptGateway::$sends,count(MoneyFacts::lateReturns($conflict->fresh()))];
    same([false,$prior+100,$before[2],1],$recovered,'A proved credit-only retry clears its repair and credits once: '.json_encode($recovered));
};
$cases['read-faults'] = static function () use (&$lateFault, &$lateFaults, &$lateLogs, &$sql, &$event, &$processing, &$isolated, &$new, &$cancel, &$retirement, &$corrupt, &$clock, &$unreadable, &$expiring, &$account, &$escaped): void {
    // Late-money read faults cannot suppress either unpaid closure or the review fallback.
    $lateFault=false;$lateFaults=0;$lateLogs=[];
    DB::connection()->beforeExecuting(static function($sql)use(&$lateFault,&$lateFaults):void {
        if($lateFault&&str_contains($sql,'from "service_cancellations"')){$lateFault=false;$lateFaults++;throw new RuntimeException('PRIVATE-late-money-detail');}
    });
    \Illuminate\Support\Facades\Log::listen(static function($event)use(&$lateLogs):void {
        if($event->message==='Domains acquisition late-money inspection deferred.'){$lateLogs[]=$event->context;}
    });
    foreach([false,true] as $processing){
        $isolated=$new(placeholderComFixtureName('late-fault-'.($processing?'processing':'unpaid').'-placeholder.com'),paid:false);
        if($processing){App\Models\InvoiceTransaction::create(['invoice_id'=>$isolated->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'processing']);}
        $cancel($isolated);
        $lateFault=true;$retirement->inspect($isolated->domain_id);expect(!$lateFault,'Late-money fault reached');
        if(!$processing){same('rejected',$isolated->fresh()->state,'Late-money failure still retires unpaid acquisition');same(null,$isolated->domain->fresh()->reservation_name,'Late-money failure releases unfunded reservation');}
        else{expect(DB::table('domains_obligation_alerts')->where('domain_id',$isolated->domain_id)->where('code','acquisition_retirement_review')->whereNull('resolved_at')->exists(),'Late-money failure still records retirement proof refusal');expect($isolated->domain->fresh()->reservation_name!==null,'Processing payment keeps the reservation');}
        $retirement->inspect($isolated->domain_id);
        same(['domain_id'=>(int)$isolated->domain_id,'exception_class'=>RuntimeException::class],$lateLogs[array_key_last($lateLogs)],'Late-money diagnostic exposes class and owned ID only');
    }
    same(2,$lateFaults,'Both late-money paths tested');same(2,count($lateLogs),'One diagnostic per failed inspection');
    // An unreadable retained operation must not abort expiry of independent unpaid invoices.
    $corrupt=$new(placeholderComFixtureName('review-decrypt-placeholder.com'));
    \Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::record($corrupt->domain,'acquisition_retirement_review',$clock->now()->getTimestamp());
    MoneyFacts::forge($corrupt,'unreadable');$unreadable=MoneyFacts::stored($corrupt);
    $expiring=$new(placeholderComFixtureName('review-decrypt-expiring-placeholder.com'),paid:false);
    DB::table('domains_operations')->where('id',$expiring->id)->update(['created_at'=>$clock->now()->modify('-2 hours')]);
    $account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$corrupt->server_id)->sole();
    $escaped=false;
    try{$retirement->expireUnpaid($account);}catch(\Illuminate\Contracts\Encryption\DecryptException){$escaped=true;}
    same('cancelled',App\Models\Invoice::findOrFail($expiring->invoice_id)->status,'An unreadable reviewed operation does not skip independent invoice expiry');
    same(null,$expiring->domain->fresh()->reservation_name,'Independent unpaid expiry releases its reservation');
    expect(!$escaped,'Review decryption failure stays inside the sweep');
    expect(DB::table('domains_obligation_alerts')->where('domain_id',$corrupt->domain_id)->where('code','acquisition_retirement_review')->whereNull('resolved_at')->exists(),'Unreadable evidence retains the unresolved review');
    same($unreadable,MoneyFacts::stored($corrupt),'The sweep preserves unreadable retained evidence');
};
$cases['cancellation-reason'] = static function () use (&$op, &$new, &$before, &$nativeMoney, &$status, &$error): void {
    $op=$new(placeholderComFixtureName('cancel-unverified-placeholder.com'));
    // A historical failed attempt is not currently processing and is not proof of a resolved result.
    DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'rejected','safe_code'=>'staff_review_required']);
    $before=$nativeMoney();
    foreach(['cancelled','suspended'] as $status){
        try { Service::findOrFail($op->service_id)->update(['status'=>$status]); expect(false,'Unverified acquisition must stay protected'); }
        catch(\Illuminate\Validation\ValidationException $error){
            same("The registration or transfer result has not been verified. Check the domain's requests on the Domains page before cancelling or suspending it.",$error->errors()['status'][0],'A stopped request names the missing proof and the next step');
        }
        same('pending',Service::findOrFail($op->service_id)->status,'Refusal keeps the service');
        same($before,$nativeMoney(),'Refusal preserves billing and queued work');
    }
    echo "Unverified cancellation reason passed.\n";
};
nativeFixtureCases($cases, compact('clock', 'staff'));
$nativeSuccessful = true;
