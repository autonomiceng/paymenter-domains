<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic card returns only.
declare(strict_types=1);
require __DIR__.'/departure-late-receipt.php';
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
use App\Models\Gateway;
use Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReturnOutcome;

$nativeSuccessful=false;
Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic card receipt','type'=>'gateway','enabled'=>true]);
MoneyReceiptGateway::$lost=false;
$before=$cash($owner);
App\Helpers\ExtensionHelper::addPayment($invoice->fresh(),'AeStripe','1.20','0.00','departed-staff-receipt');
MoneyReceiptGateway::automatic($invoice->fresh(),'departed-staff-receipt',120,'pending');
$refunds->creditRejected((int)$renewal->id);
same(120,ReturnOutcome::of($renewal->fresh())->pending(),'The departed renewal retains its in-flight card return');
same($before,$cash($owner),'An in-flight card return adds no duplicate account credit');
$note=RenewalCycles::lateNote($renewal->fresh());
same(true,$note!==null,'The in-flight return has a customer status');
// Customer History still tells the owner where that money is, though the departure closed the renewal.
$progress=$owners->present($d->fresh())->progress;
same(1,count(array_filter($progress,fn($row)=>($row['note']??null)===$note)),'Customer History keeps the late return status');
MoneyReceiptGateway::complete($invoice->fresh(),'departed-staff-receipt:excess');
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.credit','admin.invoices.update']);
$ticket=static fn($actor)=>StaffOperationReview::ticket((int)$actor->id,(int)$d->id,(int)$renewal->id,'credit',StaffOperationReview::stamp($renewal->fresh(),$d->fresh()),$clock);
$run=static fn($actor,$ticket)=>(new StaffOperations($clock))->run($actor,(int)$d->id,(int)$renewal->id,'credit',$ticket,'Checked the original payment return.');
$review=$ticket($staff);$refused=false;try{$run($staff,$review);}catch(StaffReviewRefused){$refused=true;}
same(true,$refused,'A valid staff review cannot retry the departed plan');
$refunds->retryPending($renewal->id-1,1);
same(0,ReturnOutcome::of($renewal->fresh())->pending(),'Automatic recovery observes the completed departed card return');
same([], $renewal->fresh()->policy['staff_actions']??[],'Recovery adds no staff review');
same([1,$before],[MoneyReceiptGateway::$sends,$cash($owner)],'Automatic recovery neither sends another return nor adds duplicate credit');
same(true,InvoiceMoney::settled(InvoiceMoney::project((int)$invoice->id)),'The departed invoice is settled after recovery');
echo "The departed card return recovers without staff retry.\n";
$nativeSuccessful=true;
