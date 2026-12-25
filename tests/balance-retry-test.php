<?php
// Paid retries use native funding, the runtime queue and real preflight/seal/bridge. Offline edges only.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// This registry exercises only Enom retries; keep unrelated registrar facts out of its refreshes.
$fixtureRegistrars=['enom'];
// Retries start after the order exists: native registration checkout runs without rendering the cart.
require __DIR__.'/Support/operation-fixture.php';
require __DIR__.'/Support/staff-tlds.php';tldPanel();
use Illuminate\Support\Facades\{Cache,DB,Queue};
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Capabilities, CostUnit, Disposition, DriverResult, Environment, Evidence, Money, QuoteEvidence, RequestOrigin, ResultReason, SendState};
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionLane, AcquisitionResult, OperationClaims};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{RuntimeComposition, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Operations\Work\{BalanceRetries, RuntimeDispatch, RuntimeSchema, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget, BalanceReads, WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Management,Registration,Transfer};
use Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar;
RuntimeSchema::install();\Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();Queue::fake();
$staff=staffUser(['admin.domains.view']);
$notices=static fn()=>App\Models\Notification::where('user_id',$staff->id)->count();
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
$account=Account::where('server_id',$tlds[0]->server_id)->sole();$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account);
// Independent paid-order cases span several days; simulate scheduled cost sync before each later checkout.
// The live quote stays within the fixture's frozen USD 6 cost; funding recovery cannot raise that ceiling.
$checkout=$new;
$new=static function(...$args)use($checkout,$binding,$clock){
    DB::table('domains_prices')->where('server_id',$binding->serverId)->where('account_fingerprint',$binding->fingerprint)
        ->update(['observed_at'=>$clock->now()->format('Y-m-d H:i:s'),'fresh_until'=>$clock->now()->modify('+1 day')->format('Y-m-d H:i:s')]);
    return $checkout(...$args);
};
$state=(object)['query'=>null,'price'=>'6.00','funds'=>'1.00','available'=>true,'priced'=>true,'premium'=>false,'noReply'=>false,'readers'=>[],'sends'=>0,'rdap'=>0,'cap'=>false,'prewireCap'=>false,'prewireError'=>false,'afterwireCap'=>false];
$registry=new RegistrarRegistry;
$reader=static function(AccountBinding $b,array $c)use($clock,$state):FakeRegistrar {
        $quote=new QuoteEvidence($state->query,new Money($state->price,'USD'),CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+120 seconds'));
        $reader=new FakeRegistrar($b,new Capabilities($b,[]),$state->noReply?new DriverResult($b,Disposition::Unknown,SendState::PossiblySent,ResultReason::Unresolved)
            :new DriverResult($b,Disposition::Accepted,SendState::Sent,ResultReason::Acknowledged,
            new Evidence(quote:$state->priced?$quote:null,balance:$state->funds===null?null:new Money($state->funds,'USD'),available:$state->available,premium:$state->premium)));
        $reader->beforeRead=static function($method)use($state):void {if($method==='balance'&&$state->cap){Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCalls::refuse();}};
        $state->readers[]=$reader;return $reader;
    };
// A rejected key gets the registrar's error reply, with its code, on every read.
$keyed=static function(AccountBinding $b,array $c)use($reader,$state):FakeRegistrar {
    if(!str_starts_with($c['token'],'rejected')){return $reader($b,$c);}
    $rejected=new FakeRegistrar($b,new Capabilities($b,[]),new DriverResult($b,Disposition::Unknown,SendState::Sent,ResultReason::Unresolved,registrarCode:'401'));
    $state->readers[]=$rejected;return $rejected;
};
$registry->register('enom',['token'],new class implements AccountVerifier {public function verify(Environment $e,#[SensitiveParameter] array $c):string{return $c['token'];}},$keyed,registrationPreflightFactory:$keyed);
$freshBindings=new AccountBindings($registry);
app()->instance(AccountBindings::class,$freshBindings);app()->instance(OperationClaims::class,new OperationClaims($freshBindings,$clock));
$offline=static fn()=>throw new LogicException('No network in balance retry tests');
// The case reset restores this reader, so each case reads the RDAP bootstrap again, as its old file did.
$rdap=new Rdap(static function($url)use($state):array {
    $state->rdap++;
    return ['status'=>200,'body'=>json_encode(str_contains($url,'dns.json')?['services'=>[[['com'],['https://rdap.example.com/']]]]:
        ['objectClassName'=>'domain','ldhName'=>$state->query->name,'status'=>['active'],'events'=>[
            ['eventAction'=>'registration','eventDate'=>'2020-01-01T00:00:00Z'],['eventAction'=>'expiration','eventDate'=>'2027-01-01T00:00:00Z']]])];
});$precheck=new TransferPrecheck($rdap);
$registration=new Registration($binding,static function($origin,$command,$p,$timeout)use($state,$binding):string {
    same(0,DB::transactionLevel(),'Send outside locks');
    if($state->prewireError){throw new Illuminate\Database\QueryException('sqlite','select 1',[],new PDOException('Synthetic lock timeout'));}
    if($state->prewireCap){Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCalls::refuse();}
    if(Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCalls::purchaseUnconsumed($binding->fingerprint)){
        $day=Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCalls::prepareSend($binding,true);
        Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCalls::authorizeSend($binding,true,$day);
    }
    $state->sends++;
    if($state->afterwireCap){Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCalls::refuse();}
    return '<interface-response><Command>Purchase</Command><ErrCount>0</ErrCount><Done>true</Done><RRPCode>200</RRPCode><OrderID>1234</OrderID><ExpirationDate>2027-10-18</ExpirationDate></interface-response>';
});
$transfer=new Transfer($binding,static function($origin,$command,$p,$timeout)use($state):string {
    same(0,DB::transactionLevel(),'Transfer outside locks');$state->sends++;
    return '<interface-response><Command>TP_CreateOrder</Command><ErrCount>0</ErrCount><Done>true</Done><transferorder><transferorderid>7001</transferorderid><statusid>5</statusid></transferorder></interface-response>';
});
App\Models\Server::findOrFail($binding->serverId)->settings()->updateOrCreate(['key'=>Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer::KEY],['encrypted'=>true,'type'=>'string','value'=>json_encode(['fingerprint'=>$binding->fingerprint,...Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer::protocol()],JSON_THROW_ON_ERROR)]);
$features=new WriteFeatures(registration:true,transfer:true);$accepted=new WriteAcceptance($binding,true,true,25,catalogue: $GLOBALS['caps']??null);
$offerPorts=$ports;$ports=new RuntimePorts;
$ports->register($binding->fingerprint,static fn()=>RuntimeComposition::make($binding,$freshBindings,$clock,$features,$accepted,
    new RenewalAcceptance($binding,true,true,25),$precheck,$registration,$transfer,$offline,new Management($binding,$offline)));
$worker=new RuntimeWork($clock,$ports);$dispatch=new RuntimeDispatch($clock);app()->instance(RuntimeDispatch::class,$dispatch);
$advance=static function(int $seconds)use($clock):void {
    $clock->instant=$clock->now()->modify('+'.$seconds.' seconds');Cache::flush();
    Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
};
$due=static fn($op)=>AcquisitionResult::continuation($op->fresh())->dueAt;
$readCount=static fn()=>array_sum(array_map(static fn($r)=>count($r->calls),$state->readers));
\Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema::install();
require_once __DIR__.'/Support/fixture-cases.php';
// Every case starts from the same funded Enom TEST account, fake balance reader and runtime queue before the first
// checkout. Each case replays one old file's retries in order, so a later retry still follows the earlier backoff.
$pinned=[$clock->now(),Carbon\Carbon::getTestNow(),Carbon\CarbonImmutable::getTestNow()];
$pin=static function()use($clock,$pinned):void{[$clock->instant,$native,$immutable]=$pinned;Carbon\Carbon::setTestNow($native);Carbon\CarbonImmutable::setTestNow($immutable);};
$fixed=compact('advance','state','notices','new','offerPorts','worker','staff','nativeMoney','clock','account','binding','user','due','readCount','claims','dispatch');
$report=static function(array $failures):void{if($failures){throw new RuntimeException(implode("\n",$failures));}};
// One held acquisition per retry kind: the first shortfall is proven unsent, then funds, pacing or a cap decide the send.
$retry=static function(string $case,array &$failures)use($fixed):void {extract($fixed);
    $advance(61);$state->funds='1.00';$state->price='6.00';$noticeBefore=$notices();
    config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.registration'=>true,'domains.enom_writes.transfer'=>true]);
    // Each case starts a fresh checkout after the preceding case's multi-day backoff.
    activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$offerPorts);
    activeCommerceCostObservations($clock->now(),$clock->now()->modify('+30 days'),$offerPorts);
    $op=$new(placeholderComFixtureName('balance-'.str_replace('_','-',$case).'-placeholder.com'),true,true,$case==='transfer'?'transfer':'register');$state->query=OperationClaims::query($op,$op->domain);
    config(['domains.enom_writes.registration'=>false]);
    $worker->operation($op->id);$held=$op->fresh();
    same(['held','registrar_balance_insufficient','absent'],[$held->state,$held->safe_code,($held->acquisitionAttempt()?->attempt() ?? [])['seal']],$case.': initial shortfall is proven unsent');
    same($noticeBefore+1,$notices(),'First shortfall alerts staff once');
    $alert=App\Models\Notification::where('user_id',$staff->id)->latest('id')->firstOrFail();
    same([route('filament.admin.pages.registrar-account',['account'=>$held->server_id]),true],[$alert->url,str_contains($alert->body,(string)App\Models\Server::whereKey($held->server_id)->value('name'))],
        $case.': the bell names the account that needs funds and links to it');
    $unread=static fn():int=>App\Models\Notification::where('user_id',$staff->id)->where('url',$alert->url)->whereNull('read_at')->count();
    // Another order of the same account that comes up short of the same funds.
    $short=static function(string $name)use($new,$state,$worker,$op) {
        config(['domains.enom_writes.registration'=>true]);$other=$new(placeholderComFixtureName($name),true,true,'register');config(['domains.enom_writes.registration'=>false]);
        $state->query=OperationClaims::query($other,$other->domain);Cache::flush();$worker->operation($other->id);$state->query=OperationClaims::query($op,$op->domain);
        return $other->fresh();
    };
    $second=null;$rang=1;
    if($case==='funded'){
        // It rings nobody: another order of the account already waits for funds.
        $second=$short('balance-second-placeholder.com');
        same(['held','registrar_balance_insufficient',$noticeBefore+1],[$second->state,$second->safe_code,$notices()],'A second order short of funds rings nobody');
    }
    $claim=($held->acquisitionAttempt()?->attempt() ?? [])['claim_key'];$funding=$held->acquisitionAttempt()->claimFunding();$money=$nativeMoney();$before=$state->sends;
    try {
        if($case==='cutoff'){
            $saved=$clock->now();
            $advance(3*86400-1);\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account,$clock->now());
            same('held',$op->fresh()->state,'Acquisition waits until the exact funds deadline');
            $advance(1);$state->funds='100.00';$worker->operation($op->id);
            same($before,$state->sends,'Funds arriving at the cutoff cannot authorize sending');
            $refunds=new \Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock);app()->instance(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class,$refunds);
            $refunds->closeRefused($account);$cash=App\Models\Credit::where('user_id',$user->id)->sum('amount');
            same('rejected',$op->fresh()->state,'Cutoff closes only the proven unsent acquisition');
            same('cancelled',$op->domain->service->fresh()->status,'Closed acquisition cannot activate');
            $refunds->closeRefused($account);same($cash,App\Models\Credit::where('user_id',$user->id)->sum('amount'),'Concurrent/repeated sweep cannot pay twice');

            $clock->instant=$saved;Carbon\Carbon::setTestNow($saved);Carbon\CarbonImmutable::setTestNow($saved);Cache::flush();
        }elseif(in_array($case,['refused_funded','refused_short'],true)){
            $sweep=static fn()=>\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account->fresh(),$clock->now());
            $budget=new AccountReadBudget($clock);$budget->release($binding,RequestOrigin::Background,$budget->acquire($binding,RequestOrigin::Background));
            $advance(86400);AccountReadBudget::saveLoginRefused($binding,LoginRefused::KEY);
            $advance(2*86400);$sweep();same('held',$op->fresh()->state,'Nothing closes while a refused login hides a top-up');
            AccountReadBudget::saveLoginRefused($binding,null);$sweep();same('held',$op->fresh()->state,'The order waits for the first balance read after the login works');
            $advance(1);$state->funds=$case==='refused_funded'?'100.00':'1.00';BalanceReads::record($binding,new Money($state->funds,'USD'),$clock->now(),'manual');$sweep();
            if($case==='refused_short'){same(['rejected',$before],[$op->fresh()->state,$state->sends],'Still short closes at once');}
            else{
                $advance(1);$worker->operation($op->id);$worker->operation($op->id);
                same($before+1,$state->sends,'A top-up made while the login was refused sends the order once: '.$op->fresh()->safe_code);
            }
        }elseif($case==='reason'){
            // The order stays held but for another reason, here because its account went away. No order waits for funds then.
            App\Models\Server::whereKey($op->server_id)->update(['enabled'=>false]);$advance(900);$worker->operation($op->id);
            same(['held','balance_retry_authority_changed',0],[$op->fresh()->state,$op->fresh()->safe_code,$unread()],'The bell is read once the order is held for another reason');
            App\Models\Server::whereKey($op->server_id)->update(['enabled'=>true]);$state->funds='100.00';
            $advance($due($op)-$clock->now()->getTimestamp());$worker->operation($op->id);$worker->operation($op->id);
            same($before+1,$state->sends,'The order goes out once its account is back');
        }elseif($case==='price_drop'){
            $state->funds='4.00';$state->price='3.00';
            foreach([900,1800,3600,7200,14400,21600] as $wait){
                $advance($wait);$worker->operation($op->id);if($state->sends>$before){break;}
            }
            same($before+1,$state->sends,'A lower fresh price becomes affordable without a staff click');
            same('3.00',$op->fresh()->acquisitionAttempt()?->authorizedCost()['amount'],'Send uses the decreased fresh price');
            $worker->operation($op->id);same($before+1,$state->sends,'Price recovery cannot send twice');
        }elseif($case==='short'){
            $original=AcquisitionResult::continuation($held);
            $wake=new RunOperation($op->id,(int)$held->transition_revision);
            $advance(899);$worker->operation($op->id);same($before,$state->sends,'Early retry sends nothing');
            $advance(1);$reads=$readCount();$worker->operation($op->id);
            same($clock->now()->getTimestamp()+1800,$due($op),'Still short uses the next backoff');
            same(['balance'],end($state->readers)->calls,'Still short stops after one fresh balance read');
            same($reads+1,$readCount(),'Shortfall uses only one read');same($before,$state->sends,'Still short sends nothing');
            same($funding,$op->fresh()->acquisitionAttempt()->claimFunding(),'Shortfall retains original funding');same($money,$nativeMoney(),'Retry moves no native money');
            $retry=AcquisitionResult::continuation($op->fresh());
            DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
            $wake->handle($worker);
            DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
            $wake->handle($worker);
            $current=AcquisitionResult::continuation($op->fresh());
            same([$before,$reads+1,$original->deadlineAt,$retry->dueAt],
                [$state->sends,$readCount(),$current->deadlineAt,$current->dueAt],'An old wake after Orders resumes keeps the original shortfall and cannot run before the new due time');
            $state->funds='0.00'; // An empty account still needs bounded quote refresh, not an eternal old price.
            foreach([[1800,3600],[3600,7200],[7200,14400],[14400,21600],[21600,21600]] as [$wait,$next]){
                $advance($wait);$reads=$readCount();$worker->operation($op->id);
                same($clock->now()->getTimestamp()+$next,$due($op),'Backoff grows and stays capped at six hours');
                same($reads+($wait>=14400?3:1),$readCount(),'Persistent shortfalls reprice only once backoff reaches the cap');same($before,$state->sends,'Backoff cannot send');
            }
            $advance(21600);$state->funds='100.00';$worker->operation($op->id);$worker->operation($op->id);
            same($before+1,$state->sends,'Funds after extended backoff still send exactly once');
            same($claim,($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['claim_key'],'Extended backoff retains original claim');
        }else{
            $advance(900);$state->funds='100.00';
            if($case==='paused'){
                DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);$reads=$readCount();$next=$due($op);
                $worker->tickOperations();$worker->operation($op->id);
                same($reads,$readCount(),'Paused retry performs no reads');same($before,$state->sends,'Paused retry sends nothing');same($next,$due($op),'Pause does not consume the retry');
                DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
            }
            if($case==='two_ticks'){
                Queue::fake();$worker->tickOperations();$advance(61);$worker->tickOperations();
                expect(Queue::pushed(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class)->contains(fn($job)=>$job->operationId===$op->id),'Due held order enters the existing queue');
            }
            if(in_array($case,['read_cap','sealed_cap','sealed_error'],true)){
                if($case!=='read_cap'){config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.registration'=>true]);}
                $state->cap=$case==='read_cap';$state->prewireCap=$case==='sealed_cap';$state->prewireError=$case==='sealed_error';
                $worker->operation($op->id);
                same(['held','write_rate_limited','absent'],[$op->fresh()->state,$op->fresh()->safe_code,($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['seal']],'Our cap defers a proven-unsent retry');
                same($before,$state->sends,'Cap cannot send');same($claim,($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['claim_key'],'Cap preserves original claim');
                same($clock->now()->getTimestamp()+1800,$due($op),'Cap schedules the next retry');
                same(0,$unread(),'The bell is read once the order leaves the funds wait for another hold');
                $state->cap=false;$state->prewireCap=false;$state->prewireError=false;$advance(1800);
                if($case==='read_cap'){
                    // No order of the account waits for funds now, so the next one that comes up short rings.
                    $state->funds='1.00';$second=$short('balance-next-placeholder.com');$state->funds='100.00';$rang=2;
                    same(['registrar_balance_insufficient',$noticeBefore+2,1],[$second->safe_code,$notices(),$unread()],'The next order short of funds rings');
                    $advance(61); // The balance just read is a minute old before the first order looks again.
                }
            }
            if($case==='sent_cap'){
                config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.registration'=>true]);
                $state->afterwireCap=true;
            }
            $worker->operation($op->id);$worker->operation($op->id);
            same($before+1,$state->sends,$case.': funds send once without Release hold');
            same($second===null?0:1,$unread(),$case.': the bell stays only while an order waits for funds');
            // The retry backoff paces resends only; a sent order gets its normal status checks.
            $sent=$op->fresh()->acquisitionAttemptFacts()?->sealed();
            if ($case === 'transfer') {
                $delivery = \Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::schedule($op->fresh(),$clock->now()->getTimestamp())['next_read_at'];
                $expectedDelay = \Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::delay(1);
            } else {
                $check=$op->fresh()->policy['status_check']??null; $delivery=$check===null?$clock->now()->getTimestamp():$check['next_at'];
                $expectedDelay = 300;
            }
            $wait=$delivery-$clock->now()->getTimestamp();
            same('reconciliation',\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates::handler($op->fresh(),$clock->now()->setTimestamp((int)$delivery),true,true),'Sent work is selected for status recovery when due');
            same([true,true],[$sent,$delivery!==null&&$wait<=$expectedDelay],$case.': the status check waits '.$wait.'s on its own pacing');
            if($case==='sent_cap'){
                same('sealed',($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['seal'],'A refusal after sending retains the seal');
                expect(!\Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::candidate($op->fresh()),'Possibly sent work cannot retry for balance');
            }
            same($claim,($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['claim_key'],'Automatic retry retains original claim');
            same($funding,$op->fresh()->acquisitionAttempt()->claimFunding(),'Automatic retry retains funding proof');
            expect(!isset($op->fresh()->policy['staff_actions']),'Automatic retry never invents staff history');
            if($second!==null){
                $state->query=OperationClaims::query($second,$second->domain);
                foreach([0,900,1800,3600] as $wait){$advance($wait);Cache::flush();$worker->operation($second->id);$worker->operation($second->id);if($state->sends>$before+1){break;}}
                same([$before+2,0],[$state->sends,$unread()],'The other order goes out too, and then the bell is read: '.$second->fresh()->state.' '.$second->fresh()->safe_code);
            }
        }
    }catch(Throwable $e){$failures[]=$case.': '.$e->getMessage();}
    same($noticeBefore+$rang,$notices(),'Repeated retries do not spam the hold alert');
    $state->cap=false;$state->prewireCap=false;$state->prewireError=false;$state->afterwireCap=false;config(['domains.enom_writes.registration'=>false]);
};
// Funds deadline, funds arriving and a long shortfall.
$cases['funding']=static function()use($retry,$pin,$report):void {
    $pin();$failures=[];
    foreach(['cutoff','funded','short','reason'] as $case){$retry($case,$failures);}
    $report($failures);
};
// The registrar refused the login during the wait, so nobody could see a top-up.
$cases['refused_login']=static function()use($retry,$pin,$report):void {
    $pin();$failures=[];
    foreach(['refused_funded','refused_short'] as $case){$retry($case,$failures);}
    $report($failures);
};
// A paused account, duplicate ticks and a transfer.
$cases['pacing']=static function()use($retry,$pin,$report):void {
    $pin();$failures=[];
    foreach(['paused','two_ticks','transfer'] as $case){$retry($case,$failures);}
    $report($failures);
};
// Our read and send caps before and after the wire, a database error before it, and a lower fresh price.
$cases['caps']=static function()use($retry,$pin,$report):void {
    $pin();$failures=[];
    foreach(['read_cap','sealed_cap','sealed_error','sent_cap','price_drop'] as $case){$retry($case,$failures);}
    $report($failures);
};
// Stored pre-claim balance checks need no staff release; the normal claim creates their first identity.
$cases['stored']=static function()use($fixed,$pin,$report):void {extract($fixed);
    $pin();$failures=[];
    foreach([['usd_balance_required',false],['enom_test_transfer_usd_balance_required',false],['usd_balance_required',true]] as [$oldCode,$claimed]){
        $advance(61);config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.registration'=>true,'domains.enom_writes.transfer'=>true]);
        $op=$new(placeholderComFixtureName('old-balance-'.($oldCode==='usd_balance_required'?'register':'transfer').'-'.($claimed?'claimed':'unclaimed').'-placeholder.com'),true,true,$oldCode==='usd_balance_required'?'register':'transfer');
        config(['domains.enom_writes.registration'=>false]);
        $original=$claimed?$claims->claim($op->id)[0]:null;
        if($original){$claims->finish($original,null,$oldCode);$op=$op->fresh();}
        else{$op=$claims->holdUnclaimed($op->id,$oldCode);}$state->query=OperationClaims::query($op,$op->domain);$state->funds='100.00';$before=$state->sends;$first=count($state->readers);
        try {
        $dispatch->enqueue($op->id);$advance(900);$worker->operation($op->id);$worker->operation($op->id);
        same($before+1,$state->sends,$oldCode.': funded stored hold sends once without a click');
        same('balance',$state->readers[$first]->calls[0]??null,'Stored retry reads balance first');
        expect(isset($op->fresh()->policy['balance_retry']),'Stored hold uses typed retry authority');
        expect(!isset($op->fresh()->policy['staff_actions']),'Stored retry invents no staff event');
        if($original){same(($original->acquisitionAttempt()?->attempt() ?? [])['claim_key'],($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['claim_key'],'Stored claimed retry retains its original claim');}
        }catch(Throwable $e){$failures[]=$oldCode.': '.$e->getMessage();}
    }
    $advance(61);config(['domains.enom_writes.registration'=>true]);$op=$new(placeholderComFixtureName('old-balance-low-placeholder.com'));
    config(['domains.enom_writes.registration'=>false]);$op=$claims->holdUnclaimed($op->id,'usd_balance_required');
    $state->query=OperationClaims::query($op,$op->domain);$state->funds='1.00';$before=$state->sends;
    try {
    $dispatch->enqueue($op->id);$advance(900);$worker->operation($op->id);
    same(['held','registrar_balance_insufficient'],[$op->fresh()->state,$op->fresh()->safe_code],'Stored check discovers an actual shortfall');
    same($clock->now()->getTimestamp()+1800,$due($op),'Stored shortfall schedules the next backoff');same($before,$state->sends,'Stored shortfall cannot send');
    }catch(Throwable $e){$failures[]='stored shortfall: '.$e->getMessage();}
    $report($failures);
};
$cases['reads']=static function()use($fixed,$pin,$report):void {extract($fixed);
    $pin();$failures=[];
    $advance(1);
    activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$offerPorts);
    activeCommerceCostObservations($clock->now(),$clock->now()->modify('+30 days'),$offerPorts);
    // A failed read or missing price retries the same way, with no click and no send, then runs the full fresh preflight.
    $retried=static fn($op)=>$op->fresh()->policy['read_retries']??0;
    foreach(['read'=>['available',null,true,'registrar_read_failed'],'price'=>['priced',false,true,'registrar_price_missing'],'balance_read'=>['funds',null,'100.00','registrar_read_failed']] as $case=>[$edge,$broken,$healthy,$code]){
        $advance(61);config(['domains.enom_writes.registration'=>true]);$op=$new(placeholderComFixtureName('retry-'.str_replace('_','-',$case).'-placeholder.com'));
        config(['domains.enom_writes.registration'=>false]);$state->query=OperationClaims::query($op,$op->domain);$state->funds='100.00';$state->price='6.00';$state->$edge=$broken;$noticeBefore=$notices();$before=$state->sends;
        try {
        $worker->operation($op->id);$held=$op->fresh();
        same(['held',$code,'absent',1],[$held->state,$held->safe_code,($held->acquisitionAttempt()?->attempt() ?? [])['seal'],$retried($op)],$case.': refusal is proven unsent');
        same(['read'=>['step'=>'availability','cause'=>'incomplete'],'balance_read'=>['step'=>'balance','cause'=>'incomplete']][$case]??null,$held->policy['read_failure']??null,$case.': the hold names the failed check');
        same($clock->now()->getTimestamp()+900,$due($op),$case.': first retry uses the balance backoff');
        $advance(900);$worker->operation($op->id);
        same(['held',$code,2],[$op->fresh()->state,$op->fresh()->safe_code,$retried($op)],$case.': still failing keeps its real cause');
        same($clock->now()->getTimestamp()+1800,$due($op),$case.': next retry backs off');
        $state->$edge=$healthy;$advance(1800);$worker->operation($op->id);$worker->operation($op->id);
        same($before+1,$state->sends,$case.': a healed read sends once without a click');expect(!isset($op->fresh()->policy['read_failure']),$case.': a healed read drops the failed check');
        same([($held->acquisitionAttempt()?->attempt() ?? [])['claim_key'],$held->acquisitionAttempt()->claimFunding()],[($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['claim_key'],$op->fresh()->acquisitionAttempt()->claimFunding()],$case.': retry keeps the original claim audit');
        expect(!isset($op->fresh()->policy['staff_actions']),$case.': retry invents no staff history');
        same($noticeBefore,$notices(),$case.': a read that recovers pages nobody');
        }catch(Throwable $e){$failures[]=$case.': '.$e->getMessage();}
        $state->available=true;$state->priced=true;$state->funds='100.00';
    }
    // Past the quick retries a failed read retries daily and pages nobody. Each try runs the full fresh preflight:
    // a healed price read sends once, and a name taken meanwhile meets its own refusal and is never sent.
    // A read that fails after a funds shortage starts its own streak: staff never see the shortage's date as the failure's start.
    $advance(61);config(['domains.enom_writes.registration'=>true]);$op=$new(placeholderComFixtureName('retry-streak-placeholder.com'));
    config(['domains.enom_writes.registration'=>false]);$state->query=OperationClaims::query($op,$op->domain);$state->price='6.00';
    try {
    $state->funds='1.00';$worker->operation($op->id);same('registrar_balance_insufficient',$op->fresh()->safe_code,'streak: the order first waits for funds');
    $state->funds='100.00';$state->priced=false;$advance(900);$worker->operation($op->id);$worker->operation($op->id);
    Illuminate\Support\Facades\Auth::setUser($staff);$notice=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh());
    same(['registrar_price_missing',1,$clock->now()->getTimestamp()],[$op->fresh()->safe_code,$notice['read_tries']??null,$notice['failing_since']??null],'streak: the failed read dates from itself, not the shortage');
    // A local review ends the streak: once the account is back, the next failed read counts from one again.
    $advance($due($op)-$clock->now()->getTimestamp());$worker->operation($op->id);$worker->operation($op->id);same(2,$retried($op),'streak: a second failed read counts');
    App\Models\Server::whereKey($op->server_id)->update(['enabled'=>false]);$advance($due($op)-$clock->now()->getTimestamp());$worker->operation($op->id);
    same('balance_retry_authority_changed',$op->fresh()->safe_code,'streak: an unavailable account goes to local review');
    App\Models\Server::whereKey($op->server_id)->update(['enabled'=>true]);$advance($due($op)-$clock->now()->getTimestamp());$worker->operation($op->id);$worker->operation($op->id);
    $notice=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh());
    same(['registrar_price_missing',1,$clock->now()->getTimestamp()],[$op->fresh()->safe_code,$notice['read_tries']??null,$notice['failing_since']??null],'streak: after the review the failed read counts from one, dated now');
    // A daily try past the funds deadline is not promised, and the schedule predicts no outcome.
    $deadline=AcquisitionResult::continuation($op->fresh())->deadlineAt;$row=$op->fresh();$p=$row->policy;$p['read_retries']=BalanceRetries::READ_LIMIT-1;$row->policy=$p;
    DB::table('domains_operations')->where('id',$op->id)->update(['policy'=>$row->getAttributes()['policy']]);
    $advance($deadline-43200-$clock->now()->getTimestamp());$worker->operation($op->id);$worker->operation($op->id);
    expect(is_int($deadline)&&$due($op)>$deadline,'streak: the daily try falls past the funds deadline');
    $notice=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh());same(null,$notice['next_try']??null,'streak: no try is promised past the funds deadline');
    foreach([$notice['title']??'',(string)\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::reason($op->fresh())] as $words){
        expect(!str_contains($words,Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($deadline))&&!str_contains($words,Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($due($op))),'streak: the detail and the list predict nothing past the funds deadline');
    }
    }catch(Throwable $e){$failures[]='streak: '.$e->getMessage();}
    $state->priced=true;
    // A healed quote above the paid price meets the price refusal.
    foreach(['price'=>['priced',false,true,'registrar_price_missing',1,'pending','6.00'],'taken'=>['available',null,false,'registrar_read_failed',0,'held','6.00'],
        'higher'=>['priced',false,true,'registrar_price_missing',0,'held','6.01']] as $case=>[$edge,$broken,$healed,$code,$sends,$end,$healedPrice]){
        $advance(61);config(['domains.enom_writes.registration'=>true]);$op=$new(placeholderComFixtureName('retry-daily-'.$case.'-placeholder.com'));
        config(['domains.enom_writes.registration'=>false]);$state->query=OperationClaims::query($op,$op->domain);$state->funds='100.00';$state->price='6.00';$noticeBefore=$notices();$before=$state->sends;
        try {
        $state->$edge=$broken;$worker->operation($op->id);$readAt=$clock->now()->getTimestamp();
        foreach(range(2,BalanceRetries::READ_LIMIT) as $count){$advance(21600);$worker->operation($op->id);same($count,$retried($op),$case.': each failed read counts');}
        same(['held',$code,true],[$op->fresh()->state,$op->fresh()->safe_code,BalanceRetries::pending($op->fresh())],$case.': past the quick retries the read keeps its cause and retries');
        same($clock->now()->getTimestamp()+BalanceRetries::DAILY_WAIT,$due($op),$case.': the next try is a day later');
        $advance(BalanceRetries::DAILY_WAIT);$worker->operation($op->id);
        same([BalanceRetries::READ_LIMIT+1,$clock->now()->getTimestamp()+BalanceRetries::DAILY_WAIT],[$retried($op),$due($op)],$case.': a daily read that fails tries again a day later');
        same(0,$notices()-$noticeBefore,$case.': a daily retry pages nobody');
        Illuminate\Support\Facades\Auth::setUser($staff);
        same([BalanceRetries::READ_LIMIT+1,$readAt],[\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh())['read_tries']??null,
            \Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh())['failing_since']??null],$case.': the tries count from the first failed read');
        $state->$edge=$healed;$state->premium=$case==='taken'?null:false;$state->price=$healedPrice;$advance(BalanceRetries::DAILY_WAIT);$worker->operation($op->id);$worker->operation($op->id);
        same([$before+$sends,$end],[$state->sends,$op->fresh()->state],$case.': the healed read runs the full checks');
        if($case!=='price'){same(['taken'=>'name_unavailable','higher'=>'registrar_price_increased'][$case],$op->fresh()->safe_code,$case.': a changed answer meets its own refusal');}
        if($case==='taken'){
            // The registrar answers a taken name with no price class. The payment comes back without staff.
            $cash=App\Models\Credit::where('user_id',$user->id)->sum('amount');
            app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class)->closeRefused($account);
            same(['rejected','cancelled'],[$op->fresh()->state,$op->domain->service->fresh()->status],'A taken name ends the paid order');
            expect(App\Models\Credit::where('user_id',$user->id)->sum('amount')>$cash,'The payment is returned');
        }
        }catch(Throwable $e){$failures[]='daily '.$case.': '.$e->getMessage();}
        $state->premium=false;$state->available=true;$state->priced=true;$state->price='6.00';$state->funds='100.00';
    }
    $state->available=true;
    // A check with no reply keeps checking at the cap after the quick checks, pages nobody, and sends once when it heals.
    $noReply=static function(string $name)use($advance,$new,$state,$worker):Paymenter\Extensions\Servers\Domains\Models\Operation {
        $advance(61);config(['domains.enom_writes.registration'=>true]);$op=$new(placeholderComFixtureName($name));
        config(['domains.enom_writes.registration'=>false]);$state->query=OperationClaims::query($op,$op->domain);$state->funds='100.00';$state->noReply=true;
        $worker->operation($op->id);return $op;
    };
    $op=$noReply('retry-no-reply-placeholder.com');$noticeBefore=$notices();$before=$state->sends;
    try {
    same('no_reply',$op->fresh()->policy['read_failure']['cause']??null,'The hold names a check with no reply');
    foreach(range(2,BalanceRetries::READ_LIMIT+1) as $count){$advance(21600);$worker->operation($op->id);same($count,$retried($op),'Each check with no reply counts');}
    expect(BalanceRetries::pending($op->fresh()),'No reply keeps checking after the quick checks');same(0,$notices()-$noticeBefore,'No page while a check is coming');
    $state->noReply=false;$advance(21600);$worker->operation($op->id);$worker->operation($op->id);
    same($before+1,$state->sends,'A healed check sends once without a click');
    }catch(Throwable $e){$failures[]='no reply heals: '.$e->getMessage();}
    $op=$noReply('retry-no-reply-limit-placeholder.com');$noticeBefore=$notices();$before=$state->sends;
    try {
    // One automatic readmission, then the saved count skips to the last slow checks.
    $advance(21600);$worker->operation($op->id);$old=$op->fresh();$policy=$old->policy;$policy['read_retries']=BalanceRetries::READ_RECOVERY_LIMIT-2;$old->policy=$policy;
    DB::table('domains_operations')->where('id',$op->id)->update(['policy'=>$old->getAttributes()['policy']]);
    $advance(21600);$worker->operation($op->id);expect(BalanceRetries::pending($op->fresh()),'The last slow check is still coming');
    $advance(21600);$worker->operation($op->id);
    same([BalanceRetries::READ_RECOVERY_LIMIT,true,$clock->now()->getTimestamp()+BalanceRetries::DAILY_WAIT,0,$before],[$retried($op),BalanceRetries::pending($op->fresh()),$due($op),$notices()-$noticeBefore,$state->sends],'Past the slow checks a check with no reply retries daily, pages nobody and never sends');
    }catch(Throwable $e){$failures[]='no reply limit: '.$e->getMessage();}
    $state->noReply=false;
    $report($failures);
};
// An old catch-all hold proves nothing. One fresh look, with no click, finds the real answer, and only then may this code mean what it says.
$cases['legacy']=static function()use($fixed,$pin,$report):void {extract($fixed);
    $pin();$failures=[];
    $legacy=static function(string $name)use($new,$worker,$state,$advance,$clock):Paymenter\Extensions\Servers\Domains\Models\Operation {
        $advance(61);config(['domains.enom_writes.registration'=>true]);$op=$new(placeholderComFixtureName($name));config(['domains.enom_writes.registration'=>false]);
        $state->query=OperationClaims::query($op,$op->domain);$state->available=null;$state->funds='100.00';$state->price='6.00';$worker->operation($op->id);$state->available=true;
        $old=$op->fresh();$policy=$old->policy;unset($policy['balance_retry'],$policy['read_retries']);$old->policy=$policy;
        DB::transaction(static function () use ($op,$old,$clock): void {
            DB::table('domains_operations')->where('id',$op->id)->update(['safe_code'=>'write_acceptance_required','policy'=>$old->getAttributes()['policy']]);
            AcquisitionResult::schedule($op, AcquisitionLane::BalanceWait, $clock->now()->getTimestamp()+900);
        });
        return $op->fresh();
    };
    foreach(['sends'=>[true,'pending','registration_evidence_required',1],'taken'=>[false,'held','name_unavailable',0],'read'=>[null,'held','registrar_read_failed',0]] as $case=>[$available,$end,$code,$sent]){
        $op=$legacy('legacy-'.$case.'-placeholder.com');$claim=($op->acquisitionAttempt()?->attempt() ?? [])['claim_key'];$before=$state->sends;Illuminate\Support\Facades\Auth::setUser($staff);
        try {
        $notice=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op);
        same([null,null],[$notice['action']??null,$notice['link']??null],$case.': waiting words claim no cause and offer no click');
        Queue::fake();$worker->tickOperations();$advance(61);$worker->tickOperations();
        same(0,Queue::pushed(\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,fn($job)=>$job->operationId===$op->id)->count(),$case.': the runtime scan waits until the saved due time');
        $advance(839);$worker->tickOperations();
        same(1,Queue::pushed(\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,fn($job)=>$job->operationId===$op->id)->count(),$case.': the runtime scan wakes the due row');
        $state->available=$available;$worker->operation($op->id);$worker->operation($op->id);$state->available=true;$after=$op->fresh();
        same([$end,$code,$sent,$claim],[$after->state,$after->safe_code,$state->sends-$before,($after->acquisitionAttempt()?->attempt() ?? [])['claim_key']],$case.': one look replaces the old code with the real answer');
        }catch(Throwable $e){$failures[]='legacy '.$case.': '.$e->getMessage();}
    }
    // After that look this code comes only from a real acceptance check, so a new hold keeps its meaning and waits for its fix.
    $after=$op->fresh();
    DB::transaction(static function () use ($op): void {
        DB::table('domains_operations')->where('id',$op->id)->update(['safe_code'=>'write_acceptance_required']);
        AcquisitionResult::schedule($op, null, null);
    });
    $after=$op->fresh();
    expect(!BalanceRetries::legacyHold($after)&&!BalanceRetries::pending($after),'A second look is never scheduled');
    same('registrars',\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($after)['link'],'A hold from current code keeps its meaning');
    $report($failures);
};
nativeFixtureCases($cases,compact('clock','state','staff','account','binding','user','registry','freshBindings','precheck','rdap','registration','transfer','ports','offerPorts','worker','dispatch','claims'));
echo "Automatic balance retry: funding, backoff, pause and duplicate ticks passed.\n";
$nativeSuccessful=true;
