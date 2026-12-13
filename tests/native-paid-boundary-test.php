<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
const NATIVE_PAID_LIFECYCLE=true;
require __DIR__.'/Support/native-paid-fixture.php';
use App\Admin\Resources\InvoiceResource\Pages\{EditInvoice,ListInvoices,ViewInvoice};
use App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager;
use App\Helpers\ExtensionHelper;
use App\Http\Requests\Api\Admin\Invoices\UpdateInvoiceRequest;
use App\Models\{AdjustmentNote, Credit, Gateway, Invoice, InvoiceTransaction, Service};
use Illuminate\Support\Facades\{DB, Event, Http, Schema};
use Paymenter\Extensions\Servers\Domains\Money\StripeGateway;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
$paired = defined('NATIVE_PAID_PAIR');if ($paired) { require __DIR__.'/Support/ae-pair.php'; $user->properties()->create(['key'=>'stripe_id','value'=>'cus_fixture']); } else { echo "boot mode: native-only\n"; }
config(['settings.immutable_invoices_enabled'=>false]);$staff=staffUser(['admin.domains.view','admin.invoices.viewAny','admin.invoices.view','admin.invoices.update','admin.invoice_transactions.viewAny','admin.invoice_transactions.create','admin.invoice_transactions.update']);$hosting=commerceHosting();
$mixed=function(string $name)use($user,$product,$hosting):array {
    $cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName($name.'.com'));
    $cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$hosting->plans()->sole()->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>[]]);
    commerceCheckout($user,$cart)->assertHasNoErrors();$op=Domain::where('domain',$name.'.com')->sole()->operations()->sole();
    $invoice=Invoice::findOrFail($op->invoice_id);
    DB::transaction(fn()=>$invoice->items()->create(['reference_type'=>Credit::class,'description'=>'Account credit','price'=>'3.00','quantity'=>1]));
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
// Stock cancel must commit both status and note, or neither; one failed case must not hide another.
$failures=[];$check=function(bool $ok,string $case)use(&$failures):void {
    echo ($ok?'PASS ':'FAIL ').$case."\n";if(!$ok){$failures[]=$case;}
};
$refuse=function(callable $write):void {
    try{DB::transaction($write);}catch(DomainException|Symfony\Component\HttpKernel\Exception\HttpException){}
};
$cancel=function($bill,$page)use($staff):void {
    $view=$page===ViewInvoice::class;
    $action=$view?'cancel':\Filament\Actions\Testing\TestAction::make('cancel')->table($bill);
    $form=Livewire\Livewire::actingAs($staff)->test($page,$view?['record'=>$bill->id]:[]);
    $form->assertActionVisible($action)->mountAction($action);
    submitStaffAction($form,['cancellation_reason'=>'Synthetic cancellation']);
};
[$bill,$host]=$mixed('cancel-rollback-placeholder');$total=$bill->total;$rejectNote=$bill->id;
AdjustmentNote::creating(static function(AdjustmentNote $note)use(&$rejectNote):void {
    if($note->invoice_id===$rejectNote){throw (new Filament\Support\Exceptions\Halt)->rollBackDatabaseTransaction();}
});
config(['settings.immutable_invoices_enabled'=>true]);
App\Models\Setting::updateOrCreate(['key'=>'immutable_invoices_enabled'],['value'=>true,'type'=>'boolean']);
$cancel($bill,ViewInvoice::class);$rejectNote=null;
App\Models\Setting::where('key','immutable_invoices_enabled')->update(['value'=>false]);
config(['settings.immutable_invoices_enabled'=>false]);
$check([$bill->fresh()->status,$bill->fresh()->total,$bill->adjustmentNotes()->count()]===['pending',$total,0],'Failed cancellation note rolls back invoice status');

[$bill,$host]=$mixed('cancel-note-placeholder');
$note=DB::transaction(fn()=>$bill->adjustmentNotes()->create(['type'=>'debit','amount'=>'1.00','description'=>'Additional charge']));
DB::transaction(fn()=>$note->update(['status'=>'voided']));
same(App\Enums\AdjustmentNoteStatus::Voided,$note->fresh()->status,'An ordinary live debit note can be voided');
DB::transaction(fn()=>$note->update(['status'=>'active']));
$cancel($bill,ListInvoices::class);
same(['cancelled',0.0,2],[$bill->fresh()->status,$bill->fresh()->total,$bill->adjustmentNotes()->count()],'Stock List Cancel produces exact zero');
$check((int)$bill->properties()->where('key','domains_pre_cancel_note_id')->value('value')===$note->id,'Cancel retains the last pre-cancel note id');
$offset=$bill->adjustmentNotes()->latest('id')->firstOrFail();
$refuse(fn()=>$offset->update(['status'=>'voided']));
$check($offset->fresh()->status===App\Enums\AdjustmentNoteStatus::Active&&$bill->fresh()->total===0.0,'Cannot void the cancellation note');
$line=$bill->items()->where('reference_type',Service::class)->where('reference_id',$host->id)->sole();
$original=$line->price;
$refuse(fn()=>$line->update(['price'=>'99.00']));
$check($line->fresh()->price===$original,'Cannot change cancelled hosting line debt');

[$bill,$host]=$mixed('negative-debt-placeholder');$total=$bill->total;
$refuse(fn()=>$bill->adjustmentNotes()->create(['type'=>'credit','amount'=>-$total-1,'description'=>'Excess credit']));
$check($bill->fresh()->total===$total&&$bill->adjustmentNotes()->count()===0,'Note cannot make live invoice debt negative');
[$bill,$host]=$mixed('unlocked-cancel-placeholder');
try{$bill->update(['status'=>'cancelled']);}catch(Symfony\Component\HttpKernel\Exception\HttpException){}
$check($bill->fresh()->status==='pending'&&$bill->adjustmentNotes()->count()===0,'Unwrapped managed cancellation is refused');

[$bill,$host]=$mixed('paid-cancel-placeholder');ExtensionHelper::addPayment($bill,null,$bill->total);
DB::table('domains_operations')->where('invoice_id',$bill->id)->update(['state'=>'succeeded','completed_at'=>now()]);
$operator=staffUser([...$staff->role->permissions,'admin.domains.manage','admin.domains.operations.refund']);
$before=$effects($host);fixtureNotifications();
// Save the invoice and its lines together so the line guard lets the status change reach the paid refusal.
$edit=Livewire\Livewire::actingAs($operator)->test(EditInvoice::class,['record'=>$bill->id])->set('data.status','cancelled');
DB::transaction(fn()=>$edit->call('save')->assertHasNoFormErrors());
$refusal=collect(fixtureNotifications())->where('status','danger')->sole();
expect(str_contains($refusal['body'],'This invoice is paid.'),'Cancellation reaches the paid invoice refusal');
$check(!str_contains($refusal['body'],'Cancel and refund'),'A completed domain request offers no refund action even to refund staff');
$check([$bill->fresh()->status,$bill->adjustmentNotes()->count(),$effects($host)]===['paid',0,$before],'Paid mixed invoice cannot be cancelled');

class CancelGuardGateway extends \App\Classes\Extension\Gateway {
    public static int $sends=0;
    public function pay(Invoice $invoice,$total){return '';}
    public function supportsRefunds():bool{return true;}
    public function refund(InvoiceTransaction $payment,$amount):bool{self::$sends++;return true;}
}
class_alias(CancelGuardGateway::class,'Paymenter\\Extensions\\Gateways\\CancelGuardGateway\\CancelGuardGateway');
Gateway::create(['name'=>'Synthetic refund gateway','extension'=>'CancelGuardGateway','type'=>'gateway','enabled'=>true]);
[$bill,$host]=$mixed('native-refund-placeholder');
$payment=ExtensionHelper::addPayment($bill,'CancelGuardGateway',$bill->total,null,'synthetic-refund-payment');
$refundPage=function(Invoice $bill,InvoiceTransaction $payment)use($staff){
    $action=\Filament\Actions\Testing\TestAction::make('refund')->table($payment);
    return Livewire\Livewire::actingAs($staff)->test(TransactionsRelationManager::class,['ownerRecord'=>$bill,'pageClass'=>ViewInvoice::class])
        ->assertActionVisible($action)->mountAction($action);
};
$creditBefore=$credit();
foreach([true,false] as $viaGateway){
    foreach([1,''] as $amount){
        $page=$refundPage($bill,$payment);
        submitStaffAction($page,['amount'=>$amount,'refund_via_gateway'=>$viaGateway])->assertHasNoActionErrors()->assertNotified();
        $check([CancelGuardGateway::$sends,(float)$payment->fresh()->refunded_amount,$bill->adjustmentNotes()->count(),$credit()]=== [0,0.0,0,$creditBefore],
            'Managed Refund sends and records nothing ('.($viaGateway?'gateway':'local').', '.($amount===''?'empty':'valid').' amount)');
    }
}
$ordinary=Invoice::create(['user_id'=>$user->id,'currency_code'=>'USD','status'=>'pending','due_at'=>now()]);
$ordinary->items()->create(['description'=>'Hosting','price'=>'5.00','quantity'=>1]);
$ordinaryPayment=ExtensionHelper::addPayment($ordinary,'CancelGuardGateway',5,null,'synthetic-ordinary-payment');
submitStaffAction($refundPage($ordinary,$ordinaryPayment),['amount'=>1,'refund_via_gateway'=>false])->assertHasNoActionErrors();
$check([CancelGuardGateway::$sends,(float)$ordinaryPayment->fresh()->refunded_amount,(float)$ordinary->adjustmentNotes()->sole()->amount,$credit()]=== [0,1.0,-1.0,$creditBefore],
    'Unmanaged local Refund records the refund and credit note without a gateway send');
expect($failures===[],implode('; ',$failures));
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
        if($case==='ae-unavailable'){same(2,$bill->transactions()->count(),'Retained receipts remain recorded');echo "native case: AE unavailable refused\n";continue;}echo "native case: underfunded manual Paid refused\n";
        // AE install history without its source or gateway row cannot prove there are no card receipts.
        DB::table('migrations')->insert(['migration'=>'2026_10_22_000001_create_ae_stripe_payment_fees','batch'=>1]);ExtensionHelper::addPayment($bill,null,$total/100);
        same(['pending',1,$before,$events],[$bill->fresh()->status,$bill->transactions()->count(),$effects($host),count($paidEvents)],'Missing AE with install history vetoes Paid but keeps the payment');
        DB::table('migrations')->where('migration','2026_10_22_000001_create_ae_stripe_payment_fees')->delete();}
    if($case==='late-closed'){
        DB::transaction(fn()=>$bill->update(['status'=>'cancelled']));$capture($bill,$total);
        same(['cancelled',1,$before,$events],[$bill->fresh()->status,$bill->transactions()->where('status','succeeded')->count(),$effects($host),count($paidEvents)],'Late capture retained without reopening or peer effects');
        echo "paired case: late-closed\n";continue;}
    $stale=$bill->fresh();if($paired){auth()->login($staff);$edit=Livewire\Livewire::test(EditInvoice::class,['record'=>$bill->id]);auth()->login($user);}
    if($case==='outside-return'){
        same(false,StripeGateway::receipts($bill),'No AE receipt before capture');$id=$capture($bill,$total-400);
        same([true,true],[StripeGateway::receipts($bill),DB::transaction(fn()=>StripeGateway::receipts($bill,true))],'AE receipt presence reads plain and locked');
        Schema::rename('ae_stripe_receipts','ae_stripe_receipts_unread');try{StripeGateway::receipts($bill);$read='read';}catch(DomainException $e){$read=$e->getMessage();}
        Schema::rename('ae_stripe_receipts_unread','ae_stripe_receipts');
        same('Card payment records could not be read. Restore database access and reconcile the invoice before retrying.',$read,'Unreadable AE ledger refuses, never reads as no receipts');
        $refund=['id'=>'re_fixtureOutside','payment_intent'=>$id,'amount'=>200,'currency'=>'usd','status'=>'pending','created'=>time()];
        $refunds[$refund['id']]=$refund;$deliver('refund.updated',$refund);ExtensionHelper::addPayment($bill,null,4);
        same(['pending',0.0,2,$before,$events],[$bill->fresh()->status,(float)$bill->fresh()->remaining,$bill->transactions()->count(),$effects($host),count($paidEvents)],'Pending outside return blocks mixed Paid without discarding receipts');
        echo "paired case: outside-return\n";
        $refund['status']='succeeded';$refunds[$refund['id']]=$refund;$deliver('refund.updated',$refund);
        same(2.0,(float)$bill->fresh()->remaining,'Confirmed return exposes actual debt');ExtensionHelper::addPayment($bill,null,2);
    }elseif($paired){ExtensionHelper::addPayment($bill,null,$total/100);}else{DB::transaction(fn()=>$api($bill,'paid'));}
    same(['paid','active',$before[2]+3,$events+1],[$bill->fresh()->status,$host->fresh()->status,$credit(),count($paidEvents)],'Funded invoice processes both peers once');
    $after=$effects($host);
    if($paired){auth()->login($staff);$edit->set('data.status','paid')->call('save');$api($stale,'paid');auth()->login($user);echo "paired case: stale Edit and API\n";}
    else{try{DB::transaction(fn()=>$stale->update(['status'=>'paid']));}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){}}
    same([$after,$events+1],[$effects($host),count($paidEvents)],'Stale status cannot repeat Paid or peer effects');
    echo ($paired?'paired':'native').' case: '.($case==='outside-return'?'mixed-funded':$case)."\n";
}
$nativeSuccessful=true;
