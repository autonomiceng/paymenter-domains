<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Tests;

use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use App\Models\{Category, InvoiceItem, Product, Server, Service, User};
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Installation\Registry;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations, OperationSchema};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts, Context, Cost, Edit, Facts, FactsObserved, FeedObserved, Intent, Pricing, Query, OfferState};
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier, Clock};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, CostUnit, Environment, Money, NameserverEvidence, Query as OrderQuery, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Profiles, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    AcquisitionRetirement, CheckoutEvidence, PayCheck, UnpaidAcquisitionProof,
};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDnsController;
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts;
use Paymenter\Extensions\Servers\Domains\Registrars\{Enom, NameSilo};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\{ContactDetails, ContactValidation};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, BalanceReads, LocalAccountEnrollment};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{DomainReservations, HoldingLocks};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{HolderPricing, NativeCatalogue, PricingRule};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\NativeActivationInformation;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;

require_once __DIR__.'/LifecycleProof.php';
require_once __DIR__.'/operation-row.php';
require_once __DIR__.'/business-choices.php';
require_once __DIR__.'/consumer-checkout.php';
require_once __DIR__.'/consumer-service.php';
require_once __DIR__.'/consumer-scheduled-lock.php';
require_once __DIR__.'/consumer-retained-purchase.php';

/**
 * Test fixture adapter for consumer scripts and tests. It is loaded explicitly from the pinned Domains source, never
 * from the extension package or its autoloader. Native keys go in; native keys, opaque references ("holding:<id>",
 * "request:<id>") and plain values come out. Policy JSON and arbitrary rows never leave it.
 *
 * Seeds use named synthetic scenarios for held and unverified work; complete() moves an open fixture request through
 * the guarded Domains model save, so its alerts and notice events run as in production. The consumer keeps native
 * users, orders, services, queues and its own locks; cleanup() runs inside the consumer's transaction.
 */
final class ConsumerFixtures
{
    use ConsumerCheckout, ConsumerService, ConsumerScheduledLock, ConsumerRetainedPurchase;

    /** Demo account scenario => synthetic opening balance in USD. */
    private const ACCOUNTS = ['enom' => '42.17', 'namesilo' => '7.25'];
    /** Holding scenario => [status, days until registrar expiry]. */
    private const HOLDINGS = [
        'expiring' => ['active', 10], 'active' => ['active', 90], 'review' => ['transfer_pending', null],
        'expired' => ['active', -10], 'no_expiry' => ['active', null], 'reader_unmarked' => ['active', 10],
        'owner_on' => ['active', 90], 'owner_off' => ['active', 90], 'registration_pending' => ['registration_pending', 90],
        'transfer_pending' => ['transfer_pending', 90],
        'cancelled' => ['cancelled', 90],
    ];
    /** Request scenario => [state, safe code]. These states have no real transition from a fixture; a wait enters through the operation writer. */
    private const REQUESTS = ['held' => ['held', 'configuration_unavailable'], 'uncertain' => ['uncertain', 'unverified'], 'transfer_awaiting_code' => [OperationEvent::Wait, Operations::CODE_WAIT]];
    private const TERMINAL = ['succeeded', 'rejected'];

    /**
     * Registers a consumer's synthetic registrar driver for one test process, only from the console on an in-memory
     * SQLite database, so no site can load it. The factory receives the binding and the credentials the verifier accepted.
     */
    public static function registerRegistrar(string $key, array $credentialKeys, AccountVerifier $verifier, \Closure $driverFactory): void
    {
        self::requireSyntheticRun();
        Runtime::register();
        $registry = app(RegistrarRegistry::class);
        $registry->register($key, $credentialKeys, $verifier, $driverFactory);
        app()->instance('domains.fixture.reader.'.$key, $registry);
    }

    /** Omit credentials to exercise the saved account. Explicit inputs probe the synthetic factory directly. */
    public static function demoReaderProbe(int $serverId, string $name, #[\SensitiveParameter] ?array $credentials = null,
        bool $otherIdentity = false): array
    {
        self::requireSyntheticRun();
        $account = Account::where('server_id', $serverId)->sole();
        $binding = AccountBindings::binding($account);
        $key = 'domains.fixture.reader.'.$binding->registrarKey;
        if (!DemoData::is($account) || $binding->environment !== Environment::Test
            || !app()->bound($key) || app($key) !== app(RegistrarRegistry::class)) {
            throw new \DomainException('Register the synthetic reader for this demo account first.');
        }
        $expected = $otherIdentity
            ? new AccountBinding($binding->registrarKey, $serverId, Environment::Test, 'unrelated-existing-account')
            : $binding;
        $reader = $credentials === null ? app(AccountBindings::class)->reader($serverId)
            : app(RegistrarRegistry::class)->reader($expected, $credentials);
        $clock = app(Clock::class);
        $context = requestContext($expected, CallConsumer::Staff, $clock, 30, 5, origin: RequestOrigin::Interactive);
        $answer = $reader->availability(new OrderQuery($name, Action::Register, 1), $context);
        return ['matched'=>$reader->binding()->matches($binding), 'available'=>$answer->evidence()->available];
    }

    /**
     * A synthetic driver's read of its own demo holding: only on exactly this account, never an imported one, and only
     * where a synthetic registrar may be registered.
     */
    public static function demoHolding(AccountBinding $account, string $name): ?array
    {
        self::requireSyntheticRun();
        $domain = Domain::where('domain', $name)->where('server_id', $account->serverId)->where('registrar_key', $account->registrarKey)
            ->where('account_fingerprint', $account->fingerprint)->first();
        if ($domain === null || !DemoData::is($domain) || $domain->provenance !== null) { return null; }
        return ['status' => $domain->status, 'expires' => $domain->provider_expires_at?->format('Y-m-d')];
    }

    /**
     * Records Enom TEST sends for a login as if they were sent at the given time, through the real send limiter, so the
     * counts and their expiry read back as for real sends. Returns the login's day and minute counts now.
     */
    public static function recordEnomTestSends(string $login, int $count, \DateTimeInterface $at): array
    {
        self::requireSyntheticRun();
        $prior = Carbon::getTestNow();
        Carbon::setTestNow(Carbon::instance($at));
        try {
            for ($i = 1; $i <= $count; $i++) { TestReservationPolicy::admit(Environment::Test, $login, 'GetBalance', CallConsumer::Staff); }
        } catch (EnomSendRefused $refusal) {
            throw new \DomainException('The send limit refused send '.$i.' of '.$count.' ('.$refusal->reason.'). Pass a login and stay under '
                .TestReservationPolicy::PER_DAY.' and '.TestReservationPolicy::PER_MINUTE.', or raise them.');
        } finally { Carbon::setTestNow($prior); }
        return array_intersect_key(TestReservationPolicy::usage($login), ['day' => 0, 'minute' => 0]);
    }

    private static function requireSyntheticRun(): void
    {
        if (!app()->runningInConsole() || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getPdo()->query('PRAGMA database_list')->fetch(\PDO::FETCH_ASSOC)['file'] !== '') {
            throw new \DomainException('Synthetic fixtures run only in console tests on an in-memory SQLite database.');
        }
    }

    /** Demo registrar account on a native Domains server. Credentials are the consumer's demo verifier input. */
    public static function seedAccount(int $serverId, string $scenario, #[\SensitiveParameter] array $credentials): array
    {
        // Non-demo account scenarios belong only to disposable console tests. They carry no provider authority.
        if (in_array($scenario, ['test_enom', 'test_namesilo', 'live_enom', 'local_enrollment', 'verified_test_enom'], true)) {
            self::requireSyntheticRun();
            $registrar = in_array($scenario, ['test_namesilo', 'local_enrollment'], true) ? 'namesilo' : 'enom';
            $environment = $scenario === 'live_enom' ? 'live' : 'test';
            if ($scenario === 'verified_test_enom') {
                app(AccountBindings::class)->configure($serverId, 'enom', Environment::Test, $credentials);
                return ['server_id' => $serverId, 'registrar' => 'enom', 'environment' => 'test'];
            }
            $identity = $credentials['identity'] ?? throw new \DomainException('A synthetic identity is required.');
            if ($scenario === 'local_enrollment' && (!str_starts_with($identity, LocalAccountEnrollment::PREFIX) || !is_string($credentials['api_key'] ?? null))) {
                throw new \DomainException('Local enrollment fixture identity and key required.');
            }
            $account = Account::withVerifiedBindingWrite(static fn () => Account::create(['server_id' => $serverId,
                'registrar_key' => $registrar, 'environment' => $environment, 'stable_identity' => $identity]));
            $result = ['server_id' => $serverId, 'registrar' => $registrar, 'environment' => $environment];
            if ($scenario === 'local_enrollment') {
                $key = ['api_key' => $credentials['api_key']];
                $binding = AccountBindings::binding($account);
                $facts = LocalAccountEnrollment::facts($binding, $identity, $key);
                $server = Server::findOrFail($serverId);
                foreach (['domains_credentials' => json_encode($key, JSON_THROW_ON_ERROR),
                    'domains_verified_credentials' => hash_hmac('sha256', $binding->fingerprint.json_encode($key, JSON_THROW_ON_ERROR), config('app.key')),
                    LocalAccountEnrollment::KEY => json_encode($facts, JSON_THROW_ON_ERROR)] as $name => $value) {
                    $server->settings()->create(['key' => $name, 'type' => 'string', 'encrypted' => true, 'value' => $value]);
                }
                $result['credential_revision'] = $facts['credential_revision'];
            }
            return $result;
        }
        $balance = self::ACCOUNTS[$scenario] ?? throw new \DomainException('Unknown account scenario: '.$scenario.'.');
        $account = Account::where('server_id', $serverId)->first();
        if ($account === null) {
            app(AccountBindings::class)->configure($serverId, $scenario, Environment::Test, $credentials);
            $account = Account::where('server_id', $serverId)->sole();
        }
        if (!DemoData::is($account) || $account->registrar_key !== $scenario || $account->environment !== 'test') {
            throw new \DomainException('Existing account is outside this offline demo. Use another server.');
        }
        // Synthetic costs never confer billing: the owner's early renewal stays off, and scheduled invoices follow Registrar requests.
        fixtureRules($serverId, ['early_renewal' => false]);
        if ($account->balance_observation === null) {
            BalanceReads::record(AccountBindings::binding($account), new Money($balance, 'USD'), app(Clock::class)->now(), 'manual');
        }
        return ['server_id' => $serverId, 'registrar' => $scenario, 'environment' => 'test'];
    }

    /** Equality proof for the account and all its native settings; never returns any saved credential. */
    public static function accountStateDigest(int $serverId): string
    {
        self::requireSyntheticRun();
        $account = Account::where('server_id', $serverId)->sole();
        $settings = Server::findOrFail($serverId)->settings()->orderBy('id')->get()->map(static fn ($s) => $s->getRawOriginal())->all();
        return hash('sha256', json_encode([$account->getRawOriginal(), $settings], JSON_THROW_ON_ERROR));
    }

    /** Collect the same contact fields as checkout, on a synthetic native customer. */
    public static function contactFields(int $userId): array
    {
        self::requireSyntheticRun();
        return ContactDetails::collect(User::findOrFail($userId));
    }

    public static function registrarContactAccepts(string $registrar, #[\SensitiveParameter] array $contacts): bool
    {
        self::requireSyntheticRun();
        try { ContactDetails::validate($registrar, $contacts); return true; }
        catch (ContactValidation) { return false; }
    }

    /** Use the real contact hold transition after a fixture's native payment. */
    public static function holdContact(string $requestRef): array
    {
        self::requireSyntheticRun();
        $op = ContactRecovery::hold(self::id($requestRef, 'request'));
        return ['request' => $requestRef, 'state' => $op->state, 'safe_code' => $op->safe_code];
    }

    /** Feed the fixture's observed nameservers, not the customer's requested nameservers. */
    public static function observeNameservers(string $holdingRef, NameserverEvidence $nameservers): void
    {
        self::requireSyntheticRun();
        $domain = Domain::findOrFail(self::id($holdingRef, 'holding'));
        $domain->update(['observation' => ObservationProjection::recordNameservers($domain, $nameservers)]);
    }

    /** Page tests also run on a disposable, socket-only MariaDB instance. */
    private static function requirePageTest(): void
    {
        $db = DB::connection();
        if ($db->getDriverName() === 'sqlite') {
            self::requireSyntheticRun();
            return;
        }
        if (!app()->runningInConsole() || !app()->environment('testing') || $db->getDriverName() !== 'mariadb'
            || !$db->getConfig('unix_socket') || $db->getPdo()->query('SELECT DATABASE()')->fetchColumn() !== 'speed') {
            throw new \DomainException('Page fixtures require a disposable console test database.');
        }
    }

    /** Old, finished requests and daily provider totals for page query plans. No sends or active reservations. */
    public static function seedPageHistory(string $holdingRef, int $rows): void
    {
        self::requirePageTest();
        $domain = Domain::findOrFail(self::id($holdingRef, 'holding'));
        if (!DemoData::is($domain)) { throw new \DomainException('History requires a demo holding.'); }
        $template = (new Operation([
            'domain_id' => $domain->id, 'service_id' => $domain->service_id, 'server_id' => $domain->server_id,
            'registrar_key' => $domain->registrar_key, 'account_fingerprint' => $domain->account_fingerprint,
            'authority_generation' => $domain->authority_generation, 'action' => 'lock', 'term' => 1,
            'state' => 'succeeded', 'funding_basis' => 'offline_demo', 'payload' => [],
            'policy' => ['offline_demo' => true, 'management' => ['input' => ['locked' => true]]],
        ]))->getAttributes();
        DB::transaction(static function () use ($template, $rows): void {
            $batch = bin2hex(random_bytes(16));
            $account = hash('sha256', $batch);
            $at = app(Clock::class)->now();
            for ($offset = 0; $offset < $rows; $offset += 200) {
                $requests = $calls = [];
                for ($i = $offset; $i < min($offset + 200, $rows); $i++) {
                    $at = $at->modify('-1 day');
                    $requests[] = $template + ['operation_key' => "history:$batch:$i",
                        'completed_at' => $at, 'created_at' => $at, 'updated_at' => $at];
                    $calls[] = ['account' => $account, 'day' => $at->format('Y-m-d'), 'used' => 1];
                }
                Operation::query()->insert($requests);
                DB::table(EnomLiveCallSchema::TABLE)->insert($calls);
            }
        });
    }

    /** Give only the DNS page the registrar's capabilities, with no transport or send authority. */
    public static function enableDnsPage(): void
    {
        self::requirePageTest();
        $offline = static fn () => throw new \LogicException('No registrar calls in a page fixture.');
        $ports = new OwnerPorts(static fn (AccountBinding $binding) => match ($binding->registrarKey) {
            'enom' => new Enom\Management($binding, $offline),
            'namesilo' => new NameSilo\Management($binding, $offline),
        });
        app()->when(OwnedDnsController::class)->needs(OwnedDomains::class)
            ->give(static fn ($app) => $app->makeWith(OwnedDomains::class, ['ports' => $ports]));
    }

    /** A complete list of registrar DNS records on the registrar's own nameservers. */
    public static function observeDns(string $holdingRef, array $records): void
    {
        self::requirePageTest();
        $domain = Domain::findOrFail(self::id($holdingRef, 'holding'));
        $profile = Profiles::of($domain->registrar_key) ?? throw new \DomainException('Unknown fixture registrar.');
        $now = app(Clock::class)->now();
        $delegation = NameserverEvidence::observed($profile->nameservers, $profile->nameserverSource, $now);
        $domain->observation = ObservationProjection::recordNameservers($domain, $delegation);
        ObservationRecords::save($domain, ['dns' => ['state' => 'complete', 'records' => $records],
            'srv' => ['state' => 'complete', 'records' => []]], $now);
    }

    /** Staff action on a fixture through the same one-use review and locks as the native staff page. */
    public static function runStaffAction(int $staffId, string $requestRef, string $action, string $reason): void
    {
        self::requireSyntheticRun();
        $staff = User::findOrFail($staffId);
        $op = Operation::findOrFail(self::id($requestRef, 'request'));
        $clock = app(Clock::class);
        $ticket = StaffOperationReview::ticket($staffId, $op->domain_id, $op->id, $action, StaffOperationReview::stamp($op, $op->domain), $clock);
        (new StaffOperations($clock))->run($staff, $op->domain_id, $op->id, $action, $ticket, $reason);
    }

    /** Saved account binding for synthetic adapters. No model or credentials cross the fixture boundary. */
    public static function binding(int $serverId): AccountBinding
    {
        return AccountBindings::binding(Account::where('server_id', $serverId)->sole());
    }

    /** Parse the two synthetic Enom replies using the actual read protocol. */
    public static function enomExpiry(string $info, string $extend): array
    {
        $parser = new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ResponseParser;
        $info = $parser->parse(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Info, $info);
        $extend = $parser->parse(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::RenewalInfo, $extend);
        $expiry = \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Expiry::read($info);
        return ['expiry' => $expiry?->value, 'reconciled' => \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Expiry::reconcile($extend, $expiry, $info)?->value];
    }

    /** Synthetic offer for one ending through the catalogue writer. Terms: retail (required), cost, days; explicit sell, longest, transfers and fixed USD amounts edit the offer. */
    public static function seedOffer(int $serverId, string $ending, array $terms): array
    {
        $retail = $terms['retail'] ?? null;
        $binding = self::binding($serverId);
        $tld = Tld::where('server_id', $serverId)->where('tld', $ending)->first();
        $ports = app()->bound('domains.fixture.cart') ? app('domains.fixture.cart')['ports']
            : CallerPorts::routed() ?? throw new \DomainException('Turn on the catalogue before seeding offers.');
        $query = new Query($binding, [$ending], 'register');
        $revision = static fn () => $ports->readOffers($query, Context::Staff)[0]->revision;
        if ($tld === null || $tld->catalogue_retained_annual_retail === null) {
            if ($retail === null) { throw new \DomainException('Offer retail is required.'); }
            $now = app(Clock::class)->now();
            $costs = array_map(static fn (string $action) => new Cost($action, 1, true, $terms['cost'] ?? '10.0000',
                CostUnit::TermTotal, 'offline_demo', $now, $now->modify('+'.($terms['days'] ?? 30).' days')), ['register', 'renew', 'transfer']);
            $ports->apply(new FeedObserved($binding, $ending, $costs), $revision());
            $tld = Tld::where('server_id', $serverId)->where('tld', $ending)->sole();
            if ($tld->catalogue_retained_annual_retail === null || bccomp($tld->catalogue_retained_annual_retail, $retail, 2) !== 0) {
                $ports->apply(Edit::retainRenewal($binding, $ending, $retail), $revision());
            }
            $tld = $tld->fresh();
        }
        if (isset($terms['ready_staff'])) {
            self::requireSyntheticRun();
            $account = Account::where('server_id', $serverId)->sole();
            if ($binding->registrarKey !== 'enom' || $binding->environment !== Environment::Test || DemoData::is($account)) {
                throw new \DomainException('Independent TEST fixture account required.');
            }
            app(AccountBindings::class)->setProcessing($serverId, true, static fn () => null);
            $at = app(Clock::class)->now();
            $ports->apply(new FactsObserved($binding, $ending, new Facts(['register' => [1], 'renew' => [1], 'transfer' => []],
                [], true, false, false, 'synthetic', $at, $at->modify('+1 day'))), $revision());
            $ports->apply(Edit::seller($binding, $ending, ['register']), $revision());
            $tld = $tld->fresh();
        }
        if (array_intersect_key($terms, array_flip(['sell', 'longest', 'transfers', 'fixed'])) !== []) {
            self::requireSyntheticRun();
            $saved = array_intersect_key(OfferState::decode($tld->catalogue_intent), get_object_vars(new Intent));
            foreach (['sell', 'longest', 'transfers'] as $key) {
                if (array_key_exists($key, $terms)) { $saved[$key] = $terms[$key]; }
            }
            $rule = array_key_exists('fixed', $terms)
                ? ($terms['fixed'] === null ? null : [...PricingRule::DEFAULT, 'mode' => 'fixed', 'fixed' => $terms['fixed']])
                : Pricing::own($tld);
            $ports->apply(Edit::override($binding, $ending, new Intent(...$saved), $rule, $terms['transfers'] ?? null), $revision());
            $tld = $tld->fresh();
        }
        $native = app(NativeCatalogue::class);
        $product = $native->product($tld, 'register');
        if (!$product && ($terms['retained'] ?? false)) {
            self::requireSyntheticRun();
            $category = Category::firstOrCreate(['slug' => 'domains'], ['name' => 'Domains']);
            $product = Product::create(['name' => 'Retained .'.$ending, 'slug' => NativeCatalogue::slug($tld, 'register'),
                'category_id' => $category->id, 'server_id' => $serverId, 'hidden' => true, 'allow_quantity' => 'separated',
                'email_template' => NativeActivationInformation::TEXT]);
            foreach (['domains_catalogue' => '1', 'domains_tld_id' => (string) $tld->id, 'domains_action' => 'register',
                'domains_registrar' => $binding->registrarKey] as $key => $value) {
                $product->settings()->create(['key' => $key, 'value' => $value, 'type' => 'string', 'encrypted' => false]);
            }
            $product->plans()->create(['name' => '1 year', 'type' => 'recurring', 'billing_period' => 1, 'billing_unit' => 'year']);
        }
        $transfer = $native->product($tld, 'transfer');
        return ['server_id' => $serverId, 'ending' => $ending, 'retail' => (string) $tld->catalogue_retained_annual_retail,
            'product_id' => $product?->id, 'plan_id' => $product ? $native->annualPlan($product)->id : null,
            'transfer_product_id' => $transfer?->id, 'transfer_plan_id' => $transfer ? $native->annualPlan($transfer)->id : null,
            'tld_id' => (int) $tld->id, 'revision' => (int) $tld->catalogue_revision,
            'available' => $ports->readOffers($query, Context::Public)[0]->available];
    }

    /** Demo holding for a consumer-made native registration service (its "domain" property names it). Idempotent. */
    public static function seedHolding(int $serviceId, string $scenario): array
    {
        [$status, $days] = self::HOLDINGS[$scenario] ?? throw new \DomainException('Unknown holding scenario: '.$scenario.'.');
        $marked = !in_array($scenario, ['reader_unmarked', 'owner_on', 'owner_off'], true);
        if (!in_array($scenario, ['expiring', 'active', 'review'], true)) { self::requireSyntheticRun(); }
        $autoRenew = $scenario === 'owner_on';
        $service = Service::with('product')->findOrFail($serviceId);
        $name = $service->properties()->where('key', 'domain')->value('value') ?? throw new \DomainException('Service has no domain property.');
        $account = Account::where('server_id', $service->product?->server_id)->sole();
        $binding = AccountBindings::binding($account);
        $ending = substr($name, strpos($name, '.') + 1);
        $native = app(NativeCatalogue::class);
        $action = $scenario === 'transfer_pending' ? 'transfer' : 'register';
        $product = $native->product(Tld::where('server_id', $binding->serverId)->where('tld', $ending)->sole(), $action);
        if ($product === null || $service->product_id !== $product->id || $service->plan_id !== $native->annualPlan($product)->id) {
            throw new \DomainException('Service is not a native acquisition for this offer.');
        }
        $id = DB::transaction(static function () use ($service, $name, $binding, $status, $days, $ending, $marked, $autoRenew, $action): int {
            $existing = Domain::where('domain', $name)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->service_id !== (int) $service->id || (int) $existing->user_id !== (int) $service->user_id
                    || !$binding->matches(AccountBindings::binding(Account::where('server_id', $existing->server_id)->sole()))
                    || $existing->provenance !== null || $existing->adoptionPending() || DemoData::is($existing) !== $marked || $existing->status !== $status
                    || !$marked && ($existing->renewal_policy['owner_auto_renew'] ?? false) !== $autoRenew) {
                    throw new \DomainException('Existing holding is not this fixture.');
                }
                HoldingLocks::take($existing);
                return (int) $existing->id;
            }
            // Structural native identity only: no invoice, payment, send seal or provider outcome is invented.
            $checkout = ['name' => $name, 'action' => $action, 'user_id' => (int) $service->user_id, 'order_id' => (int) $service->order_id,
                'service_id' => (int) $service->id, 'product_id' => (int) $service->product_id, 'annual_plan_id' => (int) $service->plan_id];
            $domain = DomainReservations::reserve([
                'domain' => $name, 'service_id' => $service->id, 'user_id' => $service->user_id, 'server_id' => $binding->serverId,
                'registrar_key' => $binding->registrarKey, 'account_fingerprint' => $binding->fingerprint, 'status' => $status,
                'billing_managed' => true, 'provenance' => null,
                'provider_expires_at' => $days ? app(Clock::class)->now()->modify(sprintf('%+d days', $days))->format('Y-m-d') : null,
                'snapshot' => ['offline_demo' => $marked, 'checkout' => $checkout],
                ...(!$marked ? ['renewal_policy' => ['owner_auto_renew' => $autoRenew]] : []),
            ], [$ending]);
            HoldingLocks::take($domain);
            return (int) $domain->id;
        });
        return ['holding' => 'holding:'.$id, 'service_id' => (int) $service->id, 'domain' => $name, 'status' => $status];
    }

    /** Synthetic held or unverified transfer request on a demo holding. Idempotent per holding. */
    public static function seedRequest(string $holdingRef, string $scenario, ?int $invoiceItemId = null): array
    {
        if ($scenario === 'transfer_with_code') { return self::saveTransferCode($holdingRef, $invoiceItemId); }
        $states = self::REQUESTS;
        $notice = match ($scenario) {
            'renewed' => ['renew', 'succeeded', null], 'transferred' => ['transfer', 'succeeded', null],
            'renewal_cancelled' => ['renew', 'rejected', 'renewal_cancelled_unpaid'],
            'lock_off', 'lock_on' => ['lock', 'succeeded', null],
            'nameservers_refused' => ['nameservers', 'rejected', 'management_provider_refused'],
            'nameservers_retired' => ['nameservers', 'rejected', 'management_retired'],
            'nameservers_failed' => ['nameservers', 'rejected', 'management_preparation_failed'],
            'renewal_waiting', 'renewal_early' => ['renew', OperationEvent::Wait, null],
            default => null,
        };
        if ($notice !== null || $scenario === 'transfer_awaiting_code') { self::requireSyntheticRun(); }
        [$action, $state, $code] = $notice ?? ['transfer', ...($states[$scenario] ?? throw new \DomainException('Unknown request scenario: '.$scenario.'.'))];
        [$id, $state, $code] = DB::transaction(static function () use ($holdingRef, $scenario, $action, $state, $code, $invoiceItemId): array {
            $domain = Domain::whereKey(self::id($holdingRef, 'holding'))->firstOrFail();
            if (in_array($scenario, ['held', 'uncertain'], true)) {
                if (!DemoData::is($domain)) { throw new \DomainException('Requests are seeded only on demo holdings.'); }
                HoldingLocks::take($domain);
            }
            $key = 'demo-fixture:'.$domain->domain.(in_array($scenario, ['held', 'uncertain'], true) ? '' : ':'.$scenario);
            if ($existing = Operation::where('operation_key', $key)->lockForUpdate()->first()) {
                if ((int) $existing->domain_id !== (int) $domain->id || !DemoData::is($existing)) {
                    throw new \DomainException('Existing request is not this fixture.');
                }
                return [(int) $existing->id, $existing->state, $existing->safe_code];
            }
            $policy = ['offline_demo' => true];
            if ($action === 'lock') { $policy['management'] = ['input' => ['locked' => $scenario === 'lock_on']]; }
            $line = $invoiceItemId === null ? null : InvoiceItem::findOrFail($invoiceItemId);
            if (in_array($scenario, ['renewal_waiting', 'renewal_early'], true)) {
                if (!$line || !$domain->provider_expires_at) { throw new \DomainException('A renewal needs its native invoice line and holding expiry.'); }
                $policy['price'] = ['annual_gross' => (string) $line->price];
                $policy['calendar'] = ['expiry' => $domain->provider_expires_at->format('Y-m-d'), 'due' => $line->invoice->due_at->format('Y-m-d')];
                // Ordered early: its scheduled invoice comes on a later day.
                if ($scenario === 'renewal_early') { $policy['calendar']['issue'] = $policy['calendar']['due'] = $domain->provider_expires_at->modify('-1 day')->format('Y-m-d'); }
            }
            $queued = in_array($state, self::TERMINAL, true) || $state === OperationEvent::Wait;
            $op = Operation::create(\operationRow([
                'domain_id' => $domain->id, 'service_id' => $domain->service_id, 'server_id' => $domain->server_id,
                'registrar_key' => $domain->registrar_key, 'account_fingerprint' => $domain->account_fingerprint,
                'authority_generation' => $domain->authority_generation, 'operation_key' => $key, 'action' => $action, 'term' => 1,
                'state' => $queued ? 'queued' : $state, 'safe_code' => $queued ? null : $code, 'policy' => $policy,
                'payload' => [],
                'funding_basis' => $line ? 'paid_invoice' : 'offline_demo',
                'base_expires_at' => $action === 'renew' ? $domain->provider_expires_at : null,
                'expected_expires_at' => $action === 'renew' ? $domain->provider_expires_at?->addYear() : null,
            ], $line));
            if ($state === OperationEvent::Wait) { Operations::apply($op, OperationEvent::Wait, ['safe_code' => $code]); }
            if (in_array($state, self::TERMINAL, true)) {
                $op->update(['state' => $state, 'safe_code' => $code, 'completed_at' => app(Clock::class)->now(),
                    'confirmed_expires_at' => in_array($scenario, ['renewed', 'transferred'], true) ? $domain->provider_expires_at?->addYear() : null]);
            }
            return [(int) $op->id, $op->state, $op->safe_code];
        });
        return ['request' => 'request:'.$id, 'state' => $state, 'safe_code' => $code];
    }

    /** Ends an open demo request with a normal result through the guarded model save under the holding locks. */
    public static function complete(string $requestRef, string $result): array
    {
        if (!in_array($result, self::TERMINAL, true)) { throw new \DomainException('Unknown request result: '.$result.'.'); }
        return DB::transaction(static function () use ($requestRef, $result): array {
            $id = self::id($requestRef, 'request');
            $domain = Domain::whereKey(Operation::whereKey($id)->value('domain_id'))->firstOrFail();
            HoldingLocks::take($domain);
            $op = Operation::whereKey($id)->lockForUpdate()->sole();
            if (!DemoData::is($op) || !DemoData::is($domain)) { throw new \DomainException('Only demo requests can be completed here.'); }
            if (in_array($op->state, self::TERMINAL, true)) { throw new \DomainException('Request is already '.$op->state.'.'); }
            $op->update(['state' => $result, 'safe_code' => null, 'completed_at' => app(Clock::class)->now()]);
            return ['request' => $requestRef, 'state' => $result];
        });
    }

    /**
     * Deletes the Domains rows of named holdings in the consumer's open transaction, after proving each holding, its
     * requests and the native services they name belong to the scope's users. The consumer then removes its native rows.
     * Scope: users (native user ids) and names (domain names), both required.
     */
    public static function cleanup(array $scope): array
    {
        self::requireSyntheticRun();
        if (DB::transactionLevel() === 0) { throw new \LogicException('Fixture cleanup runs inside the consumer transaction.'); }
        $users = array_map('intval', $scope['users'] ?? []);
        $names = $scope['names'] ?? [];
        if (!$users || !$names) { throw new \DomainException('Cleanup needs the fixture users and names.'); }
        $domains = DB::table('domains_domains')->whereIn('domain', $names)->orderBy('id')->lockForUpdate()->get(['id', 'user_id', 'service_id']);
        if ($foreign = $domains->first(static fn ($row) => !in_array((int) $row->user_id, $users, true))) {
            throw new \DomainException('Cleanup blocked: holding:'.$foreign->id.' belongs to another user.');
        }
        $domainIds = $domains->pluck('id')->all();
        $ops = DB::table('domains_operations')->whereIn('domain_id', $domainIds)->orderBy('id')->lockForUpdate()->get(['id', 'service_id']);
        $services = $ops->pluck('service_id')->merge($domains->pluck('service_id'))->filter()->unique()->all();
        $foreign = DB::table('services')->whereIn('id', $services)->whereNotIn('user_id', $users)->value('id');
        if ($foreign !== null) { throw new \DomainException('Cleanup blocked: service '.$foreign.' belongs to another user.'); }
        $ids = ['operation_id' => $ops->pluck('id')->all()];
        $ids['step_id'] = DB::table(OperationSchema::STEPS)->whereIn('operation_id', $ids['operation_id'])->pluck('id')->all();
        $ids['attempt_id'] = DB::table(OperationSchema::ATTEMPTS)->whereIn('step_id', $ids['step_id'])->pluck('id')->all();
        $ids['domain_id'] = $domainIds;
        $owners = ['attempt_id' => OperationSchema::ATTEMPTS, 'step_id' => OperationSchema::STEPS, 'operation_id' => 'domains_operations', 'domain_id' => 'domains_domains'];
        $deleted = 0;
        DB::table(Audit::TABLE)->where(static fn ($q) => $q->where(static fn ($q) => $q->where('subject_type', 'domain')->whereIn('subject_id', $domainIds))
            ->orWhere(static fn ($q) => $q->where('subject_type', 'operation')->whereIn('subject_id', $ids['operation_id'])))->delete();
        // Children before parents: rows naming an attempt, then a step, a request and a holding; then the owners themselves.
        foreach ($owners as $column => $owner) {
            foreach (Registry::tables() as $table) {
                if ($ids[$column] && !in_array($table, $owners, true) && Schema::hasColumn($table, $column)) {
                    $deleted += DB::table($table)->whereIn($column, $ids[$column])->delete();
                }
            }
        }
        foreach ($owners as $column => $owner) { $deleted += DB::table($owner)->whereIn('id', $ids[$column])->delete(); }
        foreach (Registry::tables() as $table) {
            foreach ($owners as $column => $owner) {
                if ($ids[$column] && Schema::hasColumn($table, $column) && DB::table($table)->whereIn($column, $ids[$column])->exists()) {
                    throw new \DomainException('Cleanup blocked: '.$table.' still names a fixture row.');
                }
            }
        }
        return ['holdings' => count($domainIds), 'requests' => count($ids['operation_id']), 'rows' => $deleted];
    }

    /** Stable fixture outcomes and proof facts. Scope: users, names and servers (native keys), each optional. */
    public static function inspect(array $scope): array
    {
        $holdings = Domain::query()->when(isset($scope['users']), static fn ($q) => $q->whereIn('user_id', $scope['users']))
            ->when(isset($scope['names']), static fn ($q) => $q->whereIn('domain', $scope['names']))
            ->when(isset($scope['servers']), static fn ($q) => $q->whereIn('server_id', $scope['servers']))->orderBy('id')->get();
        $out = ['holdings' => [], 'offers' => []];
        foreach ($holdings as $domain) {
            $requests = Operation::where('domain_id', $domain->id)->orderBy('id')->get()->map(static fn (Operation $op) => [
                'request' => 'request:'.$op->id, 'action' => $op->action, 'state' => $op->state, 'safe_code' => $op->safe_code,
                'invoice_id' => $op->invoice_id === null ? null : (int) $op->invoice_id,
                'invoice_item_id' => $op->invoice_item_id === null ? null : (int) $op->invoice_item_id,
                'staff_actions' => array_values((array) ($op->operationPolicy()['staff_actions'] ?? []))])->all();
            $out['holdings'][] = ['holding' => 'holding:'.$domain->id, 'service_id' => (int) $domain->service_id,
                'user_id' => (int) $domain->user_id, 'domain' => $domain->domain, 'status' => $domain->status,
                'expires' => $domain->provider_expires_at?->format('Y-m-d'), 'demo' => DemoData::is($domain), 'requests' => $requests];
        }
        foreach (isset($scope['servers']) ? Tld::whereIn('server_id', $scope['servers'])->orderBy('id')->get() : [] as $tld) {
            $out['offers'][] = ['server_id' => (int) $tld->server_id, 'ending' => $tld->tld,
                'register_fixed' => Pricing::rule($tld)['fixed']['register'] ?? null, 'revision' => (int) $tld->catalogue_revision];
        }
        return $out;
    }

    /** The native checkout's frozen invoice-line facts and subsequent cancellation outcome. */
    public static function checkoutOutcome(int $invoiceItemId): array
    {
        self::requireSyntheticRun();
        $op = Operation::where('invoice_item_id', $invoiceItemId)->sole();
        $domain = $op->domain;
        $checkout = CheckoutEvidence::require($op, $domain);
        return ['request' => 'request:'.$op->id, 'holding' => 'holding:'.$domain->id,
            'service_id' => (int) $op->service_id, 'invoice_id' => (int) $op->invoice_id, 'invoice_item_id' => $invoiceItemId,
            'name' => $domain->domain, 'action' => $op->action, 'term' => (int) $op->term, 'state' => $op->state,
            'funding' => $op->funding_basis, 'amount' => (string) $op->amount,
            'total' => $checkout['total'], 'tax' => $checkout['tax'], 'discount' => $checkout['discount'],
            'reserved' => $domain->reservation_name !== null, 'retired_unpaid' => $op->safe_code === UnpaidAcquisitionProof::CODE,
            'reissued_invoice_id' => $op->policy['unpaid_retirement']['reissued_invoice'] ?? null];
    }

    /** Native cancellation also protects the holding and pending service intents, not just the invoice requests. */
    public static function cancellationStateDigest(int $invoiceId): string
    {
        self::requireSyntheticRun();
        $holdings = DB::table((new Domain)->getTable())->whereIn('id',
            Operation::where('invoice_id', $invoiceId)->select('domain_id'))->orderBy('id')->get();
        $intents = DB::table('domains_native_intents')->orderBy('service_id')->get();
        return hash('sha256', json_encode([self::invoiceStateDigest($invoiceId), $holdings, $intents], JSON_THROW_ON_ERROR));
    }

    /** Boot only native invoice and service guards for tests that do not load the complete runtime. */
    public static function bootMoneyGuard(Clock $clock): void
    {
        self::requireSyntheticRun();
        (new NativeDomainGuard(new HolderPricing(), $clock))->boot();
        AcquisitionRetirement::boot();
    }

    /** Replay the normal acquisition retirement, preserving the actual native invoice replacement if any. */
    public static function closeUnpaid(int $invoiceId, string $why): array
    {
        self::requireSyntheticRun();
        return app(AcquisitionRetirement::class)->closeUnpaid($invoiceId, PayCheck::notice($why));
    }

    /** Use the actual audited funding grant, with the fixture's clock and native staff user. */
    public static function grantComplimentary(int $userId, int $staffId, bool $enabled, string $reason, Clock $clock): void
    {
        self::requireSyntheticRun();
        ComplimentaryAccounts::set($userId, User::findOrFail($staffId), $enabled, $reason, $clock);
    }

    /** Opaque equality proof for the requests of a native invoice, without exposing policy or storage. */
    public static function invoiceStateDigest(int $invoiceId): string
    {
        self::requireSyntheticRun();
        return hash('sha256', DB::table((new Operation)->getTable())->where('invoice_id', $invoiceId)->orderBy('id')->get()->toJson());
    }

    /** The Domains part of the paused-site check, as the installed domains:test-proof command reads it. */
    public static function lifecycleSnapshot(array $scope): array
    { return LifecycleProof::snapshot($scope); }

    /**
     * Closes never-sent unpaid orders in the consumer's open transaction through the Domains unpaid retirement, only while
     * the scope still matches the snapshot digest. Each order's invoice is locked before its paid check, so a payment
     * recorded after the check finds the order closed and the invoice cancelled, and the closed order sweep returns it.
     * Cancelling an invoice closes every order on it, so each open order on a named order's invoice must be named too.
     * Rows outside the closed orders' holdings must be unchanged. Returns the new digest.
     */
    public static function containNeverSent(array $scope, string $expectedDigest, array $refs): array
    {
        if (DB::transactionLevel() !== 1) { throw new \LogicException('Containment runs inside the consumer transaction.'); }
        $ids = array_map(static fn ($ref) => self::id($ref, 'request'), $refs);
        if (!$ids || count(array_unique($ids)) !== count($ids)) { throw new \DomainException('Name each request to contain once.'); }
        // The Domains lock order: each order's native rows and invoice first, then the scope's holdings and requests.
        $locks = array_map(self::retirementLocks(...), $ids);
        $state = LifecycleProof::state($scope, true);
        if (!hash_equals(LifecycleProof::digest($state), $expectedDigest)) { throw new \DomainException('Domains state changed since the snapshot. Take a new snapshot.'); }
        $rows = array_column($state['requests'], null, 'id');
        foreach ($ids as $i => $id) {
            $row = $rows[$id] ?? throw new \DomainException('request:'.$id.' is outside the scope.');
            if (!LifecycleProof::paymentWait($row) || !$row['never_sent']) { throw new \DomainException('request:'.$id.' is not never-sent unpaid work.'); }
            // A payment the Domains wake-up has not applied yet still marks the order paid.
            $invoice = $locks[$i]['invoices']->firstWhere('id', $row['invoice_id']) ?? throw new \DomainException('request:'.$id.' has no invoice to close.');
            if ($invoice->status === 'paid' || $locks[$i]['transactions']->contains('invoice_id', $invoice->id)) {
                throw new \DomainException('request:'.$id.' has a payment on its invoice, so it is not unpaid work. Leave it for the payment wake-up or staff.');
            }
            $peer = DB::table('domains_operations')->where('invoice_id', $invoice->id)->whereIn('action', ['register', 'transfer'])
                ->whereNotIn('state', ['succeeded', 'rejected'])->whereNotIn('id', $ids)->value('id');
            if ($peer !== null) {
                throw new \DomainException('request:'.$id.' shares invoice '.$invoice->id.' with open request:'.$peer.', and closing the invoice closes both. Name every open request on that invoice, or none.');
            }
        }
        $holdings = [];
        foreach ($ids as $id) {
            // Fresh rows: an earlier order in this call may have closed a shared invoice.
            $l = self::retirementLocks($id);
            app(AcquisitionRetirement::class)->closeLocked($l, UnpaidAcquisitionProof::require($l), null, 'Paused site closed unpaid work', PayCheck::notice('cancelled'));
            $holdings[] = (int) $l['domain']->id;
        }
        $after = LifecycleProof::state($scope, true);
        if (LifecycleProof::digest(self::without($after, $holdings)) !== LifecycleProof::digest(self::without($state, $holdings))) {
            throw new \DomainException('Containment changed more than the named orders. Roll back and take a new snapshot.');
        }
        return ['closed' => $refs, 'digest' => LifecycleProof::digest($after)];
    }

    private static function retirementLocks(int $id): array
    {
        $domain = DB::table('domains_operations')->where('id', $id)->value('domain_id') ?? throw new \DomainException('request:'.$id.' is outside the scope.');
        return HoldingLocks::take(Domain::findOrFail($domain), foreignInvoices: true);
    }

    /** The lifecycle state less the named holdings and their requests. */
    private static function without(array $state, array $holdings): array
    {
        $state['holdings'] = array_values(array_filter($state['holdings'], static fn ($row) => !in_array((int) $row['id'], $holdings, true)));
        $state['requests'] = array_values(array_filter($state['requests'], static fn ($row) => !in_array((int) $row['domain_id'], $holdings, true)));
        return $state;
    }

    /** The consumer's paid transfer checkout, named by its invoice item, saves a code through the customer code writer. */
    private static function saveTransferCode(string $holdingRef, ?int $invoiceItemId): array
    {
        self::requireSyntheticRun();
        $line = $invoiceItemId === null ? null : InvoiceItem::with('invoice')->find($invoiceItemId);
        if ($line?->invoice?->status !== 'paid') {
            throw new \DomainException('A transfer with its code needs the invoice item of a paid transfer checkout. Pass that invoice item id.');
        }
        $domain = Domain::whereKey(self::id($holdingRef, 'holding'))->firstOrFail();
        $op = Operation::where('domain_id', $domain->id)->where('action', 'transfer')->where('invoice_item_id', $line->id)->sole();
        if (TransferInputs::neverEntered($op)) {
            $request = Request::create('/consumer-transfer-code', 'POST', ['transfer_code' => 'synthetic-transfer-code']);
            $request->setUserResolver(static fn () => User::findOrFail($domain->user_id));
            app(TransferInputs::class)->submitCode($request, (int) $op->id);
        }
        $op->refresh();
        return ['request' => 'request:'.$op->id, 'state' => $op->state, 'safe_code' => $op->safe_code];
    }

    private static function id(string $ref, string $kind): int
    {
        if (!preg_match('/^'.$kind.':([1-9][0-9]*)$/D', $ref, $m)) { throw new \DomainException('Expected a '.$kind.' reference.'); }
        return (int) $m[1];
    }
}
