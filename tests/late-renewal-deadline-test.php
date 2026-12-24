<?php
// Native late-renewal frozen deadlines and partial receipts; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/Support/late-renewal.php';
use App\Models\{BillingAgreement,Gateway,Invoice};
use Illuminate\Support\Facades\{Cache,Mail};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts,StepKey};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLateRenewal,EnomTestRenewal};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalAutoPay};
// Review reproductions: switch pause/resume and the exact frozen funds deadline.
require __DIR__.'/Support/reminder-mail.php';
$cash=static fn()=>PricingRule::minor((string)(\App\Models\Credit::where('user_id',$user->id)->where('currency_code','USD')->value('amount')??'0.00'));
$refunds=new \Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock);
$account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server->id)->sole();
$observed=[];$expected=[];
// The sealed history of an unresolved renewal: its raw ledger rows, its sealed token, its invoice and line, and the money on that invoice.
$retained=static fn(Operation $op):array=>[retainedLedger((int)$op->id),get_object_vars(renewalAttempt($op)?->attempt()->token),$op->fresh()->only(['invoice_id','invoice_item_id','amount']),
    (array)\Illuminate\Support\Facades\DB::table('invoices')->where('id',$op->invoice_id)->first(),(array)\Illuminate\Support\Facades\DB::table('invoice_items')->where('id',$op->invoice_item_id)->first(),
    \Illuminate\Support\Facades\DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->orderBy('id')->get()->map(fn($t)=>(array)$t)->all()];
[$paused,$pbind]=$holder('review-switch-pause');$toggle(true);Cache::flush();$pinv=$lateBilling->invoice($paused->id,$user,1);$pop=Operation::where('invoice_id',$pinv->id)->sole();
$pay=new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck($renewBindings,$clock);
$checkPayment=fn()=>checkedWait(StoredWait::unpaid($pop,'pending'),fn()=>$pay->stop($pinv),fn()=>$state->writes,'Checking payment leaves the unpaid renewal intact');
$toggle(false);same('late_renewal_paused',$checkPayment()['why']??null,'A paused late renewal takes no new payment');
$toggle(true);same(null,$checkPayment(),'The same invoice can be paid when late renewal resumes');
\App\Helpers\ExtensionHelper::addPayment($pinv,null,$pop->amount);$toggle(false);[$pe,$pw]=$compose($pbind);$before=$state->writes;
$pe->run($pop->id,$pw);$observed['off']=[$pop->fresh()->state,$pop->fresh()->safe_code,$state->writes-$before];$expected['off']=['queued','late_renewal_paused',0];
$toggle(true);Cache::flush();$state->calls=[];$pe->run($pop->id,$pw);
$observed['resumed']=[$pop->fresh()->state,$state->writes-$before,count($state->calls)>0];$expected['resumed']=['pending',1,true];
require __DIR__.'/Support/registration-refusal-reply.php';
$late=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.release','admin.domains.operations.refund','admin.invoices.update','admin.domains.fund','admin.domains.costs']);
$gift=static fn(bool $on)=>\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::set($user->id,$late,$on,'Synthetic staff gift',$clock);
foreach(['on','off','unknown','refused','claimed','free'] as $case){
    // Settle older due fixtures before measuring this receipt's once-only return.
    $clock->instant=new DateTimeImmutable('2028-01-01T00:00:00Z');$refunds->closeRefused($account);$toggle(true);
    [$dead,$dbind]=$holder('review-deadline-'.$case);Cache::flush();if($case==='free'){$gift(true);}$dinv=$lateBilling->invoice($dead->id,$user,1);$dop=Operation::where('invoice_id',$dinv->id)->sole();
    if($case!=='free'){\App\Helpers\ExtensionHelper::addPayment($dinv,null,$dop->amount);}[$de,$dw]=$compose($dbind);
    if($case==='off'){$toggle(false);$de->run($dop->id,$dw);}
    if($case==='unknown'){
        // The worker sealed and sent this paid renewal and lost the reply, so the send is unresolved when the deadline comes.
        $atWire=null;$state->lost=true;$state->afterWrite=static function()use($dop,&$atWire):void{$atWire=get_object_vars(OperationAttempts::current((int)$dop->id,StepKey::renew())->token);};
        Cache::flush();$sends=$state->writes;
        try{checkedAttempt([1,true,'possibly_sent'],fn()=>$de->run($dop->id,$dw),
            function()use($state,$sends,$dop,&$atWire):array{return [$state->writes-$sends,$atWire!==null&&$atWire===get_object_vars(renewalAttempt($dop)?->attempt()->token),renewalAttempt($dop)?->sendState()->value];},
            'The renewal is sent once on its sealed attempt and its reply is lost');}
        finally{$state->lost=false;$state->afterWrite=null;}
        $history=$retained($dop);
    }
    if(in_array($case,['refused','claimed','free'],true)){
        // Enom refused our account. The next send, the sweep and staff all read the same answer, also once Release has queued one more try.
        $cutoffAt=new DateTimeImmutable($dop->policy['renewal']['late']['deadline']);$sends=$state->writes;$cashBefore=$cash();
        $state->writeReply=$accountRefusal('UpdateExpiredDomains');Cache::flush();
        checkedAttempt(['held','registrar_refused_account',1],fn()=>$de->run($dop->id,$dw),fn():array=>[$dop->fresh()->state,$dop->fresh()->safe_code,$state->writes-$sends],'The refused late renewal waits for staff');
        $state->writeReply=null;$after=static fn():array=>[$dop->fresh()->state,$dop->fresh()->safe_code,$dinv->fresh()->status,OperationAttempts::current((int)$dop->id,StepKey::renew())===null,
            OperationAttempts::sealedCount((int)$dop->id,StepKey::renew()),$cash()-$cashBefore,$state->writes-$sends];
        $wake=fn(array $expected,string $label)=>checkedAttempt($expected,fn()=>[$de->run($dop->id,$dw),$refunds->closeRefused($account),$refunds->retryPending()],$after,$label);
        if($case==='free'){
            // Nobody paid, so there is nothing for staff to return, and turning Late renewal off does not keep it open.
            $toggle(false);$clock->instant=$cutoffAt;
            $wake(['rejected','renewal_funds_expired','paid',true,1,0,1],'A refused free renewal closes at the cutoff with Late renewal off');$gift(false);
            continue;
        }
        $history=$retained($dop);$clock->instant=$cutoffAt->modify('-1 minute');
        same([false,false],$releaseTwice($late,$dop,$clock,static function()use($clock,$cutoffAt):void{$clock->instant=$cutoffAt;}),'Release pressed after the cutoff on an open page is refused');
        same($history,$retained($dop),'A refused press changes nothing');
        // Released with a minute left, but the queue gets to it after the cutoff, or a worker died with its claim open.
        $clock->instant=$cutoffAt->modify('-1 minute');same([true,false],$releaseTwice($late,$dop,$clock),'Until the cutoff staff can release it');
        if($case==='claimed'){\Illuminate\Support\Facades\DB::transaction(static fn()=>(new \Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationWriter($clock))->claim((int)$dop->id,StepKey::renew(),$clock->now()->modify('+360 seconds')));}
        $clock->instant=$cutoffAt;
        $wake(['held','registrar_refused_account','paid',true,1,0,1],'The payment stays on hold until staff decide: '.$case);
        same([false,true,'refund'],[...array_map(fn(string $action):bool=>\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers::relevant($action,$dop->fresh()),['release','refund']),
            \Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($dop->fresh())['action']??null],'Only Cancel and refund is left');
        same(['rejected',PricingRule::minor($dop->amount)],$cancelAndRefund($late,$dop,$clock),'Cancel and refund returns the payment once');
        continue;
    }
    // Expiry may add its own operation-level outcome, but no step, attempt or attempt evidence row changes.
    $attemptRows=static fn():array=>[...($rows=retainedLedger((int)$dop->id)),'evidence'=>array_values(array_filter($rows['evidence'],static fn(array $e):bool=>$e['attempt_id']!==null))];
    $clock->instant=new DateTimeImmutable($dop->policy['renewal']['late']['deadline']);$before=$state->writes;$cashBefore=$cash();
    checkedAttempt($attemptRows(),fn()=>[$de->run($dop->id,$dw),$cycles->expireUnpaid($dead->id),$refunds->closeRefused($account),$refunds->retryPending()],
        $attemptRows,'Expiry claims, seals and reads nothing: '.$case);
    $observed[$case]=[$dop->fresh()->state,$dop->fresh()->safe_code,$cash()-$cashBefore,$state->writes-$before];
    $expected[$case]=$case==='unknown'?['uncertain','renewal_confirmation_required',0,0]:['rejected','renewal_funds_expired',PricingRule::minor($dop->amount),0];
    if($case==='unknown'){
        same($history,$retained($dop),'After expiry the sealed history keeps its seal, invoice, line and money');
        continue;
    }
    $refunds->closeRefused($account);$refunds->creditRejected($dop->id);$de->run($dop->id,$dw);
    $observed[$case.'-replay']=[$cash()-$cashBefore,$state->writes-$before,$dinv->fresh()->status];$expected[$case.'-replay']=[PricingRule::minor($dop->amount),0,'cancelled'];
    if($dop->fresh()->state==='rejected'){
        $notices=new \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders($clock,$renewBindings);
        expect($notices->remind($dead->id),'Deadline closure sends the existing return notice');same(false,$notices->remind($dead->id),'Deadline return notice sends once');
        same('domains_domain_order_refunded',Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last()->emailTemplate->key,'Deadline closure uses the return notice');
    }
}
if($expected!==$observed){fwrite(STDERR,json_encode(['expected'=>$expected,'observed'=>$observed])."\n");}
same($expected,$observed,'Switch resumes paid work; frozen cutoff returns only definitely-unsent funds once');
$toggle(false);

// Independent regression: native partial credit must stop being collected and return at the frozen cutoff.
$clock->instant=new DateTimeImmutable('2028-01-01T00:00:00Z');$refunds->closeRefused($account);$refunds->retryPending();$toggle(true);
[$partialDomain,$partialBind]=$holder('recheck-native-partial-credit');Cache::flush();
$partialInvoice=$lateBilling->invoice($partialDomain->id,$user,1);$partialOp=Operation::where('invoice_id',$partialInvoice->id)->sole();
\App\Models\Credit::updateOrCreate(['user_id'=>$user->id,'currency_code'=>'USD'],['amount'=>'1.00']);
Livewire\Livewire::actingAs($user)->test(App\Livewire\Invoices\Show::class,['invoice'=>$partialInvoice->fresh()])->set('selectedMethod','credit')->call('processPayment');
same(['pending',100,0],[$partialInvoice->fresh()->status,PricingRule::minor($partialInvoice->transactions()->sole()->amount),$cash()],'Native customer flow spends the available one-dollar credit on this late invoice');
$clock->instant=new DateTimeImmutable($partialOp->policy['renewal']['late']['deadline']);$sent=$state->writes;
[$partialEngine,$partialWriter]=$compose($partialBind);$partialEngine->run($partialOp->id,$partialWriter);
$cycles->expireUnpaid($partialDomain->id);$refunds->closeRefused($account);$refunds->retryPending();
$actual=[$partialInvoice->fresh()->status,$partialOp->fresh()->state,$cash(),$state->writes-$sent];
same(['cancelled','rejected',100,0],$actual,'Frozen cutoff must cancel collection and return a definitely-unsent native partial payment');
$refunds->closeRefused($account);$refunds->creditRejected($partialOp->id);$partialEngine->run($partialOp->id,$partialWriter);
same([100,0,100],[$cash(),$state->writes-$sent,MoneyFacts::lateReturns($partialOp->fresh())[0]['minor']],'Repeated closure returns only the settled dollar once, never the unpaid balance');
$notices=new \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders($clock,$renewBindings);
expect($notices->remind($partialDomain->id),'Partial return sends the existing closed-renewal notice');same(false,$notices->remind($partialDomain->id),'Partial return notice sends once');
same('domains_domain_order_refunded',Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last()->emailTemplate->key,'Partial payment gets the return notice');

// A partial receipt still processing has no settled amount to return at the cutoff.
[$processingDomain,$processingBind]=$holder('recheck-partial-processing');Cache::flush();
$processingInvoice=$lateBilling->invoice($processingDomain->id,$user,1);$processingOp=Operation::where('invoice_id',$processingInvoice->id)->sole();
\App\Helpers\ExtensionHelper::addProcessingPayment($processingInvoice,null,'1.00','0.00','partial-processing-at-cutoff');
$clock->instant=new DateTimeImmutable($processingOp->policy['renewal']['late']['deadline']);$sent=$state->writes;
[$processingEngine,$processingWriter]=$compose($processingBind);$processingEngine->run($processingOp->id,$processingWriter);
$cycles->expireUnpaid($processingDomain->id);$refunds->closeRefused($account);$refunds->retryPending();
StoredWait::unpaid($processingOp,'pending')->check('An unsettled partial receipt stays held without a return or registrar send');same(['pending','processing',100,0],[$processingInvoice->fresh()->status,$processingInvoice->transactions()->sole()->status->value,$cash(),$state->writes-$sent],'An unsettled partial receipt stays held without a return or registrar send');
expect(\Illuminate\Support\Facades\DB::table('domains_obligation_alerts')->where('operation_id',$processingOp->id)->where('code','funds_wait_review')->whereNull('resolved_at')->exists(),'Unsettled partial payment uses the existing funds deadline review');

// AE can hold a payment with no native row yet: the frozen cutoff closes the part-paid debt only after AE cancels it.
require __DIR__.'/Support/money-receipt.php';class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic open payment','type'=>'gateway','enabled'=>true]);
[$openDomain]=$holder('recheck-open-ae-payment');Cache::flush();
$openInvoice=$lateBilling->invoice($openDomain->id,$user,1);$openOp=Operation::where('invoice_id',$openInvoice->id)->sole();
\App\Helpers\ExtensionHelper::addPayment($openInvoice,null,'1.00','0.00','open-ae-partial');MoneyReceiptGateway::$openPayments[$openInvoice->id]='kept';
$clock->instant=new DateTimeImmutable($openOp->policy['renewal']['late']['deadline']);$cashBefore=$cash();
$cutoff=static function()use($cycles,$refunds,$account,$openDomain,$openInvoice,$openOp,$cash):array{$cycles->expireUnpaid($openDomain->id);$refunds->closeRefused($account);$refunds->retryPending();
    return [$openInvoice->fresh()->status,$openOp->fresh()->only(['state','safe_code']),$cash(),\Illuminate\Support\Facades\DB::table('domains_obligation_alerts')->where('operation_id',$openOp->id)->where('code','funds_wait_review')->exists()];};
[,,$cashAfter,$review]=$cutoff();StoredWait::unpaid($openOp,'pending')->check('An open AE payment keeps the cutoff closure waiting');same([$cashBefore,false],[$cashAfter,$review],'An open AE payment keeps the cutoff closure waiting, with no staff review');
MoneyReceiptGateway::$openPayments[$openInvoice->id]='cancellable';
same(['cancelled',['state'=>'rejected','safe_code'=>'renewal_funds_expired'],$cashBefore+100,false],$cutoff(),'Once AE cancels it the cutoff closes and returns the settled dollar once');

echo "Late renewal account pause, exact deadline return, original admission and one debit passed\n";$nativeSuccessful=true;
