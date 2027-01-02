<?php
// NameSilo ordinary no-ID renewals and repeated final margin; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Data\{
    DateEvidence, DomainSnapshot, Evidence, ExpiryPrecision, Money, OrderEvidence,
};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{ReconciliationEvidence, RegistrarCheck};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{HistoryAcceptances, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt, RenewalAuthority, RenewalRetries};

require __DIR__.'/Support/namesilo-renewal-fixture.php';
// Management for the holding's automatic corrections, over a registrar whose auto-renew starts on.
$autoRenew='Yes';$managementCalls=[];$locked='Yes';
$managementDriver=new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Management($binding,static function($origin,$command,$params,$timeout)use(&$autoRenew,&$managementCalls,&$locked):string{
    same(0,Illuminate\Support\Facades\DB::transactionLevel(),'Correction wire outside locks');$managementCalls[]=$command;
    if($command==='removeAutoRenewal'){$autoRenew='No';}
    $reply=match($command){
        'getDomainInfo'=>['created'=>'2026-10-18','expires'=>'2028-10-18','status'=>'Active','locked'=>$locked,'private'=>'Yes','auto_renew'=>$autoRenew,
            'nameservers'=>[['nameserver'=>'ns1.example.com'],['nameserver'=>'ns2.example.com']],'contact_ids'=>[]],
        'removeAutoRenewal'=>[],
        'domainUnlock'=>throw new RuntimeException('Lost unlock reply'),
        default=>throw new LogicException('Unexpected correction exchange'),
    };
    return json_encode(['request'=>['operation'=>$command],'reply'=>['code'=>300,'detail'=>'synthetic']+$reply]);
});
$managementEngine=new Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement($renewBindings,$clock,new WriteFeatures(management:true),true);
$produceCorrection=static fn()=>\Paymenter\Extensions\Servers\Domains\Management\Changes\CorrectionWork::produce($holding->fresh(),$managementEngine,$managementDriver);
// The registration's own auto-renew correction, from its purchase evidence, ran before the first renewal.
$registrationCorrection=$produceCorrection();
same(['auto_renew_off',$result->operation_key],[$registrationCorrection?->action,$registrationCorrection?->policy['management']['correction']??null],'The registration schedules its own auto-renew correction');
same('succeeded',$managementEngine->run($registrationCorrection->id,$managementDriver,Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background)->state,'The registration correction completes before the renewal');
same(null,$produceCorrection(),'No correction is due before the renewal');
// A new second starts inside the seal's save: after Eloquent dates the model, before it dates the UPDATE.
$sealAcrossSecond=static function(Closure $send): Operation {
    $dates=new class(Illuminate\Support\Facades\Date::now()->startOfSecond()) extends Carbon\Factory {
        public ?int $left=null;public bool $crossed=false;
        public function __construct(private Illuminate\Support\Carbon $at){parent::__construct();}
        public function now($timezone=null): Illuminate\Support\Carbon
        {
            if($this->left!==null&&$this->left--===0){$this->at=$this->at->copy()->addSecond();$this->crossed=true;}
            return $this->at->copy();
        }
    };
    Operation::updating(static function(Operation $op)use($dates):void {if(!$dates->crossed&&$op->isDirty('state')&&$op->state==='pending'){$dates->left=1;}});
    Illuminate\Support\Facades\Date::useFactory($dates);
    try{$sent=$send();}finally{Illuminate\Support\Facades\Date::useDefault();}
    expect($dates->crossed,'The seal crossed a second');
    return $sent;
};
for ($cycle=0;$cycle<2;$cycle++) {
    $year = 2027+$cycle;
    $renewal = $paidRenewal($year);
    // A lost reply and a connection that failed before sending both leave the renewal queued for its next read.
    if($cycle===0){ foreach([1,2,3,4] as $nth){ foreach([RuntimeException::class,Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\ReadNotSent::class] as $failure){
        $remaining=$nth; $failRead=static function($command)use(&$failRead,&$remaining,$wire,$failure){ if(--$remaining===0){ throw new $failure('Synthetic transport outage'); } $wire->during=$failRead; };
        $wire->during=$failRead; same('queued',$engine->run($renewal->id,$writer)->state,'Required NameSilo read'.$nth.' outage stays retryable: '.$failure);
        same(0,$writes,'No write during required subread outage'); $wire->during=null; Cache::flush();
    } } $wire->commands=[];
        $wait=static fn(string $at)=>RenewalRetries::readWait($renewal->fresh(),$holding->fresh(),new DateTimeImmutable($at))['eligible_at']??null;
        same(['2027-10-17T00:00:00+00:00',null],[$wait('2027-10-16T23:50:00Z'),$wait('2027-10-17T00:00:00Z')],'Unread tries end at the NameSilo safety margin'); }
    if($cycle===0){
        require_once __DIR__.'/Support/staff-panel.php';
        $staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.release','admin.domains.operations.refund','admin.invoices.update']);
        Illuminate\Support\Facades\Auth::login($staff);$wire->auto='Yes';Cache::flush();
        same('held',$engine->run($renewal->id,$writer)->state,'NameSilo auto-renew refusal is held before dispatch');
        same('provider_auto_renew_unconfirmed',$renewal->fresh()->safe_code,'NameSilo included admission code');
        same(null,renewalAttempt($renewal),'NameSilo refusal has no attempt');same(0,$writes,'No premature NameSilo send');
        $heldReads=$wire->calls;$heldFinance=nativeFinancialSnapshot($renewal);$heldBytes=$renewal->fresh()->getRawOriginal();
        same('held',$engine->run($renewal->id,$writer)->state,'Held renewal is not retried automatically');
        same([$heldReads,0],[$wire->calls,$writes],'Held renewal sends neither another read nor a paid request');
        same($heldBytes,$renewal->fresh()->getRawOriginal(),'Held renewal replay preserves operation bytes');
        same($heldFinance,nativeFinancialSnapshot($renewal),'Held renewal replay preserves native finance and holding state');
        app()->instance(Clock::class,$clock);
        expect(app(Clock::class)===$clock,'Release offer and writer share the existing fixture clock');
        $notice=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestNotice::for($renewal->fresh());
        same('release',$notice['action']??null,'Unsent notice names release rather than completion reads');
        $fresh=$renewal->fresh();$ticket=Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::ticket($staff->id,$holding->id,$fresh->id,'release',Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::stamp($fresh,$holding->fresh()),$clock);
        (new Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations($clock))->run($staff,$holding->id,$fresh->id,'release',$ticket,'Corrected provider auto-renew and reviewed unsent renewal');
        same('queued',$renewal->fresh()->state,'NameSilo staff release queues original paid renewal');same(null,$renewal->fresh()->safe_code,'NameSilo refusal cleared');
        expect(!isset(\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::for($renewal->fresh())['auto_renew']),'Queued virgin renewal has no sent-attempt recovery instruction');
        expect(!isset($renewal->fresh()->policy['renewal_execution']),'Released renewal has no stale hold alert or credit-candidate flag');
        same(0,$writes,'NameSilo release grants no dispatch');$wire->auto='No';$wire->commands=[];Cache::flush();Illuminate\Support\Facades\Auth::login($user);
    }
    if($cycle===0){require __DIR__.'/Support/namesilo-account-guard-renewal.php';}
    if($cycle===1){
        // The registrar refused our balance: the renewal waits for staff, never for the automatic retry, and Release sends it once more.
        require __DIR__.'/Support/registration-refusal-reply.php';require_once __DIR__.'/Support/fixture-checkpoint.php';
        $refusal=$codeReply('renewDomain',119);$paid=$writes;$engine->run($renewal->id,$writer);$clock->instant=$clock->now()->modify('+16 minutes');
        $held=RenewalRetries::recover($renewal->id,$clock);$engine->run($renewal->id,$writer);
        same(['held','registrar_refused_funds',1],[$held->state,$held->safe_code,$writes-$paid],'A refused renewal is not sent again by itself');
        $restore=nativeFixtureCheckpoint();same(['rejected',Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($held->amount)],$cancelAndRefund($staff,$held,$clock),'Cancel and refund returns the payment once');$restore();
        same([true,false],$releaseTwice($staff,$held,$clock),'The second press changes nothing');same(1,$writes-$paid,'Release itself sends nothing');
        $refusal=null;$wire->commands=[];Cache::flush();Illuminate\Support\Facades\Auth::login($user);
    }
    $sentRenewal=$cycle===0?withNameSiloGuardLimiter(4,static function($limiter)use($binding,$engine,$writer,$renewal,&$writes,$clock,$wire) {
        Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
        $paid=$writes;
        $deferred=$engine->run($renewal->id,$writer);
        same(5,$limiter->calls,'Four admission reads precede the limited first refresh read');
        same('queued',$deferred->state,'Renewal refresh limiter refusal remains retryable');
        same('renewal_rate_limited',$deferred->safe_code,'NameSilo refresh preserves the local request-limit reason');
        same(4,count($wire->commands),'Limited fifth read makes no provider exchange after the four admission reads');
        expect(Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts::current((int)$deferred->id,Paymenter\Extensions\Servers\Domains\Operations\Authority\StepKey::renew())===null,'Renewal limiter refusal removes admission');
        same(null,renewalAttempt($deferred),'Renewal limiter refusal creates no dispatch seal');
        same($paid,$writes,'Renewal limiter refusal sends no paid request');
        $limiter->remaining=100;$clock->instant=$clock->now()->modify('+26 seconds');$wire->commands=[];
        Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
        return $engine->run($renewal->id,$writer);
    }):$sealAcrossSecond(static fn()=>$engine->run($renewal->id,$writer));
    same('pending',$sentRenewal->state,'No-ID renewal acknowledged after all required reads recover without staff release');
    same(8,count($wire->commands),'Full status, margin, flags and balance repeated before send');
    same($year.'-10-18',$holding->fresh()->provider_expires_at->format('Y-m-d'),'Acknowledgement is not expiry');
    // Without accepted renewal history: a Live deployment with no saved setting.
    if($cycle===0){
        $environment=config('domains.namesilo_account.environment');
        config(['domains.namesilo_account.environment'=>'live']);
        $calls=$wire->calls;$unreadable=$completion->run($renewal->id);same([$calls,null],[$wire->calls,\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates::handler($unreadable,$clock->now(),true,true)],'No history means no wire or automatic wake');
        // The local check cannot supply a registrar read time, even after the waiting period.
        $previous=$clock->instant;
        $clock->instant=$previous->modify('+25 hours');
        $notice=RegistrarCheck::step($unreadable);
        same(['enom_answer',null],[$notice['primary']??null,$notice['last_check']??null],'A local check does not count as a registrar read');
        $clock->instant=$previous;
        same(null,\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers::statusAction($unreadable),'An acknowledgement without order history offers no Check status');
        // Before an answer opens, the request still shows that the registrar accepted the renewal.
        staffPanel();Livewire\Livewire::actingAs(staffUser(['admin.domains.view','admin.domains.manage']))->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$unreadable->id])
            ->assertSee('Registrar reply')->assertSee('Acknowledged');
        config(['domains.namesilo_account.environment'=>$environment]);
    }
    $observeCompletedRenewal($year,(string)(902+$cycle));
    if($cycle===0){
        HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',900,86400,'namesilo_renewal_v1'));
        $ready=RenewalAttempt::of($renewal->fresh())->windowEnd()->getTimestamp()+900;
        same('renewal_completion',\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates::handler($renewal->fresh(),$clock->now(),true,true),'New history makes the attempt due');
        same('recheck',\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers::statusAction($renewal->fresh()),'Accepted history keeps Check status');$before=RegistrarCheck::status($renewal->fresh());
        $calls=$wire->calls;$early=$completion->run($renewal->id);
        $saved=$early->policy['status_check'];$after=RegistrarCheck::status($early);
        same([false,'deferred','scheduled',false],[
            ($before['outcome']??null)==='awaiting_answer',$saved['outcome'],$saved['reason'],($after['outcome']??null)==='awaiting_answer',
        ],'Accepted history lag defers renewal and neither status read asks for a registrar answer');
        expect($saved['next_at'] >= $ready,'Renewal next read is scheduled after the accepted history lag');
        same(null,\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates::handler($early,$clock->now(),true,true),'Read is not due before saved history delay');
        same([$calls,0],[$wire->calls,$early->policy['renewal_polls']??0],'History lag consumes neither a provider read nor a poll');
        $clock->instant=$clock->now()->setTimestamp($saved['next_at']);
        // The unanswered unlock must not block the renewal's own auto-renew correction or its settlement.
        Cache::flush();
        $unlock=$managementEngine->request($user,$holding->id,'lock',['locked'=>false],hash('sha256','unlock'),$managementDriver);
        same('uncertain',$managementEngine->run($unlock->id,$managementDriver)->state,'The unlock lost its reply');
        require __DIR__.'/Support/namesilo-renewal-readback.php';
    }
    if($cycle===1){
        // The OTE renewal was dated three seconds after the send window. Require exact registrar evidence.
        HistoryAcceptances::save(new HistoryAcceptance($binding,'UTC',120,86400,'namesilo_renewal_v1'));
        $window=RenewalAttempt::of($renewal->fresh())->windowEnd();$end=$window->setTimezone(new DateTimeZone('UTC'));$clock->instant=$end->modify('+121 seconds');
        $attempt=ReconciliationEvidence::attempt($renewal->fresh(),$holding->fresh(),$binding);
        $listed=static fn(string $after,string $total='8.95',string $expiry='2029-10-18',bool $auto=false)=>ReconciliationEvidence::completion($attempt,new Evidence(
            new DomainSnapshot($binding,$attempt->query->name,true,new DateEvidence($expiry,ExpiryPrecision::Date,'namesilo_domain'),$auto),
            candidates:[new OrderEvidence($binding,$attempt->query,new Money($total,'USD'),'903',new DateEvidence($end->modify($after)->format(DATE_ATOM),ExpiryPrecision::Instant,'accepted_order_history','UTC'))],
            historyComplete:true),$clock->now());
        expect($listed('+3 seconds')!==null,'A late listed renewal with exact facts is proof');
        foreach(['cost'=>$listed('+3 seconds','9.00'),'term'=>$listed('+3 seconds',expiry:'2030-10-18'),'auto_renew'=>$listed('+3 seconds',auto:true),'too_late'=>$listed('+121 seconds')] as $case=>$proof){
            same(null,$proof,'A late listed renewal without exact facts stays for staff: '.$case);
        }
        $wire->historyDate=$end->modify('+3 seconds')->format('Y-m-d H:i:s');
    }
    $completed=$completeRenewal($renewal);
    if($cycle===0){
        same('uncertain',$unlock->fresh()->state,'The renewal leaves the unanswered change alone');
        $locked='No';$clock->instant=$clock->now()->modify('+16 minutes');
        same('succeeded',$managementEngine->reconcile($unlock->id,$managementDriver)->state,'A later read confirms the unlock');
    }
    same(null,$produceCorrection(),'A renewal with matching privacy needs no correction');
    if($cycle===1){
        same([$end->modify('+3 seconds')->format(DATE_ATOM),$window->format(DATE_ATOM),'903'],[RenewalAttempt::of($completed)->readProof()['processed_at']??null,
            RenewalAttempt::of($completed)->readProof()['window_end']??null,$completed->provider_order_id],'The provider time and the original window are kept');
        HistoryAcceptances::save(new HistoryAcceptance($binding,'UTC',1,86400,'namesilo_renewal_v1'));
        expect(RenewalAuthority::completed($completed,$holding->fresh(),$binding),'Shortening the history lag does not invalidate a settled renewal');
    }
}
same(3,$writes,'Repeated cycles send once each, and the refused one once more');
$clock->instant=new DateTimeImmutable('2029-09-27T12:00:00Z'); $observeRenewal(); $bill=$billing->invoice($holding->id,$user);
$renewal=Operation::where('invoice_id',$bill->id)->sole(); App\Helpers\ExtensionHelper::addPayment($bill,null,$renewal->amount); Cache::flush();
$wire->during=static function () use ($wire) { $wire->during=static function () use ($wire) { $wire->during=static function () use ($wire) { $wire->during=static function () use ($wire) { $wire->during=static function () use ($wire) { $wire->during=static function () use ($wire) { $wire->during=static function () use ($wire) { $wire->status='Expired'; }; }; }; }; }; }; };
same('held',$engine->run($renewal->id,$writer)->state,'Final exact Active recheck refuses changed status'); same(3,$writes,'Unsafe final status sends nothing');
echo "NameSilo renewal history, repeat anchors and final Active recheck passed\n"; $nativeSuccessful=true;
