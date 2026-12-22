<?php
// Fresh active-catalogue checkout data from installed ZIP classes; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts,Context,Cost,Edit,Facts,FactsObserved,FeedObserved,Intent,Query,Revision,CatalogueActivation};
use Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator;
use Paymenter\Extensions\Servers\Domains\Data\{Environment,RequestBudget,RequestContext,RequestOrigin,SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, ProfileAttempt};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{Refunds, ReturnOutcome};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PricingRule};
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;

function installedFreshCommerceFixture(): array
{
    same('active',CatalogueActivation::routeState()['state'],'Fresh ZIP starts with the offer catalogue active');
    App\Models\Currency::firstOrCreate(['code'=>'USD'],['name'=>'US Dollar','format'=>'1,000.00','prefix'=>'$','suffix'=>'']);
    App\Models\Category::create(['name'=>'Domains','slug'=>'domains','description'=>'Domains']);
    $registry=new Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
    $reads=(object)['calls'=>0];
    $verifier=new class implements Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier {
        public function verify(Paymenter\Extensions\Servers\Domains\Data\Environment $env,#[SensitiveParameter] array $credentials): string {return $credentials['token'];}
    };
    $reader=static function($binding,$credentials)use($reads){
        expect(Illuminate\Support\Facades\DB::transactionLevel()===0,'No provider reads under locks');$reads->calls++;
        return new Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar($binding,new Paymenter\Extensions\Servers\Domains\Data\Capabilities($binding,[]),
            new Paymenter\Extensions\Servers\Domains\Data\DriverResult($binding,Paymenter\Extensions\Servers\Domains\Data\Disposition::Accepted,
                Paymenter\Extensions\Servers\Domains\Data\SendState::Sent,Paymenter\Extensions\Servers\Domains\Data\ResultReason::Acknowledged,
                new Paymenter\Extensions\Servers\Domains\Data\Evidence(premium:false,available:true)));
    };
    $registry->register('enom',['token'],$verifier,$reader);
    $registry->register('namesilo',['token'],$verifier,$reader,authenticator:new class implements CredentialAuthenticator {
        public function authenticate(Environment $environment,#[SensitiveParameter] array $credentials): void {}
    });
    $bindings=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($registry);
    $prices=new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PriceCatalogue();
    $native=new Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue();
    $now=installedFreshTime();
    app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new Paymenter\Extensions\Servers\Domains\Tests\FakeClock($now));
    foreach([\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class=>$bindings,Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::class=>$native,
        \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PriceCatalogue::class=>$prices]as$type=>$instance){app()->instance($type,$instance);}
    // Active routing composes the installed scheduler as well as checkout readers.
    \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::register();
    $server=App\Models\Server::create(['name'=>'Synthetic active Enom','type'=>'server','extension'=>'Domains','enabled'=>true]);
    $binding=$bindings->configure($server->id,'enom',Paymenter\Extensions\Servers\Domains\Data\Environment::Test,['token'=>'account-enom']);
    $bindings->setProcessing($server->id,true,static fn()=>null);
    // Synthetic TEST deployment and protocol acceptance; the installed routing/feature guards stay real.
    config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.registration'=>true,'domains.enom_writes.renewal'=>true]);
    $server->settings()->create(['key'=>Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal::KEY,'type'=>'string','encrypted'=>true,
        'value'=>json_encode(['fingerprint'=>$binding->fingerprint,...Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal::protocol($binding)])]);
    $ports=CallerPorts::routed();expect($ports instanceof CallerPorts,'Fresh checkout uses installed active ports');
    $costs=[];
    foreach([['register','6.0000'],['renew','8.0000']]as[$action,$amount]){$costs[]=new Cost($action,1,true,$amount,Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$now,$now->modify('+1 day'));}
    $revision=$ports->apply(new FeedObserved($binding,'com',$costs),new Revision(0,0,0));
    $revision=$ports->apply(new FactsObserved($binding,'com',new Facts(['register'=>[1],'renew'=>[1],'transfer'=>[]],[],true,false,false,'synthetic',$now,$now->modify('+1 day'))),$revision);
    $revision=$ports->apply(Edit::override($binding,'com',new Intent(sell:true)),$revision);
    $ports->apply(Edit::seller($binding,'com',['register']),$revision);
    $tlds=[Paymenter\Extensions\Servers\Domains\Models\Tld::where('server_id',$server->id)->sole()];
    return compact('bindings','prices','native','now','tlds','reads');
}

require_once __DIR__.'/FakeRegistrar.php';
require_once __DIR__.'/offline-acquisition.php';
require_once __DIR__.'/money-receipt.php';
require_once __DIR__.'/installed-module-routing.php';

final class InstalledReplayGateway extends MoneyReceiptGateway
{
    public static bool $readOnly = false;
    public static int $handoffs = 0;
    public static ?\Closure $onLedger = null;

    public function receiptLedger(App\Models\Invoice $invoice): array
    {
        $next = self::$onLedger; self::$onLedger = null; $next?->__invoke();
        return parent::receiptLedger($invoice);
    }

    public function allocateReceiptReturn(App\Models\Invoice $invoice, string $receipt, string $key, int $minor): array
    {
        self::$handoffs++;
        expect(!self::$readOnly, 'Retained gateway allocations must never be handed off again');
        return parent::allocateReceiptReturn($invoice, $receipt, $key, $minor);
    }
}
class_alias(InstalledReplayGateway::class, 'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');

function installedFreshRetention(AccountBindings $bindings, NativeCatalogue $native, FakeClock $clock,
    App\Models\User $user, App\Models\Product $enomProduct, string $receipt): void
{
    Illuminate\Support\Facades\Queue::fake();
    $checkout = static function (App\Models\Product $product, string $name) use ($user): Operation {
        $cart = commerceCart($user);
        commerceAdd($cart, $product, $name);
        commerceCheckout($user, $cart)->assertHasNoErrors();
        return Operation::whereHas('domain', fn ($holding) => $holding->where('domain', $name))->sole();
    };
    $returned = $checkout($enomProduct, placeholderComFixtureName('retained-return-placeholder.com'));
    App\Models\Gateway::create(['extension'=>'AeStripe', 'name'=>'Synthetic replay gateway', 'type'=>'gateway', 'enabled'=>true]);
    App\Helpers\ExtensionHelper::addPayment($returned->invoice_id, 'AeStripe', '2.00', '0.00', 'first-retained-card');
    App\Helpers\ExtensionHelper::addPayment($returned->invoice_id, 'AeStripe', PricingRule::decimal(PricingRule::minor($returned->amount)-300), '0.00', 'second-retained-card');
    App\Helpers\ExtensionHelper::addPayment($returned->invoice_id, null, '1.00', '0.00', 'retained-bridge');
    $returned->fresh()->update(['state'=>'held', 'safe_code'=>'staff_review']);
    $staff = commerceUser();
    $staff->update(['role_id'=>App\Models\Role::create(['name'=>'Retention reviewer',
        'permissions'=>['admin.domains.view','admin.domains.manage','admin.invoices.update']])->id]);
    InstalledReplayGateway::$lost = false;
    InstalledReplayGateway::$onAllocated = static function (): void { InstalledReplayGateway::$outcome = 'pending'; };
    $credit = static fn () => PricingRule::minor((string) App\Models\Credit::where('user_id', $user->id)->where('currency_code', 'USD')->sum('amount'));
    $beforeCredit = $credit();
    (new Refunds($clock))->refundHeld($staff, $returned->id, 'customer_cancelled');
    same($beforeCredit+100, $credit(), 'Exactly one dollar of native account credit is issued');
    same(2, InstalledReplayGateway::$sends, 'The two receipt allocations were sent exactly once');
    assertInstalledPartialReturn($returned->fresh());
    // The fake provider has its own state across process boots, independent of Domains funding.
    file_put_contents($receipt.'.gateway', json_encode(InstalledReplayGateway::$returns, JSON_THROW_ON_ERROR));

    Illuminate\Support\Facades\Auth::login($staff);
    $ports = CallerPorts::routed();
    [$tld] = seedCommerceCatalogue($bindings, $ports, $clock->now(), Environment::Test, 'net',
        static fn () => null, ['namesilo'], []);
    $binding = AccountBindings::binding(Account::where('server_id', $tld->server_id)->sole());
    installedFixtureRenewalReviews();
    $offer = new Query($binding, ['net'], 'register');
    $ports->apply(Edit::republish($binding, 'net'), $ports->readOffers($offer, Context::Staff)[0]->revision);
    $product = $native->product($tld->fresh(), 'register');
    expect($product !== null, 'Reviewed annual renewal allows the NameSilo registration product');
    $op = $checkout($product, reservedFixtureName('example.net'));
    App\Helpers\ExtensionHelper::addPayment($op->invoice_id, null, $op->amount, '0.00', 'retained-profile-payment');
    $claims = new OperationClaims($bindings, $clock);
    $claim = $claims->claim($op->id);
    expect($claim !== null, 'Native funding authorizes the NameSilo contact claim');
    $calls = [];
    $contact = [];
    $exchange = static function ($origin, string $command, array $parameters) use (&$calls, &$contact): string {
        same(0, Illuminate\Support\Facades\DB::transactionLevel(), 'Contact exchange runs outside database locks');
        $calls[] = $command;
        $reply = match ($command) {
            'contactAdd' => ['contact_id'=>'901'],
            'contactList' => ['contact'=>[...$contact, 'contact_id'=>$parameters['contact_id'], 'default_profile'=>'0']],
            default => throw new LogicException('Unexpected synthetic contact command'),
        };
        if ($command === 'contactAdd') {
            $contact = array_combine(['first_name','last_name','company','address','address2','city','state','zip','country','email','phone'], array_values($parameters));
        } else {
            same(['contact_id'=>'901'], $parameters, 'Readback requests the exact created profile');
        }
        return json_encode(['request'=>['operation'=>$command], 'reply'=>['code'=>300, ...$reply]], JSON_THROW_ON_ERROR);
    };
    $profiles = offlineRegistrationProfiles($binding, $claims, $clock, $exchange);
    $profiles->prepare($claim[0], new RequestContext($binding, RequestOrigin::Background, $clock->now()->modify('+25 seconds'), new RequestBudget(3), $clock));
    same(['contactAdd','contactList'], $calls, 'Verified contact requires creation and exact readback');
    same('verified', ProfileAttempt::load($op->id)->state(), 'Verified contact has a durable operation');
    $bindings->setProcessing($binding->serverId, false);
}

function assertInstalledPartialReturn(Operation $op): void
{
    $plan = MoneyFacts::returnOf($op);
    same(100, $plan['bridge'], 'The non-gateway receipt becomes account credit');
    $money = null; [[, $settled], [, $pending]] = ReturnOutcome::of($op, $money)->active();
    same(['refunded','pending'], [$settled['state'], $pending['state']], 'One gateway share reversed and one still outstanding');
    same(PricingRule::minor($op->amount)-300, ReturnOutcome::of($op)->pending(), 'The exact pending share remains reserved');
    $reversal = App\Models\InvoiceTransaction::where('invoice_id', $op->invoice_id)->whereKey($plan['allocations'][0]['transaction_id'])->sole();
    same([200, 200], [ReturnOutcome::of($op, $money)->completed(), PricingRule::minor((string) $reversal->refunded_amount)], 'One exact signed native reversal backs the gateway result');
}

function verifyInstalledFreshRetention(string $receipt): void
{
    $contact = Operation::whereIn('id', Illuminate\Support\Facades\DB::table('domains_operation_steps')->where('step_type', 'contact_profile')->select('operation_id'))->sole();
    $binding = AccountBindings::binding(Account::where('server_id', $contact->server_id)->sole());
    $clock = new FakeClock(installedFreshTime());
    $claims = new OperationClaims(app(AccountBindings::class), $clock);
    $unexpected = static fn () => throw new LogicException('Verified profile recovery must not call the registrar');
    $before = retained();
    $unknown = Operation::where('state', 'uncertain')->sole();
    same('paid', $unknown->invoice->status, 'The sealed acquisition retains the native paid invoice');
    expect($unknown->acquisitionAttempt()?->sealed(), 'The uncertain acquisition still has a seal');
    same(SendState::PossiblySent, $unknown->acquisitionAttemptFacts()?->sendState, 'Unknown execution keeps its possible send evidence');
    same(null, $claims->claim($unknown->id), 'A competing worker cannot reclaim the uncertain acquisition');
    for ($read = 0; $read < 2; $read++) {
        $profiles = offlineRegistrationProfiles($binding, $claims, $clock, $unexpected);
        same(array_fill_keys(['registrant','administrative','technical','billing'], '901'),
            $profiles->wireRoles($contact->operation_key, OperationClaims::payloadDigest($contact)), 'Independent readers recover the original NameSilo contact');
    }
    same($before, retained(), 'Contact and acquisition reads change no retained rows');

    $op = Operation::where('state', 'rejected')->sole();
    InstalledReplayGateway::$returns = json_decode(file_get_contents($receipt.'.gateway'), true, 512, JSON_THROW_ON_ERROR);
    assertInstalledPartialReturn($op);
    InstalledReplayGateway::$readOnly = true;
    $refunds = new Refunds($clock);
    // Ledger reads hold the money locks. Run the competing reconciliation after the first commit, before its next read.
    $competing = 0; InstalledReplayGateway::$onLedger = static function () use ($refunds, $op, &$competing): void {
        \Illuminate\Support\Facades\DB::afterCommit(static function () use ($refunds, $op, &$competing): void { $competing++; $refunds->creditRejected($op->id); }); };
    $refunds->creditRejected($op->id);
    same(1, $competing, 'The competing reconciliation ran between the first one\'s locked reads');
    same(0, InstalledReplayGateway::$handoffs, 'A competing reconciliation sends no gateway return');
    $after = retained();
    foreach (['credits','invoice_transactions'] as $table) {
        same($before[$table], $after[$table], 'A competing reconciliation preserves native '.$table);
    }
    same(MoneyFacts::evidence($op), MoneyFacts::evidence($op->fresh()), 'A competing reconciliation preserves allocation and credit evidence');
}

function installedFreshTime(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-10-18T12:00:00Z');
}
