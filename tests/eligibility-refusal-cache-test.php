<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native cart, real parser/transport, synthetic wire only.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/storefront.php';
require __DIR__.'/Support/enom-wire.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Log, RateLimiter};
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier, Clock};
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\{CartAdmission, CartHandoffFailure};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
require dirname(__DIR__).'/Domains/routes/web.php';
extract(commerceFixture(true));
$registry = new RegistrarRegistry;
$registry->register('enom', ['token'], new class implements AccountVerifier {
    public function verify(Environment $environment, #[SensitiveParameter] array $credentials): string { return $credentials['token']; }
}, static fn ($binding, $credentials) => new Driver(new ReadAdapter($binding, $credentials['token'], 'synthetic'), ['com']));
$bindings = new AccountBindings($registry); app()->instance(Clock::class, $clock);
$eligibility = activeFixtureEligibility($bindings, $clock, $offers);
$store = activeFixtureStorefront($offers, $native, $bindings, $eligibility, $clock);
$controller = new StorefrontController($store); storefrontViews();
(activeFixtureAdmission($native, $offers, $eligibility))->boot();
 config(['domains.enom_test_sends_per_day' => 200, 'domains.enom_test_sends_per_minute' => 100000]);
$user=commerceUser();$identity=['user_id'=>$user->id];$name='cached-refusal-placeholder.com';
$selection=$offers->selection('com','register',1);
resetWire(['reply'=>static fn()=>'<interface-response><Command>Check</Command><ErrCount>1</ErrCount><Done>true</Done><errors><Err1>Private synthetic detail</Err1></errors><RRPCode>115</RRPCode></interface-response>']);
$errors=[];$contexts=[];for($i=0;$i<2;$i++){try{$eligibility->observe($name,$selection,$identity);$errors[]='Read unexpectedly accepted';}
 catch(DomainException $e){foreach(['search','cart_handoff','checkout_check']as$phase){$contexts[$i][$phase]=CartHandoffFailure::context($e,$phase);}if(!$e instanceof \Paymenter\Extensions\Servers\Domains\Registration\Checkout\EligibilityUnconfirmed||$e->registrarCode!=='115'){$errors[]='Cached refusal loses validated registrar code';}}}
if(($contexts[0]??null)!==($contexts[1]??null)){$errors[]='Cached refusal changes safe diagnostic context';}
same(1,count($GLOBALS['enomWire']['forms']),'Repeated refusal uses one provider read');expect($errors===[],implode('; ',$errors));
// A database error is not the registrar's refusal: the cart check ends with it and keeps nothing, and search shows a name it couldn't check.
$limiter=new class implements \Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter {
    public bool $down=true;
    public function acquire(\Paymenter\Extensions\Servers\Domains\Data\AccountBinding $binding,\Paymenter\Extensions\Servers\Domains\Data\RequestOrigin $origin):string{return $this->down?throw new PDOException('Synthetic lock timeout'):'lease';}
    public function release(\Paymenter\Extensions\Servers\Domains\Data\AccountBinding $binding,\Paymenter\Extensions\Servers\Domains\Data\RequestOrigin $origin,string $token):void{}
};
app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class,new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime);
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,$limiter);
resetWire(['reply'=>static fn()=>'<interface-response><Command>Check</Command><ErrCount>0</ErrCount><Done>true</Done><RRPCode>210</RRPCode></interface-response>']);
$search=static function(string $name)use($controller):string {
    $r=Request::create('/domains/check','POST',['names'=>[['domain'=>$name]]]);$r->setLaravelSession(app('request')->session());$r->request->set('_request_key',FormKeys::issue($r,'search'));
    $response=$controller->check($r);same(200,$response->getStatusCode(),'The search page still answers');return $response->getData(true)['rows'][0]['status'];
};
$name='database-error-placeholder.com';$thrown=null;try{$eligibility->observe($name,$selection,$identity);}catch(Throwable $e){$thrown=$e::class;}
same([PDOException::class,'error',0],[$thrown,$search($name),count($GLOBALS['enomWire']['forms'])],'Nothing was asked, so nothing is answered for the registrar');
$limiter->down=false;$thrown=null;try{$eligibility->observe($name,$selection,$identity);}catch(Throwable $e){$thrown=$e::class;}
same(1,count($GLOBALS['enomWire']['forms']),'The next check asks the registrar at once');
$nativeSuccessful=true;echo "Cached typed registrar refusal passed\n";
