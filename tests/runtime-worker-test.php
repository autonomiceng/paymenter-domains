<?php
// Installed fake composition, payment dispatch, fair recovery and paired renewal mail.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
// Presenter ownership/editor assertions run in their own manifest file; reuse only real native checkout setup.
$unpaidNativeOrders=true;require __DIR__.'/Support/runtime-native-holdings.php';$nativeSuccessful=false;require __DIR__.'/Support/reminder-mail.php';require __DIR__.'/Support/FakeWriter.php';
require_once __DIR__.'/Support/offline-acquisition.php';
use Illuminate\Support\Facades\{DB,Mail,Queue};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Operations\DispatchReadiness;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalAcceptance};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Data\{
    Capabilities, Capability, DateEvidence, Disposition, DomainSnapshot, DriverResult, Evidence, ExpiryPrecision,
    Money, OrderEvidence, RegistrationEvidence, RequestBudget, RequestContext, RequestOrigin, ResultReason,
    SendState, Support,
};
use Paymenter\Extensions\Servers\Domains\Contracts\{OperationPreflight,AccountVerifier};
use Paymenter\Extensions\Servers\Domains\Tests\{FakeRegistrar,FakeWriter};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalWriter;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAdmission, RenewalCompletion, RenewalExecution};
$offerPorts=$ports;$ports=app(RuntimePorts::class);$claims=new OperationClaims($bindings,$clock);
$preflight=new class($clock) implements OperationPreflight {
    public function __construct(private $clock){}
    public function inspect(Operation $op,Domain $d,RequestContext $c): DispatchReadiness {return new DispatchReadiness($c->binding,OperationClaims::query($op,$d),new Capabilities($c->binding,['register'=>new Capability(Support::Supported,[1])]),new Money('6.00','USD'),true,false,$this->clock->now(),$this->clock->now()->modify('+120 seconds'),OperationClaims::payloadDigest($op));}
};
$sent=[];$mailPairs=[];$expiryDebts=[];
$limit=\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestSendLimit::class;
$limit::admit(\Paymenter\Extensions\Servers\Domains\Data\Environment::Test,'fixture-flush-uid','Check');
Illuminate\Support\Facades\Cache::flush();
same(1,$limit::usage('fixture-flush-uid')['day'],'Ordinary cache flush keeps the TEST send allowance');
foreach(Domain::orderBy('id')->get() as $i=>$d){
    $clock->instant=$now;activeCommerceFacts($clock->now(),$clock->now()->modify('+1 day'),$offerPorts);$a=Account::where('server_id',$d->server_id)->sole();$b=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($a);$op=$d->operations()->sole();
    StoredWait::unpaid($op,'pending')->check('Native checkout leaves the order waiting for payment');
    $registry=new RegistrarRegistry;$verify=new class implements AccountVerifier {public function verify($e,array $c):string{return $c['token'];}};
    $query=OperationClaims::query($op,$d);$expiry=new DateEvidence('2027-10-18',ExpiryPrecision::Date,'synthetic');
    $facts=new Evidence(domain:new DomainSnapshot($b,$d->domain,true,$expiry,false,false,true,'456',true),candidates:[new OrderEvidence($b,$query,new Money('6.00','USD'),'9001',new DateEvidence('2026-10-18T12:00:01+00:00',ExpiryPrecision::Instant,'synthetic','UTC'),$expiry)]);
    $registry->register($b->registrarKey,['token'],$verify,fn($binding,$credentials)=>new FakeRegistrar($binding,new Capabilities($binding,[]),new DriverResult($binding,Disposition::Accepted,SendState::Sent,ResultReason::Acknowledged,$facts)),authenticator:$b->registrarKey==='namesilo'?new class implements \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator {public function authenticate(\Paymenter\Extensions\Servers\Domains\Data\Environment $environment,array $credentials):void { /* Offline retained enrollment composition. */ }}:null);
    $reader=new AccountBindings($registry);$reconcile=new OperationReconciliation($claims,$reader,$clock);$features=new WriteFeatures(true,true,true,true);
    $writer=new FakeWriter($b,new Capabilities($b,[]),new DriverResult($b,Disposition::Unknown,SendState::PossiblySent,ResultReason::Unresolved));$engine=new DomainOperations($claims,$preflight,$writer,$clock);
    $authority=new RenewalAuthority($bindings,$clock,offers: $GLOBALS['caps']??null);$accept=new RenewalAcceptance($b,true,true,25);$renewal=new RenewalExecution($bindings,$authority,new RenewalAdmission($authority,$bindings,$accept,$clock),$accept,$features,$clock);
    $protocolClass='Paymenter\\Extensions\\Servers\\Domains\\Registrars\\'.($b->registrarKey==='enom'?'Enom':'NameSilo').'\\Management';$protocol=new $protocolClass($b,static fn()=>throw new LogicException('No management transport in lifecycle acceptance'));
    $noExchange=static fn()=>throw new LogicException('No acquisition exchange in reconciliation fixture');
    $profiles=$b->registrarKey==='namesilo'?offlineRegistrationProfiles($b,$claims,$clock,$noExchange):null;
    $writeAccept=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance($b,true,true,25,$profiles,catalogue: $GLOBALS['caps']??null);
    $namespace='Paymenter\\Extensions\\Servers\\Domains\\Registrars\\'.($b->registrarKey==='enom'?'Enom':'NameSilo').'\\';
    $registration=$b->registrarKey==='enom'?new ($namespace.'Registration')($b,$noExchange):new ($namespace.'Registration')($b,$profiles,$noExchange);
    $transfer=$b->registrarKey==='enom'?new ($namespace.'Transfer')($b,$noExchange):new ($namespace.'Transfer')($b,$profiles,$noExchange);
    $composition=\Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimeComposition::make($b,$bindings,$clock,$features,$writeAccept,$accept,
        new \Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck(new \Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap($noExchange)),
        $registration,$transfer,$noExchange,$protocol,true,$profiles);
    $composition['reconciliation']=$reconcile;
    $ports->register($b->fingerprint,fn()=>$composition);expect($ports->accepted($a),'Complete synthetic composition accepted');same($composition['management'],Runtime::management($d,null),'Owner actions use accepted current engine');
    $ports->operation($op);StoredWait::unpaid($op,'pending')->check('Unpaid job cannot permanently hold acquisition');
    $settingWriter=new StaffSettingsWrites($bindings);$bindings->setProcessing($a->server_id,false);
    config(['cache.default'=>'database','cache.limiter'=>'domains-test','session.driver'=>'database','queue.default'=>'database','queue.connections.database.retry_after'=>900]);
    if($b->registrarKey==='namesilo'){
        // Each Orders prerequisite has its own words, on the Off row and in the refusal toast. Staff read the row.
        $priorUser=Illuminate\Support\Facades\Auth::user();Illuminate\Support\Facades\Auth::setUser($staff);
        $ordersStep=static fn()=>array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup($a->fresh(),['label'=>'Active','reason'=>null]),null,'label')['Orders']['cause'];
        $ordersToast=static fn()=>\Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions::refusal(new DomainException('Runtime acceptance and shared workers are required.'),'processing',[],(int)$a->server_id);
        foreach([[['cache.default'=>'array'],'Use a shared cache (database, Redis or Memcached), then try Orders again.'],
            [['cache.limiter'=>'array'],'Use a shared cache (database, Redis or Memcached), then try Orders again.'],
            [['session.driver'=>'array'],'Use shared sessions (database, Redis or Memcached), then try Orders again.'],
            [['queue.default'=>'sync'],'Use a background queue (database or Redis), then start the queue worker.'],
            [['queue.connections.database.retry_after'=>899],'Set the queue retry time to at least 900 seconds, then restart the queue worker.']] as [$unsupported,$words]){
            config($unsupported);same([$words,$words],[$ordersStep(),$ordersToast()],'Orders names its own setup step: '.$words);config(['cache.default'=>'database','cache.limiter'=>'domains-test','session.driver'=>'database','queue.default'=>'database','queue.connections.database.retry_after'=>900]);
        }
        same(['Ready. Turn on Orders.','Orders setup changed. Reopen Orders and try again.'],[$ordersStep(),$ordersToast()],'A ready account says so, and a refusal after setup changed asks to reopen Orders');
        // A runtime that can't be built has its own words. Orders On has no next step, so it builds the runtime once fewer.
        $built=0;$broken=new RuntimePorts;$broken->register($b->fingerprint,static function()use(&$built){$built++;throw new RuntimeException('Synthetic broken composition');});
        app()->instance(RuntimePorts::class,$broken);$runtimeWords='The order runtime is not ready for this account. See Site setup in System checks.';
        same([$runtimeWords,$runtimeWords],[$ordersStep(),$ordersToast()],'Orders names a runtime that cannot be built');
        $built=0;$ordersStep();$offBuilds=$built;
        DB::table('domains_accounts')->where('id',$a->id)->update(['processing_enabled'=>true]);
        $built=0;same(null,$ordersStep(),'Orders On has no next step');same($offBuilds-1,$built,'Orders On skips the setup checks that build the runtime');
        DB::table('domains_accounts')->where('id',$a->id)->update(['processing_enabled'=>false]);app()->instance(RuntimePorts::class,$ports);unset($broken);
        $priorUser?Illuminate\Support\Facades\Auth::setUser($priorUser):Illuminate\Support\Facades\Auth::forgetUser();
    }
    $processingReview=static function()use($staff,$a):Review{$stamp=Review::stamp($a->server_id,null);return new Review($staff->id,$a->server_id,null,'processing',Review::ticket($staff->id,$a->server_id,null,'processing',$stamp),'Reject unsupported runtime settings');};
    foreach([
        ['cache.default'=>'array'],['cache.limiter'=>'array'],['session.driver'=>'array'],['queue.default'=>'sync'],['queue.connections.database.retry_after'=>899],
    ] as $unsupported){
        config($unsupported);$badReview=$processingReview();
        try{$settingWriter->run($badReview,['enabled'=>true,'confirmed'=>true]);expect(false,'Unsupported runtime acceptance must refuse');}
        catch(DomainException $error){same('Runtime acceptance and shared workers are required.',$error->getMessage(),'Unsupported runtime refusal reaches its intended guard');}
        same(false,$a->fresh()->processing_enabled,'Unsupported shared worker setting keeps processing off');
        config(['cache.default'=>'database','cache.limiter'=>'domains-test','session.driver'=>'database','queue.default'=>'database','queue.connections.database.retry_after'=>900]);
    }
    $review=new Review($staff->id,$a->server_id,null,'processing',Review::ticket($staff->id,$a->server_id,null,'processing',Review::stamp($a->server_id,null)),'Review synthetic runtime acceptance');
    $settingWriter->run($review,['enabled'=>true,'confirmed'=>true]);$sameState=new Review($staff->id,$a->server_id,null,'processing',Review::ticket($staff->id,$a->server_id,null,'processing',Review::stamp($a->server_id,null)),'Reject duplicate processing change');
    try{$settingWriter->run($sameState,['enabled'=>true,'confirmed'=>true]);expect(false,'Unchanged processing state must refuse');}
    catch(DomainException $error){same('Processing state unchanged.',$error->getMessage(),'Duplicate processing request reaches the state check');}
    expect($a->fresh()->processing_enabled,'Confirmed accepted activation succeeds');config(['cache.default'=>'array','session.driver'=>'array','queue.default'=>'sync']);
    DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'paid']);App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'succeeded']);
    $bindings->setProcessing($a->server_id,false);if($b->registrarKey==='enom'){app(RuntimeWork::class)->operation($op->id);same(['state'=>'held','safe_code'=>'processing'],$op->fresh()->only(['state','safe_code']),'Paused processing never executes paid queued acquisition');}
    else{checkedWait(StoredWait::paidUnclaimed($op),fn()=>app(RuntimeWork::class)->operation($op->id),fn()=>$writer->calls,'Paused processing never executes paid queued acquisition');}
    same([],$writer->calls,'Paused worker sends no purchase');$bindings->setProcessing($a->server_id,true,static fn()=>null);if($b->registrarKey==='enom'){same('processing',$op->fresh()->safe_code,'Enabled TEST runtime records its orders-off hold');expect($claims->readmitOrdersOff($op->id),'Unattempted orders-off hold returns through locked native funding proof');}
    $claimResult=$claims->claim($op->id);expect($claimResult!==null,'Installed claim available: '.$op->fresh()->state.' / '.$op->fresh()->safe_code);[$claimed,$domain]=$claimResult;$ctx=new RequestContext($b,RequestOrigin::Background,$now->modify('+300 seconds'),new RequestBudget(10),$clock);
    $sealed=$claims->seal($claimed,$preflight->inspect($claimed,$domain,$ctx),$clock->now());expect($sealed!==null,'Installed acquisition seals with real native funding');
    $claims->finish($sealed,new DriverResult($b,$b->registrarKey==='enom'?Disposition::Unknown:Disposition::Accepted,SendState::Sent,$b->registrarKey==='enom'?ResultReason::Unresolved:ResultReason::Acknowledged,new Evidence(registration:new RegistrationEvidence($query,'9001',$b->registrarKey==='enom'?null:$expiry,null,[]))));
    $originalAttempt=$op->fresh()->acquisitionAttempt()?->attempt();
    $bindings->setProcessing($a->server_id,false);app(RuntimeWork::class)->operation($op->id);same('succeeded',$op->fresh()->state,'Paused runtime reconciliation completes original fake order: '.$op->fresh()->state.' / '.$op->fresh()->safe_code);$bindings->setProcessing($a->server_id,true,static fn()=>null);$d->refresh();same($originalAttempt,array_diff_key($op->fresh()->acquisitionAttempt()?->attempt(),['reconciliation'=>true]),'Background completion retains the original reply');same([],$writer->calls,'Background captured recovery never invokes a writer');
    // An account that isn't ready is skipped: its correction work fails no job.
    $notReady=new RuntimePorts;$notReady->register($b->fingerprint,static fn()=>throw new RuntimeException('Synthetic broken composition'));$code=$op->fresh()->safe_code;
    DB::table('domains_operations')->where('id',$op->id)->update(['safe_code'=>'registration_correction_required']);
    checkedAttempt(['registration_correction_required'],fn()=>(new RuntimeWork($clock,$notReady))->operation($op->id),fn()=>[$op->fresh()->safe_code],'Its correction waits for the account');
    DB::table('domains_operations')->where('id',$op->id)->update(['safe_code'=>$code]);
    ReminderSchedules::enroll($a->server_id);$schedule=ReminderSchedules::read($a->server_id);ReminderSchedules::save($staff,$a->server_id,$schedule->revision,true,'60,30,7,1','3','Review installed reminders');
    App\Models\Server::find($a->server_id)->settings()->updateOrCreate(['key'=>'domains_manual_renewals_enabled'],['type'=>'boolean','value'=>true]);$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');
    activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$offerPorts);
    $d->service->product->server->settings()->updateOrCreate(['key'=>'domains_billing_enabled'],['type'=>'boolean','value'=>true]);
    $invoice=app(DomainBilling::class)->invoice($d->id,$i===0?$user:null);$expiryDebts[]=[$d,$invoice];$renew=Operation::where('invoice_id',$invoice->id)->sole();
    $dto=$presenter->service($user,$d->service_id);same('2027-10-11',$dto->renewalDue,'Renewal payment date separate from expiry');same('2027-10-18',$dto->expiry,'Confirmed expiry unchanged');expect(isset($presenter->invoice($user,$invoice->id)[$renew->invoice_item_id]),'Retained renewal line uses invoice binding');
    $invoiceLine=static fn($debt,$itemId)=>$presenter->invoice($user,$debt->id)[$itemId]??throw new RuntimeException('Expected bound invoice line');
    same('2027-10-11',$invoiceLine($invoice,$renew->invoice_item_id)->renewalDue,'Pending current renewal line shows its due date');
    $registrationInvoice=App\Models\Invoice::findOrFail($op->invoice_id);
    same(null,$invoiceLine($registrationInvoice,$op->invoice_item_id)->renewalDue,'Paid registration line hides a later renewal debt');
    foreach(['paid','cancelled']as$status){
        DB::table('invoices')->where('id',$invoice->id)->update(['status'=>$status]);
        same(null,$invoiceLine($invoice,$renew->invoice_item_id)->renewalDue,'Nonpending renewal line hides payment due: '.$status);
    }
    DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'pending']);
    $oldInvoice=$invoice->getRawOriginal();unset($oldInvoice['id']);$oldInvoice['number']=null;
    $oldInvoiceId=DB::table('invoices')->insertGetId($oldInvoice);
    $oldItem=(array)DB::table('invoice_items')->where('id',$renew->invoice_item_id)->sole();unset($oldItem['id']);$oldItem['invoice_id']=$oldInvoiceId;
    $oldItemId=DB::table('invoice_items')->insertGetId($oldItem);
    $oldDebt=$renew->getRawOriginal();unset($oldDebt['id']);$oldDebt['invoice_id']=$oldInvoiceId;$oldDebt['invoice_item_id']=$oldItemId;$oldDebt['operation_key']='retained-other-cycle-'.$i;
    $oldDebtId=DB::table('domains_operations')->insertGetId($oldDebt);
    $old=App\Models\Invoice::findOrFail($oldInvoiceId);
    same(null,$invoiceLine($old,$oldItemId)->renewalDue,'Another pending invoice with the same due date is not the current cycle');
    same('2027-10-11',$invoiceLine($invoice,$renew->invoice_item_id)->renewalDue,'Other retained debt does not hide the current pending line');
    DB::table('domains_operations')->where('id',$oldDebtId)->delete();DB::table('invoice_items')->where('id',$oldItemId)->delete();DB::table('invoices')->where('id',$oldInvoiceId)->delete();
    $clock->instant=new DateTimeImmutable('2027-10-11T12:00:00Z');expect(app(Reminders::class)->remind($d->id),'Installed issued-invoice notice sends');$mail=Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last();$mailPairs[$i][]=str_replace([$d->domain,route('invoices.show',$invoice),url('/domains/'.$d->id)],['example.com','INVOICE_URL','DOMAIN_URL'],$mail->render());
    $clock->instant=new DateTimeImmutable('2027-10-21T12:00:00Z');expect(app(Reminders::class)->remind($d->id),'Installed expired notice sends');$mail=Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last();$mailPairs[$i][]=str_replace([$d->domain,url('/domains/'.$d->id)],['example.com','DOMAIN_URL'],$mail->render());
}
same($mailPairs[0],$mailPairs[1],'Actual installed holder planners produce identical normalized renewal/expired emails');
Queue::fake();$clock->instant=$now;app()->instance(Rdap::class,new Rdap($noExchange)); // The sweep asks the registry about expired domains.
$balances=app(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\RegistrarBalances::class);$balanceOrder=[];
app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\RegistrarBalances::class,new class($balanceOrder) {
    public function __construct(private array &$seen){}
    public function daily($account): void {
        Queue::assertNotPushed(\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class);
        $this->seen[]=(int)$account->server_id;
        if(count($this->seen)===1){throw new RuntimeException('PRIVATE-balance-detail');}
    }
});
try{
    app(RuntimeWork::class)->tick();same(2,count(array_unique($balanceOrder)),'A failed first balance does not block the next account');
    app(RuntimeWork::class)->tick();same(2,count($balanceOrder),'No early repeated balance visit');
    $clock->instant=$now->modify('+61 seconds');app(RuntimeWork::class)->tick();same(4,count($balanceOrder),'Both due accounts get another visit');
}finally{app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\RegistrarBalances::class,$balances);}
// Event-suppressed maintenance has no deleted event; the existing durable cursor detects its orphan.
$orphan=Domain::create(['user_id'=>$user->id,'service_id'=>987654,'domain'=>'sweep-orphan-placeholder.com','sld'=>'sweep-orphan-placeholder','tld'=>'com',
    'server_id'=>$tlds[0]->server_id,'registrar_key'=>'enom','account_fingerprint'=>$tlds[0]->account_fingerprint,'status'=>'registration_pending']);
$clock->instant=$now->modify('+122 seconds');app(RuntimeWork::class)->tick();
expect(DB::table('domains_obligation_alerts')->where('domain_id',$orphan->id)->where('code','native_identity_missing')->whereNull('resolved_at')->exists(),'Durable turn records missed deletion discrepancy');
$clock->instant=$now->modify('+2 hours');$b=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id',$tlds[0]->server_id)->sole());$limiter=app(\Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class);
for($n=0;$n<48;$n++){$token=$limiter->acquire($b,RequestOrigin::Background);$limiter->release($b,RequestOrigin::Background,$token);}
try{$limiter->acquire($b,RequestOrigin::Background);expect(false,'Background headroom enforced');}catch(\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred){}
for($n=0;$n<12;$n++){$token=$limiter->acquire($b,RequestOrigin::Interactive);$limiter->release($b,RequestOrigin::Interactive,$token);}
try{$limiter->acquire($b,RequestOrigin::Interactive);expect(false,'Shared ceiling enforced');}catch(\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred){}
// The existing domain cursor cancels both manual and scheduled debts, even when renewal is Off.
foreach($expiryDebts as [$holding,$debt]){$holding->update(['renewal_policy'=>[...($holding->renewal_policy??[]),'owner_auto_renew'=>false]]);}
// The same sweep closes an early renewal nobody paid. Its billing window here opens after this tick.
[,$earlyDebt]=array_pop($expiryDebts);$earlyRenewal=Operation::where('invoice_id',$earlyDebt->id)->sole();
DB::table('domains_operations')->where('id',$earlyRenewal->id)->update(['policy'=>encrypt(json_encode([...$earlyRenewal->policy,'calendar'=>[...$earlyRenewal->policy['calendar'],'issue'=>'2027-12-01']]),false)]);
$clock->instant=new DateTimeImmutable('2027-10-17T23:58:00Z');app(RuntimeWork::class)->tick();
foreach($expiryDebts as [$holding,$debt]){same('pending',$debt->fresh()->status,'Scheduled cleanup waits until expiry');}
same(['cancelled','Early renewal not paid'],[$earlyDebt->fresh()->status,$earlyRenewal->fresh()->policy['unpaid_retirement']['reason']??null],'Scheduled work closes the early renewal');
$clock->instant=new DateTimeImmutable('2027-10-18T00:00:00Z');$expiryVisits=[];
Domain::retrieved(static function($d)use(&$expiryVisits,$clock){if(is_array($expiryVisits)&&in_array('expireUnpaid',array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,40),'function'),true)&&!isset($expiryVisits[$d->id])){
    if(!$expiryVisits){$clock->instant=$clock->now()->modify('+781 seconds');}$expiryVisits[$d->id]=true;
}});
app(RuntimeWork::class)->tick();same([$expiryDebts[0][0]->id],array_keys($expiryVisits),'The current money row finishes, but the next domain cannot enter after the budget');$expiryVisits=null;
foreach($expiryDebts as [$holding,$debt]){
    same('cancelled',$debt->fresh()->status,'Existing scheduled work cancels expired renewal debt');
    $retired=Operation::where('invoice_id',$debt->id)->sole();same('renewal_cancelled_unpaid',$retired->safe_code,'Scheduled work retains terminal proof');
    same('Domain expired',$retired->policy['unpaid_retirement']['reason'],'Scheduled cancellation is audited');
}
$closed=serialize(array_map(fn($pair)=>[$pair[1]->fresh()->getRawOriginal(),Operation::where('invoice_id',$pair[1]->id)->sole()->getRawOriginal()],$expiryDebts));
$clock->instant=$clock->now()->modify('+122 seconds');app(RuntimeWork::class)->tick();
same($closed,serialize(array_map(fn($pair)=>[$pair[1]->fresh()->getRawOriginal(),Operation::where('invoice_id',$pair[1]->id)->sole()->getRawOriginal()],$expiryDebts)),'Repeated scheduled cancel is a no-op');
// Independent producer successors survive cache loss; a slow holding leaves too little time for feed,
// and a slow feed leaves too little time for another balance exchange.
for($i=0;$i<7;$i++){fixtureAccount((int)App\Models\Server::max('id')+1,'enom','fair-scan-'.$i);}
$events=[];$probePorts=new RuntimePorts;$probePorts->registerInitialManagedRecordObservations(static function($kind='holding')use(&$events,$clock):void {
    $events[]=$kind;$clock->instant=$clock->now()->modify($kind==='holding'?'+531 seconds':'+756 seconds');
});
app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\RegistrarBalances::class,new class($events) {
    public function __construct(private array &$events){}
    public function daily($a):void{$this->events[]=(int)$a->server_id;}
});
$runtime=new RuntimeWork($clock,$probePorts);$all=[];
try{
    for($i=0;$i<9;$i++){$events=[];Illuminate\Support\Facades\Cache::flush();$clock->instant=$clock->now()->modify('+61 seconds');$runtime->tick();
        foreach(['holding','offer'] as $kind){if(($at=array_search($kind,$events,true))!==false){same([],array_slice($events,$at+1),'No registrar producer starts below its reserved headroom');}}
        $all=[...$all,...$events];
    }
    expect(in_array('holding',$all,true)&&in_array('offer',$all,true)&&count(array_unique(array_filter($all,'is_int')))===9,'Interrupted turns reach both slow producers and all nine actual accounts');
}finally{app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\RegistrarBalances::class,$balances);}
echo "Installed activation, original-order reconciliation, paired renewal/expired notices and durable worker rotation passed.\n";$nativeSuccessful=true;
