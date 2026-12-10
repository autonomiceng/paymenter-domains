<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
require __DIR__.'/Support/staff-panel.php';
use App\Admin\Resources\AdjustmentNoteResource\Pages\ListAdjustmentNotes;
use App\Models\{AdjustmentNote, ApiKey, Invoice};
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/Support/ConsumerFixtures.php';
Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures::bootMoneyGuard($clock);
staffPanel();
$staff=staffUser(['admin.adjustment_notes.viewAny','admin.adjustment_notes.view','admin.adjustment_notes.delete','admin.adjustment_notes.deleteAny']);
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
