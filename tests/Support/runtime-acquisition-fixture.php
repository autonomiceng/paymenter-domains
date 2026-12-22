<?php
// Fresh ZIP composition and native paid work; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/reserved-fixtures.php';
require_once __DIR__.'/offline-acquisition.php';
require __DIR__.'/commerce.php';require __DIR__.'/native-commerce.php';
use Illuminate\Support\Facades\{Cache,DB,Queue};
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier,Clock};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Action,Capabilities,CostUnit,Disposition,DriverResult,Environment,Evidence,Money,QuoteEvidence,ResultReason,SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{RuntimeComposition, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{CheckoutEligibility, InvoiceBinding};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{AcquisitionPort, AcquisitionPorts};
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PriceCatalogue};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Registration,Transfer,Management};
use Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar;
expect(!is_link(base_path('extensions/Servers/Domains')),'Acquisition tests use extracted ZIP bytes');
foreach([AcquisitionPort::class,AcquisitionPorts::class,RuntimeComposition::class] as $type){
    expect(str_starts_with((new ReflectionClass($type))->getFileName(),base_path('extensions/Servers/Domains/')),'Composition is installed runtime');
}
extract(commerceFixture(true,static fn()=>null));
$clock=new class($now) implements Clock {
    public function __construct(public DateTimeImmutable $at){}
    public function now(): DateTimeImmutable {return $this->at;}
};
app()->instance(Clock::class,$clock);
require_once __DIR__.'/installed-module-routing.php';
$offline=static fn()=>throw new LogicException('No exchange supplied to this fixture');
$checkoutCheck=new TransferPrecheck(new Rdap($offline));
[$prices,$native]=installedModuleRouting($bindings,$checkoutCheck);
Queue::fake();
$user=commerceUser();$user->update(['email'=>'acquisition-owner@example.com']);
foreach(['address'=>'1 Synthetic Street','city'=>'Seattle','state'=>'WA','zip'=>'98101','country'=>'US','phone'=>'(206) 555-0100'] as $key=>$value){$user->properties()->create(['key'=>$key,'name'=>$key,'value'=>$value]);}
App\Models\Server::find($tlds[0]->server_id)->settings()->create(['key'=>'domains_transfer_endings','value'=>'com']);
$account=Account::where('server_id',$tlds[0]->server_id)->sole();$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account);
$other=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id',$tlds[1]->server_id)->sole());
$state=(object)['query'=>null,'reads'=>0,'premium'=>false,'writes'=>[],'rdap'=>0];
$registry=new RegistrarRegistry;
$verifier=new class implements AccountVerifier {public function verify(Environment $e,array $c):string{return $c['token'];}};
$reader=static function($b)use($clock,$state){
    same(0,DB::transactionLevel(),'Composition reader runs outside financial locks');$state->reads++;
    $quote=new QuoteEvidence($state->query,new Money($state->query->action===Action::Transfer?'7.00':'6.00','USD'),CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+120 seconds'));
    return new FakeRegistrar($b,new Capabilities($b,[]),new DriverResult($b,Disposition::Accepted,SendState::Sent,ResultReason::Acknowledged,
        new Evidence(quote:$quote,balance:new Money('100.00','USD'),available:true,premium:$state->premium)));
};
$registry->register('enom',['token'],$verifier,$reader,null,false,$reader);
$freshBindings=new AccountBindings($registry);
$precheck=new TransferPrecheck(new Rdap(static function($url)use($state){
    same(0,DB::transactionLevel(),'Transfer RDAP runs outside financial locks');$state->rdap++;
    return ['status'=>200,'body'=>json_encode(str_contains($url,'dns.json')?['services'=>[[['com'],['https://rdap.example.com/']]]]:
        ['objectClassName'=>'domain','ldhName'=>$state->query->name,'status'=>['active'],'events'=>[
            ['eventAction'=>'registration','eventDate'=>'2020-01-01T00:00:00Z'],['eventAction'=>'expiration','eventDate'=>'2027-01-01T00:00:00Z']]])];
}));
$register=new Registration($binding,static function($origin,$command,$p,$timeout)use($state){
    same('Purchase',$command,'Registration has its own fixed protocol spy');same(0,DB::transactionLevel(),'Purchase outside locks');
    expect($timeout>0&&$timeout<=25000,'Bounded purchase deadline');$state->writes[]=['register',$p['SLD'].'.'.$p['TLD']];
    return '<interface-response><Command>Purchase</Command><ErrCount>0</ErrCount><Done>true</Done><RRPCode>200</RRPCode><OrderID>1234</OrderID><ExpirationDate>2027-10-18</ExpirationDate></interface-response>';
});
$transfer=new Transfer($binding,static function($origin,$command,$p,$timeout)use($state){
    same('TP_CreateOrder',$command,'Transfer has its own fixed protocol spy');same(0,DB::transactionLevel(),'Transfer outside locks');
    expect($timeout>0&&$timeout<=25000,'Bounded transfer deadline');$state->writes[]=['transfer',$p['SLD1'].'.'.$p['TLD1']];
    return '<interface-response><Command>TP_CreateOrder</Command><ErrCount>0</ErrCount><Done>true</Done><transferorder><transferorderid>7001</transferorderid><statusid>5</statusid></transferorder></interface-response>';
});
$features=new WriteFeatures(registration:true,transfer:true);$accepted=new WriteAcceptance($binding,true,true,25,catalogue: $GLOBALS['caps']??null);
$renewAccepted=new RenewalAcceptance($binding,true,true,25);$management=new Management($binding,$offline);
$factory=static fn(?WriteFeatures $flags=null)=>RuntimeComposition::make($binding,$freshBindings,$clock,$flags??$features,$accepted,$renewAccepted,$precheck,$register,$transfer,$offline,$management);
$before=[$state->reads,$state->rdap,$state->writes,Account::orderBy('id')->get()->map->getRawOriginal()->all()];
$composition=$factory();
same(array_keys(RuntimePorts::TYPES),array_keys($composition),'Factory supplies exactly seven existing runtime roles');
same($before,[$state->reads,$state->rdap,$state->writes,Account::orderBy('id')->get()->map->getRawOriginal()->all()],'Factory has no provider or processing side effects');
$refused=static function(callable $call,string $message):void{
    try{$call();}catch(DomainException|InvalidArgumentException $error){same($message,$error->getMessage(),'Specific composition refusal');return;}
    throw new RuntimeException('Expected composition refusal: '.$message);
};
$registrationPort=AcquisitionPort::registration($binding,$freshBindings,$clock,$features,$accepted,$register);
$transferPort=AcquisitionPort::transfer($binding,$freshBindings,$clock,$features,$accepted,$transfer,$precheck);
foreach([
    AcquisitionPort::transfer($binding,$freshBindings,$clock,new WriteFeatures(true,true),$accepted,$transfer,$precheck),
    AcquisitionPort::transfer($binding,$freshBindings,$clock,$features,new WriteAcceptance($binding,true,true,25,catalogue: $GLOBALS['caps']??null),$transfer,$precheck),
    AcquisitionPort::transfer($binding,$freshBindings,$clock,$features,$accepted,$transfer,$precheck,offlineRegistrationProfiles($other,new OperationClaims($bindings,$clock),$clock,$offline)),
] as $differentPolicy){$refused(fn()=>new AcquisitionPorts($binding,$registrationPort,$differentPolicy),'Acquisition policy objects differ.');}
$refused(fn()=>AcquisitionPort::registration($binding,$freshBindings,$clock,$features,$accepted,$transfer),'Registration protocol action mismatch.');
try { AcquisitionPort::transfer($binding,$freshBindings,$clock,$features,$accepted,$register,$precheck);throw new RuntimeException('Expected typed transfer refusal'); }
catch (TypeError) {}
$refused(fn()=>new AcquisitionPorts($binding,$transferPort,$transferPort),'Acquisition action mismatch.');
$refused(fn()=>new AcquisitionPorts($binding,$registrationPort,$registrationPort),'Acquisition action mismatch.');
$refused(fn()=>new AcquisitionPorts($other,$registrationPort,$transferPort),'Registrar account binding mismatch.');
$refused(fn()=>AcquisitionPort::registration(new AccountBinding('unavailable',1,Environment::Test,'synthetic'),$freshBindings,$clock,$features,$accepted,$register),'Acquisition registrar unavailable.');
$refused(fn()=>AcquisitionPort::registration($other,$freshBindings,$clock,$features,$accepted,$register),'Registration policy composition is unavailable.');
$refused(fn()=>RuntimeComposition::make($binding,$freshBindings,$clock,$features,$accepted,$renewAccepted,$precheck,$register,$transfer,$offline,new Management($other,$offline)),'Runtime management binding changed.');
// NameSilo requires one exact profile object across acceptance, both preflights and protocols.
$profiles=offlineRegistrationProfiles($other,new OperationClaims($bindings,$clock),$clock,$offline);
$nsAccept=new WriteAcceptance($other,true,true,25,$profiles,catalogue: $GLOBALS['caps']??null);
$nsRegistration=new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Registration($other,$profiles,$offline);
$nsTransfer=new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Transfer($other,$profiles,$offline);
$nsSelector=new AcquisitionPorts($other,AcquisitionPort::registration($other,$bindings,$clock,$features,$nsAccept,$nsRegistration,$profiles),
    AcquisitionPort::transfer($other,$bindings,$clock,$features,$nsAccept,$nsTransfer,$precheck,$profiles));
$wrongProfiles=offlineRegistrationProfiles($other,new OperationClaims($bindings,$clock),$clock,$offline);
$refused(fn()=>AcquisitionPort::registration($other,$bindings,$clock,$features,$nsAccept,$nsRegistration,$wrongProfiles),'Registration policy composition is unavailable.');
$refused(fn()=>AcquisitionPort::transfer($other,$bindings,$clock,$features,$nsAccept,$nsTransfer,$precheck,$wrongProfiles),'Registration policy composition is unavailable.');
$ports=installedRuntimePorts();$ports->register($binding->fingerprint,fn()=>$composition);app()->instance(RuntimePorts::class,$ports);
expect($ports->accepted($account),'Checked factory is locally complete');
same(['register'=>true,'transfer'=>true],$ports->acquisitionGates($account),'Separate action features visible');
$closed=installedRuntimePorts();$closed->register($binding->fingerprint,fn()=>$factory(new WriteFeatures(transfer:true)));
same(['register'=>false,'transfer'=>true],$closed->acquisitionGates($account),'Registration can be off while transfer is on');
$closedReverse=installedRuntimePorts();$closedReverse->register($binding->fingerprint,fn()=>$factory(new WriteFeatures(registration:true)));
same(['register'=>true,'transfer'=>false],$closedReverse->acquisitionGates($account),'Transfer can be off while registration is on');
$wrong=installedRuntimePorts();$bad=$composition;$bad['acquisition']=$nsSelector;$wrong->register($binding->fingerprint,fn()=>$bad);
expect(!$wrong->accepted($account),'Wrong acquisition binding is incomplete even with matching management');
same(['register'=>null,'transfer'=>null],$wrong->acquisitionGates($account),'Wrong binding has no action readiness');
$old=installedRuntimePorts();$legacy=$composition;$legacy['acquisition']=(new ReflectionProperty($registrationPort,'engine'))->getValue($registrationPort);
$old->register($binding->fingerprint,fn()=>$legacy);expect(!$old->accepted($account),'Legacy single-engine acquisition is refused');
Illuminate\Support\Facades\Auth::setUser(App\Models\User::where('email','fixture-enrollment@example.test')->sole());
app()->instance(RuntimePorts::class,$closed);$rows=array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup($account,['label'=>'Active','reason'=>null]),null,'label');
expect($rows['Registrations']['cause']!==null,'Registrations off for the site says so on the row');same(['Not available yet','This site does not offer this yet. Your site admin can turn it on.'],[$rows['Registrations']['value'],$rows['Registrations']['help']],'System checks names a feature that is off in server config');
same('On',$rows['Transfers (Experimental)']['value'],'System checks describes the exact per-action gates');
app()->instance(RuntimePorts::class,$ports);
$inputs=new TransferInputs($clock,new Refunds($clock));
$new=static function(string $name,string $action)use($user,$native,$tlds,$clock,$state,$inputs):Operation{
    Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
    $cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[0],$action),$name);commerceCheckout($user,$cart)->assertHasNoErrors();
    $op=Domain::where('domain',$name)->sole()->operations()->sole();
    DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'paid']);
    App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'succeeded']);
    if($action==='transfer'){
        $inputs->paymentAccepted($op->id);$r=Illuminate\Http\Request::create('/internal-transfer-input','POST',['transfer_code'=>'SyntheticOnly']);
        $r->setUserResolver(fn()=>$user);$inputs->submitCode($r,$op->id);
    }
    $state->query=OperationClaims::query($op,$op->domain);return $op->fresh();
};
