<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\{Currency,Server};
use Illuminate\Support\Facades\{Auth,Cache,DB,Queue};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Action, AttemptEvidence, Environment, Query, RequestOrigin, SendState,
};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationWork;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Operations\{DispatchSeal, ExecutionRecord};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation,Tld};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestRegistration, EnomTestSendLimit};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestCalls, EnomTestCallLimit};
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
require __DIR__.'/enom-test-sales-fixture.php';
$reader=$bindings->reader($server->id,true);$generalReader=$bindings->reader($server->id);
$unpaidOp=Domain::where('domain','unpaid-test-placeholder.com')->sole()->operations()->sole();
$op=Domain::where('domain','paid-test-placeholder.com')->first()?->operations()->sole();
$clock->at=$clock->at->modify('+61 seconds');Cache::flush();$reconcileCapOp=$new(placeholderComFixtureName('reconcile-cap-placeholder.com'));$worker->operation($reconcileCapOp->id);same('pending',$reconcileCapOp->fresh()->state,'Second Purchase ACK remains Processing');
$GLOBALS['testRegisteredName']=$reconcileCapOp->domain->domain;$used=enomTestSendCount();config(['domains.enom_test_sends_per_day'=>$used+3]);
$before=count($GLOBALS['enomWire']['forms']);(new RuntimeWork($clock,new RuntimePorts))->operation($reconcileCapOp->id);
same(3,count($GLOBALS['enomWire']['forms'])-$before,'Mid-reconciliation cap permits only three reads');same('pending',$reconcileCapOp->fresh()->state,'Cap during reconciliation remains Processing');same('enom_test_reconciliation_call_cap',$reconcileCapOp->fresh()->safe_code,'Staff sees the reconciliation cap reason');same('enom_test_reconciliation_call_cap',$reconcileCapOp->fresh()->policy['reconciliation']['reason'],'Reconciliation retains the cap reason');
same('Registrar has not confirmed the result',\Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels::reason('enom_test_reconciliation_call_cap'),'Staff wording reflects cap recovery and possible sent Purchase');
$before=count($GLOBALS['enomWire']['forms']);$worker->operation($reconcileCapOp->id);same($before,count($GLOBALS['enomWire']['forms']),'Duplicate reconciliation cannot resend Purchase or exceed cap');same('pending',$reconcileCapOp->fresh()->state,'Duplicate remains Processing');
config(['domains.enom_test_sends_per_day'=>enomTestSendCount()+7]);
$capCheck=$reconcileCapOp->fresh()->policy['status_check'];$clock->at=$clock->at->setTimestamp(max($clock->now()->getTimestamp()+61,(int)$capCheck['next_at']));Cache::flush();
$GLOBALS['enomWire']['execFail']=true;$before=count($GLOBALS['enomWire']['forms']);$worker->operation($reconcileCapOp->id);$GLOBALS['enomWire']['execFail']=false;
expect(count($GLOBALS['enomWire']['forms'])>$before,'Unrelated reconciliation failure consumes its reserved reads');
same('reconciliation_required',$reconcileCapOp->fresh()->safe_code,'A later non-cap read failure clears the stale cap safe code');
same('reconciliation_required',$reconcileCapOp->fresh()->policy['reconciliation']['reason'],'A later non-cap read failure updates its reconciliation reason');
config(['domains.enom_test_sends_per_day'=>enomTestSendCount()+9]);Cache::flush(); // Eight reads to resume, and the wait's one test read.
fixtureScan('operation',(int)$server->id);
$failedCheck=$reconcileCapOp->fresh()->policy['status_check'];expect($failedCheck['next_at']-$clock->now()->getTimestamp()>$capCheck['next_at']-$capCheck['at'],'Unavailable read increases the saved wait');$clock->at=$clock->at->setTimestamp($failedCheck['next_at']);
$before=count($GLOBALS['enomWire']['forms']);Cache::flush();Queue::fake();(new RuntimeWork($clock,new RuntimePorts))->tick();
Queue::assertPushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,static fn($job)=>$job->operationId===$reconcileCapOp->id);
// The two failed reads in a row made the account wait, so the scheduler's one call is the wait's test: the balance read.
same(['GetBalance'],array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command'),'Runtime scheduler queues paused reconciliation, and its only provider call tests the registrar');$before=count($GLOBALS['enomWire']['forms']);
Queue::pushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,static fn($job)=>$job->operationId===$reconcileCapOp->id)->sole()->handle(new RuntimeWork($clock,new RuntimePorts));
$resumeCommands=array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command');same(['GetDomainInfo','GetRenew','GetRegLock','GetWPPSInfo','GetDomainInfo','GetDomainExp','GetOrderDetail','GetDNS'],$resumeCommands,'Raised cap resumes bounded proof and post-proof nameserver reads: '.json_encode($resumeCommands));same('succeeded',$reconcileCapOp->fresh()->state,'Resumed reconciliation completes without a new Purchase: '.json_encode([$resumeCommands,$reconcileCapOp->fresh()->safe_code,$reconcileCapOp->fresh()->policy['reconciliation']??null]));same(['ns1.provider.example','ns2.provider.example'],$reconcileCapOp->domain->fresh()->observation['nameservers']['nameservers']??null,'Resumed reconciliation stores observed nameservers');unset($GLOBALS['testRegisteredName']);

$nativeSuccessful=true;
