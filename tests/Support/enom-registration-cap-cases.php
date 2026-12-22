<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/money-facts.php';
use App\Models\{Currency,Server};
use Illuminate\Support\Facades\{Auth,Cache,DB,Queue};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Action, AttemptEvidence, Environment, Query, RequestOrigin, SendState,
};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationWork;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundProof, Refunds};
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
// Reach the send limit after preflight: the Purchase is armed and sealed, then refused at send. Unsent evidence stays staff-retryable.
$clock->at=$clock->at->modify('+61 seconds');Cache::flush();$capOp=$new(placeholderComFixtureName('cap-held-placeholder.com'));
expect(EnomTestRegistration::applies($capOp),'TEST deployment opts in only Enom registration operations');
$otherRegistrar=clone $capOp;$otherRegistrar->registrar_key='namesilo';
expect(!EnomTestRegistration::applies($otherRegistrar),'Enom TEST opt-in leaves NameSilo registration on its own path');
$used=enomTestSendCount();config(['domains.enom_test_sends_per_day'=>$used+3]);
$before=count($GLOBALS['enomWire']['forms']);$worker->operation($capOp->id);same(['Check','PE_GetProductPrice','GetBalance'],array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command'),'Cap refuses Purchase before send');same('held',$capOp->fresh()->state,'Cap held');same('enom_test_call_cap',$capOp->fresh()->safe_code,'Safe staff reason');
same(1,count(($capOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['test_call_refusals']??[]),'Refused claim retained as retryable cap evidence');expect(!isset(($capOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['claim_key'],($capOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['seal']),'No uncertain or sealed attempt remains');
same('purchase',$capOp->fresh()->acquisitionAttempt()?->history()['test_call_refusals'][0]['phase']??null,'The limit refused the Purchase itself, at send');
same(1,count(($capOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['test_call_refusals']??[]),'Cap refusal history remains append-only');
same('Not sent: stopped by our test send check',\Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels::reason('enom_test_call_cap'),'Staff wording directs safe cap recovery and states the USD evidence requirement');
expect(str_contains(EnomTestSendLimit::facts('test-uid'),'Limit reached. Try again later.'),'Staff sees the reached limit');
$capViewer=Auth::user();Auth::setUser($staff);
expect(OperationActions::relevant('release',$capOp->fresh()),'Retained registration cap proof offers release');
same('release',RequestFacts::notice($capOp->fresh())['action']??null,'Retained registration cap notice offers release');
Auth::setUser($capViewer);
$capDomain=$capOp->domain->fresh();$releaseTicket=Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::ticket((int)$staff->id,(int)$capDomain->id,(int)$capOp->id,'release',
    Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::stamp($capOp->fresh(),$capDomain),$clock);
app(Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations::class)->run($staff,(int)$capDomain->id,(int)$capOp->id,'release',$releaseTicket,'Capacity is available after review');
same('queued',$capOp->fresh()->state,'Staff release preserves the proven-unsent TEST retry');$used=enomTestSendCount();
config(['domains.enom_test_sends_per_day'=>$used+8]);$clock->at=$clock->at->modify('+61 seconds');Cache::flush();$GLOBALS['testNameUnavailable']=true;$before=count($GLOBALS['enomWire']['forms']);$worker->operation($capOp->id);unset($GLOBALS['testNameUnavailable']);
same(['Check','PE_GetProductPrice','GetBalance'],array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command'),'Retried preflight may refuse a taken name');
same(['held','name_unavailable'],[$capOp->fresh()->state,$capOp->fresh()->safe_code],'A taken name keeps its cause and stays a reviewed unsent hold');
same(1,count(($capOp->fresh()->acquisitionAttempt()?->attempt() ?? [])['test_call_refusals']??[]),'Retry retains original cap refusal history');
expect(Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionRetryProof::testCallRefusalRetryable($capOp->fresh()),'Prior cap refusal preserves narrow retry and refund proof');
RefundProof::requireUnsent($capOp->fresh(),$capDomain);
$clock->at=$clock->at->modify('+300 seconds');
$releaseTicket=Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::ticket((int)$staff->id,(int)$capDomain->id,(int)$capOp->id,'release',
    Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::stamp($capOp->fresh(),$capDomain),$clock);
app(Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations::class)->run($staff,(int)$capDomain->id,(int)$capOp->id,'release',$releaseTicket,'Registry availability will be rechecked after a delayed safe readmission');
$used=enomTestSendCount();config(['domains.enom_test_sends_per_day'=>$used+5]);
fixtureScan('operation',(int)$server->id);
// Facts refreshes are covered separately; the synthetic fixture costs cannot rebuild renewal terms, so keep them not due here.
$offerQueue=DB::table('domains_accounts')->where('server_id',$server->id);$work=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($offerQueue->value('offer_work'));
foreach(array_keys($work['facts']??[]) as $ending){$work['facts'][$ending]['due_at']=$clock->now()->getTimestamp()+86400;}$offerQueue->update(['offer_work'=>json_encode($work,JSON_THROW_ON_ERROR)]);
$before=count($GLOBALS['enomWire']['forms']);Cache::flush();Queue::fake();app(RuntimeWork::class)->tick();
Queue::assertPushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,static fn($job)=>$job->operationId===$capOp->id);
$worker->operation($capOp->id);
same(['Check','PE_GetProductPrice','GetBalance','Purchase'],array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command'),'Released retry performs fresh admission and one Purchase without pre-proof nameserver reads: '.json_encode([array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command'),$capOp->fresh()->state,$capOp->fresh()->safe_code,$capOp->fresh()->acquisitionAttempt()?->attempt()]));
same('pending',$capOp->fresh()->state,'Recovered operation has one acknowledged Purchase');
$clock->at=$clock->at->modify('+61 seconds');Cache::flush();
config(['domains.enom_test_sends_per_day'=>500]);$refundOp=$new(placeholderComFixtureName('cap-refund-placeholder.com'));$used=enomTestSendCount();config(['domains.enom_test_sends_per_day'=>$used+3]);
$before=count($GLOBALS['enomWire']['forms']);
$worker->operation($refundOp->id);same(['held','enom_test_call_cap'],[$refundOp->fresh()->state,$refundOp->fresh()->safe_code],'Refund case starts from a proven-unsent cap hold');
$refunds=app(Refunds::class);
same(['amount'=>$refundOp->amount,'currency'=>'USD'],$refunds->refundHeld($staff,$refundOp->id,'enom_test_call_cap'),'Cap-held operation returns the original payment');
same('account_credit',MoneyFacts::returnOf($refundOp->fresh())['to']??null,'Cap refusal history remains valid through account credit');
same(null,$refunds->refundHeld($staff,$refundOp->id,'enom_test_call_cap'),'Repeating the refund returns nothing');
expect(!in_array('Purchase',array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command'),true),'Cancellation sends no purchase');

$nativeSuccessful=true;
