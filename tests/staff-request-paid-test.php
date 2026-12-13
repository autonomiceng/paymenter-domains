<?php
// A request whose invoice is paid tells staff it is paid on the request list and its page, never that the customer has not paid.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/Support/staff-operation-fixture.php';
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\{ListOperations,ViewOperation};
use Paymenter\Extensions\Servers\Domains\Admin\Support\RequestFacts;
use Paymenter\Extensions\Servers\Domains\Data\{Disposition,DriverResult,Evidence,RegistrationEvidence,ResultReason,SendState};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts;
$op=$new('staff-request-paid-placeholder.com',false);\Illuminate\Support\Facades\Auth::setUser($staff);
StoredWait::unpaid($op,'pending')->check('Fixture: a real order the customer has not paid');
$unpaid=RequestFacts::status($op->fresh());
same(['Awaiting payment','Customer has not paid the invoice. Not sent yet.'],[$unpaid['label'],$unpaid['reason']],'An unpaid request waits on the customer');
same('Not paid',RequestFacts::for($op->fresh())['invoice_state']??null,'The invoice row says an open invoice is not paid');
checkedWait(StoredWait::paidUnclaimed($op),fn()=>\App\Helpers\ExtensionHelper::addPayment($op->invoice,null,$op->invoice->remaining),fn()=>$writer->calls,'Fixture: paid, and no worker has picked it up');
$account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->sole();
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
$paid=RequestFacts::status($op->fresh());
same('In progress',$paid['label'],'A paid request not yet picked up reads paid');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertSee('Paid')->assertDontSee('Customer has not paid the invoice');
same('Paid',RequestFacts::for($op->fresh())['invoice_state']??null,'The invoice row says the invoice is paid');
// The request list's Note reads what its Status column does: paid, never that the customer has not paid.
$note=static function($record=null)use($staff,$op):?string{\Illuminate\Support\Facades\Auth::setUser($staff);
    return Livewire::actingAs($staff)->test(ListOperations::class)->instance()->getTable()->getColumn('note')->record(($record??$op)->fresh())->getState();};
same(RequestFacts::PAID_QUEUED,$note(),'The list note reads paid while the request waits to be picked up');
// A paid order keeps saying where it is from its worker's claim and seal to the registrar's reply, on the list and the request page.
$sent=$new('staff-request-sent-placeholder.com');
same(['paid_invoice',null],[$sent->funding_basis,$sent->acquisitionAttemptFacts()],'Fixture: a paid order no worker has picked up');
$says=static function(string $case,?string $words)use($sent,$note):void{
    $reason=RequestFacts::status($sent->fresh())['reason'];
    if($words===null){
        same('Paid',RequestFacts::for($sent->fresh())['invoice_state']??null,'The invoice stays paid while the request is '.$case);
        expect($reason!==null&&$reason!==RequestFacts::PAID_QUEUED,'A claimed order no longer waits to be picked up');
    }
    else{same($words,$reason,'A paid request '.$case.' says where it is');}
    same($reason,$note($sent),'The list and the request agree for a paid request '.$case);
};
$says('not yet picked up',RequestFacts::PAID_QUEUED);
$seen=['claimed'=>[],'sealed'=>[]];$wires=$writer->calls;
$preflight->during=static function()use($sent,$says,$clock,&$seen):void{
    $facts=$sent->fresh()->acquisitionAttemptFacts();expect($facts?->claiming($clock->now())===true,'Fixture: the worker holds a live claim before its seal');
    $says('picked up',null);$seen['claimed'][]=get_object_vars($facts->token);};
$writer->during=static function(Operation $saved)use($says,$writer,&$seen):DriverResult{
    $facts=$saved->acquisitionAttemptFacts();
    same([true,null],[$facts?->sealed(),OperationAttempts::evidence((int)$saved->id,$facts?->token->attemptId,'reply')],'Fixture: sealed with no reply yet');
    $says('sealed without a reply',null);$seen['sealed'][]=get_object_vars($facts->token);
    return new DriverResult($writer->last->binding,Disposition::Accepted,SendState::Sent,ResultReason::Acknowledged,
        new Evidence(registration:new RegistrationEvidence($writer->last->query,'9001',null,null,[])));};
$reply=static fn():?array=>OperationAttempts::evidence((int)$sent->id,$sent->fresh()->acquisitionAttemptFacts()?->token->attemptId,'reply');
try{checkedAttempt([1,'reply','accepted'],fn()=>$engine->execute($sent->id),fn()=>[$writer->calls-$wires,$reply()['source']??null,$reply()['outcome']??null],
    'The paid order is sent once and its reply is the acceptance');}
finally{$preflight->during=null;$writer->during=null;}
$token=get_object_vars($sent->fresh()->acquisitionAttemptFacts()->token);
same(['claimed'=>[$token],'sealed'=>[$token]],$seen,'The claim and the wire each saw the answered attempt once');
// The registrar's real acceptance carries its own words: sent, waiting for the charge, still in progress and never unpaid.
same(['pending','In progress'],[$sent->fresh()->state,RequestFacts::status($sent->fresh())['label']],'An accepted paid request is in progress');
$says('accepted and waiting for its charge','Sent. Waiting for the registrar charge.');
// A paid transfer still waiting on its auth code is not on its way, so it never says it goes on its own.
$saved=DB::table('domains_operations')->where('id',$op->id)->first(['action','payload','state','safe_code']);
DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'queued','safe_code'=>null,'action'=>'transfer']);
$transfer=$op->fresh();$transfer->payload=[...($transfer->payload??[]),'epp'=>''];
same('code',Paymenter\Extensions\Servers\Domains\Admin\Support\OperationActions::customerOwes($transfer),'Fixture: the transfer has no auth code');
expect(RequestFacts::reason($transfer,false)!==RequestFacts::PAID_QUEUED,'A transfer without its auth code does not read as on its way');
DB::table('domains_operations')->where('id',$op->id)->update((array)$saved);
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
same('Paid. Not sent. Orders are off for this account.',RequestFacts::status($op->fresh())['reason'],'A paid request waiting on Orders says so');
// The rendered list note is one clause, and a paid request that can't go out keeps what blocks it there.
$cell=Livewire::actingAs($staff)->test(ListOperations::class)->instance()->getTable()->getColumn('note')->record($op->fresh());
$shown=trim(html_entity_decode(strip_tags((string)$cell->formatState($cell->getState()))));
expect(str_starts_with($shown,'Paid')&&str_contains($shown,'Orders off'),'The list says the paid request is blocked by Orders off: '.$shown);
same($cell->getState(),$cell->getExtraAttributes()['title']??null,'A mouse hover on the note reads its full text');
// List projections use one prefetched invoice batch for both status and reason.
$page=Livewire::actingAs($staff)->test(ListOperations::class)->instance();
$records=$page->getTableRecords();
$listed=$records->firstWhere('id',$op->id);
expect($listed!==null,'The measured list contains the expected paid request');
expect($listed->relationLoaded('invoice'),'The expected request preloads its invoice');
same((int)$op->invoice_id,(int)$listed->invoice?->id,'The preloaded relation is the expected invoice');
same('paid',$listed->invoice->status,'The measured request has a paid invoice');
$off=Paymenter\Extensions\Servers\Domains\Admin\Support\OperationQueries::ordersOffAccounts();
DB::flushQueryLog();DB::enableQueryLog();
foreach($records as $record){RequestFacts::status($record,accounts:$off);RequestFacts::reason($record,accounts:$off);}
$invoiceReads=array_filter(DB::getQueryLog(),fn($q)=>str_contains($q['query'],'from "invoices"'));
DB::disableQueryLog();
same([],$invoiceReads,'Already-loaded list rows do not read invoices per status, reason or column');
$nativeSuccessful=true;echo "Staff paid request status passed\n";
