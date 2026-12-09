<?php
// Hold is only offered when it has a way back. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
require_once __DIR__.'/Support/stored-waits.php';
use App\Models\InvoiceTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Services\{OwnedDomains,OwnerPorts};
$open=fn($op)=>Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertSuccessful();
$force=static fn(Operation $op,array $values)=>Operation::withoutEvents(static fn()=>$op->fresh()->update($values));

// Hold has no way back while the customer still owes payment or the auth code, so it is not offered then.
$unpaid=$new(placeholderComFixtureName('truth-unpaid-placeholder.com'),paid:false);
StoredWait::unpaid($unpaid,'pending')->check('Unpaid order waits on the customer');
$open($unpaid)->assertActionHidden('hold');
[$renewal]=$makeRenewal(placeholderComFixtureName('truth-renewal-placeholder.com'),paid:false);
StoredWait::unpaid($renewal,'pending')->check('Unpaid renewal waits on the customer');
$open($renewal)->assertActionHidden('hold');
// The next independent checkout has fresh typed provider observations, beyond the prior renewal year.
activeCommerceFacts($clock->now(),$clock->now()->modify('+1 day'),$ports);
activeCommerceCostObservations($clock->now(),$clock->now()->modify('+1 day'),$ports);
$paid=$new(placeholderComFixtureName('truth-paid-placeholder.com'));
StoredWait::paidUnclaimed($paid)->check('A paid order waits unclaimed until the worker runs');same(null,$paid->acquisitionAttempt()?->attempt(),'A paid order waits unclaimed until the worker runs');
$open($paid)->assertActionVisible('hold');
// The customer checks out a transfer without its code and pays; accepting the payment then waits for the code.
$code=$new(placeholderComFixtureName('truth-code-placeholder.com'),paid:false,action:'transfer',code:false);
$codeInvoice=App\Models\Invoice::findOrFail($code->invoice_id);\App\Helpers\ExtensionHelper::addPayment($codeInvoice,null,$codeInvoice->total,'0.00');
$transfers->paymentAccepted($code->id);
StoredWait::missingCode($code)->check('Paid transfer without its code waits for it unclaimed, never entered, 30 days from payment');
$open($code->fresh())->assertActionHidden('hold');
// A row already held while unpaid says when Release comes back, and it does come back.
$run($renewal->fresh(),'hold');
$open($renewal->fresh())->assertActionHidden('release')->assertSee('Customer has not paid the invoice.')->assertSee('You can release it once it is paid.');
DB::table('invoices')->where('id',$renewal->invoice_id)->update(['status'=>'paid']);
InvoiceTransaction::create(['invoice_id'=>$renewal->invoice_id,'amount'=>$renewal->amount,'fee'=>'0.00','status'=>'succeeded']);
$open($renewal->fresh())->assertActionVisible('release')->assertDontSee('You can release it once it is paid.');
// A transfer already held without its code: the customer can still add it, then Release comes back.
$force($code,['state'=>'held','safe_code'=>'staff_review_required']);
$open($code->fresh())->assertActionHidden('release')->assertSee('You can release it once they add it.');
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';
app('router')->getRoutes()->refreshNameLookups();
$owner=new OwnedDomains($clock,new OwnerPorts());
same(true,$owner->present($code->domain->fresh())->transfer['open'],'The customer form stays open');
$save=function(string $value)use($transfers,$user,$code):void {
    $request=Request::create('/internal-transfer-input','POST',['transfer_code'=>$value]);$request->setUserResolver(fn()=>$user);
    $transfers->submitCode($request,$code->id);
};
$save('LateCode');
same(['held','staff_review_required','LateCode'],[$code->fresh()->state,$code->fresh()->safe_code,$code->fresh()->payload['epp']],'The hold stays until staff release it');
$open($code->fresh())->assertActionVisible('release')->assertDontSee('You can release it once they add it.');
// Staff hold what is saved, so the customer can fill a gap but not change the code.
same(false,$owner->present($code->domain->fresh())->transfer['open'],'The form closes once the code is in');
try{$save('OtherCode');expect(false,'A saved code stays frozen under a staff hold');}catch(DomainException){}
same('LateCode',$code->fresh()->payload['epp'],'The held code is unchanged');
// Past the deadline nobody can add it, so the page offers the refund and promises nothing.
$late=$new(placeholderComFixtureName('truth-late-code-placeholder.com'),paid:false,action:'transfer',code:false);
$lateInvoice=App\Models\Invoice::findOrFail($late->invoice_id);\App\Helpers\ExtensionHelper::addPayment($lateInvoice,null,$lateInvoice->total,'0.00');
$transfers->paymentAccepted($late->id);
StoredWait::missingCode($late)->check('The late transfer waits unclaimed for a code it never received');
// Held while it still waits: a stored reader case that keeps the real payment time and the empty input history.
$force($late,['state'=>'held','safe_code'=>'staff_review_required']);
$clock->instant=$clock->now()->modify('+31 days');
$open($late->fresh())->assertSee('Auth code deadline passed.')->assertDontSee('once they add it')->assertActionVisible('refund');
echo "Hold passed.\n";

$nativeSuccessful=true;
