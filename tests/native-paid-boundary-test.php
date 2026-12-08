<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
const NATIVE_PAID_LIFECYCLE=true;
require __DIR__.'/Support/native-paid-fixture.php';
use App\Admin\Resources\InvoiceResource\Pages\EditInvoice;
use App\Helpers\ExtensionHelper;
use App\Http\Requests\Api\Admin\Invoices\UpdateInvoiceRequest;
use App\Models\{Credit, Invoice, Service};
use Illuminate\Support\Facades\{DB, Event, Http};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
$paired = defined('NATIVE_PAID_PAIR');if ($paired) { require __DIR__.'/Support/ae-pair.php'; $user->properties()->create(['key'=>'stripe_id','value'=>'cus_fixture']); } else { echo "boot mode: native-only\n"; }
config(['settings.immutable_invoices_enabled'=>false]);$staff=staffUser(['admin.domains.view','admin.invoices.viewAny','admin.invoices.view','admin.invoices.update','admin.invoice_transactions.viewAny','admin.invoice_transactions.create']);$hosting=commerceHosting();
$mixed=function(string $name)use($user,$product,$hosting):array {
    $cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName($name.'.com'));
    $cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$hosting->plans()->sole()->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>[]]);
    commerceCheckout($user,$cart)->assertHasNoErrors();$op=Domain::where('domain',$name.'.com')->sole()->operations()->sole();
    $invoice=Invoice::findOrFail($op->invoice_id);
    $invoice->items()->create(['reference_type'=>Credit::class,'description'=>'Account credit','price'=>'3.00','quantity'=>1]);
    $host=$invoice->items()->where('reference_type',Service::class)->where('reference_id','!=',$op->service_id)->sole()->reference;
    // Normalize the native date field so this fixture tests status, not a date edit.
    DB::table('invoices')->where('id',$invoice->id)->update(['due_at'=>$invoice->due_at->toDateString().' 00:00:00']);
    return [$invoice->fresh(),$host];
};
$credit=fn()=>(float)$user->credits()->sum('amount');
$paidEvents=[];Event::listen(App\Events\Invoice\Paid::class,function($event)use(&$paidEvents){$paidEvents[]=$event->invoice->id;});
$effects=fn($host)=>[$host->fresh()->status,$host->fresh()->expires_at?->toDateTimeString(),$credit()];
$api=function(Invoice $invoice,string $status) {
    $request=UpdateInvoiceRequest::create('/api/v1/admin/invoices/'.$invoice->id,'PATCH',['status'=>$status]);
    $request->setContainer(app())->setRedirector(app('redirect'));$request->attributes->set('api_key_permissions',['admin.invoices.update']);$request->validateResolved();
    return app('router')->getRoutes()->getByName('api.v1.admin.invoices.update')->getController()->update($request,$invoice);
};
// Real AE owner with synthetic Stripe HTTP responses; no replacement of native payment events.
$intents=[];$refunds=[];$disputes=[];if ($paired) {
    Http::swap(new class extends Illuminate\Http\Client\Factory { protected function newPendingRequest(){return parent::newPendingRequest()->setHandler(static fn()=>throw new RuntimeException('Unexpected provider transport'));} });
    Http::preventStrayRequests();Http::fake(function($request)use(&$intents,&$refunds,&$disputes){
    $path=parse_url($request->url(),PHP_URL_PATH);$query=$request->data();if(!$query){parse_str(parse_url($request->url(),PHP_URL_QUERY)??'',$query);}
    if($request->method()==='GET'&&str_starts_with($path,'/v1/payment_intents/')){return Http::response($intents[basename($path)]);}
    if($request->method()==='GET'&&str_starts_with($path,'/v1/disputes/')){return Http::response($disputes[basename($path)]);}
    if($request->method()==='GET'&&$path==='/v1/refunds'){return Http::response(['data'=>array_values(array_filter($refunds,fn($r)=>$r['payment_intent']===$query['payment_intent'])),'has_more'=>false]);}
    if($request->method()==='GET'&&str_starts_with($path,'/v1/refunds/')){return Http::response($refunds[basename($path)]);}
    if($request->method()==='POST'&&$path==='/v1/refunds'){return Http::response(['id'=>'re_fixtureReturn','payment_intent'=>$query['payment_intent'],'amount'=>(int)$query['amount'],'currency'=>'usd','status'=>'pending','metadata'=>$query['metadata']]);}
    throw new RuntimeException('Unexpected Stripe fixture request: '.$path);
}); }
$deliver=function(string $type,array $object)use(&$gateway):void {
    $body=json_encode(['api_version'=>Paymenter\Extensions\Gateways\AeStripe\StripeRequest::API_VERSION,'type'=>$type,'data'=>['object'=>$object]],JSON_THROW_ON_ERROR);
    $time=time();$signature=hash_hmac('sha256',$time.'.'.$body,'synthetic-pair-signature');
    $request=Illuminate\Http\Request::create('/extensions/ae-stripe/webhook','POST',[],[],[],['HTTP_STRIPE_SIGNATURE'=>'t='.$time.',v1='.$signature],$body);
    same(200,$gateway->webhook($request)->getStatusCode(),'Real AE accepts synthetic provider event');
};
$capture=function(Invoice $bill,int $amount)use(&$intents,$deliver):string {
    $id='pi_fixture'.$bill->id;$intents[$id]=['id'=>$id,'status'=>'succeeded','customer'=>'cus_fixture','currency'=>'usd','amount'=>$amount,'amount_received'=>$amount,
        'metadata'=>['invoice_id'=>(string)$bill->id,'ae_stripe_gateway'=>'1']];
    $deliver('payment_intent.succeeded',$intents[$id]);return $id;
};
// Interleave a committed writer after an unlocked cancellation has read its preimage.
$overlaps=[];
foreach(['payment','cancel'] as $winner){
    [$bill,$host]=$mixed('overlap-'.$winner.'-placeholder');$other=$bill->fresh();$armed=true;$events=count($paidEvents);
    Invoice::retrieved(function(Invoice $row)use($bill,$other,$winner,&$armed):void {
        if(!$armed||$row->id!==$bill->id||DB::transactionLevel()){return;}
        $armed=false;
        if($winner==='payment'){ExtensionHelper::addPayment($other,null,$other->total);}
        else{$other->update(['status'=>'cancelled','cancellation_reason'=>'First cancellation']);}
    });
    try{$bill->update(['status'=>'cancelled','cancellation_reason'=>'Stale cancellation']);}
    catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(409,$e->getStatusCode(),'Conflicting status write refused');}
    expect(!$armed,'Interleaving reached the unlocked preimage read');
    $overlaps[$winner]=[$bill->fresh()->status,$bill->adjustmentNotes()->count(),count($paidEvents)-$events,$host->fresh()->status];
}
echo 'overlapping status writes: '.json_encode($overlaps)."\n";
same(['payment'=>['paid',0,1,'active'],'cancel'=>['cancelled',1,0,'pending']],$overlaps,'Only the first committed status write reaches native observers');
foreach($paired?['native-funded','outside-return','late-closed']:['native-funded','ae-unavailable'] as $case){
    [$bill,$host]=$mixed($case.'-paid-boundary-placeholder');$before=$effects($host);$events=count($paidEvents);
    $total=(int)round($bill->total*100);
    if(!$paired){
        if($case==='ae-unavailable'){$ae=App\Models\Gateway::create(['name'=>'AE Stripe','extension'=>'AeStripe','type'=>'gateway','enabled'=>true]);
            Livewire\Livewire::actingAs($staff)->test(App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager::class,['ownerRecord'=>$bill,'pageClass'=>EditInvoice::class])->callTableAction('create',data:['gateway'=>['name'=>$ae->id],'amount'=>$total/100,'fee'=>'0.00'])->assertHasNoTableActionErrors();
            if($bill->transactions()->exists()){same($ae->id,$bill->transactions()->sole()->gateway_id,'Staff selected the installed gateway');}
            same(['pending',0,$before,$events],[$bill->fresh()->status,$bill->transactions()->count(),$effects($host),count($paidEvents)],'Unavailable owner refuses the staff receipt before peer processing');
            auth()->login($user);$notices=App\Models\Notification::where('user_id',$staff->id)->count();$error=null;
            try{ExtensionHelper::addPayment($bill,null,$total/100);}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){$error=$e->getStatusCode();}
            $recorded=[$error,$bill->fresh()->status,$bill->transactions()->count(),$effects($host),count($paidEvents)];echo 'unbooted owner: '.json_encode($recorded)."\n";
            same([null,'pending',1,$before,$events],$recorded,'Unavailable owner vetoes Paid but keeps the captured payment');
            expect(App\Models\Notification::where('user_id',$staff->id)->count()>$notices,'Staff get a notice to reconcile the retained payment');
            DB::table('extensions')->where('id',$ae->id)->update(['deleted_at'=>now()]);ExtensionHelper::addPayment($bill,null,1);
            same(['pending',2,$before,$events],[$bill->fresh()->status,$bill->transactions()->count(),$effects($host),count($paidEvents)],'Deleted owner still prevents native-only Paid without losing payment');
            DB::table('extensions')->where('id',$ae->id)->update(['deleted_at'=>null]);}
        foreach([false,true] as $locked){try {$locked?DB::transaction(fn()=>$api($bill,'paid')):$api($bill,'paid');}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){}
            same(['pending',$before,$events],[$bill->fresh()->status,$effects($host),count($paidEvents)],'Underfunded manual Paid must be refused without peer effects');}
        if($case==='ae-unavailable'){same(2,$bill->transactions()->count(),'Retained receipts remain recorded');echo "native case: AE unavailable refused\n";continue;}echo "native case: underfunded manual Paid refused\n";}
    if($case==='late-closed'){
        DB::transaction(fn()=>$bill->update(['status'=>'cancelled']));$capture($bill,$total);
        same(['cancelled',1,$before,$events],[$bill->fresh()->status,$bill->transactions()->where('status','succeeded')->count(),$effects($host),count($paidEvents)],'Late capture retained without reopening or peer effects');
        echo "paired case: late-closed\n";continue;}
    $stale=$bill->fresh();if($paired){auth()->login($staff);$edit=Livewire\Livewire::test(EditInvoice::class,['record'=>$bill->id]);auth()->login($user);}
    if($case==='outside-return'){
        $id=$capture($bill,$total-400);
        $refund=['id'=>'re_fixtureOutside','payment_intent'=>$id,'amount'=>200,'currency'=>'usd','status'=>'pending','created'=>time()];
        $refunds[$refund['id']]=$refund;$deliver('refund.updated',$refund);ExtensionHelper::addPayment($bill,null,4);
        same(['pending',0.0,2,$before,$events],[$bill->fresh()->status,(float)$bill->fresh()->remaining,$bill->transactions()->count(),$effects($host),count($paidEvents)],'Pending outside return blocks mixed Paid without discarding receipts');
        echo "paired case: outside-return\n";
        $refund['status']='succeeded';$refunds[$refund['id']]=$refund;$deliver('refund.updated',$refund);
        same(2.0,(float)$bill->fresh()->remaining,'Confirmed return exposes actual debt');ExtensionHelper::addPayment($bill,null,2);
    }else{ExtensionHelper::addPayment($bill,null,$total/100);}
    same(['paid','active',$before[2]+3,$events+1],[$bill->fresh()->status,$host->fresh()->status,$credit(),count($paidEvents)],'Funded invoice processes both peers once');
    $after=$effects($host);
    if($paired){auth()->login($staff);$edit->set('data.status','paid')->call('save');$api($stale,'paid');auth()->login($user);echo "paired case: stale Edit and API\n";}
    else{try{DB::transaction(fn()=>$stale->update(['status'=>'paid']));}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){}}
    same([$after,$events+1],[$effects($host),count($paidEvents)],'Stale status cannot repeat Paid or peer effects');
    echo ($paired?'paired':'native').' case: '.($case==='outside-return'?'mixed-funded':$case)."\n";
}
$nativeSuccessful=true;
