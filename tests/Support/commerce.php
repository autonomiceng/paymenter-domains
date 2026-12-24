<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/FakeRegistrar.php';
require_once __DIR__.'/offer-generation.php';
require_once __DIR__.'/offer-writers.php';
require_once __DIR__.'/commerce-database.php';
use App\Models\{Category, Currency, Server};
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Capabilities, Disposition, DriverResult, Environment, Evidence, ResultReason, SendState,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{
    CatalogueRate, NativeCatalogue, PriceCatalogue, PricingRules,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar;

function commerceFixture(bool $eligible = false, ?Closure $activation = null, Environment $environment = Environment::Test, string $ending = 'com', bool $active = true, ?Closure $authorize = null, array $registrars = ['enom','namesilo'], bool $nameSiloLocal = true, array $identities = [], ?InstalledCommerceFixture $installed = null, bool $freshOperation = false, bool $fundedRegistration = false): array
{
    if (class_exists(FixtureSetup::class, false)) { $fixtureTimer = new FixtureSetup; }
    if(!app()->bound(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)){app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new \Paymenter\Extensions\Servers\Domains\Tests\FakeClock(new DateTimeImmutable('2026-10-18T12:00:00Z')));}
    if (!$active) { throw new LogicException('Final package fixtures require active commerce.'); }
    // Whether a call is $eligible changes only its fake driver, so every standard call starts from the same catalogue.
    $standard = $activation === null && $environment === Environment::Test
        && $ending === 'com' && $authorize === null && $registrars === ['enom', 'namesilo'] && $nameSiloLocal && $identities === [];
    $snapshot = match (true) { !$standard => null, !$freshOperation || !$eligible => 'CATALOGUE', $fundedRegistration => 'FUNDED', default => 'OPERATION' };
    $installed ??= InstalledCommerceFixture::prepare($snapshot);
    $installed->consume();
    $catalogue = $installed->catalogue;
    app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class);app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts::class);
    // Fresh empty ports keep the installed catalogue contract, without retaining provider factories.
    $runtimePorts=new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
    $runtimePorts->registerInitialManagedRecordObservations(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::initialManagedRecordObservations(...));
    app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts::class,$runtimePorts);
    if ($catalogue === null) {
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'format' => '1,000.00', 'prefix' => '$', 'suffix' => '']);
        Category::create(['name' => 'Domains', 'slug' => 'domains', 'description' => 'Domains']);
    }
    $registry = new RegistrarRegistry;
    $reads = (object) ['calls' => 0, 'premium' => false, 'available' => true, 'transferable' => false];
    $verifier = new class implements AccountVerifier {
        public function verify(Environment $env, #[SensitiveParameter] array $credentials): string { return $credentials['token']; }
    };
    foreach (['enom', 'namesilo'] as $key) {
        $factory = static function (AccountBinding $b, array $c) use ($eligible, $reads): FakeRegistrar {
            expect(Illuminate\Support\Facades\DB::transactionLevel() === 0, 'No provider reads under locks'); $reads->calls++;
            $driver = new FakeRegistrar($b, new Capabilities($b, []), $eligible
                ? new DriverResult($b, Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged, new Evidence(premium: $reads->premium, available: $reads->available))
                : new DriverResult($b, Disposition::Unknown, SendState::PossiblySent, ResultReason::Unverified));
            if ($reads->transferable) { $driver->transferable = new DriverResult($b, Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged, new Evidence(premium: false, available: true)); }
            return $driver;
        };
        $registry->register($key, ['token'], $verifier, $factory, registrationPreflightFactory:$key==='enom'?$factory:null,authenticator:$key==='namesilo'&&$nameSiloLocal?new class implements \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator {
            public function authenticate(Environment $environment,array $credentials):void { /* Synthetic connectivity only. */ }
        }:null);
    }
    $bindings = new AccountBindings($registry); $prices = new PriceCatalogue();
    $native = new NativeCatalogue();
    $now = new DateTimeImmutable('2026-10-18T12:00:00Z');
    $clock=new \Paymenter\Extensions\Servers\Domains\Tests\FakeClock($now);
    // Callers that test permissions pass the installed staff rule; staff arranging below then needs a staff actor.
    $ports=new \Paymenter\Extensions\Servers\Domains\Catalogue\CallerPorts(new \Paymenter\Extensions\Servers\Domains\Catalogue\Projection($native),$clock,$bindings,$authorize??static fn()=>null,static fn()=>true);
    $caps=new \Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities($ports,$clock,static fn()=>null);
    $prices=new PriceCatalogue($caps,$ports);$native=new NativeCatalogue();
    $offers=new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers($ports,$bindings,$native);
    app()->instance(AccountBindings::class,$bindings);app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
    if ($catalogue === null) {
        $tlds = seedCommerceCatalogue($bindings, $ports, $now, $environment, $ending, $activation, $registrars, $identities);
    } else {
        config($catalogue['config']);
        $reads->calls = $catalogue['reads'];
        $tlds = array_map(static fn (array $row) => (new Tld)->newFromBuilder($row), $catalogue['tlds']);
    }
    return ['restoredOperation' => $catalogue !== null && $snapshot !== 'CATALOGUE', 'restoredRegistration' => $catalogue['funded'] ?? false, ...compact('bindings','prices','native','now','tlds','reads','clock','ports','caps','offers'), 'fixturePorts' => $ports, 'fixtureClock' => $clock];
}

function seedCommerceCatalogue(AccountBindings $bindings, ?\Paymenter\Extensions\Servers\Domains\Catalogue\CallerPorts $ports,
    DateTimeImmutable $now, Environment $environment, string $ending, ?Closure $activation, array $registrars, array $identities): array
{
    $tlds = [];
    foreach ($registrars as $key) {
        // Schema is ready; this synthetic insert does not exercise native server installation.
        $server = Server::withoutEvents(static fn () => Server::create(['name' => 'Synthetic', 'type' => 'server', 'extension' => 'Domains', 'enabled' => true]));
        $review=null;
        if($key==='namesilo'){
            if ($environment === Environment::Test) { config(['domains.namesilo_account.environment'=>'test']); }
            // Use the real local enrollment/review with a synthetic authenticator; no provider routing is installed.
            $role=App\Models\Role::create(['name'=>'Synthetic account reviewer','permissions'=>array_keys(\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::permissions())]);
            $actor=App\Models\User::create(['first_name'=>'Synthetic','last_name'=>'Reviewer','email'=>'fixture-enrollment@example.test','password'=>'synthetic-password','role_id'=>$role->id]);
            $class=\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::class;
            $review=new $class($actor->id,$server->id,null,'configure',$class::ticket($actor->id,$server->id,null,'configure',$class::stamp($server->id,null)),'Synthetic fixture account enrollment');
        }
        $binding = $bindings->configure($server->id, $key, $environment, ['token' => $identities[$key]??'account-'.$key],$review);
        // This shared fixture keeps its explicit historical arithmetic; new-account defaults have an upgrade regression.
        \Illuminate\Support\Facades\DB::transaction(static fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Settings\BusinessSetting::saveLocked(PricingRules::KEY,\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::DEFAULT));
        if ($environment === Environment::Live) { $bindings->confirmLiveSite($server->id, rtrim(config('app.url'), '/')); }
        $bindings->setProcessing($server->id, true, $activation ?? syntheticActivation());
        $tld = Tld::create(tldColumns(['server_id' => $server->id, 'registrar_key' => $key, 'account_fingerprint' => $binding->fingerprint,
            'tld' => $ending, 'enabled' => true, 'min_years' => 1, 'max_years' => 3, ...($ports !== null?['registry_fields'=>[]]:[])]));
        $terms = $key === 'enom' ? [1, 3] : [1];
        if($ports !== null){
            $q=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,[$ending],'register');
            $rev=fn()=>$ports->readOffers($q,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision;
            $costs=[];
            foreach([['renew',1,'8.0000'],['transfer',1,'7.0000'],...array_map(static fn($n)=>['register',$n,'6.0000'],$terms)] as [$a,$n,$cost]){
                $costs[]=new \Paymenter\Extensions\Servers\Domains\Catalogue\Cost($a,$n,true,\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::decimal(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::units($cost)*$n,4),\Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$now,$now->modify('+1 day'));
            }
            $ports->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding,$ending,$costs),$rev());
            $ports->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FactsObserved($binding,$ending,new \Paymenter\Extensions\Servers\Domains\Catalogue\Facts(['register'=>$terms,'renew'=>[1],'transfer'=>[1]],[],true,false,false,'synthetic',$now,$now->modify('+1 day'))),$rev());
            $ports->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::override($binding,$ending,new \Paymenter\Extensions\Servers\Domains\Catalogue\Intent(sell:true,longest:max($terms),transfers:true)),$rev());
            $ports->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::seller($binding,$ending,['register','transfer']),$rev());
            $tlds[]=$tld->fresh();continue;
        }
        throw new LogicException('Final package fixtures require active commerce.');
    }
    if ($ports === null) { return $tlds; }
    $first=AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$tlds[0]->server_id)->sole());
    $q=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($first,[$ending],'register');
    $ports->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::seller($first,$ending,['register','transfer']),$ports->readOffers($q,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
    return $tlds;
}

/** The checkout and its payment worker run on the same test deployment. */
function fixtureTransferSite(): void
{
    config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.transfer'=>true]);
}

/** Approve the synthetic Enom Test account for transfers using its own binding and protocol. */
function fixtureTestTransfers(int|\App\Models\Server $server): void
{
    $server = is_int($server) ? \App\Models\Server::findOrFail($server) : $server;
    $binding = AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $server->id)->sole());
    if ($binding->registrarKey !== 'enom' || $binding->environment !== Environment::Test) { return; }
    fixtureTransferSite();
    $type = \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer::class;
    $server->settings()->updateOrCreate(['key'=>$type::KEY],
        ['type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$binding->fingerprint,...$type::protocol($binding)])]);
}

/** An operation write through its one writer, as production makes it. */
function operationWrite(Paymenter\Extensions\Servers\Domains\Models\Operation $op, array $changes = []): bool
{ return Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations::apply($op, Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent::Note, $changes); }

function commerceReject(callable $call): void
{
    try { $call(); $caller=debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0];expect(false,'Expected commerce refusal at '.basename($caller['file']).':'.$caller['line']); }
    catch (DomainException|InvalidArgumentException|LogicException|Illuminate\Database\Eloquent\ModelNotFoundException|Illuminate\Database\MultipleRecordsFoundException $e) { }
}

/** Independent synthetic provider support, with an explicit age for financial fixture preparation. */
function activeCommerceFacts(DateTimeImmutable $now,DateTimeImmutable $until,?\Paymenter\Extensions\Servers\Domains\Catalogue\CallerPorts $ports=null): void
{
    foreach(Tld::all() as $t){
        $terms=$t->registrar_key==='enom'?[1,3]:[1];
        Illuminate\Support\Facades\DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_facts'=>
            \Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::encodeFacts(new \Paymenter\Extensions\Servers\Domains\Catalogue\Facts(
                ['register'=>$terms,'renew'=>[1],'transfer'=>[1]],[],true,false,false,'synthetic',$now,$until))]);
        if($ports!==null){
            // Independent scenarios rewind this synthetic clock; discard only observations from its future.
            foreach(\Paymenter\Extensions\Servers\Domains\Models\Price::where('server_id',$t->server_id)->where('tld',$t->tld)->get() as $p){
                if(costEvidence($p)===null){continue;}
                $cost=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::cost(\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode(costEvidence($p)));
                if($cost->observedAt<=$now){continue;}
                $reset=new \Paymenter\Extensions\Servers\Domains\Catalogue\Cost($cost->action,$cost->term,$cost->enabled,$cost->total,$cost->sourceUnit,$cost->source,$now,$until,normalized:true);
                Illuminate\Support\Facades\DB::table('domains_prices')->where('id',$p->id)->update([...costColumns(\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::json(\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::encodeCost($reset)))]);
            }
            $b=AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$t->server_id)->sole());
            $q=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($b,[$t->tld],'register');
            $ports->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::republish($b,$t->tld),$ports->readOffers($q,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
        }
    }
}

/** A new independent checkout observes the same synthetic costs at its own scenario clock. */
function activeCommerceCostObservations(DateTimeImmutable $now,DateTimeImmutable $until,\Paymenter\Extensions\Servers\Domains\Catalogue\CallerPorts $ports): void
{
    foreach(Tld::all() as $t){
        $binding=AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$t->server_id)->sole());
        $costs=[];
        foreach(\Paymenter\Extensions\Servers\Domains\Models\Price::where('server_id',$t->server_id)->where('tld',$t->tld)->get() as $row){
            if(costEvidence($row)===null){continue;}
            $cost=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::cost(\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode(costEvidence($row)));
            $costs[]=new \Paymenter\Extensions\Servers\Domains\Catalogue\Cost($cost->action,$cost->term,$cost->enabled,$cost->total,$cost->sourceUnit,$cost->source,$now,$until,normalized:true);
        }
        $query=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,[$t->tld],'register');
        $ports->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding,$t->tld,$costs),$ports->readOffers($query,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
    }
}

function fixtureNoticeEvents(?int $domain=null,?string $template=null): \Illuminate\Support\Collection
{
    $rows=\Illuminate\Support\Facades\DB::table(\Paymenter\Extensions\Servers\Domains\Audit\Audit::TABLE)->where('subject_type','domain')->where('kind','like','notice_%')->when($domain!==null,fn($q)=>$q->where('subject_id',$domain))->orderBy('id')->get();
    return $template===null?$rows:$rows->filter(fn($r)=>\Paymenter\Extensions\Servers\Domains\Audit\Audit::details($r)['template']===$template)->values();
}
function fixtureScan(string $producer,int $server=0,int $after=0,int $due=0): void
{ \Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save($producer,$server,['after_id'=>$after,'due_at'=>$due,'pending'=>null]); }
function fixtureCandidates(string $kind,int $accounts=8,int $limit=25): array
{
    $out=[];
    foreach($kind==='refund'?['refund','complimentary']:[$kind] as $producer){
        foreach(\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::accounts($producer,$accounts) as $a){
            $page=$kind==='timeout'?\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates::timeoutPage($a,$limit):\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates::refundPage($a,$producer==='complimentary',$limit);
            $out[$a->server_id]=[...($out[$a->server_id]??[]),...$page];
        }
    }
    return $out;
}
