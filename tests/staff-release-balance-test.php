<?php
// Automatic balance holds and remaining staff releases say what will happen. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
// Native invoices, claims and the actual Filament action must agree; reuse the existing offline fixture.
$fixtureRegistrars = ['enom'];
require_once __DIR__.'/Support/fixture-cases.php';
require __DIR__.'/Support/staff-operation-fixture.php';
use Illuminate\Support\Facades\{Auth, DB, Queue};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Operations\Work\{BalanceRetries, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, HistoryAcceptances, WriteAcceptance, WriteFeatures,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts;
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Capabilities, CostUnit, Disposition, DriverResult, Environment, Evidence, Money, QuoteEvidence,
    ResultReason, SendState,
};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionRetryProof, OperationClaims};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRegistration;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistrationPreflight;
use Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar;
// These independent recovery cases span days; arrange dated synthetic facts/costs for that window.
$fixtureBinding=AccountBindings::binding(Account::where('server_id',$tlds[0]->server_id)->sole());
$clock->instant=$clock->now()->modify('+1 second');
$fixtureQuery=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($fixtureBinding,['com'],'register');
$fixtureRevision=fn()=>$ports->readOffers($fixtureQuery,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision;
$fixtureFacts=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::facts($tlds[0]->fresh()->catalogue_facts);
$ports->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FactsObserved($fixtureBinding,'com',new \Paymenter\Extensions\Servers\Domains\Catalogue\Facts(
    $fixtureFacts->terms,[] ,true,false,false,'synthetic',$clock->now(),$clock->now()->modify('+30 days'))),$fixtureRevision());
$fixtureCosts=[];
foreach(\Paymenter\Extensions\Servers\Domains\Models\Price::where('server_id',$fixtureBinding->serverId)->get() as $rate){
    $c=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::cost(\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode(costEvidence($rate)));
    $fixtureCosts[]=new \Paymenter\Extensions\Servers\Domains\Catalogue\Cost($c->action,$c->term,$c->enabled,$c->total,$c->sourceUnit,$c->source,$clock->now(),$clock->now()->modify('+30 days'),normalized:true);
}
$ports->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($fixtureBinding,'com',$fixtureCosts),$fixtureRevision());
activeFixtureRepublish($fixturePorts,$fixtureClock,$tlds[0]->id);
\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock));
// The registrar edge only: the page, service and balance row are real.
$registry=new RegistrarRegistry;
$registry->register('enom',['token'],new class implements AccountVerifier { public function verify(Environment $env,#[SensitiveParameter] array $credentials): string {return $credentials['token'];} },
    static fn(AccountBinding $b,array $c)=>new FakeRegistrar($b,new Capabilities($b,[]),new DriverResult($b,Disposition::Accepted,SendState::Sent,ResultReason::Acknowledged,new Evidence(balance:new Money('100.00','USD')))));
app()->instance(AccountBindings::class,new AccountBindings($registry));
$account=Account::where('server_id',$tlds[0]->server_id)->sole();$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account);
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.registration'=>true,'domains.enom_writes.transfer'=>true]);
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
app()->offsetUnset(RuntimePorts::class);Runtime::register();
app()->instance(OperationClaims::class, $claims);
expect(EnomTestRegistration::enabled($binding),'Real TEST registration policy on');
$open=fn($op)=>Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertSuccessful();

$advance = static function (int $seconds) use ($clock): void {
    $clock->instant = $clock->now()->modify('+'.$seconds.' seconds');
    Carbon\Carbon::setTestNow($clock->now());
    Carbon\CarbonImmutable::setTestNow($clock->now());
};
$scheduled = static function (int $seconds) use ($advance): void {
    $advance($seconds);
    config(['domains.enom_writes.registration' => true]);
    Queue::fake();
    app(RuntimeWork::class)->tickOperations();
};
$runCase = static function (Closure $case) use ($clock, $claims, $binding, $staff, $writer): void {
    nativeCaseUlids('00');
    config(['domains.enom_writes.transfer' => false]);
    Auth::setUser($staff);
    Queue::fake();
    FakeRegistrar::$readClaims = [];
    $runtimePorts = new RuntimePorts;
    $runtimePorts->registerInitialManagedRecordObservations(Runtime::initialManagedRecordObservations(...));
    app()->instance(RuntimePorts::class, $runtimePorts);
    app()->instance(RuntimeWork::class, new RuntimeWork($clock, $runtimePorts));

    $registrar = (object) ['query' => null, 'funds' => '100.00', 'available' => true, 'quote' => '6.00', 'lastRead' => null];
    $lowRegistry = new RegistrarRegistry;
    $lowRegistry->register('enom', ['token'], new class implements AccountVerifier {
        public function verify(Environment $environment, #[SensitiveParameter] array $credentials): string
        {
            return $credentials['token'];
        }
    }, static function (AccountBinding $binding) use ($registrar, $clock): FakeRegistrar {
        $quote = new QuoteEvidence($registrar->query, new Money($registrar->quote, 'USD'), CostUnit::TermTotal,
            'synthetic', $clock->now(), $clock->now()->modify('+120 seconds'));
        $balance = $registrar->funds === null ? null : new Money($registrar->funds, 'USD');
        return $registrar->lastRead = new FakeRegistrar($binding, new Capabilities($binding, []),
            new DriverResult($binding, Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged,
                new Evidence(quote: $quote, balance: $balance, available: $registrar->available, premium: false)));
    });
    $writer = clone $writer;
    $preflight = new RegistrationPreflight(new AccountBindings($lowRegistry), new WriteFeatures(registration: true),
        new WriteAcceptance($binding, true, true, 25, catalogue: $GLOBALS['caps'] ?? null));
    $lowEngine = $writer->engine = new DomainOperations($claims, $preflight, $writer, $clock);
    $case($writer, $lowEngine, $registrar);
};

$cases = [
    'paused checks' => static function () use ($account, $held, $open, $claims, $run, $staff): void {
        config(['domains.enom_writes.transfer' => true]);
        // Stored pre-claim checks share automatic recovery, including pause words and stale-action rejection.
        DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
        foreach(['usd_balance_required','enom_test_transfer_usd_balance_required'] as $code){
            $op=$held(placeholderComFixtureName('truth-'.str_replace('_','-',$code).'-placeholder.com'));
            $op->update(['state'=>'queued','safe_code'=>null]);
            $op = $claims->holdUnclaimed($op->id,$code);
            $open($op)->assertSeeText(RequestFacts::notice($op->fresh())['title'])->assertDontSee('check the registrar balance first')
                ->assertDontSee('Check balance')->assertDontSee(\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::OPEN)->assertActionHidden('release');
            $summary=\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::status($op->domain->fresh());
            expect(str_contains($summary['step']??'','Not sent. Orders are off for this account.'),'Domain list shares the paused words for '.$code);
            same('Not sent. Orders are off for this account.',RequestFacts::for($op->fresh())['reason'],'Request facts share the paused words');
            same('Not sent. Orders are off for this account.',\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices::notice($op->domain->fresh())['title'],'Domain banner shares the paused words');
            Livewire::actingAs($staff)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ListOperations::class)->assertSee('Orders are off for this account')->assertDontSee('earlier balance check');
            commerceReject(fn()=>$run($op,'release'));
            app(RuntimeWork::class)->operation((int)$op->id);
            same('held',$op->fresh()->state,'Paused stored hold cannot send');
            DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
            same(null,AcquisitionRetryProof::balanceAdmissionReason($op->fresh()),'Current '.$code.' retry authority is valid: '.AcquisitionRetryProof::balanceAdmissionReason($op->fresh()));
            $open($op)->assertDontSee(\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::OPEN)->assertActionHidden('release');
            commerceReject(fn()=>$run($op,'release'));
            DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
        }
        $waiting=$held(placeholderComFixtureName('truth-queued-placeholder.com'));$waiting->update(['state'=>'queued','safe_code'=>null]);Auth::setUser($staff);
        Livewire::actingAs($staff)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ListOperations::class)->assertSee(\Paymenter\Extensions\Servers\Domains\Admin\Support\ListNote::clause(RequestFacts::reason($waiting->fresh())));
        DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
    },
    'balance release' => static function ($writer, $lowEngine, $registrar) use ($new, $open, $run, $clock, $advance, $claims, $account, $binding, $observation, $reconcile): void {
        config(['domains.enom_writes.transfer' => true]);
        // Real preflight shortfall, automatic funding retry, retained claim, then no duplicate send.
        $low=$new(placeholderComFixtureName('truth-low-placeholder.com'));
        config(['domains.enom_writes.registration'=>false]);
        $registrar->query=OperationClaims::query($low,$low->domain);$registrar->funds='1.00';
        $before=$writer->calls;$result=$lowEngine->execute($low->id);
        same(['held','registrar_balance_insufficient',false],[$result->state,$result->safe_code,$result->acquisitionAttempt()->sealed()],'Low funds holds before the seal');
        same($before,$writer->calls,'Low funds cannot send');
        $open($result)->assertSee(BalanceRetries::MESSAGE)->assertActionHidden('release')->assertDontSee('Check balance');
        expect(str_contains(\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::status($result->domain->fresh())['step']??'',BalanceRetries::MESSAGE),'Domain list shares automatic retry words');
        commerceReject(fn()=>$run($result,'release'));
        same('held',$result->fresh()->state,'A stale staff action cannot bypass automatic backoff');
        $originalClaim=$result->acquisitionAttempt()->claimKey();$registrar->funds='100.00';
        $advance(86400);
        // An unrelated refusal still needs a person; automatic retry grants no blanket recovery.
        expect($claims->readmitBalance((int)$low->id),'Due balance retry opens a new preflight window');
        $registrar->available=false;$result=$lowEngine->execute($low->id);
        same(['held','name_unavailable',false],[$result->state,$result->safe_code,$result->acquisitionAttempt()->sealed()],'Changed availability keeps its own unsent hold');
        same($before,$writer->calls,'Changed availability sends nothing');
        $noAudit=clone $result;$noAudit->policy=array_diff_key($result->policy,['balance_retry'=>true,'staff_actions'=>true]);
        expect(AcquisitionRetryProof::balanceRefusalRetryable($noAudit),'The stored balance admission survives loss of the old audit fields');
        $restoreBalance=nativeFixtureCheckpoint();$balanceQuery=$registrar->query;
        try {
            config(['domains.enom_writes.registration'=>true]);
            $unrelated=$new(placeholderComFixtureName('unrelated-unsent-claim-placeholder.com'));
            config(['domains.enom_writes.registration'=>false]);
            $registrar->query=OperationClaims::query($unrelated,$unrelated->domain);
            $unrelated=$lowEngine->execute($unrelated->id);
            same(['held','name_unavailable',false],[$unrelated->state,$unrelated->safe_code,$unrelated->acquisitionAttempt()->sealed()],'A first claim can encounter the same refusal');
            expect(!AcquisitionRetryProof::balanceRefusalRetryable($unrelated),'An unrelated unsent claim needs its original recovery path');
        } finally {
            $registrar->query=$balanceQuery;
            $restoreBalance();
        }
        $wrongReason=clone $result;$wrongReason->safe_code='claim_authority_invalid';
        expect(!AcquisitionRetryProof::balanceRefusalRetryable($wrongReason),'Balance history cannot bypass an authority refusal');
        $registrar->available=true;$registrar->funds='100.00';$advance(600);

        $open($result)->assertActionVisible('release')->callAction('release')->assertNotified('Hold released');
        // Processing can pause between runtime admission and claim validation, without stranding the claim.
        DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
        $result=$lowEngine->execute($low->id);
        same(['held','processing'],[$result->state,$result->safe_code],'Processing pause retains an unsent recovery hold');
        same($before,$writer->calls,'Paused recovery cannot send');
        config(['domains.enom_writes.registration'=>true]);
        $open($result)->assertActionHidden('release')->assertSeeText(RequestFacts::notice($result->fresh())['title']);
        expect(str_contains(\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::status($result->domain->fresh())['step']??'','Not sent. Orders are off for this account.'),'Domain list shares the paused retry words');
        $advance(600);

        $open($result)->assertActionHidden('release')->assertSeeText(RequestFacts::notice($result->fresh())['title']);
        $advance(1800);
        DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
        config(['domains.enom_writes.registration'=>false]);
        $claims->readmitOrdersOff((int)$low->id);
        $result=$low->fresh();
        same(['held','name_unavailable',$before],[$result->state,$result->safe_code,$writer->calls],'An expired Staff Release restores its saved hold without sending');
        $open($result)->assertActionVisible('release')->callAction('release')->assertHasNoActionErrors();
        same('queued',$result->fresh()->state,'The second reviewed Release admits the request');
        $result=$lowEngine->execute($low->id);
        same($originalClaim,$result->acquisitionAttempt()->claimKey(),'Reviewed recovery preserves the original unsent claim');
        same(['availability','quote','balance'],$registrar->lastRead->calls,'Reviewed recovery repeats the fresh preflight');
        same($before+1,$writer->calls,'A fresh reviewed Release sends once');
        $lowEngine->execute($low->id);same($before+1,$writer->calls,'Repeated execution never sends twice');
        expect(!AcquisitionRetryProof::balanceRefusalRetryable($result),'Sealed or uncertain outcome cannot enter balance recovery');
        // A send recovered a day later must still reconcile its own order, charge and billing anchor.
        HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,86400,'enom_registration_v1'));
        $observation->name=$low->domain->domain;$observation->billDate=$clock->now()->setTimezone(new DateTimeZone('America/Denver'))->format('m/d/Y g:i:s A');$observation->calls=[];
        $advance(301);
        $result=$reconcile->run($low->id);
        same('succeeded',$result->state,'One-day balance recovery completes through original-attempt reconciliation');
        same('8.95',$result->cost['actual']['amount'],'Recovered purchase retains its proven charge');
        expect(RenewalAuthority::completed($result,$result->domain,$binding),'Recovered purchase has a valid billing anchor');
        same($originalClaim,$result->acquisitionAttempt()->claimKey(),'Completion keeps the original claim identity');
        $lowEngine->execute($low->id);same($before+1,$writer->calls,'Completion and duplicate execution never resend');
        $foreign=clone $result;$policy=$foreign->policy;$policy['balance_retry']['generation']++;
        $foreign->policy=$policy;
        commerceReject(fn()=>\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::attempt($foreign,$foreign->domain,$binding));
        $outside=clone $result;$policy=$outside->policy;
        $policy['balance_retry']['window_at']=$result->acquisitionAttempt()->sentAt()->modify('+1 second')->format(DATE_ATOM);
        $outside->policy=$policy;
        commerceReject(fn()=>\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::attempt($outside,$outside->domain,$binding));
    },
    'changed proof' => static function ($writer, $lowEngine, $registrar) use ($new, $clock, $advance, $claims, $open, $staff, $credit): void {
        // Changed proof stops sending; scheduled local checks resume only after the exact original proof matches.
        $reviewWork=app(RuntimeWork::class);
        $advance(61);
        config(['domains.enom_writes.registration'=>true]);
        $order=$new(placeholderComFixtureName('retry-fault-placeholder.com'));
        config(['domains.enom_writes.registration'=>false]);
        $registrar->query=OperationClaims::query($order,$order->domain);$registrar->funds='1.00';

        // Fork the two retained claim states from one real paid order.
        $restorePaid=nativeRegistrarCheckpoint($clock);
        $lowEngine->execute($order->id);
        $restoreBalanceHold=nativeRegistrarCheckpoint($clock);
        foreach(['payment','missing_claim','authority','legacy_authority','configuration','setup'] as $fault){
            Queue::fake();
            if($fault==='legacy_authority'){
                $restorePaid();
                [$claimed]=$claims->claim((int)$order->id);
                $claims->finish($claimed, holdReason: 'usd_balance_required');
            }else{
                $restoreBalanceHold();
            }
            $changed=$order->fresh();
            $saved=$changed->acquisitionAttempt()->claimFunding();$savedPayload=$changed->payload;$before=$writer->calls;
            if($fault==='payment'){App\Models\InvoiceTransaction::create(['invoice_id'=>$changed->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded']);}
            if ($fault === 'missing_claim') {
                changeAcquisitionEvidence($changed, 'claim', static function (array $facts): array {
                    unset($facts['funding']);
                    return $facts;
                });
            }
            if(in_array($fault,['authority','legacy_authority'],true)){DB::table('domains_domains')->where('id',$changed->domain_id)->update(['billing_managed'=>false]);}
            if($fault==='configuration'){App\Models\Server::whereKey($changed->server_id)->update(['enabled'=>false]);}
            if($fault==='setup'){\Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup::recoveryWrite(fn()=>$changed->update(['payload'=>[...$savedPayload,'setup_required'=>true]]));}
            $changed=$changed->fresh();
            if($fault==='payment'){
                $advance(900);$registrar->funds='100.00';
                expect(BalanceRetries::candidate($changed),'Additional payment preserves covered balance readmission');
                $reviewWork->operation((int)$changed->id);
                $sent=$lowEngine->execute($changed->id);$lowEngine->execute($changed->id);
                same([$before+1,$saved,$saved],[$writer->calls,$sent->acquisitionAttempt()->claimFunding(),$sent->acquisitionAttempt()->sealFunding()],'Covered changed money sends once with original claim and seal');
                $registrar->funds='1.00';continue;
            }
            expect(!\Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::candidate($changed),'Changed '.$fault.' proof is not an automatic-send candidate');
            $advance(900);
            $reads=count(FakeRegistrar::$readClaims);$reviewWork->operation((int)$changed->id);$changed=$changed->fresh();
            $code=match($fault){'missing_claim'=>'balance_retry_funding_changed','authority','legacy_authority','configuration'=>'balance_retry_authority_changed','setup'=>'balance_retry_setup_changed'};
            same($code,$changed->safe_code,'Changed '.$fault.' has an actionable hold');
            $retryDue=\Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionResult::continuation($changed)->dueAt;
            expect($retryDue>$clock->now()->getTimestamp()&&$retryDue<=$clock->now()->getTimestamp()+21600,'Refused proof has a bounded later local check');
            $reviewWork->operation((int)$changed->id);
            same($reads,count(FakeRegistrar::$readClaims),'Diagnosing or checking refused proof performs no provider reads');
            same($before,$writer->calls,'Changed proof sends nothing');
            if($fault!=='missing_claim'){same($saved,$changed->acquisitionAttempt()->claimFunding(),'Review never replaces original funding proof');}
            Auth::setUser($staff);$notice=RequestFacts::notice($changed);expect(!str_contains(json_encode($notice),'automatically'),'Review never promises an automatic send');
            $open($changed)->assertActionHidden('release')->assertActionVisible('refund')->assertDontSee(BalanceRetries::MESSAGE);
            if($fault==='missing_claim'){
                same('invoice',$notice['link'],'Payment review opens the invoice');
                $refunds=app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class);$balanceBefore=$credit();
                $refunds->refundHeld($staff,(int)$changed->id,'changed_payment_proof');
                same('rejected',$changed->fresh()->state,'Changed payment can close through the existing safe refund');
                same((float)$balanceBefore+(float)$changed->amount,(float)$credit(),'Changed payment adds the paid order credit once');
                $refunds->creditRejected((int)$changed->id);same((float)$balanceBefore+(float)$changed->amount,(float)$credit(),'Repeated credit cannot pay twice');
            }else{
                if(in_array($fault,['authority','legacy_authority'],true)){DB::table('domains_domains')->where('id',$changed->domain_id)->update(['billing_managed'=>true]);}
                elseif($fault==='configuration'){App\Models\Server::whereKey($changed->server_id)->update(['enabled'=>true]);}
                else{\Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup::recoveryWrite(fn()=>$changed->update(['payload'=>$savedPayload]));}
                $open($changed->fresh())->assertActionHidden('release');
                $reviewWork->operation((int)$changed->id);same('held',$changed->fresh()->state,'Repair does not skip the local check backoff');
                $advance($retryDue-$clock->now()->getTimestamp());
                Queue::fake();$reviewWork->tickOperations();
                $job=Queue::pushed(\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class)->first(fn($job)=>$job->operationId===$changed->id);
                expect($job!==null,'Repaired claimed hold enters scheduled work without a staff action');
                $job->handle($reviewWork);$restored=$changed->fresh();
                same('queued',$restored->state,'Exact restored '.$fault.' proof readmits automatically: '.$restored->state.'/'.$restored->safe_code);
                same($reads,count(FakeRegistrar::$readClaims),'Local readmission needs no provider reads');
                // This fixture has no accepted runtime ports; the normal executor must still freshly check funds.
                $retried=$lowEngine->execute((int)$changed->id);same('registrar_balance_insufficient',$retried->safe_code,'Restored proof gets a validated fresh preflight window');
                same($saved,$retried->acquisitionAttempt()->claimFunding(),'Recovery retains the original funding claim');
                same($changed->policy['staff_actions']??[],$retried->policy['staff_actions']??[],'Automatic repair invents no staff event');
            }
        }
    },
    'pre-claim funding' => static function () use ($new, $claims, $clock, $advance, $staff): void {
        // A pre-claim row has no old financial claim to replace: repair of current funding needs no staff release.
        config(['domains.enom_writes.registration'=>true]);$unclaimed=$new(placeholderComFixtureName('retry-preclaim-payment-placeholder.com'));
        config(['domains.enom_writes.registration'=>false]);$unclaimed=$claims->holdUnclaimed($unclaimed->id,'usd_balance_required');
        App\Models\Invoice::whereKey($unclaimed->invoice_id)->update(['status'=>'pending']);
        expect(!\Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::candidate($unclaimed->fresh()),'Unpaid pre-claim row never promises an automatic send');
        $advance(900);
        $claims->readmitBalance((int)$unclaimed->id);
        expect(\Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionResult::continuation($unclaimed->fresh())->dueAt>$clock->now()->getTimestamp(),'Unpaid pre-claim retry defers instead of remaining overdue');
        Auth::setUser($staff);$notice=RequestFacts::notice($unclaimed->fresh());
        same('invoice',$notice['link'],'Pre-claim payment issue opens the invoice');expect(!str_contains(json_encode($notice),'automatically'),'Unpaid pre-claim notice names the payment issue');
        App\Models\Invoice::whereKey($unclaimed->invoice_id)->update(['status'=>'paid']);
        $advance(900);
        expect($claims->readmitBalance((int)$unclaimed->id),'Restored current funding readmits the unclaimed row without a click');
        same('queued',$unclaimed->fresh()->state,'Pre-claim repair returns to the existing queue');
    },
    'failed read' => static function ($writer, $lowEngine, $registrar) use ($new, $advance, $open, $staff, $account, $run, $claims, $clock): void {
        // A retry that is coming hides Release; past the quick retries it retries daily and sends once the read heals.
        $step=static fn () => $advance(21600);
        $step();config(['domains.enom_writes.registration'=>true]);$failed=$new(placeholderComFixtureName('truth-read-placeholder.com'));config(['domains.enom_writes.registration'=>false]);
        $registrar->query=OperationClaims::query($failed,$failed->domain);$registrar->funds='100.00';$registrar->available=null;$before=$writer->calls;
        $result=$lowEngine->execute($failed->id);$claim=$result->acquisitionAttempt()->claimKey();$paid=$result->acquisitionAttempt()->claimFunding();
        same(['held','registrar_read_failed',false],[$result->state,$result->safe_code,$result->acquisitionAttempt()->sealed()],'A failed read is proven unsent');
        $failedPage=$open($result);
        same('availability',RequestFacts::for($result->fresh())['read_failure']['step']??null,'Domain managers can identify the failed check');
        $failedPage->assertActionHidden('release');
        Auth::setUser($staff);$nextTry=\Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionResult::continuation($result)->dueAt;
        // The notice supplies the scheduled instant separately from its text; the rendered page keeps it as a time.
        same($nextTry,RequestFacts::notice($result)['next_try'],'A timed retry retains its queued instant');
        $retryPage=$failedPage->html();$retryDom=new DOMDocument;@$retryDom->loadHTML('<?xml encoding="utf-8"?>'.$retryPage);
        $retryTimes=(new DOMXPath($retryDom))->query('//*[@data-piece="notice"]//time[@datetime]');$instants=[];
        foreach($retryTimes as $time){$instants[]=(new DateTimeImmutable($time->getAttribute('datetime')))->getTimestamp();}
        expect(in_array($nextTry,$instants,true),'The rendered notice shows the queued retry instant');
        // Pausing Orders keeps the recovery destination while the failed read still has retries.
        DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
        $paused=RequestFacts::notice($result->fresh());
        same('registrars',$paused['link'],'A retrying read held by Orders off links to the Orders switch');
        same('orders',RequestFacts::SWITCH_LINKS[$paused['link_label']]??null,'The recovery label and destination refer to the same switch');
        DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
        commerceReject(fn()=>$run($result,'release'));
        foreach(range(2,BalanceRetries::READ_LIMIT) as $i){
            $step();
            expect($claims->readmitBalance((int)$failed->id),'Due failed read is readmitted for preflight');
            $result=$lowEngine->execute($failed->id);
        }
        same(['held','registrar_read_failed',BalanceRetries::READ_LIMIT],[$result->state,$result->safe_code,$result->policy['read_retries']],'Quick retries end at the limit');
        $due=\Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionResult::continuation($result->fresh())?->dueAt;
        same([true,$clock->now()->getTimestamp()+BalanceRetries::DAILY_WAIT],[BalanceRetries::pending($result->fresh()),$due],'Past the limit the failed read retries daily');
        same($before,$writer->calls,'Retried reads never send');
        $viewer=staffUser(['admin.domains.view']);
        Livewire::actingAs($viewer)->test(ViewOperation::class,['record'=>$result->id])->assertActionHidden('release')->assertActionHidden('refund');
        expect(!isset(RequestFacts::for($result)['read_failure']),'A view-only role cannot inspect the failed check');
        $open($result)->assertActionHidden('release');
        $advance(BalanceRetries::DAILY_WAIT);$registrar->available=true;
        expect($claims->readmitBalance((int)$failed->id),'The daily retry goes back by itself');
        $result=$lowEngine->execute($failed->id);
        same($before+1,$writer->calls,'A healed daily read sends once with no click');
        same([$claim,$paid],[$result->acquisitionAttempt()->claimKey(),$result->acquisitionAttempt()->claimFunding()],'The daily retry keeps the original claim audit');
    },
    'staff price release' => static function ($writer, $lowEngine, $registrar) use ($new, $advance, $open): void {
        // The native page and claim engine must agree that a paid, unsent price hold can be released.
        config(['domains.enom_writes.registration'=>true]);$priceHeld=$new(placeholderComFixtureName('truth-price-placeholder.com'));
        config(['domains.enom_writes.registration'=>false]);
        $registrar->query=OperationClaims::query($priceHeld,$priceHeld->domain);$registrar->funds='100.00';$registrar->quote='6.01';$before=$writer->calls;
        $priceHeld=$lowEngine->execute($priceHeld->id);
        same(['held','registrar_price_increased',false],[$priceHeld->state,$priceHeld->safe_code,$priceHeld->acquisitionAttempt()->sealed()],'A higher live price holds the paid request before sealing');
        expect(!isset($priceHeld->acquisitionAttempt()?->history()['test_call_refusals'])&&!isset($priceHeld->policy['balance_retry']),'Price hold has no earlier cap or balance recovery');
        same('paid',App\Models\Invoice::find($priceHeld->invoice_id)->status,'Price hold retains the paid invoice');
        $candidate = \Paymenter\Extensions\Servers\Domains\Registration\Execution\PriceHoldRetries::candidate(...);
        expect($candidate($priceHeld), 'Writer-backed price hold is eligible');
        $claim = $priceHeld->acquisitionAttemptFacts()->token;
        $attemptRow = DB::table(\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema::ATTEMPTS)->where('id', $claim->attemptId);
        $attemptRow->update(['send_state' => 'possibly_sent']);
        try { expect(!$candidate($priceHeld->fresh()), 'Possible send refuses price release'); }
        finally { $attemptRow->update(['send_state' => 'definitely_unsent']); }
        $restoreClaim = changeAcquisitionEvidence($priceHeld, 'claim', static fn (array $a) => [...$a, 'funding' => false]);
        try { expect(!$candidate($priceHeld->fresh()), 'Malformed claim funding refuses price release'); }
        finally { $restoreClaim(); }
        foreach (['funding_basis' => 'complimentary', 'safe_code' => 'staff_review_required'] as $field => $value) {
            $lookalike = $priceHeld->fresh(); $lookalike->$field = $value;
            expect(!$candidate($lookalike), 'Automatic price recovery checks '.$field);
        }
        $ceiling=$priceHeld->cost;$amount=$priceHeld->amount;$priceClaim=$priceHeld->acquisitionAttempt()->claimKey();$priceFunding=$priceHeld->acquisitionAttempt()->claimFunding();
        foreach(['6.01','6.00'] as $quote){
            $registrar->quote=$quote;
            $advance(600);
            config(['domains.enom_writes.registration'=>true]);
            $open($priceHeld)->assertActionVisible('release')->callAction('release')->assertNotified('Hold released');
            config(['domains.enom_writes.registration'=>false]);
            $priceHeld=$lowEngine->execute($priceHeld->id);
            same([$priceClaim,$priceFunding],[$priceHeld->acquisitionAttempt()->claimKey(),$priceHeld->acquisitionAttempt()->claimFunding()],'Price retry retains the original claim and funding proof');
            same($ceiling['estimated'],$priceHeld->cost['estimated'],'Release retains the frozen cost ceiling');same($amount,$priceHeld->amount,'Release retains the customer total');
            if($quote==='6.01'){
                same(['held','registrar_price_increased',false],[$priceHeld->state,$priceHeld->safe_code,$priceHeld->acquisitionAttempt()->sealed()],'Release cannot bypass an unchanged higher quote');
                same($before,$writer->calls,'Higher quote sends nothing after release');
            }
        }
        same($before+1,$writer->calls,'The same paid request sends once after its quote falls inside the frozen ceiling');
        $lowEngine->execute($priceHeld->id);same($before+1,$writer->calls,'Repeated execution never buys twice');
        $open($priceHeld)->assertActionHidden('release');
    },
    'scheduled price release' => static function ($writer, $lowEngine, $registrar) use ($new, $account, $scheduled): void {
        // The operations scheduler retries a paid price hold through Release, without another customer payment.
        config(['domains.enom_writes.registration'=>true]);$automatic=$new(placeholderComFixtureName('automatic-price-placeholder.com'));
        config(['domains.enom_writes.registration'=>false]);$registrar->query=OperationClaims::query($automatic,$automatic->domain);$registrar->quote='6.01';
        $automatic=$lowEngine->execute($automatic->id);$before=$writer->calls;
        $priceMoney=static function()use($automatic):array {
            $rows=[];
            foreach(['invoices','invoice_items','invoice_transactions'] as $table){
                $rows[$table]=DB::table($table)->where($table==='invoices'?'id':'invoice_id',$automatic->invoice_id)->orderBy('id')->get()->toJson();
                $rows[$table.'_count']=DB::table($table)->count();
            }
            return $rows;
        };$money=$priceMoney();
        $original=[$automatic->acquisitionAttempt()->claimKey(),$automatic->acquisitionAttempt()->claimFunding(),$automatic->cost,$automatic->amount];
        $scheduled(899);same('held',$automatic->fresh()->state,'Price recovery waits before its first automatic retry');
        $scheduled(61);
        Queue::assertPushed(\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,fn($job)=>$job->operationId===$automatic->id);
        same('queued',$automatic->fresh()->state,'The scheduler automatically releases the unsent paid price hold');
        config(['domains.enom_writes.registration'=>false]);$automatic=$lowEngine->execute($automatic->id);
        same(['held','registrar_price_increased'],[$automatic->state,$automatic->safe_code],'A still higher quote returns to its price hold');
        same($before,$writer->calls,'An automatic retry never sends at the higher quote');
        same($original,[$automatic->acquisitionAttempt()->claimKey(),$automatic->acquisitionAttempt()->claimFunding(),$automatic->cost,$automatic->amount],'Automatic recovery retains the original frozen purchase proof');
        $registrar->quote='6.00';DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
        $scheduled(3600);same('held',$automatic->fresh()->state,'Orders off prevents automatic price release');
        DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
        DB::table('invoice_transactions')->where('invoice_id',$automatic->invoice_id)->update(['status'=>'pending']);$scheduled(61);
        same('held',$automatic->fresh()->state,'Automatic release requires current settled funding, beyond a paid invoice status');
        DB::table('invoice_transactions')->where('invoice_id',$automatic->invoice_id)->update(['status'=>'succeeded']);$scheduled(61);
        same('queued',$automatic->fresh()->state,'Restored processing and funding release the due price hold');
        config(['domains.enom_writes.registration'=>false]);$automatic=$lowEngine->execute($automatic->id);
        same($before+1,$writer->calls,'The automatic retry sends once after the price falls inside the original ceiling');
        $lowEngine->execute($automatic->id);$scheduled(21600);config(['domains.enom_writes.registration'=>false]);$lowEngine->execute($automatic->id);
        same($before+1,$writer->calls,'Repeated scheduler and worker execution never double-send');
        same($money,$priceMoney(),'Automatic price retries retain invoice and payment rows without additional customer charges');
        same($original[0],$automatic->fresh()->acquisitionAttempt()->claimKey(),'Successful readmission retains its original claim');
    },
    'exhausted price retries' => static function ($writer, $lowEngine, $registrar) use ($new, $credit, $run, $scheduled): void {
        // A persistent increase exhausts three automatic tries without consuming staff recovery or refund history.
        config(['domains.enom_writes.registration'=>true]);$capped=$new(placeholderComFixtureName('capped-price-placeholder.com'));
        config(['domains.enom_writes.registration'=>false]);$registrar->query=OperationClaims::query($capped,$capped->domain);$registrar->quote='6.01';
        $capped=$lowEngine->execute($capped->id);$before=$writer->calls;
        foreach([900,3600,21600] as $wait){
            $scheduled($wait);
            same('queued',$capped->fresh()->state,'Each of the three spaced automatic tries releases the paid price hold');
            config(['domains.enom_writes.registration'=>false]);$capped=$lowEngine->execute($capped->id);
            same(['held','registrar_price_increased'],[$capped->state,$capped->safe_code],'The still higher quote holds each automatic try without sending');
        }
        $history=$capped->policy['staff_actions'];$scheduled(21600);
        same('held',$capped->fresh()->state,'The fourth automatic price retry stays held for staff');
        same($history,$capped->fresh()->policy['staff_actions'],'Exhausted automatic retries leave staff History unchanged');
        Queue::assertNotPushed(\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,fn($job)=>$job->operationId===$capped->id);
        app(\Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders::class)->remind((int)$capped->domain_id);
        expect(\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::open([(int)$capped->domain_id])->where('operation_id',$capped->id)->where('code','operation_review')->exists(),'An exhausted price hold retains its normal staff alert');
        $run($capped->fresh(),'release');same('queued',$capped->fresh()->state,'Staff Release still works after automatic tries run out');
        config(['domains.enom_writes.registration'=>false]);$capped=$lowEngine->execute($capped->id);
        same(['held','registrar_price_increased'],[$capped->state,$capped->safe_code],'A staff release at the high quote returns to held');
        $scheduled(21600);same('held',$capped->fresh()->state,'Staff Release does not restart exhausted automatic retries');
        $beforeCredit=\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)$credit());
        $run($capped->fresh(),'refund');$capped=$capped->fresh();
        same(['rejected','refund_approved'],[$capped->state,$capped->safe_code],'Reviewed Cancel and refund works after the failed staff Release');
        $expectedCredit=$beforeCredit+\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)$capped->amount);
        same($expectedCredit,\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)$credit()),'Exhausted retry cancellation returns exactly the original paid amount');
        app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class)->creditRejected((int)$capped->id);
        same($expectedCredit,\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)$credit()),'Retrying the exhausted order refund never credits twice');
        $lowEngine->execute($capped->id);same($before,$writer->calls,'Automatic tries, staff Release and cancellation at a high price never send');
    },
    'pre-claim refund' => static function ($writer, $lowEngine) use ($new, $claims, $advance, $binding, $staff, $credit, $fixturePorts, $fixtureClock): void {
        // A stored check can close after an acceptance gate fails before the purchase claim.
        config(['domains.enom_writes.registration'=>true]);$legacy=$new(placeholderComFixtureName('retry-preclaim-refund-placeholder.com'));
        config(['domains.enom_writes.registration'=>false]);$legacy=$claims->holdUnclaimed($legacy->id,'usd_balance_required');
        same(false,$claims->readmitBalance((int)$legacy->id),'Stored pre-claim check gets the normal backoff');
        $advance(900);
        // This is the real pre-claim deployment gate, not a synthetic terminal row.
        config(['domains.enom_writes.registration'=>true]);
        $current=fixtureOfferFacts($binding);$endings=$current->endings;$endings['com']['register']=[3];
        fixtureObserveOfferFacts($fixturePorts,$fixtureClock,$binding,$endings);
        expect($claims->readmitBalance((int)$legacy->id),'Due pre-claim check enters preflight');
        $legacy=$lowEngine->execute((int)$legacy->id);
        same(['held','write_acceptance_required',null,[]],[$legacy->state,$legacy->safe_code,$legacy->acquisitionStart(),$legacy->acquisitionAttempt()?->attempt()??[]],'Acceptance gate stops before a claim');
        $retry=$legacy->policy['balance_retry'];same(null,$retry['claim_key'],'Retained retry has no purchase claim');
        $beforeCredit=$credit();$beforeSend=$writer->calls;$refunds=app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class);
        $refunds->refundHeld($staff,(int)$legacy->id,'acceptance_unavailable');$legacy=$legacy->fresh();
        same('rejected',$legacy->state,'Pre-claim retry can close without enabling purchases');
        expect(\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof::safe($legacy,$legacy->domain),'Existing terminal unsent proof remains valid');
        same($retry,$legacy->policy['balance_retry'],'Closing retains immutable retry history');
        same((float)$beforeCredit+(float)$legacy->amount,(float)$credit(),'Pre-claim cancellation credits the paid order');
        $refunds->creditRejected((int)$legacy->id);same((float)$beforeCredit+(float)$legacy->amount,(float)$credit(),'Pre-claim credit is idempotent');
        $lowEngine->execute((int)$legacy->id);same($beforeSend,$writer->calls,'Closed retry cannot send');
        commerceReject(fn()=>operationWrite($legacy->fresh(),['cost'=>[...$legacy->cost,'actual'=>null]]));
    },
];
nativeFixtureCases(array_map(static fn (Closure $case) => static fn () => $runCase($case), $cases),
    compact('clock', 'observation', 'account', 'staff', 'fixturePorts', 'fixtureClock'));
echo "Automatic balance recovery, manual acceptance recovery and shared reconciliation windows passed.\n";
$nativeSuccessful=true;
