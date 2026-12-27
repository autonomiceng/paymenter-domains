<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\{Cache,Queue};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Environment, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomPurchaseSend, EnomSendRefused};
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
require __DIR__.'/enom-test-sales-fixture.php';
$reader=$bindings->reader($server->id,true);$generalReader=$bindings->reader($server->id);
$unpaidOp=Domain::where('domain','unpaid-test-placeholder.com')->sole()->operations()->sole();
$op=Domain::where('domain','paid-test-placeholder.com')->first()?->operations()->sole();
config(['domains.enom_test_sends_per_day'=>500]);$beforeCalls=count($GLOBALS['enomWire']['forms']);$beforeUsed=enomTestSendCount();
try{EnomPurchaseSend::prepareSend($binding,true);throw new LogicException('Purchase requires an armed worker scope');}catch(EnomSendRefused){}
try{EnomPurchaseSend::withPurchase(new AccountBinding('enom',$binding->serverId,Environment::Live,'live-uid'),fn()=>null);throw new LogicException('Purchase scope is TEST-only');}catch(EnomSendRefused){}
$otherBinding=new AccountBinding('enom',$binding->serverId,Environment::Test,'another-test-uid');
try{EnomPurchaseSend::withPurchase($binding,function()use($binding,$otherBinding):void{EnomPurchaseSend::reservePurchase($binding,CallConsumer::Registration);EnomPurchaseSend::prepareSend($otherBinding,true);});throw new LogicException('Purchase scope binds the fingerprint');}catch(EnomSendRefused){}
EnomPurchaseSend::withPurchase($binding,function()use($binding):void{
    try{EnomPurchaseSend::prepareSend($binding,true);throw new LogicException('An unarmed Purchase scope cannot send');}catch(EnomSendRefused){}
    expect(!EnomPurchaseSend::purchaseUnconsumed($binding->fingerprint),'An unarmed scope proves nothing unsent');
    EnomPurchaseSend::reservePurchase($binding,CallConsumer::Registration);
    try{EnomPurchaseSend::reservePurchase($binding,CallConsumer::Registration);throw new LogicException('A Purchase scope is armed once');}catch(EnomSendRefused){}
    $day=EnomPurchaseSend::prepareSend($binding,true);same('',$day,'An armed TEST Purchase has no UTC day');
    EnomPurchaseSend::authorizeSend($binding,true,$day);
    expect(!EnomPurchaseSend::purchaseUnconsumed($binding->fingerprint),'A Purchase handed to cURL is never proven unsent');
    try{EnomPurchaseSend::prepareSend($binding,true);throw new LogicException('Purchase scope is single-use');}catch(EnomSendRefused){}
    try{EnomPurchaseSend::authorizeSend($binding,true,$day);throw new LogicException('A consumed Purchase cannot be authorized again');}catch(EnomSendRefused){}
    expect(!EnomPurchaseSend::purchaseUnconsumed($binding->fingerprint),'Consumed stays sticky after a later refusal');
});
EnomPurchaseSend::withPurchase($binding,function()use($binding,$op):void{
    EnomPurchaseSend::reservePurchase($binding,CallConsumer::Registration);
    expect(EnomPurchaseSend::purchaseUnconsumed($binding->fingerprint,(int)$op->id),'Unsent Purchase proof matches its operation scope');
    expect(!EnomPurchaseSend::purchaseUnconsumed($binding->fingerprint,(int)$op->id+1),'Unsent Purchase proof rejects a different operation');
},(int)$op->id);
same($beforeUsed,enomTestSendCount(),'Scope guard checks record no send attempt');
same($beforeCalls,count($GLOBALS['enomWire']['forms']),'Scope guard checks never reach transport');
$sealedLimitOp=$new(placeholderComFixtureName('sealed-limit-placeholder.com'));
$clock->at=new DateTimeImmutable('2026-10-21T23:59:59Z');Cache::flush();$write('import',['ending'=>'com']);$write('probe');Cache::flush();
$limiter=Runtime::limiter();expect($limiter instanceof Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter,'Installed TEST worker uses the shared account read limiter');
$heldRead=$limiter->acquire($binding,RequestOrigin::Background);$before=count($GLOBALS['enomWire']['forms']);
$worker->operation($sealedLimitOp->id);
same($before,count($GLOBALS['enomWire']['forms']),'Saturated account read slot defers before provider traffic');
same('queued',$sealedLimitOp->fresh()->state,'Local read-capacity refusal remains retryable');
same(1,count(($sealedLimitOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['capacity_deferrals']??[]),'First claim retains its bounded capacity deferral');
$limiter->release($binding,RequestOrigin::Background,$heldRead);Cache::flush();
fixtureScan('operation',(int)$server->id);
Queue::fake();app(RuntimeWork::class)->tick();
Queue::assertPushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,static fn($job)=>$job->operationId===$sealedLimitOp->id);
$before=count($GLOBALS['enomWire']['forms']);

$GLOBALS['enomWire']['during']=static function(array $form)use($clock,$sealedLimitOp):void {
    if(($form['Command']??null)!=='GetBalance'){return;}
    $GLOBALS['enomWire']['during']=null;
    $GLOBALS['enomWire']['before']=static function()use($clock,$sealedLimitOp):void {
        same('sealed',($sealedLimitOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['seal']??null,'Limit hook runs after the paid operation is sealed');
        config(['domains.enom_test_sends_per_day'=>enomTestSendCount()]);
    };
};
$worker->operation($sealedLimitOp->id);
unset($GLOBALS['enomWire']['before']);$GLOBALS['enomWire']['during']=null;config(['domains.enom_test_sends_per_day'=>500]);
same(['Check','PE_GetProductPrice','GetBalance'],array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command'),'Limit reached after seal refuses before Purchase enters cURL');
same(['held','enom_test_call_cap'],[$sealedLimitOp->fresh()->state,$sealedLimitOp->fresh()->safe_code],'Post-seal unsent limit refusal becomes a retryable cap hold');
same('purchase',$sealedLimitOp->fresh()->acquisitionAttempt()?->history()['test_call_refusals'][0]['phase']??null,'Post-seal refusal is recorded as Purchase phase');
same(1,count(($sealedLimitOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['capacity_deferrals']??[]),'Purchase cap retains earlier bounded capacity deferrals');
expect(!isset(($sealedLimitOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['claim_key'],($sealedLimitOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['seal'],($sealedLimitOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['execution']),'Refusal clears seal and execution evidence');

Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
expect(Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionRetryProof::unsentHoldRetryable($sealedLimitOp->fresh()),'Post-seal unsent refusal passes the staff release guard');
$sealedDomain=$sealedLimitOp->domain->fresh();
$sealedRelease=Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::ticket((int)$staff->id,(int)$sealedDomain->id,(int)$sealedLimitOp->id,'release',
    Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::stamp($sealedLimitOp->fresh(),$sealedDomain),$clock);
app(Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations::class)->run($staff,(int)$sealedDomain->id,(int)$sealedLimitOp->id,'release',$sealedRelease,'The send limit refusal was verified as unsent');
same('queued',$sealedLimitOp->fresh()->state,'Staff can release the post-seal unsent cap hold');
same(1,count(($sealedLimitOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['capacity_deferrals']??[]),'Release preserves capacity deferrals alongside refusal history');
fixtureScan('operation',(int)$server->id);
// The order's dispatch alone: a full turn also runs domain checks, which follow Registrar requests.
Cache::flush();Queue::fake();$before=count($GLOBALS['enomWire']['forms']);app(RuntimeWork::class)->tickOperations();
Queue::assertPushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,static fn($job)=>$job->operationId===$sealedLimitOp->id);
same($before,count($GLOBALS['enomWire']['forms']),'Runtime scheduler queues released TEST write without provider traffic');
$rolloverStart=$clock->at;$rolloverUsed=enomTestSendCount();
EnomPurchaseSend::withPurchase($binding,function()use($binding,$clock):void{
    EnomPurchaseSend::reservePurchase($binding,CallConsumer::Registration);$clock->at=$clock->at->modify('+1 day');
    same('',EnomPurchaseSend::prepareSend($binding,true),'An armed TEST Purchase has no UTC day to cross');
    expect(EnomPurchaseSend::purchaseUnconsumed($binding->fingerprint),'A day change alone does not consume the Purchase');
});
$clock->at=$rolloverStart;same($rolloverUsed,enomTestSendCount(),'Scope checks across a day change record no attempt');
Cache::flush();$deadlineUsed=enomTestSendCount();$slowCounter=false;
\Illuminate\Support\Facades\Event::listen(\Illuminate\Cache\Events\RetrievingKey::class,static function($event)use(&$slowCounter):void {
    if(!$slowCounter&&str_starts_with($event->key,'domains.enom_test.')){$slowCounter=true;$GLOBALS['enomWire']['nanoseconds']+=26000000000;}
});
$deadlineContext=requestContext($binding, CallConsumer::Registration, $clock, 25, 1, origin: RequestOrigin::Interactive, limiter: Runtime::limiter());
$before=count($GLOBALS['enomWire']['forms']);$reader->balance($deadlineContext);
same($before,count($GLOBALS['enomWire']['forms']),'Send limit latency past the deadline refuses before read send');
same($deadlineUsed+1,enomTestSendCount(),'Deadline-expired read attempt stays counted');

$nativeSuccessful=true;
