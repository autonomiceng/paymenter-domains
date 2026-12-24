<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic transport only.
declare(strict_types=1);
require_once __DIR__.'/operation-row.php';
require_once dirname(__DIR__).'/native-app.php';
require_once __DIR__.'/adoption-holding.php';
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ReadCommand, Transport, Environment as EnomEnvironment};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalAcceptance};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalWriter;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAdmission, RenewalCompletion, RenewalExecution};
/** Staff turn renewal invoices off and on again before the first bill of an imported domain. */
function adoptedRenewalSwitch(array $f): void
{
    extract($f); $review = new \Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview($clock);
    $staff->update(['role_id' => \App\Models\Role::create(['name' => 'Renewal switch', 'permissions' => ['admin.domains.view', 'admin.domains.manage', 'admin.domains.holdings.stop', 'admin.domains.holdings.resume']])->id]);
    foreach (['stop' => true, 'resume' => false] as $action => $stopped) {
        $stamp = $review::stamp(\Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($domain->fresh(), advisory: true));
        $review->run($staff->fresh(), $domain->id, $action, $review::ticket((int) $staff->id, (int) $domain->id, $action, $stamp, $clock), 'Reviewed with the customer');
        same($stopped, $domain->fresh()->renewal_policy['renewals_stopped'], 'Staff switch: '.$action);
    }
    $domain->refresh();
}
/** A Live holding renews only inside the site's Live runtime: site switches, the listed account, the approval and Renewals on. */
function adoptedRenewalLiveSite(AccountBinding $binding): void
{
    $account = \Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $binding->serverId)->sole();
    config(['domains.enom_identity.environment' => 'live', 'domains.enom_live' => ['site' => config('app.url'), 'catalogue' => true, 'renewal' => true,
        'accounts' => [$account->stable_identity => ['fingerprint' => $binding->fingerprint, 'daily_call_cap' => 1000, 'daily_spend_limit_usd' => '1000.00']]]]);
    \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema::install(); syntheticApproval($account);
    $renewal = \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal::class;
    \App\Models\Server::findOrFail($binding->serverId)->settings()->create(['key' => \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive::key($binding, $renewal::KEY),
        'type' => 'string', 'encrypted' => true, 'value' => json_encode(['fingerprint' => $binding->fingerprint, ...$renewal::protocol($binding)])]);
}
function adoptedRenewalFixture(Environment $environment = Environment::Live, bool $retainedHistory = false): array
{
    config(['app.url' => 'https://domains-tests.invalid']);
    if ($environment === Environment::Live) { config(['app.url' => 'https://billing.example.com']); }
    $f = adoptionHoldingFixture($environment, $retainedHistory ? static function ($f, $d): void {
        $op = \Paymenter\Extensions\Servers\Domains\Models\Operation::create(operationRow(['domain_id' => $d->id, 'service_id' => $f['service']->id,
            'server_id' => $d->server_id, 'registrar_key' => $d->registrar_key, 'account_fingerprint' => $d->account_fingerprint,
            'authority_generation' => $d->authority_generation, 'action' => 'register', 'operation_key' => 'retained-definitely-unsent',
            'term' => 1, 'state' => 'rejected', 'policy' => [], 'payload' => []]));
        DB::transaction(fn () => \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof::recordUnsent($op, null, $f['clock']->now()));
    } : null); extract($f);
    attachHolding($f); $bindings->setProcessing($binding->serverId, true, syntheticActivation());
    if ($environment === Environment::Live) { adoptedRenewalLiveSite($binding); }
    $domain->refresh(); $service->update(['status' => 'active']);
    \App\Models\Setting::updateOrCreate(['key'=>'credits_auto_use','settingable_type'=>null], ['value'=>false,'type'=>'boolean']);
$state = (object) ['name' => '', 'expiry' => '10/20/2027 5:00:00 AM', 'day' => '10/20/2027',
    'price' => '8.95', 'balance' => '100.00', 'owner' => 'account-enom', 'id' => '123', 'auto' => '0',
    'premium' => '0', 'hold' => 'False', 'maximum' => '8', 'expired' => 'Expired', 'during' => null, 'duringCommand' => null, 'calls' => [], 'fail' => null, 'years' => 1, 'writes' => 0, 'lost' => false, 'after' => '2028-10-20', 'charge' => '8.95', 'order' => '9002', 'orderYear' => '2027', 'multiple' => false, 'afterWrite' => null, 'lastWrite' => null];
$transport = new class($state) implements Transport {
    public function __construct(private $s) {}
    public function send(EnomEnvironment $env, ReadCommand $command, array $parameters, string $uid, string $token, int $timeoutMs): string {
        same(0, DB::transactionLevel(), 'Every fresh read is outside locks');
        expect($timeoutMs > 0 && $timeoutMs <= 25000, 'Per-request deadline bounded');
        $s = $this->s; $s->calls[] = $command;
        if ($s->during && ($s->duringCommand === null || $s->duringCommand === $command)) { $hook = $s->during; $s->during = null; $hook(); }
        if ($s->fail === $command) { throw new RuntimeException('synthetic-private-token'); }
        $data = match ($command) {
            ReadCommand::Info => '<GetDomainInfo><DomainName DomainNameID="'.$s->id.'">'.$s->name.'</DomainName><Status><Belongs-To>'.$s->owner.'</Belongs-To><Expiration>'.$s->expiry.'</Expiration></Status></GetDomainInfo>',
            ReadCommand::RenewalInfo => '<Expiration>'.$s->day.'</Expiration><Price>'.$s->price.'</Price><RegistrarHold>'.$s->hold.'</RegistrarHold><MaxExtension>'.$s->maximum.'</MaxExtension>',
            ReadCommand::Check => '<Domains><Domain><Name>'.$s->name.'</Name><RRPCode>211</RRPCode><IsPremium>'.$s->premium.'</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP><Prices><Currency/><Renewal>'.$s->price.'</Renewal></Prices></Domain></Domains>',
            ReadCommand::Renewal => '<RenewName>'.$s->auto.'</RenewName>',
            ReadCommand::Lock => '<Reg-Lock>1</Reg-Lock>',
            ReadCommand::Nameservers => '',
            ReadCommand::Privacy => '<GetWPPSInfo><WPPSAllowed>1</WPPSAllowed><WPPSExists>0</WPPSExists><WPPSEnabled>0</WPPSEnabled></GetWPPSInfo>',
            ReadCommand::Balance => '<AvailableBalance>'.$s->balance.'</AvailableBalance>',
            ReadCommand::Expired => '<DomainCount>1</DomainCount><DomainDetail><DomainName>'.$s->name.'</DomainName><DomainNameID>'.$s->id.'</DomainNameID><Status>'.$s->expired.'</Status><Expiration-Date>'.$s->day.'</Expiration-Date></DomainDetail>',
            ReadCommand::Expiry => '<ExpirationDate>'.$s->after.'</ExpirationDate>',
            ReadCommand::Order => '<Order><OrderID>'.$s->order.'</OrderID><Result>true</Result><OrderBillAmount>$'.$s->charge.'</OrderBillAmount><BillDate>10/20/'.$s->orderYear.' 5:00:01 AM</BillDate><OrderDetail><Description>'.$s->name.'</Description><ProductType>Renew</ProductType><Quantity>'.$s->years.'</Quantity><Status>Successful</Status><OrderStatus>Closed</OrderStatus><AmountPaid>'.$s->charge.'</AmountPaid><ExpiryDateTime>'.$s->after.'</ExpiryDateTime></OrderDetail></Order>',
            default => throw new LogicException('No spending or unbounded command permitted'),
        };
        return '<interface-response><Command>'.$command->value.'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$data.'</interface-response>';
    }
};

    $registry = new RegistrarRegistry;
    $registry->register('enom', ['uid', 'token'], new class implements AccountVerifier {
        public function verify(Environment $e, array $c): string { return $c['uid']; }
    }, fn ($b, $c) => new Driver(new ReadAdapter($b, $c['uid'], $c['token'], $transport), ['com']));
    $renewBindings = new AccountBindings($registry);
    $ports = new \Paymenter\Extensions\Servers\Domains\Catalogue\CallerPorts(new \Paymenter\Extensions\Servers\Domains\Catalogue\Projection($native),$clock,$renewBindings,static fn()=>null,static fn()=>true);
    $caps = new \Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities($ports,$clock,static fn()=>null);
    $authority = new RenewalAuthority($renewBindings, $clock,offers:$caps);
    $guard = new NativeDomainGuard(new HolderPricing(), $clock); $guard->boot();
    $billing = new DomainBilling($renewBindings, $guard, $clock,catalogue:$caps);
    $state->name = 'example.com'; $state->price = '8.00';
    $clock->time = new DateTimeImmutable('2027-09-29T12:00:00Z');
    $observeRenewal = static function () use ($clock,$ports,$binding): void {
        activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'));
        $q=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,['com'],'renew');
        $cost=new \Paymenter\Extensions\Servers\Domains\Catalogue\Cost('renew',1,true,'8.0000',\Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+30 days'));
        $ports->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding,'com',[$cost]),$ports->readOffers($q,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
    };
    $observeRenewal();
    fixtureRules($binding->serverId, ['early_renewal'=>true]);
$compose = static function ($binding, bool $enabled = true, bool $grace = true) use ($renewBindings, $authority, $clock, $state) {
    $accepted = new RenewalAcceptance($binding, true, true, 25, $grace); $features = new WriteFeatures(renewal: $enabled);
    $service = new RenewalAdmission($authority, $renewBindings, $accepted, $clock);
    $engine = new RenewalExecution($renewBindings, $authority, $service, $accepted, $features, $clock);
    $writer = new RenewalWriter($binding, $features, $accepted, fn () => $engine, static function ($origin, $command, $params, $timeout) use ($state) {
        same(0, DB::transactionLevel(), 'Renewal wire outside locks'); expect($timeout > 0 && $timeout <= 25000, 'Bounded write timeout');
        same('https://reseller.enom.com/interface.asp', $origin, 'Live origin is intercepted by the synthetic sender');
        same('no', $params['UseCreditCard'], 'Account balance only'); $state->writes++; $state->lastWrite = [$command,$params];
        if ($state->afterWrite) { ($state->afterWrite)(); }
        if ($state->lost) { throw new RuntimeException('Synthetic lost response'); }
        if ($command === 'UpdateExpiredDomains') { return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done><ReactivateDomainName><Status>true</Status><OrderID>'.$state->order.'</OrderID></ReactivateDomainName></interface-response>'; }
        return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done><RRPCode>200</RRPCode><OrderID>'.$state->order.'</OrderID></interface-response>';
    });
    return [$engine, $writer, new RenewalCompletion($renewBindings, $clock)];
};

    return [...$f, ...compact('state', 'authority', 'billing', 'compose', 'renewBindings','ports','caps','observeRenewal')];
}
