<?php
// Enom 444f31c request-gates/provider-disposition/transfer-codes; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureRetainedTransfer = true;
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/transfer-dispatch-fixture.php';
// An unpaid-input sweep cannot suppress the wake after the customer saves the code.
\Illuminate\Support\Facades\Queue::fake();
$waiting=$newTransfer(placeholderComFixtureName('dispatch-code-race-placeholder.com'),0,true,false);
$dispatch=new \Paymenter\Extensions\Servers\Domains\Services\RuntimeDispatch($clock);
$job=\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class;
$dispatch->enqueue($waiting->id);\Illuminate\Support\Facades\Queue::assertNotPushed($job);
$inputs->submitCode(Illuminate\Http\Request::create('/','POST',['transfer_code'=>'SyntheticOnly'])->setUserResolver(fn()=>$user),$waiting->id);
$dispatch->enqueue($waiting->id);\Illuminate\Support\Facades\Queue::assertPushed($job,fn($wake)=>$wake->operationId===$waiting->id);
$assertTransferGuards(0);
$assertTransferDispatch(0);
$balanceRow=fixtureBalance((int) $binding->serverId);
same(['100.00','USD',null,'preflight'],[$balanceRow->amount,$balanceRow->currency,$balanceRow->last_error_code,$balanceRow->source],'Successful transfer preflight retains exact account balance');
same(2,$state->reads,'Transfer performs exactly two fresh preflight reader acquisitions');
foreach(array_slice($state->readers,-2) as $reader){same(1,count(array_filter($reader->calls,fn($call)=>$call==='balance')),'Each transfer observation reads balance exactly once');}

$state->mode='';
$op=$newTransfer(placeholderComFixtureName('rdap-unchecked-placeholder.com')); $makeTransfer(); $state->rdapUnknown=true; $r=$engine->execute($op->id);
same(true,$r->acquisitionAttempt()?->transferAdmission()['rdap_unchecked'],'Explicit unchecked provenance'); same(null,$r->acquisitionAttempt()?->transferAdmission()['base_expiry'],'Missing baseline never inferred');
// Enom TP_CreateOrder: the documented nested ID and an agreeing top-level ID are retained; disagreeing IDs retain none.
foreach (['nested'=>'7001','top'=>'7001','agree'=>'7001','conflict'=>null] as $shape=>$expected) {
    $state->mode='ok'; $state->rdapUnknown=false; $state->createShape=$shape; $state->calls=[]; $state->reads=0; $op=$newTransfer(placeholderComFixtureName('shape-'.$shape.'-placeholder.com')); $makeTransfer();
    $r=$engine->execute($op->id); same($expected,$r->acquisitionAttempt()?->reply()['evidence']['evidence']['transferReference']??null,'Transfer order ID read from the '.$shape.' shape');
    same(null,$r->provider_order_id,'Transfer reference never becomes a billing order ID');
}
$state->createShape='nested';
echo "Enom transfer one-use dispatch, RDAP provenance and order references passed.\n"; $nativeSuccessful=true;
