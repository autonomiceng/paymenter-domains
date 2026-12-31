<?php
// Storefront transfer checks: refusal reasons and dated waits; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/storefront.php';
require __DIR__.'/Support/storefront-reader.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Contracts\RegistrarDriver;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Data\AttemptEvidence;
use Paymenter\Extensions\Servers\Domains\Data\Capabilities;
use Paymenter\Extensions\Servers\Domains\Data\DriverResult;
use Paymenter\Extensions\Servers\Domains\Data\Query;
use Paymenter\Extensions\Servers\Domains\Data\ReconciliationResult;
use Paymenter\Extensions\Servers\Domains\Data\RequestContext;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedTransferController;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\StatusRead;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
$cases = [];
// Offline customer transfer results.
$cases['reason'] = static function () use (&$session, &$state, &$transferBindings, &$public, &$rdap, &$url, &$events, &$eligibility, &$clock, &$offers, &$store, &$native, &$controller, &$server, &$tlds, &$enom, &$req, &$input, &$method, &$r, &$key, &$check, &$transfer, &$assertRefusal, &$result, &$reason, &$now, &$locked, &$taken, &$recent, &$flags, &$unregistered, &$unsupported, &$routing, &$caps, &$routed, &$ports, &$unread, &$unknown, &$reads, &$limiter, &$calls, &$binding, &$origin, &$token, &$deferred, &$deferredRegister, &$tile, &$page, &$b, &$registry, &$wire, &$environment, &$command, &$parameters, &$uid, &$timeoutMs, &$credentials, &$driver, &$c, &$q, &$n, &$name, &$context, &$a, &$mode, &$transferMode, &$onlyTransfer, &$failures, &$spoof, &$typed, &$user, &$product, &$order, &$service, &$reserved, &$failure, &$policy): void {
    extract(commerceFixture(true));
    require dirname(__DIR__).'/Domains/routes/web.php';
    require dirname(__DIR__).'/Domains/routes/owned.php';
    storefrontViews();
    $session = app('request')->session();
    $state = (object) ['calls' => 0, 'fail' => false];
    $transferBindings = storefrontTransferReader($state);
    $public = (object) ['status' => 200, 'states' => ['client transfer prohibited'], 'created' => '2020-01-01T00:00:00Z', 'transferred' => null, 'calls' => 0];
    $rdap = new Rdap(static function ($url) use ($public): array {
        $public->calls++;
        $events = [['eventAction' => 'registration', 'eventDate' => $public->created], ['eventAction' => 'expiration', 'eventDate' => '2027-01-01T00:00:00Z']];
        if ($public->transferred) { $events[] = ['eventAction' => 'transfer', 'eventDate' => $public->transferred]; }
        return ['status' => str_contains($url, 'dns.json') ? 200 : $public->status,
            'body' => json_encode(str_contains($url, 'dns.json') ? ['services' => [[['com'], ['https://rdap.example.com/']]]]
                : ['objectClassName' => 'domain', 'ldhName' => 'transfer-placeholder.com', 'status' => $public->states, 'events' => $events])];
    });
    $eligibility = activeFixtureEligibility($transferBindings, $clock, $offers, new TransferPrecheck($rdap));
    $store = activeFixtureStorefront($offers, $native, $transferBindings, $eligibility, $clock);
    $controller = new StorefrontController($store);
    $server = App\Models\Server::findOrFail($tlds[0]->server_id);
    enomTestSite();
    $enom=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server->id)->sole());
    $req = static function (array $input = [], string $method = 'POST') use ($session): Request {
        $r = Request::create('/domains/check', $method, $input, server: ['REMOTE_ADDR' => '192.0.2.77']);
        $r->setLaravelSession($session); return $r;
    };
    $key = FormKeys::issue($req(), 'search');
    // Reads live each time: the checks below change what the registrar and the registry say about one name.
    $check = static function (bool $transfer = true) use ($controller, $store, $req, $key): array {
        $store->forgetAnswer('transfer-placeholder.com');
        return $controller->check($req(['domain' => 'transfer-placeholder.com', '_request_key' => $key, 'mode' => $transfer ? 'transfer' : 'register']))->getData(true);
    };
    $assertRefusal = static function (array $result, string $reason) : void {
        expect(str_contains($result['html'], $reason), 'Transfer result explains: '.$reason.'; actual: '.strip_tags($result['html']));
        expect(!str_contains($result['html'], 'name="action"'), 'Refused transfer has no purchase action');
    };
    $assertRefusal($locked = $check(), 'Unlock this domain at your current registrar.');
    expect(str_contains($locked['html'], 'data-locked'), 'A locked answer marks itself, so the page leaves out the unlock step');
    $held = $store->transferForRegistered('transfer-placeholder.com');
    same(['transfer_refused', 'Locked', false], [$held['status'], $held['label'], isset($held['cents'])], 'A hosting choice does not bypass the transfer lock');
    $price = $held['price'];
    expect(preg_match('/^\$\d+\.\d{2}$/', $price) === 1 && str_contains($locked['html'], $price), 'transfer.check: A locked domain shows what its transfer will cost.');
    $taken=$check(false); same('taken', $taken['status'], 'Registration search keeps its Taken result');
    // Someone who owns the name gets a way forward from Register: the transfer search for that name.
    expect(str_contains($taken['html'],'href="'.e(route('domains.domains.transfer',['name'=>'transfer-placeholder','tld'=>'com'])).'"'),'A taken name on Register links to the transfer search');
    $public->states = ['active']; $public->created = $now->modify('-30 days')->format(DATE_ATOM);
    $assertRefusal($recent = $check(), 'registered less than 60 days ago');
    expect(!str_contains($recent['html'], 'data-locked'), 'A domain without a registrar lock keeps the unlock step');
    $public->created = '2020-01-01T00:00:00Z'; $public->transferred = $now->modify('-30 days')->format(DATE_ATOM);
    $assertRefusal($check(), 'transferred less than 60 days ago');
    same([$price, 'Wait to transfer'], [($wait = $store->transferForRegistered('transfer-placeholder.com'))['price'], $wait['label']], 'A dated wait shows the transfer price');
    $public->transferred = null; $public->states = ['redemption period'];
    same([false, 'Can’t transfer'], [isset(($gone = $store->transferForRegistered('transfer-placeholder.com'))['price']), $gone['label']], 'A domain nobody can transfer soon shows no price');
    $public->states = ['active'];
    $public->transferred = null; $public->status = 404;
    $flags=$store->check('transfer-placeholder.com',true);same([true,false],[$flags['register'],$flags['support']],'Only an unregistered refusal offers registration');
    $unregistered=$check();$assertRefusal($unregistered, 'isn’t registered.');
    expect(str_contains($unregistered['html'],'href="'.e(route('domains.domains.search',['name'=>'transfer-placeholder.com'])).'"')&&str_contains($unregistered['html'],'Register this domain'),'transfer.unregistered: Unregistered transfer offers the real safe registration search link');
    $public->status = 200; config(['domains.enom_identity.environment'=>null]); // The site leaves Test mode: its Test account takes no transfers.
    config(['settings.tickets_disabled'=>true,'domains.support_url'=>'https://support.example.test/domains']);
    $flags=$store->check('transfer-placeholder.com',true);same([false,true],[$flags['register'],$flags['support']],'Unsupported ending offers support, never registration');
    $unsupported=$check();$assertRefusal($unsupported, 'We don’t offer transfers for .com domains.');
    expect(str_contains($unsupported['html'],'href="https://support.example.test/domains"')&&str_contains($unsupported['html'],'Contact support'),'Unsupported ending offers the configured safe support link');
    expect(!str_contains($unsupported['html'],'Register this domain'),'An unsupported ending does not imply registration is available');
    // A catalogue that can't be read says nothing about the ending.
    fixtureTestTransfers($server);
    same('transferable',$store->check('transfer-placeholder.com',true)['status'],'The catalogue offers the ending');
    $routing=\Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::class;$caps=\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::class;
    $routed=new ReflectionProperty($routing,'active');
    $routed->setValue(null,[...$routed->getValue(),$caps=>new $caps($ports,$clock,static fn()=>throw new DomainException('Catalogue active generation changed.'))]);
    $unread=$store->check('transfer-placeholder.com',true);$routing::reset();
    same('transfer_unconfirmed',$unread['status'],'A catalogue that cannot be read is no refusal: '.$unread['message']);
    $state->transferable='unknown';
    $flags=$store->check('transfer-placeholder.com',true);same(['transfer_unconfirmed',false,true],[$flags['status'],$flags['register'],$flags['support']],'Unknown registrar eligibility stays unconfirmed with support and no registration offer');
    $unknown=$check();$assertRefusal($unknown,'Try again in a few minutes.');
    expect(str_contains($unknown['html'],'data-domains-retry'),'Unknown eligibility retains Retry without a purchase submit');
    $state->transferable='true';
    $result = $check();
    same('transferable', $result['status'], 'Eligible name offers a transfer');
    $tile = storefrontDom($result['html']);
    same([1, '1'], [preg_match('/^\$\d+\.\d{2}$/', trim($tile->evaluate('string(//*[@data-register-total])'))), $tile->evaluate('string(//*[@data-term-line][not(@hidden)]/@data-term-line)')],
        'transfer.check: Check a domain registered elsewhere and see what its transfer costs and adds.');
    // The page a search's link opens shows what that search learned: the same reason, date and price, asking nobody and uncounted.
    $asked = static fn (): int => $state->calls + $public->calls;
    $counted = static fn (): int => \Illuminate\Support\Facades\RateLimiter::attempts('domains.transfer.ip:'.hash('sha256', '192.0.2.77'));
    $open = static fn (array $more = []): array => $controller->check($req(['domain' => 'transfer-placeholder.com', '_request_key' => $key, 'mode' => 'transfer', ...$more]))->getData(true);
    $text = static fn (array $row): string => trim(preg_replace('/\s+/', ' ', strip_tags($row['html'])));
    foreach ([['client transfer prohibited', '2020-01-01T00:00:00Z'], ['client transfer prohibited', $now->modify('-30 days')->format(DATE_ATOM)], ['active', '2020-01-01T00:00:00Z']] as [$status, $created]) {
        $public->states = [$status]; $public->created = $created;
        $live = $check(); $check(false); $before = [$asked(), $counted()]; $linked = $open(['kept' => 1]);
        same([$live['status'], $text($live), ...$before], [$linked['status'], $text($linked), $asked(), $counted()], 'A linked transfer page says what a live check says and asks nobody');
    }
    // The owner unlocks the name. The Check button asks live, and the older answer goes with it.
    $public->states = ['client transfer prohibited']; $check(false); $public->states = ['active'];
    same(['transfer_refused', 'transferable', 'transferable'], [$open(['kept' => 1])['status'], $open()['status'], $open(['kept' => 1])['status']], 'Check asks live and replaces the kept answer');
    // So it does when the registrar fails at the first read, before the transfer is looked at.
    $public->states = ['client transfer prohibited']; $check(false); $public->states = ['active'];
    $state->fail = true; $failed = $open()['status']; $state->fail = false;
    same([true, 'transferable'], [!in_array($failed, ['transferable', 'transfer_refused'], true), $open(['kept' => 1])['status']], 'A failed live check leaves no older answer');
    // Nor does one that fails earlier still, at the catalogue.
    $public->states = ['client transfer prohibited']; $check(false); $public->states = ['active'];
    $unreadable = new class($native, $transferBindings, $eligibility, $clock) extends \Paymenter\Extensions\Servers\Domains\Storefront\Storefront {
        protected function catalogue(): never { throw new DomainException('Catalogue active generation changed.'); }
    };
    $failed = null; try { $unreadable->check('transfer-placeholder.com', true); } catch (DomainException $error) { $failed = $error->getMessage(); }
    same(['Catalogue active generation changed.', 'transferable'], [$failed, $open(['kept' => 1])['status']], 'A live check that cannot read the catalogue leaves no older answer');
    // Registration sales end after the search. The linked page still shows the kept answer, asking nobody and uncounted.
    $check(false); $registers = \Illuminate\Support\Facades\DB::table('domains_sales_policies')->where('tld', 'com'); $registers->update(['register_enabled' => false]);
    $before = [$asked(), $counted()]; $linked = $open(['kept' => 1])['status']; $registers->update(['register_enabled' => true]);
    same(['transferable', ...$before], [$linked, $asked(), $counted()], 'Without registration sales the linked transfer page still asks nobody');
    $reads = $state->calls;
    same('taken', $store->check('transfer-placeholder.com',false,true)['status'], 'Hosting can use the name before the transfer check');
    same($reads + 1, $state->calls, 'The hosting lookup only reads registration');
    $offered = $store->transferForRegistered('transfer-placeholder.com');
    same(['transferable', true, $price, false], [$offered['status'], !empty($offered['label']), $offered['price'], isset($offered['message'])], 'The separate check can offer a transfer');
    same($reads + 2, $state->calls, 'The transfer check did not repeat the registration lookup');
    expect(str_contains($result['html'], 'value="transfer"'), 'Eligible name has the Transfer action');
    // The first registrar read succeeds; admission defers the second, transfer-specific read.
    $limiter = new class implements Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter {
        public int $calls = 0;
        public function acquire($binding, $origin): string {
            if (++$this->calls === 2) { throw new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred; }
            return 'synthetic-read';
        }
        public function release($binding, $origin, string $token): void {}
    };
    app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class, new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime);
    app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class, $limiter);
    $deferred = $check();
    same(2,$limiter->calls,'The transfer precheck reaches the second read admission');
    same('busy',$deferred['status'],'Deferred transfer read is retryable');
    expect(str_contains($deferred['html'],'data-domains-retry'),'Deferred transfer keeps the Retry control');
    $limiter->calls=0;
    $deferredRegister=$check(false);
    same(2,$limiter->calls,'Registration search confirms availability before the transfer read defers');
    same('taken',$deferredRegister['status'],'A deferred transfer read preserves confirmed registration unavailability');
    $transferTotal=storefrontDom($result['html'])->evaluate('string(//*[@data-register-total])');
    preg_match('/\$[\d,.]+/',storefrontDom($deferredRegister['html'])->evaluate('string(//a[contains(@href,"/transfer")])'),$asked);
    same([$transferTotal],$asked,'transfer.from-taken: A registered name on Register shows the price its transfer costs on the Transfer page');
    // Its registration answer is kept and its transfer answer is not, so this search still asks the registrar and counts. As a suggestion it asks nothing.
    $counted='domains.search.ip:'.hash('sha256','192.0.2.77');\Illuminate\Support\Facades\RateLimiter::clear($counted);
    $search=static function(array $more=[]) use($controller,$req,$key,$limiter,$counted):array{
        $from=$limiter->calls;$controller->check($req(['domain'=>'transfer-placeholder.com','_request_key'=>$key,...$more]));
        return [$limiter->calls-$from,\Illuminate\Support\Facades\RateLimiter::attempts($counted)];
    };
    $limiter->calls=1;
    same([[1,0],[0,0],[1,1],[0,1]],[$search(),$search(['tile'=>1]),$search(),$search()],'Only the transfer lookup that was sent spends visitor quota');
    \Illuminate\Support\Facades\RateLimiter::clear($counted);
    $before = $state->calls;
    same('transferable', $check(false)['status'], 'A taken registration can still offer its transfer');
    same([2,2], [$state->calls-$before, \Illuminate\Support\Facades\RateLimiter::attempts($counted)],
        'The two physical lookups use one visitor place each');
    \Illuminate\Support\Facades\RateLimiter::increment($counted, 60, 45);
    $before = $state->calls;
    same('taken', $check(false)['status'], 'The first lookup retains its answer when transfer has no visitor headroom');
    same([1,48], [$state->calls-$before, \Illuminate\Support\Facades\RateLimiter::attempts($counted)],
        'The last place admits only one lookup');
    \Illuminate\Support\Facades\RateLimiter::clear($counted);
    $limiter->calls=0; $store->forgetAnswer('transfer-placeholder.com');
    $tile=$controller->check($req(['domain'=>'transfer-placeholder.com','_request_key'=>$key,'tile'=>1]))->getData(true);
    same([1,'taken'],[$limiter->calls,$tile['status']],'A taken suggestion makes only its availability read, no transfer read');
    app()->forgetInstance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class);
    app()->forgetInstance(Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class);
    $public->states = ['pending transfer'];
    $assertRefusal($check(), 'already in progress');
    $page = (new OwnedTransferController($store))->show($req(['name' => 'transfer-placeholder.com'], 'GET'))->render();
    expect(str_contains($page, 'data-mode="transfer"'), 'Transfer page requests transfer results');
    expect(storefrontDom($page)->query('//*[@id="domains-before"]//li')->length > 0, 'transfer.steps: Read what to do at the current registrar before the transfer.');
    // Transfer-only sales must not depend on a one-year registration check. The real Enom
    // adapter rejects that query when the synthetic registry requires at least two years.
    $public->states = ['active'];
    $b = \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$tlds[0]->server_id)->sole());
    $registry = (new ReflectionProperty($transferBindings,'registry'))->getValue($transferBindings);
    $wire = new class implements Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Transport {
        public function send($environment,$command,array $parameters,string $uid,string $token,int $timeoutMs): string {
            return '<interface-response><Command>'.$command->value.'</Command><ErrCount>0</ErrCount><Done>true</Done><Domains><Domain><Name>transfer-placeholder.com</Name><RRPCode>211</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP><Properties><Transferable>true</Transferable><MinRegYear>2</MinRegYear></Properties></Domain></Domains></interface-response>';
        }
    };
    $registry->registerBoundReader($b,static function($binding,$credentials)use($wire,$state){
        $driver=new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver(new Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter($binding,$credentials['token'],'synthetic',$wire),['com']);
        return new class($driver,$state) implements RegistrarDriver {
            public function __construct(private RegistrarDriver $driver,private object $state){}
            public function binding():AccountBinding{return $this->driver->binding();}
            public function accountCapabilities(RequestContext $c):Capabilities{return $this->driver->accountCapabilities($c);}
            public function balance(RequestContext $c):DriverResult{return $this->driver->balance($c);}
            public function quote(Query $q,RequestContext $c):DriverResult{return $this->driver->quote($q,$c);}
            public function availability(Query $q,RequestContext $c):DriverResult{
                if ($q->action->value === 'register' || ($this->state->missingTransferClass ?? false)) {
                    $r = $this->driver->availability($q, $c);
                    return new DriverResult($r->binding, $r->disposition, $r->sendState, $r->reason,
                        new Paymenter\Extensions\Servers\Domains\Data\Evidence(available: $q->action->value === 'transfer'));
                }
                if(isset($this->state->exception)){$this->state->plainThrown=($this->state->plainThrown??0)+1;throw $this->state->exception;}return $this->driver->availability($q,$c);}
            public function readDomain(string $n,RequestContext $c):DriverResult{return $this->driver->readDomain($n,$c);}
            public function readRenewalDomain(string $n,RequestContext $c):DriverResult{return $this->driver->readRenewalDomain($n,$c);}
            public function renewalAssessment(Query $q,RequestContext $c):DriverResult{return $this->driver->renewalAssessment($q,$c);}
            public function confirmRenewalExpiry(string $name, RequestContext $context): bool { return $this->driver->confirmRenewalExpiry($name, $context); }
        public function reconcile(AttemptEvidence $a,RequestContext $c, StatusRead $mode = StatusRead::Full):ReconciliationResult{return $this->driver->reconcile($a,$c,$mode);}
        };
    });
    // A taken registration may lack premium metadata. Only the independent transfer read can grant eligibility.
    same('taken', $check(false)['status'], 'A negative registration answer alone never offers a transfer purchase');
    same('transferable', $check()['status'], 'A taken name without registration pricing still gets the transfer check');
    $state->missingTransferClass = true;
    same('transfer_unconfirmed', $check()['status'], 'A transfer with unknown premium status remains blocked');
    $state->missingTransferClass = false;
    $q = new Paymenter\Extensions\Servers\Domains\Catalogue\Query($b,['com'],'register');
    $ports->apply(Paymenter\Extensions\Servers\Domains\Catalogue\Edit::seller($b,'com',['transfer']),$ports->readOffers($q,Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
    foreach ([true,false] as $transferMode) {
        $onlyTransfer = $check($transferMode);
        same('transferable',$onlyTransfer['status'],'Transfer-only sales bypass registration minimum terms');
        expect(str_contains($onlyTransfer['html'],'value="transfer"'),'Transfer-only sales retain the Transfer action');
    }
    // Without registration offers, the initial Taken placeholder is not confirmed availability.
    $limiter->calls=1;
    app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class,new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime);
    app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,$limiter);
    same('busy',$check(false)['status'],'A transfer-only seller keeps Retry when no registration read confirmed Taken');
    app()->forgetInstance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class);
    app()->forgetInstance(Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class);
    // Plain reader exceptions must not impersonate typed public eligibility reasons.
    $state->exception=new DomainException('premium');$public->states=['active'];
    $failures=[];$spoof=$check();same(1,$state->plainThrown,'The actual bound reader throws the plain exception');if($spoof['status']!=='transfer_unconfirmed'||!str_contains($spoof['html'],'data-domains-retry')||str_contains($spoof['html'],'premium domains')){$failures[]='Plain provider exception must stay unconfirmed with Retry';}
    $state->exception=new \Paymenter\Extensions\Servers\Domains\Operations\WriteHeld('premium_name');$typed=$check();same('transfer_refused',$typed['status'],'Typed premium refusal remains authoritative');expect(str_contains($typed['html'],'premium domains')&&!str_contains($typed['html'],'data-domains-retry'),'Typed refusal retains fixed safe guidance');
    unset($state->exception);
    $user=commerceUser();$product=$native->product($tlds[0],'register');
    $order=App\Models\Order::create(['user_id'=>$user->id,'currency_code'=>'USD','status'=>'pending']);
    $service=App\Models\Service::withoutEvents(fn()=>App\Models\Service::create(['order_id'=>$order->id,'user_id'=>$user->id,'product_id'=>$product->id,'plan_id'=>$product->plans()->where('billing_period',1)->sole()->id,'price'=>10,'quantity'=>1,'currency_code'=>'USD','status'=>'pending']));
    Paymenter\Extensions\Servers\Domains\Models\Domain::create(['domain'=>'transfer-placeholder.com','sld'=>'transfer-placeholder','tld'=>'com','reservation_name'=>'transfer-placeholder.com','user_id'=>$user->id,'service_id'=>$service->id,'server_id'=>$tlds[0]->server_id,'registrar_key'=>'enom','account_fingerprint'=>$tlds[0]->account_fingerprint,'authority_generation'=>1,'status'=>'registration_pending']);
    $reads=$state->calls;$reserved=$check();
    same('transfer_refused', $store->transferForRegistered('transfer-placeholder.com')['status'], 'A reserved name still cannot transfer');
    if($reserved['status']!=='transfer_refused'||!str_contains($reserved['html'],'Contact support')||str_contains($reserved['html'],'data-domains-retry')||str_contains($reserved['html'],'name="action"')){$failures[]='Local reservation must refuse with support and no retry or purchase';}
    same($reads,$state->calls,'Reserved names never reach the provider');
    same('taken',$check(false)['status'],'Registration reservation remains Taken');
    foreach($failures as $failure){echo 'FAIL: '.$failure."\n";}expect($failures===[],implode('; ',$failures));
    $policy=\Illuminate\Support\Facades\DB::table('domains_sales_policies')->where('tld','com');
    $policy->update(['transfer_enabled'=>false]);
    expect(!str_contains($check(false)['html'],e(route('domains.domains.transfer',['name'=>'transfer-placeholder','tld'=>'com']))),'A TLD with transfers off has no transfer link on Register');
    $policy->update(['transfer_enabled'=>true]);

    echo "Customer transfer reasons, next steps and registration isolation passed.\n";
};
// Offline customer transfer results.
$cases['date'] = static function () use (&$session, &$state, &$transferBindings, &$public, &$rdap, &$url, &$events, &$eligibility, &$clock, &$offers, &$store, &$native, &$controller, &$server, &$tlds, &$req, &$input, &$method, &$r, &$key, &$check, &$transfer, &$assertRefusal, &$result, &$reason, &$now, &$recent, &$dom, &$failures, &$coherent, &$fresh, &$previous, &$datedOnly, &$unknown, &$failure): void {
    extract(commerceFixture(true));
    require dirname(__DIR__).'/Domains/routes/web.php';
    require dirname(__DIR__).'/Domains/routes/owned.php';
    storefrontViews();
    $session = app('request')->session();
    $state = (object) ['calls' => 0, 'fail' => false];
    $transferBindings = storefrontTransferReader($state);
    $public = (object) ['status' => 200, 'states' => ['client transfer prohibited'], 'created' => '2020-01-01T00:00:00Z', 'transferred' => null];
    $rdap = new Rdap(static function ($url) use ($public): array {
        $events = [['eventAction' => 'registration', 'eventDate' => $public->created], ['eventAction' => 'expiration', 'eventDate' => '2027-01-01T00:00:00Z']];
        if ($public->transferred) { $events[] = ['eventAction' => 'transfer', 'eventDate' => $public->transferred]; }
        if (!str_contains($url, 'dns.json') && isset($public->afterRead)) { ($public->afterRead)(); }
        return ['status' => str_contains($url, 'dns.json') ? 200 : $public->status,
            'body' => json_encode(str_contains($url, 'dns.json') ? ['services' => [[['com'], ['https://rdap.example.com/']]]]
                : ['objectClassName' => 'domain', 'ldhName' => 'transfer-placeholder.com', 'status' => $public->states, 'events' => $events])];
    });
    $eligibility = activeFixtureEligibility($transferBindings, $clock, $offers, new TransferPrecheck($rdap));
    $store = activeFixtureStorefront($offers, $native, $transferBindings, $eligibility, $clock);
    $controller = new StorefrontController($store);
    $server = App\Models\Server::findOrFail($tlds[0]->server_id);
    fixtureTestTransfers($server);
    $req = static function (array $input = [], string $method = 'POST') use ($session): Request {
        $r = Request::create('/domains/check', $method, $input, server: ['REMOTE_ADDR' => '192.0.2.77']);
        $r->setLaravelSession($session); return $r;
    };
    $key = FormKeys::issue($req(), 'search');
    $check = static fn (bool $transfer = true) => $controller->check($req(['domain' => 'transfer-placeholder.com', '_request_key' => $key, 'mode' => $transfer ? 'transfer' : 'register']))->getData(true);
    $assertRefusal = static function (array $result, string $reason) : void {
        expect(str_contains($result['html'], $reason), 'Transfer result explains: '.$reason.'; actual: '.strip_tags($result['html']));
        expect(!str_contains($result['html'], 'name="action"'), 'Refused transfer has no purchase action');
    };
    $public->created=$now->modify('-30 minutes')->format(DATE_ATOM);
    $recent=$check();$dom=storefrontDom($recent['html']);
    same('transfer_wait',$recent['status'],'A known registry lock is waiting, not an uncertain check');
    expect(str_contains($recent['html'],StaffTime::day(StaffTime::local($now->modify('-30 minutes')->modify('+60 days')->getTimestamp()))),'transfer.refused: The customer sees the exact public lock end');
    same('Wait to transfer',trim($dom->query('//*[contains(@class,"domains-result__status")]')->item(0)->textContent),'The rendered status describes a dated wait');
    $failures=[];if(!str_contains($recent['html'],'Unlock this domain at your current registrar')){$failures[]='Dated wait must retain independent registrar unlock instruction';}
    fixtureRules($server, ['creation_lock_days'=>60]);
    $public->afterRead=static function()use($server):void{fixtureRules($server, ['creation_lock_days'=>120]);};
    $coherent=$check();
    if(!str_contains($coherent['html'],'registered less than 60 days ago')||str_contains($coherent['html'],'120 days')){$failures[]='Reason and retry date must retain one applied policy snapshot';}
    unset($public->afterRead);
    $fresh=$check();expect(str_contains($fresh['html'],'registered less than 120 days ago')&&str_contains($fresh['html'],StaffTime::day(StaffTime::local($now->modify('-30 minutes')->modify('+120 days')->getTimestamp()))),'A new check independently applies current policy');
    fixtureRules($server, ['creation_lock_days'=>60]);
    $public->created='2020-01-01T00:00:00Z';$public->transferred=$now->modify('-30 minutes')->format(DATE_ATOM);$public->states=['server transfer prohibited'];
    $previous=$check();if(!str_contains($previous['html'],'transferred less than 60 days ago')||!str_contains($previous['html'],StaffTime::day(StaffTime::local($now->modify('-30 minutes')->modify('+60 days')->getTimestamp())))||!str_contains($previous['html'],'Unlock this domain at your current registrar')){$failures[]='Prior transfer plus server lock must retain date, applied days and unlock instruction';}
    $public->states=['active'];$datedOnly=$check();expect(!str_contains($datedOnly['html'],'Unlock this domain at your current registrar'),'Dated-only restriction invents no registrar lock');$public->transferred=null;

    $public->created='2020-01-01T00:00:00Z';$public->status=503;$state->transferable='false';
    $unknown=$check();same('transfer_unconfirmed',$unknown['status'],'Unknown registrar eligibility is not a hard refusal');
    expect(str_contains($unknown['html'],'data-domains-retry')&&!str_contains($unknown['html'],'name="action"'),'Unconfirmed transfer offers Retry and no purchase');
    foreach($failures as $failure){echo 'FAIL: '.$failure."\n";}expect($failures===[],implode('; ',$failures));
    echo "Native storefront transfer waits and unknown outcomes passed\n";
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
