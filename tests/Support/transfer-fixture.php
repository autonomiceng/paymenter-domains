<?php
// Synthetic Enom 444f31c transfer inputs/dispatch scenarios; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/operation-row.php';
require_once __DIR__.'/stored-waits.php';
require dirname(__DIR__).'/native-app.php';
require __DIR__.'/commerce.php';
require_once __DIR__.'/namesilo-account-guard.php';
require_once __DIR__.'/offline-acquisition.php';
require __DIR__.'/native-commerce.php';
require_once __DIR__.'/ready-checkout.php';
require_once __DIR__.'/native-financial-snapshot.php';
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Capabilities, CostUnit, Disposition, DriverResult, Environment, Evidence, Money, QuoteEvidence, ResultReason, SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCalls;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{CheckoutEligibility, InvoiceBinding};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPreflight;
use Paymenter\Extensions\Servers\Domains\Tests\{FakeClock, FakeRegistrar};
if (($transferEnvironment??Environment::Test)===Environment::Live) { config(['app.url'=>'https://domains-tests.invalid']); }
extract(commerceFixture(true,environment:$transferEnvironment??Environment::Test,active:$activeCommerceFixture??true,registrars:$fixtureTransferRegistrars??['enom','namesilo'],nameSiloLocal:$fixtureNameSiloLocal??true)); $clock ??= new FakeClock($now);
// NameSilo-only consumers retain the historical slot used by their genuine transfer callbacks.
if(($fixtureTransferRegistrars??null)===['namesilo']){$tlds=[1=>$tlds[0]];}
$guard=new Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard(new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing(),$clock); $guard->boot();
Carbon\Carbon::setTestNow($now); Carbon\CarbonImmutable::setTestNow($now); \Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
$state = (object) ['query'=>null,'calls'=>[],'reads'=>0,'readers'=>[],'premium'=>false,'available'=>true,'funds'=>'100.00','mode'=>'','profile'=>[], 'id'=>100,'during'=>null,'rdap'=>0,'rdapUnknown'=>false,'rdap404'=>false,'createShape'=>'nested','enomOrigin'=>($transferEnvironment??Environment::Test)===Environment::Live?'https://reseller.enom.com/interface.asp':'https://resellertest.enom.com/interface.asp'];
if (isset($tlds[0]) && ($transferEnvironment??Environment::Test)===Environment::Live) {
    // Synthetic Live reconciliation starts with a transfer approved for this site and login.
    $account=Account::where('server_id',$tlds[0]->server_id)->sole();
    $live=AccountBindings::binding($account);
    $site=config('app.url');
    $proof=['fingerprint'=>$live->fingerprint,'site'=>$site,'confirmed_on'=>$now->format('Y-m-d'),'reference'=>'Offline transfer history',
        'sha256'=>hash('sha256','Synthetic transfer history'),'currency'=>'USD','complete_history'=>true,
        'history'=>['transfer'=>['timezone'=>'America/Los_Angeles','lag'=>0,'retention'=>86400]]];
    config(['domains.enom_identity.environment'=>'live','domains.enom_live.site'=>$site,'domains.enom_live.catalogue'=>true,
        'domains.enom_live.transfer'=>true,'domains.enom_live.accounts'=>[$account->stable_identity=>['fingerprint'=>$live->fingerprint,
            'daily_call_cap'=>1000,'daily_spend_limit_usd'=>'1000.00','evidence'=>$proof]]]);
    \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema::install();
    $activation=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveActivation(new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ActivationEvidence);
    $transferClass=\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer::class;
    $key=\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive::key($live,$transferClass::KEY);
    $approveLiveHistory=static function(int $days)use($account,$activation,$live,$tlds):void{
        config(['domains.enom_live.accounts.'.$account->stable_identity.'.evidence.history.transfer.retention'=>$days*86400]);
        $tlds[0]->server->settings()->updateOrCreate(['key'=>$activation::KEY],
            ['type'=>'string','encrypted'=>true,'value'=>json_encode($activation->receiptFor($live),JSON_THROW_ON_ERROR)]);
    };
    $approveLiveHistory(1);
    $tlds[0]->server->settings()->updateOrCreate(['key'=>$key],
        ['type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$live->fingerprint,...$transferClass::protocol($live)],JSON_THROW_ON_ERROR)]);
    // A NameSilo seller sits inside the same Live site: listed, approved, with Transfers and DNS on.
    if (isset($tlds[1])) {
        approvedNameSiloLiveFixture($tlds[1]->server_id);
        config(['domains.namesilo_live.catalogue'=>true,'domains.namesilo_live.transfer'=>true,'domains.namesilo_live.management'=>true]);
        $tlds[1]->server->settings()->updateOrCreate(['key'=>'domains_namesilo_transfer'],
            ['type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>AccountBindings::binding(Account::where('server_id',$tlds[1]->server_id)->sole())->fingerprint,'enabled'=>true],JSON_THROW_ON_ERROR)]);
    }
}
$rdap = new Rdap(static function ($url) use ($state): array {
    same(0, DB::transactionLevel(), 'RDAP outside financial locks'); $state->rdap++;
    if ($state->rdapUnknown) { throw new RuntimeException('Synthetic offline failure'); }
    if ($state->rdap404 && !str_contains($url,'dns.json')) { return ['status'=>404,'body'=>'']; }
    return ['status'=>200, 'body'=>json_encode(str_contains($url,'dns.json') ? ['services'=>[[['com','us','app'],['https://rdap.example.com/']]]]
        : ['objectClassName'=>'domain','ldhName'=>$state->query?->name ?? 'example.com','status'=>['active'],'nameservers'=>array_map(fn($host)=>['ldhName'=>$host],$state->nameservers??['ns1.provider.example','ns2.provider.example']),'events'=>[
            ['eventAction'=>'registration','eventDate'=>'2020-01-01T00:00:00Z'],['eventAction'=>'expiration','eventDate'=>'2027-01-01T00:00:00Z']]])];
});
$checkoutTransfer=new TransferPrecheck(new Rdap(fn()=>throw new RuntimeException('Synthetic checkout lookup')));
require_once __DIR__.'/offer-commerce.php';
$eligibility=activeFixtureEligibility($bindings,$clock,$offers,$checkoutTransfer);
$admission=activeFixtureAdmission($native,$offers,$eligibility);
$invoiceBinding = new InvoiceBinding($admission,$native,$clock);
app()->instance(InvoiceBinding::class,$invoiceBinding);
$admission->boot(); $invoiceBinding->boot();
$user = commerceUser(); $user->update(['email'=>'transfer-owner@example.com']);
foreach (['address'=>'1 Synthetic Street','city'=>'Seattle','state'=>'WA','zip'=>'98101','country'=>'US','phone'=>'(206) 555-0100'] as $key=>$value) { $user->properties()->create(['key'=>$key,'name'=>$key,'value'=>$value]); }
$refunds = new Refunds($clock); $inputs = new TransferInputs($clock,$refunds);
// Build a retained native checkout when checkout itself is outside the case under test.
$historicalTransfer = static function(string $name,int $i)use($user,$native,$prices,$tlds,$clock):Operation {
    return DB::transaction(static function()use($name,$i,$user,$native,$prices,$tlds,$clock):Operation {
        $t=$tlds[$i];$product=$native->product($t,'transfer');$plan=$native->annualPlan($product);
        $price=$prices->current($t->server_id,$t->account_fingerprint,$t->tld,'transfer',1,'USD',$clock->now());
        $renew=$prices->current($t->server_id,$t->account_fingerprint,$t->tld,'renew',1,'USD',$clock->now());
        $snapshot=static fn($p)=>[...get_object_vars($p),'observedAt'=>$p->observedAt->format(DATE_ATOM),'freshUntil'=>$p->freshUntil->format(DATE_ATOM)];
        $decimal=static fn($v)=>\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RetailLine::decimal($v);
        $order=App\Models\Order::withoutEvents(fn()=>App\Models\Order::create(['user_id'=>$user->id,'currency_code'=>'USD']));
        $service=App\Models\Service::withoutEvents(fn()=>App\Models\Service::create(['order_id'=>$order->id,'product_id'=>$product->id,'plan_id'=>$plan->id,
            'user_id'=>$user->id,'currency_code'=>'USD','quantity'=>1,'price'=>$decimal($renew->retail),'status'=>'pending','label'=>$name,'expires_at'=>null]));
        App\Models\Property::withoutEvents(fn()=>$service->properties()->create(['key'=>'domain','value'=>$name]));
        $invoice=App\Models\Invoice::withoutEvents(fn()=>App\Models\Invoice::create(['user_id'=>$user->id,'currency_code'=>'USD','status'=>'pending','due_at'=>$clock->now()]));
        $item=App\Models\InvoiceItem::withoutEvents(fn()=>$invoice->items()->create(['description'=>'Historical synthetic transfer','price'=>$decimal($price->retail),'quantity'=>1,'reference_type'=>$service->getMorphClass(),'reference_id'=>$service->id]));
        $checkout=['total'=>$decimal($price->retail),'tax'=>'0.00','discount'=>'0.00','net'=>$decimal($price->retail),'name'=>$name,
            'user_id'=>(int)$user->id,'order_id'=>(int)$order->id,'service_id'=>(int)$service->id,'product_id'=>(int)$product->id,'plan_id'=>(int)$plan->id,
            'annual_plan_id'=>(int)$plan->id,'annual_price'=>$decimal($renew->retail),'invoice_id'=>(int)$invoice->id,'invoice_item_id'=>(int)$item->id,'term'=>1,'action'=>'transfer','currency'=>'USD'];
        $domain=\Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations::reserve(['service_id'=>$service->id,'user_id'=>$user->id,'domain'=>$name,
            'server_id'=>$t->server_id,'registrar_key'=>$t->registrar_key,'account_fingerprint'=>$t->account_fingerprint,'authority_generation'=>1,
            'status'=>'transfer_pending','snapshot'=>['checkout'=>$checkout],'renewal_policy'=>$snapshot($renew)],[$t->tld]);
        $op=Operation::create(operationRow(['domain_id'=>$domain->id,'service_id'=>$service->id,'server_id'=>$t->server_id,'registrar_key'=>$t->registrar_key,
            'account_fingerprint'=>$t->account_fingerprint,'authority_generation'=>1,'operation_key'=>'invoice-item:'.$item->id,
            'action'=>'transfer','term'=>1,'funding_basis'=>'paid_invoice',...StoredWait::seed('payment'),
            'policy'=>[\Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEvidence::DIGEST=>\Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEvidence::digest($domain,$checkout),'price'=>$snapshot($price)],'cost'=>['estimated'=>$price->wholesale,'currency'=>'USD','unit'=>'term_total'],
            'payload'=>\Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup::forOrder($t,\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::collect($user),'transfer',0,null)],$item));
        InvoiceBinding::requireIdentity($op,$domain,$service,$invoice,$item);return $op;
    });
};
$prepareTransfer = static function (Operation $op, bool $paid = true, bool $code = true, bool $complimentary = false) use ($inputs,$state,$user): Operation {
    $name = $op->domain->domain;
    // Each phase checks the outcome it leaves, with no registrar send: checkout unpaid, native payment missing its code,
    // then the code saved before payment, or released to the worker once paid.
    $sends=static fn()=>$state->calls;
    if ($complimentary) { StoredWait::missingCode($op)->check('Complimentary checkout leaves '.$name.' waiting for its code'); }
    else { StoredWait::unpaid($op,'pending')->check('Checkout leaves '.$name.' unpaid'); }
    if ($paid) { checkedWait(StoredWait::missingCode($op),static function()use($op,$inputs):void{App\Helpers\ExtensionHelper::addPayment($op->invoice_id,null,$op->amount);$inputs->paymentAccepted($op->id);},$sends,'Paid '.$name.' waits for its code'); }
    if ($code) { $r = Illuminate\Http\Request::create('/internal-transfer-input','POST',['transfer_code'=>'SyntheticOnly']); $r->setUserResolver(fn()=>$user); $submit=static fn()=>$inputs->submitCode($r,$op->id);
        if ($paid || $complimentary) { checkedWait(StoredWait::codeQueued($op),$submit,$sends,'Saving the code for paid '.$name.' releases it with no attempt'); }
        else { checkedWait(StoredWait::codeBeforePayment($op),$submit,$sends,'Saving the code for unpaid '.$name.' claims nothing'); } }
    if ($op->registrar_key === 'namesilo') { $op->refresh()->update(['payload'=>[...$op->payload,'privacy'=>false]]); }
    $state->query = OperationClaims::query($op,$op->domain); return $op->fresh();
};
$startsWithRetainedTransfer = $fixtureRetainedTransfer ?? false;
$newTransfer = static function ($name, int $i=0, bool $paid=true, bool $code=true) use ($user,$native,$admission,$fixturePorts,$tlds,$prepareTransfer,$historicalTransfer,$startsWithRetainedTransfer): Operation {
    if (class_exists(FixtureSetup::class, false)) { $fixtureTimer = new FixtureSetup; }
    if ($tlds[$i]->registrar_key === 'enom') { fixtureTestTransfers($tlds[$i]->server_id); }
    $policy = DB::table('domains_sales_policies')->where('tld','com')->first();
    if ((int) $policy->server_id !== $tlds[$i]->server_id) { activeFixtureSeller($fixturePorts,'com',$policy->revision,$tlds[$i]->server_id,true,true); }
    $complimentary=false;
    if($startsWithRetainedTransfer||Account::where('server_id',$tlds[$i]->server_id)->sole()->environment==='live'){$op=$historicalTransfer($name,$i);}
    else{$cart = commerceCart($user); commerceAdd($cart,$native->product($tlds[$i],'transfer'),$name);
        // Synthetic retained transfers can have incomplete contacts from the former checkout.
        try { \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::validate($tlds[$i]->registrar_key, \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::collect($user)); $legacyContacts=false; }
        catch (\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation) { $legacyContacts=true; }
        $legacyContacts?commerceLegacyCheckout($user,$cart):readyCheckout($cart,$admission);
        $op = Domain::where('domain',$name)->sole()->operations()->sole();
        // A complimentary account (set by the test) funds checkout at once, so the transfer waits for its code.
        $complimentary=\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::authorization($user->id)!==null;}
    return $prepareTransfer($op, $paid, $code, $complimentary);
};
$registry = new RegistrarRegistry;
$verifier = new class implements AccountVerifier, \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator {
    public function verify(Environment $e, array $c): string { return $c['token']; }
    public function authenticate(Environment $e, array $c): void { /* Synthetic connectivity only, as in commerceFixture. */ }
};
foreach (['enom','namesilo'] as $key) {
    $factory = static function ($b,$c) use ($state,$clock) {
        same(0,DB::transactionLevel(),'Fresh reads outside locks'); $state->reads++;
        if ($state->during) { ($state->during)($state->reads); }
        $q = new QuoteEvidence($state->query,($state->missingCost??false)?null:new Money($state->quote??'7.00','USD'),CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+120 seconds'));
        $reader = new FakeRegistrar($b,new Capabilities($b,[]),new DriverResult($b,Disposition::Accepted,SendState::Sent,ResultReason::Acknowledged,
            new Evidence(quote:$q,balance:new Money($state->funds,'USD'),available:$state->available,premium:$state->premium)));
        $state->readers[]=$reader;return $reader;
    };
    $registry->register($key,['token'],$verifier,$factory, registrationPreflightFactory:$key==='enom'?$factory:null,authenticator:$key==='namesilo'?$verifier:null);
}
$freshBindings = new AccountBindings($registry); $claims = new OperationClaims($bindings,$clock,$caps??null);
$exchange = static function ($origin,$command,$p,$timeout) use ($state,&$binding): string {
    // Even a lost response consumed the one purchase admitted at the wire boundary.
    if ($command==='TP_CreateOrder' && EnomTestCalls::purchaseUnconsumed($binding->fingerprint)) {
        EnomTestCalls::authorizeSend($binding,true,EnomTestCalls::prepareSend($binding,true));
    }
    same(0,DB::transactionLevel(),'Wire outside locks'); expect($timeout > 0 && $timeout <= 25000,'Bounded wire'); $state->calls[] = $command;
    $reply = ['code'=>300,'detail'=>'synthetic'];
    if ($command === 'contactAdd') { $state->profile=$p; $reply['contact_id']=(string)++$state->id; }
    elseif ($command === 'contactList') {
        if ($state->contactReadLost ?? false) { throw new RuntimeException('Synthetic contact read loss'); }
        $nexus = array_intersect_key($state->profile, array_flip(['usnc','usap']));
        $row = array_combine(['first_name','last_name','company','address','address2','city','state','zip','country','email','phone'],array_values(array_diff_key($state->profile, $nexus)));
        $reply['contact'] = $row + $nexus + ['contact_id'=>(string)$state->id,'default_profile'=>$state->mode==='default'?'1':'0'];
    }
    else {
        if ($state->mode === 'lost') { throw new RuntimeException('Synthetic response loss'); }
        if ($state->mode === 'malformed') { return '{}'; }
        if ($state->mode === 'refused') { return $state->refusal; }
        if ($command === 'TP_CreateOrder') {
            same($state->enomOrigin,$origin,'Fixed Enom route');
            same([1,0,1,0,'no'],[$p['DomainCount'],$p['PreConfig'],$p['Lock'],$p['Renew'],$p['UseCreditCard']],'Frozen external-transfer flags');
            same([],preg_grep('/^NS/i',array_keys($p)),'Enom keeps the nameservers by itself and is sent none');
            expect(isset($p['AuthInfo1'],$p['RegistrantEmailAddress'],$p['AuxBillingEmailAddress']),'Frozen input and four roles mapped');
            // Documented nested ID, top-only compatibility, agreeing IDs and conflicting IDs.
            $id=['nested'=>'<transferorder><transferorderid>7001</transferorderid><statusid>5</statusid></transferorder>','top'=>'<TransferOrderID>7001</TransferOrderID>',
                'agree'=>'<transferorder><transferorderid>7001</transferorderid></transferorder><TransferOrderID>7001</TransferOrderID>',
                'conflict'=>'<transferorder><transferorderid>7001</transferorderid></transferorder><TransferOrderID>7002</TransferOrderID>'][$state->createShape];
            return '<interface-response><Command>TP_CreateOrder</Command><ErrCount>0</ErrCount><Done>true</Done>'.$id.'</interface-response>';
        }
        same('transferDomain',$command,'Only monetary transfer command'); same('https://ote.namesilo.com/apibatch',$origin,'Fixed batch route');
        same(0,$p['auto_renew'],'No automatic registrar renewal'); same(0,$p['private'],'Frozen privacy'); expect(str_starts_with($p['auth'],'base64:'),'Encoded auth');
        $state->sent=array_values(array_filter($p,fn($key)=>preg_match('/^ns\d+$/D',$key)===1,ARRAY_FILTER_USE_KEY));
        $reply += ['domain'=>$p['domain'],'order_amount'=>$state->quote??'7.00']; $reply['code']=in_array($state->mode,['301','302'],true)?(int)$state->mode:300;
    }
    return json_encode(['request'=>['operation'=>$command],'reply'=>$reply]);
};
$caps??=null;
$makeTransfer = static function (int $i=0, ?WriteFeatures $features=null) use ($tlds,$claims,$clock,$freshBindings,$rdap,$caps,&$exchange,&$engine,&$bridge,&$protocol,&$fresh,&$accepted,&$profiles,&$binding): void {
    $binding = \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id',$tlds[$i]->server_id)->sole()); $features ??= new WriteFeatures(transfer:true);
    $profiles = $i === 0 ? null : offlineRegistrationProfiles($binding,$claims,$clock,$exchange); $accepted = new WriteAcceptance($binding,true,true,25,$profiles,catalogue:$caps??null);
    $fresh = new TransferPreflight($freshBindings,$features,$accepted,new TransferPrecheck($rdap),$profiles);
    $class='Paymenter\\Extensions\\Servers\\Domains\\Registrars\\'.($i===0?'Enom':'NameSilo').'\\';
    $protocol=$i===0?new ($class.'Transfer')($binding,$exchange):new ($class.'Transfer')($binding,$profiles,$exchange);
    $bridge=new \Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationBridge($binding,$features,$accepted,static function()use(&$engine){return $engine;},$protocol);
    $engine=new DomainOperations($claims,$fresh,$bridge,$clock); Cache::forget('domains-write-slot:'.$binding->fingerprint);
};
