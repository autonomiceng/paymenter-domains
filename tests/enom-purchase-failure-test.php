<?php
// A real admitted Purchase must retain only safe failure facts. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom {
    function curl_errno($handle): int { return $GLOBALS['failureErrno'] ?? 0; }
}
namespace {
require __DIR__.'/Support/registration-fixture.php';
require __DIR__.'/Support/enom-wire.php';
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{Environment, Money};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, OperationClaims};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountReadBudget, BalanceReads, ProviderSendGuard, WriteAcceptance, WriteFeatures,
};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestRegistration, TestReservationPolicy};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestCallLimit, EnomTestCalls};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
app()->instance(Clock::class,$clock);app()->instance(Runtime::class,new Runtime);
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,new AccountReadBudget($clock));
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
$binding=$bindingFor(0);
BalanceReads::record($binding,new Money('100.00','USD'),$clock->now(),'manual');
enomTestSite();config(['domains.enom_test_sends_per_day'=>1000,'domains.enom_test_sends_per_minute'=>100000]);
expect(EnomTestRegistration::enabled($binding)&&EnomTestTransfer::enabled($binding),'Real TEST registration and transfer policy enabled');
$factory=RuntimeFactory::make($binding,$freshBindings,$clock,new WriteFeatures(registration:true),new WriteAcceptance($binding,true,true,25,catalogue: $GLOBALS['caps']??null),new RenewalAcceptance($binding),
    new TransferPrecheck(new Rdap(static fn()=>null)),static fn()=>['uid'=>'account-enom','token'=>'SYNTHETIC-TOKEN']);
$wire=(new ReflectionFunction($factory))->getStaticVariables()['wire'];
$exchange=(new ReflectionMethod($wire,'exchange'))->invoke($wire,'registration');
$transfer=(new ReflectionMethod($wire,'exchange'))->invoke($wire,'transfer');
// Preflight reads stay on the fixture's socket-free registrar, so only the write reaches the counted wire.
$preflightRegistry=new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$read=static fn($b,$c)=>$registry->reader($b,$c);
$preflightRegistry->register('enom',['token'],$verifier,$read,registrationPreflightFactory:$read);
$preflightBindings=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($preflightRegistry);
$features=new WriteFeatures(registration:true);$accepted=new WriteAcceptance($binding,true,true,25,catalogue: $GLOBALS['caps']??null);
$protocol=new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Registration($binding,$exchange);
$fresh=new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistrationPreflight($preflightBindings,$features,$accepted);
$bridge=new \Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationBridge($binding,$features,$accepted,static function()use(&$engine){return $engine;},$protocol);
$engine=new \Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations($claims,$fresh,$bridge,$clock);
Cache::forget('domains-write-slot:'.$binding->fingerprint);
$purchaseForms=static fn():int=>count(array_filter($GLOBALS['enomWire']['forms'],fn($p)=>$p['Command']==='Purchase'));
$accepts=static fn($p)=>'<interface-response><Command>'.$p['Command'].'</Command><ErrCount>0</ErrCount><Done>true</Done><RRPCode>200</RRPCode><OrderID>1234</OrderID><ExpirationDate>2027-10-18</ExpirationDate></interface-response>';

require __DIR__.'/Support/staff-panel.php';staffPanel();
$sends=static fn():int=>TestReservationPolicy::usage('account-enom')['day'];
$releaser=staffUser(['admin.domains.view','admin.domains.manage',StaffOperationReview::permission('release')]);
$release=static function($op)use($releaser,$clock):void {
    $key=StaffOperationReview::ticket($releaser->id,$op->domain_id,$op->id,'release',StaffOperationReview::stamp($op,$op->domain->fresh()),$clock);
    (new StaffOperations($clock))->run($releaser,$op->domain_id,$op->id,'release',$key,'Release the held request');
};
// Our send switch refuses a sealed Purchase: nothing is sent or counted, its message is not stored, and the request sends once later.
$op=$new(placeholderComFixtureName('guard-held-placeholder.com'));$used=$sends();
config(['domains.provider_send_guard'=>static function():void{throw new RuntimeException('PRIVATE-DEPLOYMENT-REASON');}]);
$logged=[];\Illuminate\Support\Facades\Log::listen(static function($event)use(&$logged):void{$logged[]=[$event->message,array_map(static fn($value)=>$value instanceof Throwable?(string)$value:$value,$event->context)];});
resetWire();$result=$runRegistration($op)->fresh();
same([[],$used,'held'],[$GLOBALS['enomWire']['forms'],$sends(),$result->state],'A refused Purchase sends nothing, uses no allowance and is held');
$ledger=retainedLedger($op->id);$ledger['evidence']=array_map(static fn(array $row)=>OperationAttempts::decodeEvidence($row['evidence']),$ledger['evidence']);
$stored=json_encode([array_map(static fn($name)=>$result->getAttribute($name),array_keys($result->getAttributes())),$ledger],JSON_THROW_ON_ERROR);
expect(!str_contains($stored,'PRIVATE-DEPLOYMENT-REASON'),'Nothing of the switch message is stored');
$caught=[];foreach(['enom','namesilo'] as $registrar){try{ProviderSendGuard::beforeSend($registrar,'test','Purchase');}catch(Throwable $e){for(;$e!==null;$e=$e->getPrevious()){$caught[]=$e->getMessage();}}}
expect(count($caught)>=2&&!str_contains(json_encode([$logged,$caught],JSON_THROW_ON_ERROR),'PRIVATE-DEPLOYMENT-REASON'),'The switch message reaches neither the log nor the refusal a caller gets');
$release($result);config(['domains.provider_send_guard'=>null]);$clock->instant=$clock->now()->modify('+61 seconds');Cache::flush();
resetWire(['reply'=>$accepts]);same('pending',$runRegistration($op->fresh())->state,'The released request sends once the switch is back');
same(1,$purchaseForms(),'Exactly one Purchase across the refusal and the retry');
// An Enom cap error after the Purchase left keeps it possibly sent: staff release refuses and nothing is sent again.
$clock->instant=$clock->now()->modify('+61 seconds');Cache::flush();
$sent=$new(placeholderComFixtureName('limit-after-send-placeholder.com'));
resetWire(['reply'=>$accepts,'during'=>static function(array $form)use($sends):void {
    if($form['Command']==='Purchase'){config(['domains.enom_test_sends_per_day'=>$sends()]);TestReservationPolicy::admit(Environment::Test,'account-enom','GetOrderDetail');}
}]);
$result=$runRegistration($sent)->fresh();
same([1,'possibly_sent'],[$purchaseForms(),($result->acquisitionAttempt()?->attempt() ?? [])['send_state']??null],'A cap error after the Purchase left keeps it possibly sent');
$state=$result->state;try{$release($result);}catch(\Throwable){}
same($state,$sent->fresh()->state,'Staff release refuses a possibly sent Purchase');
config(['domains.enom_test_sends_per_day'=>1000]);$clock->instant=$clock->now()->modify('+61 seconds');Cache::flush();resetWire(['reply'=>$accepts]);
$engine->execute($sent->id);same(0,$purchaseForms(),'A later run never sends the Purchase again');
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.secrets-metadata']);
Illuminate\Support\Facades\Auth::setUser($staff);
foreach ([['timeout',28,200,false],['connect',7,200,false],['tls',60,200,false],['http 503',0,503,false],['parse',0,200,true],['other',0,200,false]] as $index=>[$category,$errno,$status,$parse]) {
    Cache::flush();$clock->instant=$clock->now()->modify('+61 seconds');
    // Each kind of lost reply is its own case. Two in a row would make the account wait, and the next order would not be sent.
    DB::table('domains_read_budgets')->update(['down_since'=>null,'down_until'=>0]);
    $op=$new(placeholderComFixtureName('lost-reply-'.$index.'-placeholder.com'));
    $GLOBALS['failureErrno']=$errno;
    $expectedTimeout=$parse?24900:25000;
    resetWire(['configure'=>$parse?static function():void{$GLOBALS['enomWire']['nanoseconds']=100000000;}:null,'execFail'=>!$parse&&$status===200,'status'=>$status,'chunks'=>['<invalid private="SENTINEL">']]);
    $used=$sends();$result=$runRegistration($op)->fresh();
    Illuminate\Support\Facades\Auth::setUser($staff);
    same(25,$GLOBALS['enomWire']['options'][CURLOPT_LOW_SPEED_TIME],'A quiet Purchase is allowed its full call limit');
    same(['category'=>$category,'timeout_ms'=>$expectedTimeout],($result->acquisitionAttempt()?->attempt() ?? [])['send_failure']??null,'The original attempt keeps the fixed reason and actual call limit');
    same('uncertain',$result->state,'Failure never authorizes another Purchase');
    same(null,($result->acquisitionAttempt()?->attempt() ?? [])['execution'],'Lost reply keeps recorded-null execution');
    same(1,$purchaseForms(),'One Purchase only');
    $engine->execute($op->id);same([1,$used+1],[$purchaseForms(),$sends()],'A lost reply counts once and never authorizes a replay');
    $facts=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::for($result);
    same($category.'; time limit '.$expectedTimeout.' ms',$facts['send_failure']??null,'Staff sees safe send failure');
    $page=Livewire\Livewire::test(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$result->id]);
    $page->assertSee('Registrar reply')->assertSee($category.'; time limit '.$expectedTimeout.' ms')->assertDontSee('SENTINEL');
}
$nativeSuccessful=true;echo "Safe Purchase failure retained and shown without replay or raw response.\n";
}
