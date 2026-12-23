<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
require __DIR__.'/Support/staff-panel.php';
use App\Admin\Resources\AdjustmentNoteResource\Pages\{CreateAdjustmentNote, EditAdjustmentNote, ListAdjustmentNotes};
use App\Admin\Resources\InvoiceResource\Pages\EditInvoice;
use App\Admin\Resources\InvoiceResource\RelationManagers\AdjustmentNotesRelationManager;
use App\Models\{AdjustmentNote, ApiKey, Invoice};
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/Support/ConsumerFixtures.php';
Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures::bootMoneyGuard($clock);
staffPanel();
$staff=staffUser(['admin.adjustment_notes.viewAny','admin.adjustment_notes.view','admin.adjustment_notes.create','admin.adjustment_notes.update','admin.adjustment_notes.delete','admin.adjustment_notes.deleteAny',
    'admin.invoices.view','admin.invoices.update']);
$failures=[];
$check=static function(bool $ok,string $case)use(&$failures):void {
    echo ($ok?'PASS ':'FAIL ').$case."\n";if(!$ok){$failures[]=$case;}
};
$notes=[];
foreach (['older','newer'] as $age) {
    $op=$new('note-bulk-'.$age.'-placeholder.com',false);
    $bill=Invoice::findOrFail($op->invoice_id);
    $notes[]=DB::transaction(fn()=>$bill->adjustmentNotes()->create(['type'=>'debit','amount'=>'1.00','status'=>'active','description'=>'Additional charge']));
}
// A server-side rollback can leave the connection's Laravel transaction count positive.
DB::beginTransaction();DB::connection()->getPdo()->rollBack();
try{$notes[0]->update(['amount'=>'2.00']);}catch(DomainException|HttpException){}finally{DB::rollBack();}
$check($notes[0]->fresh()->amount==='1.00','Lost database transaction cannot save a managed note');
// A consumer refuses its own invoice rule through the published refusal; outside invoice pages it is a plain DomainException.
try{Paymenter\Extensions\Servers\Domains\Contracts\InvoiceRefusal::refuse('Consumer rule.');$check(false,'Published refusal throws');}
catch(DomainException $e){$check($e->getMessage()==='Consumer rule.','Published refusal keeps the consumer reason');}

// A renewal goes out only for the amount it was issued at, so staff add no note while a domain request on the invoice is open.
$active=static fn(Invoice $bill):array=>[$bill->adjustmentNotes()->where('status','active')->count(),(float)$bill->fresh()->total];
$add=static fn(Invoice $bill,string $amount)=>Livewire\Livewire::actingAs($staff)->test(AdjustmentNotesRelationManager::class,['ownerRecord'=>$bill->fresh(),'pageClass'=>EditInvoice::class])
    ->callTableAction('create',data:['type'=>(float)$amount<0?'credit':'debit','amount'=>$amount,'status'=>'active']);
[$renewal,,$renewalBinding,$bill]=$makeRenewal(placeholderComFixtureName('note-open-renewal-placeholder.com'),false);
$issued=[0,(float)$bill->total];
foreach(['-2.00','2.00'] as $amount){$add($bill,$amount);$check($active($bill)===$issued,'An unpaid renewal invoice takes no note of '.$amount);}
Livewire\Livewire::actingAs($staff)->test(CreateAdjustmentNote::class)->fillForm(['invoice_id'=>$bill->id,'type'=>'credit','amount'=>'-2.00','status'=>'active'])->call('create');
$check($active($bill)===$issued,'Nor from the Adjustment Notes page');
// A note from before this rule can be voided, which heals the invoice, but not brought back.
$old=DB::transaction(fn()=>$bill->adjustmentNotes()->create(['type'=>'credit','amount'=>'-2.00','description'=>'Older discount']));
$toggle=static fn()=>Livewire\Livewire::actingAs($staff)->test(EditAdjustmentNote::class,['record'=>$old->id])->callAction('void');
$toggle();$check($active($bill)===$issued,'An older note can be voided');$toggle();$check($active($bill)===$issued,'A voided note stays voided');
App\Helpers\ExtensionHelper::addPayment($bill->fresh(),null,(string)$renewal->amount);
$add($bill,'-2.00');$check($active($bill)===$issued,'A paid renewal takes no note before the registrar answers');
$sent=$runRenewal($renewal,$renewalBinding);$check($sent->state==='pending','The renewal goes out for the issued amount');
$renewal->update(['state'=>'succeeded']);$add($bill,'-2.00');$check($active($bill)===[1,$issued[1]-2],'A finished request takes a note again');
$hosting=Invoice::create(['user_id'=>$bill->user_id,'currency_code'=>'USD','status'=>'pending','due_at'=>$clock->now()]);
DB::transaction(fn()=>$hosting->items()->create(['price'=>'5.00','quantity'=>1,'description'=>'Hosting']));
$add($hosting,'-1.00');$check($active($hosting)===[1,4.0],'An invoice without a domain request takes a note');

$bill=Invoice::findOrFail($op->invoice_id);
config(['settings.immutable_invoices_enabled'=>true]);
App\Models\Setting::updateOrCreate(['key'=>'immutable_invoices_enabled'],['value'=>true,'type'=>'boolean']);
Livewire\Livewire::actingAs($staff)->test(ListAdjustmentNotes::class)->callTableBulkAction('delete',$notes);
$check(AdjustmentNote::whereKey(array_map(fn($note)=>$note->id,$notes))->count()===2,'Standalone bulk delete leaves both managed notes untouched');

// The stock admin API has no invoice-item write transaction; its response must explain the refusal.
App\Models\Setting::where('key','immutable_invoices_enabled')->update(['value'=>false]);
config(['settings.immutable_invoices_enabled'=>false,'app.debug'=>false]);
$line=DB::transaction(fn()=>$bill->items()->create(['price'=>'2.00','quantity'=>1,'description'=>'Hosting']));
$key='synthetic-invoice-guard-api-fixture';
ApiKey::create(['name'=>'Invoice fixture','type'=>'admin','token'=>hash('sha256',$key),'enabled'=>true,'user_id'=>$staff->id,
    'permissions'=>['admin.invoice_items.update']]);
$request=Illuminate\Http\Request::create('/api/v1/admin/invoice-items/'.$line->id,'PATCH',[],[],[],
    ['HTTP_ACCEPT'=>'application/json','HTTP_AUTHORIZATION'=>'Bearer '.$key,'CONTENT_TYPE'=>'application/json'],json_encode(['price'=>3]));
$response=app(Illuminate\Contracts\Http\Kernel::class)->handle($request);
$body=json_decode($response->getContent(),true);
$check($response->getStatusCode()===409&&str_contains(strtolower($body['message']??''),'invoice')&&str_contains(strtolower($body['message']??''),'panel')
    &&$line->fresh()->price==='2.00','Managed line API refusal gives a conflict and the panel recovery');
expect($failures===[],implode('; ',$failures));
$nativeSuccessful=true;
