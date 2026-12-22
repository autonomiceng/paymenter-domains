<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
$fixtureReadyRegistration = true;
require __DIR__.'/Support/registration-fixture.php';require __DIR__.'/Support/WireLimit.php';
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\ProfileAttempt;
PHPUnit\TextUI\Configuration\Registry::init((new PHPUnit\TextUI\CliArguments\Builder)->fromParameters([]),PHPUnit\TextUI\XmlConfiguration\DefaultConfiguration::create());
$binding=$bindingFor(0);$op=$new(placeholderComFixtureName('capacity-registration-placeholder.com'));$calls=0;$purchases=[];
$makeEngine($binding,function($origin,$command,$parameters)use(&$calls,&$purchases){$calls++;if($command==='Purchase'){$purchases[]=$parameters['SLD'].'.'.$parameters['TLD'];}$data=match($command){'Purchase'=>'<OrderID>1234</OrderID><ExpirationDate>2027-10-18</ExpirationDate>','GetDNS'=>'<dns>ns1.provider.example</dns><dns>ns2.provider.example</dns>',default=>''};return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done><RRPCode>200</RRPCode>'.$data.'</interface-response>';});
app()->instance(Runtime::class,new Runtime);$limit=new WireLimit(0);app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,$limit);
$result=$runRegistration($op);same(0,$calls,'Capacity refusal has zero registration exchanges');same('queued',$result->state,'Local capacity defers acquisition');same('absent',($result->acquisitionAttempt()?->attempt() ?? [])['seal'],'Capacity refusal precedes financial seal');expect($result->acquisitionAttempt()?->sealFunding() === null,'No sealed funding');$claim=($result->acquisitionAttempt()?->attempt() ?? [])['claim_key'];
$limit->allowed=100;Illuminate\Support\Facades\Cache::flush();$clock->instant=$clock->now()->modify('+30 seconds');$result=$runRegistration($result);same('pending',$result->state,'Acquisition recovers after capacity returns');same($claim,($result->acquisitionAttempt()?->attempt() ?? [])['claim_key'],'Recovery retains immutable claim');expect($calls>0,'Recovered acquisition exchanges');
same([], ($result->acquisitionAttempt()?->attempt() ?? [])['corrections'], 'Matching recovered nameservers need no correction');
$registry=new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$registry->register('enom',['token'],$verifier,function($b)use($clock){$result=\Paymenter\Extensions\Servers\Domains\Models\Operation::where('account_fingerprint',$b->fingerprint)->where('state','pending')->orderBy('id')->firstOrFail();
    $expiry=new \Paymenter\Extensions\Servers\Domains\Data\DateEvidence('2027-10-18',\Paymenter\Extensions\Servers\Domains\Data\ExpiryPrecision::Date,'synthetic');
    $facts=new \Paymenter\Extensions\Servers\Domains\Data\Evidence(domain:new \Paymenter\Extensions\Servers\Domains\Data\DomainSnapshot($b,$result->domain->domain,true,$expiry,false,false,true,'456',true),candidates:[new \Paymenter\Extensions\Servers\Domains\Data\OrderEvidence($b,\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims::query($result,$result->domain),new \Paymenter\Extensions\Servers\Domains\Data\Money('6.00','USD'),'1234',new \Paymenter\Extensions\Servers\Domains\Data\DateEvidence($clock->now()->format(DATE_ATOM),\Paymenter\Extensions\Servers\Domains\Data\ExpiryPrecision::Instant,'synthetic','UTC'),$expiry)]);
    return new \Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar($b,new \Paymenter\Extensions\Servers\Domains\Data\Capabilities($b,[]),new \Paymenter\Extensions\Servers\Domains\Data\DriverResult($b,\Paymenter\Extensions\Servers\Domains\Data\Disposition::Accepted,\Paymenter\Extensions\Servers\Domains\Data\SendState::Sent,\Paymenter\Extensions\Servers\Domains\Data\ResultReason::Acknowledged,$facts));
});
$reconcile=new \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation($claims,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($registry),$clock);same('succeeded',$reconcile->run($result->id)->state,'Recovered purchase reconciles to real native billing anchor');
$headroom=$new(placeholderComFixtureName('capacity-headroom-placeholder.com'));$before=$calls;$released=$limit->released;$limit->onAcquire=function()use($clock){$clock->instant=$clock->now()->modify('+6 seconds');};Illuminate\Support\Facades\Cache::flush();$headroom=$runRegistration($headroom);$limit->onAcquire=null;
same('queued',$headroom->state,'Slow reservation defers before sealing');same('absent',($headroom->acquisitionAttempt()?->attempt() ?? [])['seal'],'Headroom checked under seal locks');same($before,$calls,'Expired headroom sends nothing');same($released+1,$limit->released,'Unused reservation released');
$late=$new(placeholderComFixtureName('capacity-late-placeholder.com'));$limit->allowed=0;Illuminate\Support\Facades\Cache::flush();$late=$runRegistration($late);$before=$calls;$clock->instant=$clock->now()->modify('+6 minutes');$limit->allowed=100;Illuminate\Support\Facades\Cache::flush();$late=$runRegistration($late);same('held',$late->state,'Expired original window refuses retry');same($before,$calls,'Expired retry has zero exchanges');
\Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof::requireUnsent($late,$late->domain);
$held=$new(placeholderComFixtureName('capacity-exhausted-placeholder.com'));$limit->allowed=0;$before=$calls;
for($i=0;$i<6;$i++){Illuminate\Support\Facades\Cache::flush();$held=$runRegistration($held);}
same('held',$held->state,'Repeated local refusal reaches bounded hold');same($before,$calls,'Exhaustion sends nothing');same(6,count(($held->acquisitionAttempt()?->attempt() ?? [])['capacity_deferrals']),'Bounded refusal evidence');
$staff=commerceUser();$role=App\Models\Role::create(['name'=>'Capacity refund','permissions'=>['admin.domains.manage','admin.invoices.update']]);$staff->update(['role_id'=>$role->id]);
$refund=(new \Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock))->refundHeld($staff,$held->id,'capacity_exhausted');same($held->amount,$refund['amount'],'Exhausted unsent acquisition refunded');
// Our own rate guard needs no person: once its delay passes the request queues itself, on its original claim.
\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$freshBindings);app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);$wait=$new(placeholderComFixtureName('capacity-returns-placeholder.com'));$limit->allowed=0;
for($i=0;$i<6;$i++){Illuminate\Support\Facades\Cache::flush();$wait=$runRegistration($wait);}
same(['held','write_rate_limited'],[$wait->state,$wait->safe_code],'Exhausted guard holds');$claim=($wait->acquisitionAttempt()?->attempt() ?? [])['claim_key'];
expect(\Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::pending($wait),'An exhausted guard keeps a timed retry');
$clock->instant=$clock->now()->modify('+31 minutes');$limit->allowed=100;Illuminate\Support\Facades\Cache::flush();
expect($claims->readmitBalance($wait->id),'The delay passing admits it');
same(['queued',null,$claim],[$wait->fresh()->state,$wait->fresh()->safe_code,($wait->fresh()->acquisitionAttempt()?->attempt() ?? [])['claim_key']],'Back in the queue on its original claim');
// A paid native invoice enqueues both registrations; shared write-slot contention must defer.
$cart=commerceCart($user);foreach(['batch-capacity-one-placeholder.com','batch-capacity-two-placeholder.com'] as $name){commerceAdd($cart,$product,$name);}commerceCheckout($user,$cart)->assertHasNoErrors();
$batch=\Paymenter\Extensions\Servers\Domains\Models\Operation::whereHas('domain',fn($q)=>$q->whereIn('domain',['batch-capacity-one-placeholder.com','batch-capacity-two-placeholder.com']))->orderBy('id')->get();same(2,$batch->count(),'Two paid acquisitions issued');same($batch[0]->invoice_id,$batch[1]->invoice_id,'One native invoice');
Illuminate\Support\Facades\DB::table('invoices')->where('id',$batch[0]->invoice_id)->update(['status'=>'paid']);App\Models\InvoiceTransaction::create(['invoice_id'=>$batch[0]->invoice_id,'amount'=>$batch->sum('amount'),'fee'=>'0.00','status'=>'succeeded']);
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();Illuminate\Support\Facades\Queue::fake();(new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock,new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts))->invoice($batch[0]->invoice_id);Illuminate\Support\Facades\Queue::assertPushed(\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,2);
$limit->allowed=100;$limit->calls=0;Illuminate\Support\Facades\Cache::flush();Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());$before=count($purchases);
$first=$runRegistration($batch[0]);same('pending',$first->state,'First native invoice acquisition accepted');$second=checkedWait(StoredWait::paidUnclaimed($batch[1]),fn()=>$runRegistration($batch[1]),function()use(&$purchases){return count($purchases);},'Shared slot refusal leaves funded acquisition retryable');same($before+1,count($purchases),'Second purchase waits for slot');
same('succeeded',$reconcile->run($first->id)->state,'First purchase settles before more account spending');$clock->instant=$clock->now()->modify('+61 seconds');Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
$ports=new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;$authority=new \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority($freshBindings,$clock,offers: $GLOBALS['caps']??null);$renewAccept=new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance($binding,true,true,25);$features=new WriteFeatures(true,true,true,true);
$renewal=new \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalExecution($freshBindings,$authority,new \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAdmission($authority,$freshBindings,$renewAccept,$clock),$renewAccept,$features,$clock);
$builds=0;$acceptedBuilds=null;
$ports->register($binding->fingerprint,function($requested)use($binding,$freshBindings,$clock,$features,$acceptance,$renewAccept,$protocol,$profiles,$reconcile,&$builds,&$acceptedBuilds){
    $binding->requireMatch($requested);
    $builds++;
    if($acceptedBuilds!==null&&$builds>$acceptedBuilds){throw new DomainException('Synthetic runtime withdrawal');}
    $composition=\Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimeComposition::make($binding,$freshBindings,$clock,$features,$acceptance,$renewAccept,
        new \Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck(new \Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap(static fn()=>throw new LogicException('Unused transfer lookup'))),
        $protocol,new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Transfer($binding,static fn()=>throw new LogicException('Unused transfer exchange')),
        static fn()=>throw new LogicException('Unused renewal exchange'),new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($binding,static fn()=>throw new LogicException('Unused management exchange')),true,$profiles);
    $composition['reconciliation']=$reconcile;return $composition;
});
(new Illuminate\Bus\UniqueLock(Illuminate\Support\Facades\Cache::store()))->release(new \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($second->id));app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch::class)->enqueue($second->id);Illuminate\Support\Facades\Queue::assertPushed(\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,3);
$worker=new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock,$ports);
$worker->operation($second->id);$second->refresh();same('pending',$second->state,'Second invoice acquisition proceeds through native worker after one minute');same(1,$builds,'Ordinary delivery constructs one runtime');same(['batch-capacity-one-placeholder.com','batch-capacity-two-placeholder.com'],array_slice($purchases,-2),'Exactly one purchase per native line');same('succeeded',$reconcile->run($second->id)->state,'Second native line reconciles');

$recovering=$new(placeholderComFixtureName('worker-recovery-placeholder.com'));
$registration->query=\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims::query($recovering,$recovering->domain);
expect($claims->claim($recovering->id)!==null,'Paid registration has an interrupted pre-seal claim');
$clock->instant=$clock->now()->modify('+361 seconds');
Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
$before=$purchases;
$builds=0;$acceptedBuilds=0;
$worker->operation($recovering->id);
same([1,'held','write_disabled',$before],[$builds,$recovering->fresh()->state,$recovering->fresh()->safe_code,$purchases],
    'Closed recovery probe holds the expired claim without executing');
$builds=0;$acceptedBuilds=1;
$worker->operation($recovering->id);
same([2,'held','write_disabled',$before],[$builds,$recovering->fresh()->state,$recovering->fresh()->safe_code,$purchases],
    'Held recovery checks acceptance again before execution and sends nothing after withdrawal');
$builds=0;$acceptedBuilds=null;Illuminate\Support\Facades\Cache::flush();
$worker->operation($recovering->id);
same([2,'pending',[...$before,$recovering->domain->domain]],[$builds,$recovering->fresh()->state,$purchases],
    'Readmitted recovery probes and constructs once for execution, sending one purchase');
$policy=\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->sole();activeFixtureSeller($fixturePorts,'com',$policy->revision,$tlds[1]->server_id,true,true);
$cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[1],'register'),'capacity-profile-placeholder.com');commerceCheckout($user,$cart);$profile=\Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain','capacity-profile-placeholder.com')->sole()->operations()->sole();
Illuminate\Support\Facades\DB::table('invoices')->where('id',$profile->invoice_id)->update(['status'=>'paid']);App\Models\InvoiceTransaction::create(['invoice_id'=>$profile->invoice_id,'amount'=>$profile->amount,'fee'=>'0.00','status'=>'succeeded']);
$profileCalls=[];$createdContact=[];$note=null;$blockMoney=false;
$makeEngine($bindingFor(1),function($origin,$command,$params)use(&$profileCalls,&$createdContact,&$note,&$blockMoney,$profile){
    $reply=match($command){
        'contactAdd'=>['code'=>300,'contact_id'=>'101'],
        'contactList'=>['code'=>300,'contact'=>$createdContact+['contact_id'=>'101','default_profile'=>'0']],
        'registerDomain'=>['code'=>300,'domain'=>$params['domain'],'order_amount'=>'6.00'],
        'getDomainInfo'=>['code'=>280],
    };
    if($command==='contactList'&&$blockMoney){
        $blockMoney=false;$note=App\Models\Invoice::findOrFail($profile->invoice_id)->adjustmentNotes()->create(['type'=>'debit','amount'=>'1.00','status'=>'active','description'=>'Additional charge']);
    }
    if($command==='contactAdd'){
        $fields=['first_name','last_name','company','address','address2','city','state','zip','country','email','phone'];
        $createdContact=array_combine($fields,array_values($params));
    }
    if($command!=='getDomainInfo'){$profileCalls[]=$command==='contactList'?[$command,$params]:[$command];}
    return json_encode(['request'=>['operation'=>$command],'reply'=>$reply],JSON_THROW_ON_ERROR);
});
$limit->calls=0;$limit->allowed=1;
$profile=$runRegistration($profile);
same(2,$limit->calls,'One contact creation consumes capacity and its readback is refused');
same('held',$profile->state,'Created contact awaiting readback holds');
same([['contactAdd']],$profileCalls,'Readback capacity refusal follows one contact creation');
$limit->allowed=100;Illuminate\Support\Facades\Cache::flush();$blockMoney=true;
$clock->instant=$clock->now()->modify('+15 minutes');
expect(\Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactStepRetries::readmit($profile->id,$clock),'The scheduled check admits the saved profile');
$profile->refresh();
$profile=$runRegistration($profile);
same(['held','invoice_unpaid',[['contactAdd'],['contactList',['contact_id'=>'101']]]],[$profile->state,$profile->safe_code,$profileCalls],
    'NameSilo readback money refusal retains the created contact and holds payment');
$note->update(['status'=>'voided']);Illuminate\Support\Facades\Cache::flush();
$profile=$runRegistration($profile);
same('verified',ProfileAttempt::load($profile->id)->state(),'Recovery verifies the saved contact');
same([['contactAdd'],['contactList',['contact_id'=>'101']],['contactList',['contact_id'=>'101']],['registerDomain']],$profileCalls,'Recovery reads the saved ID before the one purchase');
// A sent contact read that fails is a failed registrar check: the balance retry reads the saved ID again before the one purchase.
$cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[1],'register'),'contact-read-retry-placeholder.com');
checkedAttempt([1],fn()=>commerceCheckout($user,$cart),fn()=>[\Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain','contact-read-retry-placeholder.com')->sole()->operations()->count()],'Checkout issues the one registration');$retry=\Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain','contact-read-retry-placeholder.com')->sole()->operations()->sole();
Illuminate\Support\Facades\DB::table('invoices')->where('id',$retry->invoice_id)->update(['status'=>'paid']);App\Models\InvoiceTransaction::create(['invoice_id'=>$retry->invoice_id,'amount'=>$retry->amount,'fee'=>'0.00','status'=>'succeeded']);
$retryCalls=[];$retryContact=[];$lostReads=1;
$makeEngine($bindingFor(1),function($origin,$command,$params)use(&$retryCalls,&$retryContact,&$lostReads){
    if($command!=='getDomainInfo'){$retryCalls[]=$command;}
    if($command==='contactList'&&$lostReads-->0){throw new RuntimeException('Synthetic lost contact read reply');}
    if($command==='contactAdd'){$retryContact=array_combine(['first_name','last_name','company','address','address2','city','state','zip','country','email','phone'],array_values($params));}
    $reply=match($command){'contactAdd'=>['code'=>300,'contact_id'=>'102'],'contactList'=>['code'=>300,'contact'=>$retryContact+['contact_id'=>'102','default_profile'=>'0']],
        'registerDomain'=>['code'=>300,'domain'=>$params['domain'],'order_amount'=>'6.00'],'getDomainInfo'=>['code'=>280]};
    return json_encode(['request'=>['operation'=>$command],'reply'=>$reply],JSON_THROW_ON_ERROR);
});
Illuminate\Support\Facades\Cache::flush();$retry=$runRegistration($retry);
same(['held','registrar_read_failed',['step'=>'contact','cause'=>'no_reply'],1,'created'],[$retry->state,$retry->safe_code,$retry->policy['read_failure']??null,$retry->policy['read_retries']??null,ProfileAttempt::load($retry->id)->state()],
    'A lost contact read reply holds as a failed registrar check and keeps the saved contact');
expect(\Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::pending($retry->fresh()),'The failed contact read waits on the balance retry schedule');
$clock->instant=$clock->now()->modify('+901 seconds');Illuminate\Support\Facades\Cache::flush();
expect($claims->readmitBalance($retry->id),'The scheduled retry readmits the order');
$retry=$runRegistration($retry->fresh());
same(['verified',['contactAdd','contactList','contactList','registerDomain']],[ProfileAttempt::load($retry->id)->state(),$retryCalls],
    'The retry reads the saved contact ID again, never creates another, and sends the one purchase');
echo "Installed physical registration capacity refusal and recovery passed.\n";$nativeSuccessful=true;
