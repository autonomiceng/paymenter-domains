<?php
// Consumer fixture: checkout, synthetic registrar, reader, retained purchase, scheduled lock and the full walk; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/ConsumerFixtures.php';
require_once __DIR__.'/Support/stored-waits.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
$demoConsole = require __DIR__.'/Support/demo-console.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Server;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Data\Capabilities;
use Paymenter\Extensions\Servers\Domains\Data\Disposition;
use Paymenter\Extensions\Servers\Domains\Data\DriverResult;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Data\Evidence;
use Paymenter\Extensions\Servers\Domains\Data\ResultReason;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection;
use Paymenter\Extensions\Servers\Domains\Installation\FoundationSchema;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Models\Price;
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\RegistrarBalances;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestSendLimit;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Environment as WireEnvironment;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Transport;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures as Fixtures;
use Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar;
$cases = [];
$cases['checkout'] = static function () use (&$cartOffer, &$product, &$user, &$cart, &$name, &$before, &$line, &$invoice, &$item, &$op, &$outcome, &$queued, &$long, &$storefront): void {
    $cartOffer = Fixtures::startCartCheckout();
    $product = Product::findOrFail($cartOffer['product_id']);
    same($cartOffer['server_id'], $product->server_id, 'Registration product belongs to this seller');
    $user = commerceUser();
    Fixtures::establishedCartOwner($user->id);
    same(1, Invoice::where('user_id', $user->id)->where('status', 'paid')->count(), 'Established owner has a prior receipt');
    $cart = commerceCart($user);
    $name = placeholderComFixtureName('three-placeholder.com');
    $before = Fixtures::cartReads();
    $line = commerceAdd($cart, $product, $name, 3);
    expect(Fixtures::cartLineEligible($line->id, $name) && !Fixtures::cartLineEligible($line->id, 'other.example'), 'Check belongs to this line and name');
    // A plan change must not reuse a receipt from another term, even for the same cart and name.
    DB::beginTransaction();
    try {
        $line->updateQuietly(['plan_id'=>$product->plans()->where('billing_period', 1)->sole()->id]);
        expect(!Fixtures::cartLineEligible($line->id, $name), 'Three-year check cannot authorize one year');
    } finally { DB::rollBack(); }
    same($before+1, Fixtures::cartReads(false), 'Admission reads once');
    expect(Fixtures::cartLineEligible($line->id, $name), 'Reuse a fresh check without reading again');
    same($before+1, Fixtures::cartReads(advanceMinutes:5), 'Reuse has no new read');
    expect(!Fixtures::cartLineEligible($line->id, $name), 'The same check expires');
    commerceReject(fn()=>commerceAdd($cart, $product, placeholderComFixtureName('taken-placeholder.com')));
    same($before+2, Fixtures::cartReads(true), 'The unavailable name was checked');

    Fixtures::enableCartBilling();
    config(['queue.default'=>'database']);
    checkedAttempt([1, 1], fn()=>commerceCheckout($user, $cart),
        fn()=>[Invoice::where('status', 'pending')->count(), Operation::count()], 'Issue one invoice and registration')->assertHasNoErrors();
    $invoice = Invoice::where('status', 'pending')->sole();
    $item = $invoice->items()->sole();
    $op = Operation::where('invoice_item_id', $item->id)->sole();
    StoredWait::unpaid($op, 'pending')->check('Checkout keeps the issued line unpaid');
    $outcome = Fixtures::checkoutOutcome($item->id);
    same([$name, 3, '28.60'], [$outcome['name'], $outcome['term'], $outcome['amount']], 'The frozen three-year total');
    $queued = count(Fixtures::queuedCheckoutRequests());
    checkedWait(StoredWait::paidUnclaimed($op), fn()=>ExtensionHelper::addPayment($invoice, null, 28.60, transactionId:'fixture-checkout'),
        fn()=>Fixtures::cartReads(), 'Payment does not run the worker');
    same(['native-create', $outcome['request']], array_slice(Fixtures::queuedCheckoutRequests(), $queued), 'One native job then this exact registration');

    Queue::pushRaw(json_encode(['displayName'=>'OtherJob'], JSON_THROW_ON_ERROR));
    same(['native-create', $outcome['request'], 'unknown'], array_slice(Fixtures::queuedCheckoutRequests(), $queued),
        'An unrelated job cannot disappear from the checkout delta');

    $long = $product->plans()->where('billing_period', 3)->sole()->prices()->sole();
    $storefront = app(Storefront::class);
    $storefront->offer('com', 'register', 3);
    Fixtures::seedOffer($cartOffer['server_id'], 'com', ['sell'=>true, 'longest'=>1, 'transfers'=>true]);
    $storefront->offer('com', 'register', 1);
    commerceReject(fn()=>$storefront->offer('com', 'register', 3));
    same($long->getAttributes(), $long->fresh()->getAttributes(), 'Withdrawing a term keeps its native history');
    echo "Consumer checkout passed.\n";
};
// A consumer's synthetic registrar and staged send counts load only through the fixture adapter, only in memory.
$cases['fixture-registrar'] = static function () use (&$demoConsole, &$verifier, &$environment, &$credentials, &$driver, &$b, &$c, &$disk, &$e, &$registry, &$binding, &$identity, &$usage, &$artisan, &$server, &$account, &$facts, &$local, &$enrollment, &$enom, &$origin, &$never, &$declared, &$untrusted, &$orphan, &$what, &$fix, &$step, &$refused, &$error, &$id, &$users, &$text, &$stream, &$input, &$signature, &$description, &$staff, &$bindings, &$review, &$registrar, &$same, &$stored, &$endings, &$token, &$m, &$name, &$sellers, &$ending, &$sold, &$changed, &$rule, &$before, &$catalogue, &$units, &$checks, &$check, &$ok, &$setup, &$scheduler, &$generation, &$feed, &$blocker, &$settings, &$nameSilo, &$refresh, &$syncing, &$now, &$fresh, &$until, &$seller, &$action, &$out, &$problems, &$servers, &$proof, &$accounts, &$extra, &$offer, &$rows, &$q, &$status, &$reads, &$domains, &$domain, &$register, &$op, &$historical, &$candidate, &$console, &$command): void {
    $verifier=new class implements AccountVerifier {
        public function verify(Environment $environment,#[SensitiveParameter] array $credentials): string
        { if($environment!==Environment::Test||$credentials!==['api_key'=>'synthetic-only']){throw new DomainException('Synthetic only.');} return 'synthetic-account'; }
    };
    $driver=static fn(AccountBinding $b,array $c)=>new FakeRegistrar($b,new Capabilities($b,[]),new DriverResult($b,Disposition::Accepted,SendState::Sent,ResultReason::Acknowledged,new Evidence));
    // A database on disk could be a site's: refused before anything is registered.
    $disk=tempnam(getenv('TMPDIR')?:sys_get_temp_dir(),'fixture-registrar-');config(['database.connections.disk'=>['driver'=>'sqlite','database'=>$disk,'prefix'=>'']]);
    DB::setDefaultConnection('disk');
    try{Fixtures::registerRegistrar('namesilo',['api_key'],$verifier,$driver);expect(false,'A database on disk refuses the synthetic registrar');}
    catch(DomainException $e){expect(str_contains($e->getMessage(),'in-memory SQLite'),'The refusal names the in-memory requirement');}
    try{Fixtures::recordEnomTestSends('fixture-uid',1,new DateTimeImmutable);expect(false,'A database on disk refuses staged sends');}
    catch(DomainException $e){expect(str_contains($e->getMessage(),'in-memory SQLite'),'The send refusal names the in-memory requirement');}
    finally{DB::setDefaultConnection('sqlite');DB::purge('disk');unlink($disk);}
    expect(!app()->bound(RegistrarRegistry::class)||!in_array('namesilo',app(RegistrarRegistry::class)->keys(),true),'Nothing was registered by the refused call');
    Fixtures::registerRegistrar('namesilo',['api_key'],$verifier,$driver);
    $registry=app(RegistrarRegistry::class);
    [$binding,$identity]=$registry->verify('namesilo',7,Environment::Test,['api_key'=>'synthetic-only']);
    same(['synthetic-account',true],[$identity,$registry->reader($binding,['api_key'=>'synthetic-only'])->binding()->matches($binding)],'The registered verifier and driver serve the synthetic account');
    // The holding read refuses on disk too, so a site cannot read demo holdings through the fixture.
    $disk=tempnam(getenv('TMPDIR')?:sys_get_temp_dir(),'fixture-registrar-');config(['database.connections.disk'=>['driver'=>'sqlite','database'=>$disk,'prefix'=>'']]);
    DB::setDefaultConnection('disk');
    try{Fixtures::demoHolding($binding,'demo.example');expect(false,'A database on disk refuses the synthetic holding read');}
    catch(DomainException $e){expect(str_contains($e->getMessage(),'in-memory SQLite'),'The holding read names the in-memory requirement');}
    finally{DB::setDefaultConnection('sqlite');DB::purge('disk');unlink($disk);}
    // Staged sends go through the real limiter: usage reads them back, and sends two minutes ago leave only the day count.
    FoundationSchema::install();
    $usage=static fn():array=>array_intersect_key(EnomTestSendLimit::usage('fixture-uid'),['day'=>0,'minute'=>0]);
    Fixtures::recordEnomTestSends('fixture-uid',3,new DateTimeImmutable('-2 minutes'));
    same(['day'=>3,'minute'=>0],$usage(),'Sends two minutes ago count for the day, not this minute');
    same(['day'=>5,'minute'=>2],Fixtures::recordEnomTestSends('fixture-uid',2,new DateTimeImmutable),'Sends now count for both');
    config([EnomTestSendLimit::PER_MINUTE=>2]);
    try{Fixtures::recordEnomTestSends('fixture-uid',1,new DateTimeImmutable);expect(false,'The real limit refuses a send over it');}
    catch(DomainException $e){expect(str_contains($e->getMessage(),EnomTestSendLimit::PER_MINUTE),'The over-limit refusal names the setting to raise');}
    same(['day'=>5,'minute'=>2],$usage(),'A refused send is not counted');
    $artisan = $demoConsole();
    same(1,$artisan->call('domains:test-facts'),'Site facts refuse outside TEST');
    config(['domains.enom_identity.environment'=>'test']);
    same(0,$artisan->call('domains:test-facts'),'Site facts read before the first server exists');
    same(['account'=>null,'accounts'=>[],'configuration'=>null,'catalogue'=>'absent','local_enrollment'=>false,'enom_usage'=>null],
        json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR),'Empty site facts');
    same(1,$artisan->call('domains:test-facts',['server'=>999]),'Unknown named server refuses');
    $server=App\Models\Server::withoutEvents(fn()=>App\Models\Server::create(['name'=>'Synthetic','extension'=>'Domains','type'=>'server','enabled'=>true]));
    $account=Paymenter\Extensions\Servers\Domains\Models\Account::class;
    $account::withVerifiedBindingWrite(fn()=>$account::create(['server_id'=>$server->id,'registrar_key'=>'namesilo','environment'=>'test','stable_identity'=>'synthetic-account']));
    same(0,$artisan->call('domains:test-facts',['server'=>$server->id]),'Facts read without provider requests');
    $facts=json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR);
    same([false,null,true,false],[$facts['account']['synthetic'],$facts['account']['endpoint'],$facts['account']['domain_reads'],$facts['account']['balance_only']],'Synthetic reader is not a certified TEST endpoint');
    expect($facts['account']['synthetic_hint'] && !str_contains(json_encode($facts),'synthetic-account'),'Operator hint does not disclose saved identity');
    $local=App\Models\Server::withoutEvents(fn()=>App\Models\Server::create(['name'=>'Local fixture','extension'=>'Domains','type'=>'server','enabled'=>true]));
    $enrollment=Fixtures::seedAccount($local->id,'local_enrollment',['identity'=>'local-account-enrollment:'.str_repeat('a',64),'api_key'=>'fixture-key']);
    expect(strlen($enrollment['credential_revision'])===32,'Local account scenario supplies the opaque facts revision');
    same(0,$artisan->call('domains:test-facts',['server'=>$server->id]),'Account inventory reads retained enrollment');
    $facts=json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR);
    expect($facts['local_enrollment'] && count($facts['accounts'])===2,'Local enrollment is retained in site facts');
    // Register-only saved-work path reconstructs declared production reader composition, never its transports.
    app()->offsetUnset(RegistrarRegistry::class);
    app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class);
    config(['domains.namesilo_account.environment'=>'test']);
    same(0,$artisan->call('domains:test-facts',['server'=>$local->id]),'Saved-work reads the declared composition');
    $facts=json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR);
    same(['https://ote.namesilo.com','matched','matched'],[$facts['account']['endpoint'],$facts['configuration'],$facts['account']['configuration']],'Local credentials match without separate ending settings');
    app(RegistrarRegistry::class)->registerBoundReader(Fixtures::binding($local->id),$driver);
    same(0,$artisan->call('domains:test-facts',['server'=>$local->id]),'Saved-work reads overridden composition');
    $facts=json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR);
    same(null,$facts['account']['endpoint'],'Bound reader override cannot claim the declared endpoint');
    DB::table('extensions')->where('id',$server->id)->update(['enabled'=>false]);
    same(0,$artisan->call('domains:test-facts',['server'=>$local->id]),'Enabled anchor can observe a disabled retained account');
    $facts=json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR);
    same('server_disabled',$facts['accounts'][0]['configuration'],'Disabled retained account is not lost from the inventory');
    DB::table('extensions')->where('id',$local->id)->update(['enabled'=>false]);
    same(0,$artisan->call('domains:test-facts'),'Site facts read without any enabled server');
    $facts=json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR);
    same(['server_disabled','server_disabled'],array_column($facts['accounts'],'configuration'),'Disabled accounts remain in site facts');
    same(1,$artisan->call('domains:test-facts',['server'=>$local->id]),'Disabled named server refuses');
    // The override for NameSilo must not hide another account's declared TEST reader.
    $enom = App\Models\Server::withoutEvents(fn()=>App\Models\Server::create(['name'=>'Enom test','extension'=>'Domains','type'=>'server','enabled'=>true]));
    Fixtures::seedAccount($enom->id, 'test_enom', ['identity'=>'test-reader']);
    $origin = static function () use ($artisan, $enom): ?string {
        same(0, $artisan->call('domains:test-facts', ['server'=>$enom->id]), 'Read the Enom binding');
        return json_decode(trim($artisan->output()), true, 16, JSON_THROW_ON_ERROR)['account']['endpoint'];
    };
    same('https://resellertest.enom.com/interface.asp', $origin(), 'Another binding override leaves Enom TEST visible');
    $never = static fn()=>throw new LogicException('Reading facts cannot open a provider transport');
    foreach ([Environment::Live, null] as $declared) {
        $untrusted = new RegistrarRegistry;
        $untrusted->register('enom', ['token'], $verifier, $never, $never, readerEnvironment:$declared);
        app()->instance(RegistrarRegistry::class, $untrusted);
        same(null, $origin(), 'A live or undeclared reader pair supplies no TEST origin');
    }
    DB::table('extensions')->where('id', $enom->id)->delete();
    same(0, $artisan->call('domains:test-facts'), 'Orphaned account remains visible');
    $orphan = collect(json_decode($artisan->output(), true, 16, JSON_THROW_ON_ERROR)['accounts'])->sole('server_id', $enom->id);
    same('server_unavailable', $orphan['configuration'], 'A missing server cannot match');
    echo "Consumer fixture registrar passed.\n";
};
$cases['reader'] = static function () use (&$credentials, &$verifier, &$expected, &$environment, &$name, &$wire, &$calls, &$command, &$parameters, &$uid, &$token, &$timeoutMs, &$binding, &$input, &$server, &$before, &$other, &$different, &$error, &$clock, &$silo, &$reads, &$readClaims, &$key, &$amount, &$testUrl, &$liveUrl, &$savedAccount): void {
    $credentials = ['uid'=>'demo-enom', 'token'=>'fixture-only'];
    $verifier = new class($credentials) implements AccountVerifier {
        public function __construct(private array $expected) {}
        public function verify(Environment $environment, array $credentials): string
        {
            if ($environment !== Environment::Test || $credentials !== $this->expected) { throw new DomainException('Synthetic only.'); }
            return $credentials['uid'];
        }
    };
    $name = placeholderComFixtureName('demo-placeholder.com');
    $wire = new class($name) implements Transport {
        public int $calls = 0;
        public function __construct(private string $name) {}
        public function send(WireEnvironment $environment, ReadCommand $command, array $parameters, string $uid, string $token, int $timeoutMs): string
        {
            same(ReadCommand::Check, $command, 'Probe only checks registration availability');
            $this->calls++;
            // Only the synthetic name matches this reply.
            return '<interface-response><Command>Check</Command><ErrCount>0</ErrCount><Done>true</Done><Domains><Domain><Name>'
                .$this->name.'</Name><RRPCode>210</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP></Domain></Domains></interface-response>';
        }
    };
    Fixtures::registerRegistrar('enom', ['uid','token'], $verifier, static function (AccountBinding $binding, array $input) use ($wire, $verifier) {
        $uid = $verifier->verify($binding->environment, $input);
        return new Driver(new ReadAdapter($binding, $uid, $input['token'], $wire), ['com']);
    });
    Runtime::register();
    (new Installation)->install();
    $server = Server::withoutEvents(fn()=>Server::create(['name'=>'Demo', 'extension'=>'Domains', 'type'=>'server', 'enabled'=>true]));
    Fixtures::seedAccount($server->id, 'enom', $credentials);
    $before = Fixtures::accountStateDigest($server->id);
    $other = ['uid'=>'another', 'token'=>'another'];
    try { Fixtures::seedAccount($server->id, 'verified_test_enom', $other); throw new LogicException('Accepted unrelated credentials'); }
    catch (RuntimeException) {}
    same($before, Fixtures::accountStateDigest($server->id), 'Failed verification leaves stored account and settings intact');
    foreach ([[$credentials, true], [$other, false], [$other, true]] as [$input, $different]) {
        try { Fixtures::demoReaderProbe($server->id, $name, $input, $different); throw new LogicException('Unexpected reader'); }
        catch (RuntimeException $error) { expect(!str_contains($error->getMessage(), 'another'), 'No credentials in refusal'); }
    }
    same(0, $wire->calls, 'Refusals precede the availability check');
    foreach ([null, $credentials] as $input) {
        same(['matched'=>true, 'available'=>true], Fixtures::demoReaderProbe($server->id, $name, $input), 'Exact TEST reader');
        same(['matched'=>true, 'available'=>null], Fixtures::demoReaderProbe($server->id, 'example.com', $input), 'No invented availability');
    }
    same(4, $wire->calls, 'Each accepted probe uses the registered reader once');
    // The second synthetic reader is installed after runtime registration, as on an extension-first boot.
    Fixtures::registerRegistrar('namesilo', ['api_key'], new class implements AccountVerifier {
        public function verify(Environment $environment, array $credentials): string
        {
            if ($environment !== Environment::Test || $credentials !== ['api_key'=>'demo-namesilo']) { throw new DomainException; }
            return 'demo-namesilo';
        }
    }, static fn(AccountBinding $binding)=>new FakeRegistrar($binding, new Capabilities($binding, []),
        new DriverResult($binding, Disposition::Unknown, SendState::PossiblySent, ResultReason::Unverified, new Evidence)));
    $clock = app(Clock::class);
    $silo = Server::withoutEvents(fn()=>Server::create(['name'=>'Demo NameSilo', 'type'=>'server', 'extension'=>'Domains', 'enabled'=>true]));
    Fixtures::seedAccount($silo->id, 'namesilo', ['api_key'=>'demo-namesilo']);
    same(['matched'=>true, 'available'=>null], Fixtures::demoReaderProbe($silo->id, 'example.com'), 'Reader installed after runtime registration');
    $reads = count(FakeRegistrar::$readClaims);
    foreach ([[$server, 'enom', '$42.17', 'https://cp.enom.com/', 'https://cp.enom.com/'],
        [$silo, 'namesilo', '$7.25', 'https://ote.namesilo.com/cart/add-funds', 'https://www.namesilo.com/cart/add-funds']] as [$server, $key, $amount, $testUrl, $liveUrl]) {
        $savedAccount = Account::where('server_id', $server->id)->sole();
        same(['test', 'demo-'.$key, $amount, $testUrl, $liveUrl], [$savedAccount->environment, $savedAccount->stable_identity,
            RegistrarBalances::facts($savedAccount, $clock->now())['balance'], RegistrarBalances::fundsUrl($key, 'test'),
            RegistrarBalances::fundsUrl($key, 'live')], 'Demo balance and funding destinations survive an account reload');
    }
    same($reads, count(FakeRegistrar::$readClaims), 'Balance facts require no additional reader calls');
    same(4, $wire->calls, 'Enom balance stays local too');
    echo "Consumer reader probes passed.\n";
};
$cases['retained-purchase'] = static function () use (&$demoConsole, &$name, &$held, &$purchase, &$domain, &$key, &$console, &$proof, &$receipt, &$what, &$fix, &$step, &$refused, &$error, &$id, &$server, &$users, &$text, &$account, &$stream, &$input, &$signature, &$description, &$staff, &$bindings, &$credentials, &$review, &$registrar, &$same, &$stored, &$endings, &$token, &$m, &$sellers, &$ending, &$sold, &$changed, &$rule, &$identity, &$before, &$catalogue, &$units, &$binding, &$facts, &$checks, &$check, &$ok, &$setup, &$scheduler, &$generation, &$feed, &$blocker, &$settings, &$nameSilo, &$refresh, &$syncing, &$now, &$fresh, &$until, &$seller, &$action, &$out, &$problems, &$c, &$servers, &$registry, &$accounts, &$extra, &$offer, &$rows, &$enom, &$q, &$status, &$reads, &$domains, &$register, &$op, &$historical, &$candidate, &$command): void {
    $name = placeholderComFixtureName('retained-placeholder.com');
    $held = placeholderComFixtureName('held-placeholder.com');
    $purchase = Fixtures::retainedPurchase($name, 'held', $held);
    same('2026-10-18T12:01:01+00:00', $purchase['now'], 'The retained clock advances beyond the short wait');
    same($purchase['now'], app(Clock::class)->now()->format(DATE_ATOM), 'Reload can use the saved instant');
    $domain = Domain::where('service_id', $purchase['service_id'])->sole();
    same(['dns1.name-services.com','dns2.name-services.com'], ObservationProjection::registrationNameservers($domain)?->nameservers,
        'Retain observed nameservers from registration');
    foreach (['invoice_id', 'paid_renewal_invoice_id', 'held_invoice_id'] as $key) {
        same('paid', Invoice::findOrFail($purchase[$key])->status, 'All three native receipts are settled');
    }
    (new Domains)->installed(checkOnly:true);
    config(['domains.enom_identity.environment'=>'test']);
    $console = $demoConsole();
    same(0, $console->call('domains:test-proof', ['server'=>$purchase['server_id'], '--observe'=>true]), 'No scheduler work');
    $proof = json_decode($console->output(), true, 16, JSON_THROW_ON_ERROR);
    same(true, collect($proof['requests'])->sole('request', $purchase['held_request'])['never_sent'], 'Paid hold remains unsent');
    same(0, $console->call('domains:test-purchase', ['name'=>$held, 'user'=>$purchase['user_id']]), 'Held purchase is readable');
    $receipt = json_decode($console->output(), true, 16, JSON_THROW_ON_ERROR);
    same(['stopped', $purchase['held_request'], $purchase['held_invoice_id'], null],
        [$receipt['outcome'], $receipt['candidate']['request'], $receipt['candidate']['invoice_id'], $receipt['proof']], 'Staff hold has no completion proof');
    echo "Consumer paid hold passed.\n";
};
$cases['scheduled-lock'] = static function () use (&$start, &$event, &$money, &$table, &$before, &$tick, &$done): void {
    $start = Fixtures::scheduledLock();
    same(['queued', true, null, []], [$start['state'], $start['locked'], $start['due'], $start['reads']], 'Established holding with one queued unlock');
    Queue::swap(Queue::getFacadeRoot()->queue);
    config(['queue.default'=>'database', 'queue.connections.database.retry_after'=>900]);
    foreach (app(Schedule::class)->events() as $event) {
        if ($event->command) { $event->skip(static fn()=>true); }
    }
    $money = static fn()=>array_map(static fn($table)=>DB::table($table)->orderBy('id')->get()->toJson(),
        ['invoices', 'invoice_items', 'invoice_transactions', 'services', 'credits']);
    $before = $money();
    $tick = static function () use ($before, $money): array {
        same(0, Artisan::call('schedule:run'), 'Native scheduler runs');
        same(1, DB::table('jobs')->count(), 'One full runtime job');
        same(0, Artisan::call('queue:work', ['--stop-when-empty'=>true, '--tries'=>1, '--sleep'=>0]), 'Database worker drains the queue');
        same(0, DB::table('failed_jobs')->count(), 'No failed jobs');
        same($before, $money(), 'Management and observation leave billing and services alone');
        return Fixtures::scheduledLockFacts();
    };
    $done = $tick();
    same(['succeeded', false, $start['now']+86400], [$done['state'], $done['locked'], $done['due']], 'Unlock confirmed and observation due tomorrow');
    same(['GetDomainInfo','GetRenew','GetRegLock','GetWPPSInfo','GetDNS','GetBalance'], $done['reads'], 'Holding and account reads');
    same(['GetHosts','GetDomainSRVHosts','GetDnsSec','GetDomainInfo','SetRegLock','GetDomainInfo','GetRegLock'],
        $done['management'], 'Discover managed records and confirm one lock write');
    Fixtures::scheduledLockFacts(nextMinute:true);
    same([...$done, 'now'=>$done['now']+60], $tick(), 'No additional reads or writes before the next observation');
    // A killed worker leaves its job reserved. The next worker finishes that job instead of failing it.
    Fixtures::scheduledLockFacts(nextMinute:true);
    same(0, Artisan::call('schedule:run'), 'Native scheduler runs');
    Queue::connection('database')->pop();
    DB::table('jobs')->update(['reserved_at'=>now()->getTimestamp()-901]);
    same(0, Artisan::call('queue:work', ['--stop-when-empty'=>true, '--tries'=>1, '--sleep'=>0]), 'The next worker takes over');
    same([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()], 'A killed job leaves nothing for staff');
    echo "Consumer scheduled lock passed.\n";
};
$cases['walk'] = static function () use (&$demoConsole, &$name, &$purchase, &$console, &$receipt, &$key, &$seller, &$transfer, &$priced, &$other, &$what, &$fix, &$step, &$refused, &$error, &$id, &$server, &$users, &$text, &$account, &$stream, &$input, &$signature, &$description, &$staff, &$bindings, &$credentials, &$review, &$registrar, &$same, &$stored, &$endings, &$token, &$m, &$sellers, &$ending, &$sold, &$changed, &$rule, &$identity, &$before, &$catalogue, &$units, &$binding, &$facts, &$checks, &$check, &$ok, &$setup, &$scheduler, &$generation, &$feed, &$blocker, &$settings, &$nameSilo, &$refresh, &$syncing, &$now, &$fresh, &$until, &$action, &$out, &$problems, &$c, &$servers, &$proof, &$registry, &$accounts, &$extra, &$offer, &$rows, &$enom, &$q, &$status, &$reads, &$domains, &$domain, &$register, &$op, &$historical, &$candidate, &$command): void {
    $name = placeholderComFixtureName('retained-placeholder.com');
    $purchase = Fixtures::retainedPurchase($name, 'walk');
    (new Domains)->installed(checkOnly:true);
    config(['domains.enom_identity.environment'=>'test']);
    $console = $demoConsole();
    same(0, $console->call('domains:test-purchase', ['name'=>$name, 'user'=>$purchase['user_id']]), 'Read saved purchase');
    $receipt = json_decode($console->output(), true, 16, JSON_THROW_ON_ERROR);
    same(['completed', $purchase['service_id'], $purchase['invoice_id'], $purchase['order_id'], '2028-10-18'],
        [$receipt['outcome'], $receipt['proof']['service_id'], $receipt['proof']['invoice_id'], $receipt['proof']['order_id'],
            $receipt['proof']['expires']], 'Registration and renewal both have sealed receipts');
    same([$purchase['paid_renewal_invoice_id'], $purchase['renewal_invoice_id']], $receipt['renewal_invoice_ids'], 'Renewals in issue order');
    same(['paid', 'paid', 'pending'], array_map(fn($key)=>Invoice::findOrFail($purchase[$key])->status,
        ['invoice_id', 'paid_renewal_invoice_id', 'renewal_invoice_id']), 'Only the walk renewal remains payable');
    foreach (Tld::where('tld', 'com')->get() as $seller) {
        $transfer = app(NativeCatalogue::class)->product($seller, 'transfer');
        $priced = Price::where('server_id', $seller->server_id)->where('action', 'transfer')->exists();
        $other = $purchase['server_id'] !== $seller->server_id;
        same([$other, $other], [$transfer !== null, $priced], 'Only the purchased seller is register-only');
    }
    echo "Consumer retained walk passed.\n";
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
