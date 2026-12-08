<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/acquisition-retirement.php';
require_once __DIR__.'/Support/fixture-cases.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Illuminate\Support\Facades\{Artisan,DB,Event,Http,Queue};
use App\Admin\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Helpers\ExtensionHelper;
use App\Models\{Invoice,Service,ServiceCancellation};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,Edit,Intent,Query};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings,AcquisitionRetirement,HolderPricing,InvoiceMoney,NativeDomainGuard,PayCheck,PricingRule,Refunds};
// No event, raw cancelled fixtures model missed wake-ups and privileged bulk changes.
// Money, send and sibling refusals, then age and native cancellation cases, share one retirement fixture;
// each case makes its own unpaid order and the reset restores rows, config, clock and the retirement service after it.
$fixture=compact('new','retirement','staff','ticket','cancel','clock');
foreach(['processing','reversed','sent','null_execution','claim','provider','sibling'] as $case){
$cases[$case]=static function()use($fixture,$case):void{extract($fixture);
    $op=$new(placeholderComFixtureName('unpaid-'.str_replace('_','-',$case).'-placeholder.com'),paid:false);
    if(in_array($case,['processing','reversed'],true)){
        App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>$case==='reversed'?'-1.00':'1.00','fee'=>'0.00','status'=>$case==='processing'?'processing':'succeeded']);
    }elseif($case==='sent'){fixturePurchaseAttempt($op,$clock->now());}
    elseif($case==='null_execution'){$op->update(['attempt'=>['execution'=>null]]);}
    elseif($case==='claim'){fixturePurchaseAttempt($op, $clock->now(), seal: false);}
    elseif($case==='provider'){$op->domain->update(['provider_order_id'=>'synthetic-provider']);}
    else{Operation::create(['domain_id'=>$op->domain_id,'service_id'=>$op->service_id,'server_id'=>$op->server_id,'registrar_key'=>$op->registrar_key,'account_fingerprint'=>$op->account_fingerprint,'authority_generation'=>1,'operation_key'=>'other:'.$op->id,'action'=>'renew','term'=>1,'state'=>'queued','amount'=>'1.00','currency'=>'USD']);}
    $cancel($op);$retirement->inspect($op->domain_id);same($op->domain->domain,$op->domain->fresh()->reservation_name,$case.' retains name');
    same(1,DB::table('domains_obligation_alerts')->where('domain_id',$op->domain_id)->where('code','acquisition_retirement_review')->count(),$case.' durable review alert');
    commerceReject(fn()=>$retirement->retire($op->domain_id,$staff,$ticket($op),'Adversarial staff retirement'));
};
}
$cases['old-partial']=static function()use($fixture):void{extract($fixture);
    $oldPartial=$new(placeholderComFixtureName('unpaid-old-partial-placeholder.com'),paid:false);
    App\Models\InvoiceTransaction::create(['invoice_id'=>$oldPartial->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'processing']);
    DB::table('services')->where('id',$oldPartial->service_id)->update(['created_at'=>$clock->now()->modify('-8 days')]);
    $retirement->inspect($oldPartial->domain_id);same(1,DB::table('domains_obligation_alerts')->where('domain_id',$oldPartial->domain_id)->where('code','acquisition_retirement_review')->count(),'Old partial pending acquisition gets durable review without cancellation');
};
$cases['unpaid-transfer']=static function()use($fixture):void{extract($fixture);
    $transferOp=$new(placeholderComFixtureName('unpaid-transfer-placeholder.com'),paid:false,action:'transfer');$cancel($transferOp);$retirement->inspect($transferOp->domain_id);same('rejected',$transferOp->fresh()->state,'Unpaid transfer closes with same proof');same(null,$transferOp->domain->fresh()->reservation_name,'Unpaid transfer releases name');
};
$cases['open-invoice']=static function()use($fixture):void{extract($fixture);
    $open=$new(placeholderComFixtureName('unpaid-open-invoice-placeholder.com'),paid:false);DB::table('services')->where('id',$open->service_id)->update(['status'=>'cancelled']);$retirement->inspect($open->domain_id);
    same('unpaid-open-invoice-placeholder.com',$open->domain->fresh()->reservation_name,'Incomplete native cancellation retains name');same(1,DB::table('domains_obligation_alerts')->where('domain_id',$open->domain_id)->where('code','acquisition_retirement_review')->whereNull('resolved_at')->count(),'Open invoice cancellation alerts staff');
    $retirement->retire($open->domain_id,$staff,$ticket($open),'Finish reviewed unpaid cancellation');same(0,DB::table('domains_obligation_alerts')->where('domain_id',$open->domain_id)->where('code','acquisition_retirement_review')->whereNull('resolved_at')->count(),'Proven retirement resolves its earlier incomplete review');
};
$cases['configured-age']=static function()use($fixture):void{extract($fixture);
    $configured=$new(placeholderComFixtureName('unpaid-configured-age-placeholder.com'),paid:false);App\Models\InvoiceTransaction::create(['invoice_id'=>$configured->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'processing']);DB::table('services')->where('id',$configured->service_id)->update(['created_at'=>$clock->now()->modify('-8 days')]);
    $cancelDays=config('settings.cronjob_order_cancel',7);config(['settings.cronjob_order_cancel'=>10]);$retirement->inspect($configured->domain_id);same(0,DB::table('domains_obligation_alerts')->where('domain_id',$configured->domain_id)->count(),'Configured native cancellation delay is respected');config(['settings.cronjob_order_cancel'=>4]);$retirement->inspect($configured->domain_id);same(1,DB::table('domains_obligation_alerts')->where('domain_id',$configured->domain_id)->count(),'Configured shorter delay reviews old partial money');config(['settings.cronjob_order_cancel'=>$cancelDays]);
};
nativeFixtureCases($cases, compact('clock', 'retirement', 'staff', 'user'));
echo "Unpaid retirement money, send, sibling and age refusals passed.\n";

// Actual native billing paths, with the same witness on the native and real gateway owner exports.
require __DIR__.'/Support/installed.php';
config(['settings.immutable_invoices_enabled'=>true]);
App\Models\Setting::updateOrCreate(['key'=>'immutable_invoices_enabled'],['value'=>true,'type'=>'boolean']);
installedPanel();(new NativeDomainGuard(new HolderPricing($prices),$clock))->boot();AcquisitionRetirement::boot();Queue::fake();
$staff->role->update(['permissions'=>[...$staff->role->permissions,'admin.invoices.viewAny','admin.invoices.view','admin.invoices.update','admin.domains.operations.credit','admin.domains.operations.disposition']]);$staff->refresh();
$paired=is_file(dirname(__DIR__).'/.cache/ae-pair/manifest.json');
$intents=$cardReturns=[];$sends=0;$reads=0;
if($paired){
    require __DIR__.'/Support/ae-pair.php';
    $user->properties()->create(['key'=>'stripe_id','value'=>'cus_fixture']);
    App\Models\Gateway::where('extension','AeStripe')->sole()->settings()->create(['key'=>'stripe_secret_key','value'=>'synthetic-pair-key']);
    Http::swap(new class extends Illuminate\Http\Client\Factory { protected function newPendingRequest(){return parent::newPendingRequest()->setHandler(static fn()=>throw new RuntimeException('Unexpected provider transport'));} });
    Http::preventStrayRequests();
    Http::fake(function($request)use(&$intents,&$cardReturns,&$sends,&$reads){
        $path=parse_url($request->url(),PHP_URL_PATH);$query=$request->data();
        if(!$query){parse_str(parse_url($request->url(),PHP_URL_QUERY)??'',$query);}
        if($request->method()==='GET'&&str_starts_with($path,'/v1/payment_intents/')){++$reads;return Http::response($intents[basename($path)]);}
        if($request->method()==='GET'&&str_starts_with($path,'/v1/refunds/')){return Http::response($cardReturns[basename($path)]);}
        if($request->method()==='GET'&&$path==='/v1/refunds'){return Http::response(['data'=>array_values(array_filter($cardReturns,fn($r)=>$r['payment_intent']===$query['payment_intent'])),'has_more'=>false]);}
        if($request->method()==='POST'&&$path==='/v1/refunds'){
            $id='re_fixtureClosure'.(++$sends);$payment=$query['payment_intent'];
            $cardReturns[$id]=['id'=>$id,'payment_intent'=>$payment,'amount'=>(int)$query['amount'],'currency'=>'usd','status'=>'succeeded','metadata'=>$query['metadata'],'created'=>time()];
            $intents[$payment]['latest_charge']['amount_refunded']=(int)$query['amount'];
            return Http::response($cardReturns[$id]);
        }
        throw new RuntimeException('Unexpected provider transport');
    });
}
$deliver=function(string $type,array $object)use(&$gateway):void {
    $body=json_encode(['api_version'=>Paymenter\Extensions\Gateways\AeStripe\StripeRequest::API_VERSION,'type'=>$type,'data'=>['object'=>$object]],JSON_THROW_ON_ERROR);
    $time=time();$signature=hash_hmac('sha256',$time.'.'.$body,'synthetic-pair-signature');
    $request=Illuminate\Http\Request::create('/extensions/ae-stripe/webhook','POST',[],[],[],['HTTP_STRIPE_SIGNATURE'=>'t='.$time.',v1='.$signature],$body);
    same(200,$gateway->webhook($request)->getStatusCode(),'Real gateway accepts synthetic event');
};
$capture=function(Invoice $bill,int $amount,bool $card)use(&$intents,$deliver):int {
    if(!$card){return ExtensionHelper::addPayment($bill,null,PricingRule::decimal($amount),'0.00')->id;}
    $id='pi_fixtureClosure'.$bill->id;$intents[$id]=['id'=>$id,'status'=>'succeeded','customer'=>'cus_fixture','currency'=>'usd','amount'=>$amount,'amount_received'=>$amount,
        'metadata'=>['invoice_id'=>(string)$bill->id,'ae_stripe_gateway'=>'1'],
        'latest_charge'=>['id'=>'ch_fixtureClosure'.$bill->id,'amount_refunded'=>0,'disputed'=>false]];
    $deliver('payment_intent.succeeded',$intents[$id]);return $bill->transactions()->where('amount','>',0)->sole()->id;
};
$account=Account::where('server_id',$tlds[0]->server_id)->sole();$binding=AccountBindings::binding($account);$query=new Query($binding,[$tlds[0]->tld],'register');
$ports->apply(Edit::override($binding,$tlds[0]->tld,new Intent(sell:true,longest:3,transfers:true),
    ['mode'=>'fixed','round_up'=>'none','fixed'=>['register'=>'30.00','renew'=>'14.00','transfer'=>'13.00']]),$ports->readOffers($query,Context::Staff)[0]->revision);
$hosting=commerceHosting();$hosting->update(['slug'=>'hosting-kept']);$otherHosting=commerceHosting();
$otherHosting->plans()->sole()->prices()->sole()->update(['price'=>'10.00']);
$returns=app(Refunds::class);
$sweep=function()use($returns,$account):void {for($i=0;$i<3;$i++){$returns->creditRetired($account,false);}};
$cash=static fn()=>PricingRule::minor((string)$user->credits()->sum('amount'));
$paidEvents=0;Event::listen(App\Events\Invoice\Paid::class,function()use(&$paidEvents):void {$paidEvents++;});
foreach(['view','cron','peer','note','held'] as $case){
    auth()->login($user);$name=placeholderComFixtureName('deposit-'.$case.'-placeholder.com');$cart=commerceCart($user);
    $hosting->plans()->sole()->prices()->sole()->update(['price'=>match($case){'peer'=>'60.00','held'=>'40.00',default=>'70.00'}]);
    commerceAdd($cart,$product,$name);$cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$hosting->plans()->sole()->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>[]]);
    if($case==='held'){commerceAdd($cart,$product,placeholderComFixtureName('deposit-held-peer-placeholder.com'));}
    if($case==='peer'){$cart->items()->create(['product_id'=>$otherHosting->id,'plan_id'=>$otherHosting->plans()->sole()->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>[]]);}
    commerceCheckout($user,$cart)->assertHasNoErrors();
    $op=Domain::where('domain',$name)->sole()->operations()->sole();$bill=Invoice::findOrFail($op->invoice_id);$sibling=$case==='held'?Operation::where('invoice_id',$bill->id)->where('id','!=',$op->id)->sole():null;
    $hostLines=$bill->items()->whereNotIn('reference_id',array_filter([$op->service_id,$sibling?->service_id]))->orderByDesc('price')->get();$host=$hostLines->first()->reference;
    same(100.0,$bill->total,'Two issued charges total 100');
    $before=$cash();$priorSends=$sends;$priorInvoices=Invoice::count();
    $card=$paired;$deposit=$capture($bill,4000,$card);
    same(['pending',4000],[$bill->fresh()->status,InvoiceMoney::project($bill->fresh())['N']],'A 40 deposit is not full payment');
    $lines=$bill->items()->orderBy('id')->get()->toJson();
    $withNote=in_array($case,['note','peer'],true);
    $note=$withNote?DB::transaction(fn()=>$bill->adjustmentNotes()->create(['type'=>'credit','amount'=>'-20.00','description'=>'Previous credit note'])):null;
    if($case==='view'||$case==='note'){
        $page=Livewire\Livewire::actingAs($staff)->test(ViewInvoice::class,['record'=>$bill->id])->assertSuccessful()->assertActionVisible('cancel')->mountAction('cancel');
        submitStaffAction($page,['cancellation_reason'=>'Synthetic cancellation']);
        same(['cancelled',0.0],[$bill->fresh()->status,$bill->fresh()->total],'Native View Cancel closes invoice and debt atomically');
        same('rejected',$op->fresh()->state,'View Cancel closes after its outer commit');
    }elseif($case==='cron'){
        DB::table('services')->where('status','pending')->update(['created_at'=>$clock->now()]);
        DB::table('services')->whereIn('id',[$op->service_id,$host->id])->update(['created_at'=>$clock->now()->modify('-8 days')]);
        same(0,Artisan::call('app:cron-job'),'Part-paid cancellation does not roll back cron');
        same('rejected',$op->fresh()->state,'Cron closes after its outer commit');
    }elseif($case==='peer'){
        $cancellation=ServiceCancellation::create(['service_id'=>$hostLines->last()->reference_id,'type'=>'immediate','reason'=>'Synthetic hosting closure']);
        (new App\Listeners\CancellationCreatedListener)->handle(new App\Events\ServiceCancellation\Created($cancellation));
        same('cancelled',$bill->fresh()->status,'Hosting cancellation bulk-closes invoice');
        same(80.0,$bill->fresh()->total,'Bulk cancellation skips its note');
        $retirement->inspect($op->domain_id);
        same([$note->id,'-80.00'],[(int)$bill->properties()->where('key','domains_pre_cancel_note_id')->value('value'),$bill->adjustmentNotes()->latest('id')->firstOrFail()->amount],'Repair records preimage and one exact cancellation note');
    }else{
        // Missed wake, worker had held the order before settlement. Staff's refund must take the same closure.
        $op->update(['state'=>'held','safe_code'=>'invoice_unpaid']);
        DB::table('invoices')->where('id',$bill->id)->update(['status'=>'cancelled']);
        auth()->login($staff);expect(!\Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease::offered($op->fresh(),$clock->now()),'Cancelled invoice cannot release its hold');
        $returns->refundHeld($staff,$op->id,'customer_cancelled');
        $sweep();
        $returned=InvoiceMoney::project($bill->fresh());same([0,0],[$returned['T'],$returned['N']],'First order returns the invoice pool before its peer closes');
        $retirement->inspect($sibling->domain_id);
        $sibling->refresh();
        same(['rejected',UnpaidAcquisitionProof::CODE,null,true],[$sibling->state,$sibling->safe_code,$sibling->domain->fresh()->reservation_name,
            UnpaidAcquisitionProof::terminal($sibling,$sibling->domain->fresh())],'Second order closes after the signed return');
        same($op->fresh()->policy['unpaid_retirement']['reissued_invoice'],$sibling->policy['unpaid_retirement']['reissued_invoice'],'Both orders retain one replacement');
        same([$deposit],UnpaidAcquisitionProof::terminalEvidence($sibling)['transactions'],'Returned deposit is still the original payment evidence');
    }
    $sweep();$op->refresh();$audit=$op->policy['unpaid_retirement']??[];$newId=$audit['reissued_invoice']??null;
    same(['rejected',UnpaidAcquisitionProof::CODE,'cancelled',null,true],[$op->state,$op->safe_code,$op->domain->fresh()->status,$op->domain->fresh()->reservation_name,
        UnpaidAcquisitionProof::terminal($op,$op->domain->fresh())],'Never-claimed order closes with retained no-send evidence');
    same([$deposit],$audit['prior_payments']??null,'Terminal proof freezes deposits rather than live postings');
    $money=InvoiceMoney::project($bill->fresh());
    same([0,0],[$money['T'],$money['N']],'Old invoice debt and net payment both zero: '.json_encode([$money['T'],$money['N'],$sends-$priorSends,$reads,array_column($money['ledger'],'state')]));
    same($lines,$bill->items()->orderBy('id')->get()->toJson(),'Issued lines remain untouched');
    $keep=$case!=='cron';
    same($priorInvoices+($keep?1:0),Invoice::count(),'Only kept services get a replacement invoice');
    if($keep){
        $replacement=Invoice::findOrFail($newId);
        same([match($case){'peer'=>'60.00','held'=>'40.00',default=>'70.00'},$host->id,match($case){'note'=>56.0,'peer'=>48.0,'held'=>40.0,default=>70.0}],[$replacement->items()->sole()->price,$replacement->items()->sole()->reference_id,$replacement->total],'Kept host price and share of earlier credit are reissued');
        same(match($case){'note'=>['-14.00'],'peer'=>['-12.00'],default=>[]},$replacement->adjustmentNotes()->pluck('amount')->all(),'One note carries the kept share');
    }else{same(null,$newId,'Cancelled hosting charge never becomes payable again');}
    same($card?0:4000,$cash()-$before,'Exactly the deposit is returned to account credit for non-card payments');
    same($card?1:0,$sends-$priorSends,'Card deposit is returned once through its real gateway owner');
    if($card){same(4000,end($cardReturns)['amount'],'Card return covers the deposit');}
    $retirement->closeUnpaid($bill->id,PayCheck::notice('cancelled'));$retirement->inspect($op->domain_id);$sweep();
    $receiptCount=$bill->transactions()->count();$noteCount=$bill->adjustmentNotes()->count();
    // Later money is another receipt, not a reason to rewrite or invalidate the closure.
    ExtensionHelper::addPayment($bill,null,'1.00','0.00');
    $sweep();$sweep();$retirement->closeUnpaid($bill->id,PayCheck::notice('cancelled'));
    same([$priorInvoices+($keep?1:0),$noteCount,$receiptCount+2,$card?100:4100,$card?1:0],
        [Invoice::count(),$bill->adjustmentNotes()->count(),$bill->transactions()->count(),$cash()-$before,$sends-$priorSends],'Reruns and later receipts duplicate neither debt, return nor replacement');
    same([$deposit],UnpaidAcquisitionProof::terminalEvidence($op->fresh())['transactions'],'Later receipt does not change terminal proof');
    expect(UnpaidAcquisitionProof::terminal($op->fresh(),$op->domain->fresh()),'No-send evidence still matches');
    same(0,$paidEvents,'No false Paid event');
    echo 'Deposit closure '.$case." passed.\n";
}
$nativeSuccessful=true;
