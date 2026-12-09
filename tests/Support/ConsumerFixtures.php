<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Tests;

use App\Models\{Server, Service};
use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts, Context, Cost, Edit, FeedObserved, Pricing, Query};
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier, Clock};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, CostUnit, Environment, Money};
use Paymenter\Extensions\Servers\Domains\Installation\Registry;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation, Tld};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, Operations, OperationSchema, StepKey};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, AcquisitionRetirement, BalanceReads, DomainReservations, HoldingLocks, NativeCatalogue, PayCheck, RenewalBillingSettings, Runtime};
use Paymenter\Extensions\Servers\Domains\Support\DemoData;

require_once __DIR__.'/operation-row.php';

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
    /** Demo account scenario => synthetic opening balance in USD. */
    private const ACCOUNTS = ['enom' => '42.17', 'namesilo' => '7.25'];
    /** Holding scenario => [status, days until registrar expiry]. */
    private const HOLDINGS = ['expiring' => ['active', 10], 'active' => ['active', 90], 'review' => ['needs_review', null]];
    /** Request scenario => [state, safe code]. These states have no real transition from a fixture. */
    private const REQUESTS = ['held' => ['held', 'configuration_unavailable'], 'uncertain' => ['uncertain', 'unverified']];
    private const TERMINAL = ['succeeded', 'rejected'];
    private const LEDGER_COLUMNS = ['turn', 'due_at', 'leases', 'claim', 'offer_claim'];

    /**
     * Registers a consumer's synthetic registrar driver for one test process, only from the console on an in-memory
     * SQLite database, so no site can load it. The factory receives the binding and the credentials the verifier accepted.
     */
    public static function registerRegistrar(string $key, array $credentialKeys, AccountVerifier $verifier, \Closure $driverFactory): void
    {
        self::requireSyntheticRun();
        Runtime::register();
        app(RegistrarRegistry::class)->register($key, $credentialKeys, $verifier, $driverFactory);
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

    private static function requireSyntheticRun(): void
    {
        if (!app()->runningInConsole() || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getPdo()->query('PRAGMA database_list')->fetch(\PDO::FETCH_ASSOC)['file'] !== '') {
            throw new \DomainException('Synthetic registrars run only in console tests on an in-memory SQLite database.');
        }
    }

    /** Demo registrar account on a native Domains server. Credentials are the consumer's demo verifier input. */
    public static function seedAccount(int $serverId, string $scenario, #[\SensitiveParameter] array $credentials): array
    {
        $balance = self::ACCOUNTS[$scenario] ?? throw new \DomainException('Unknown account scenario: '.$scenario.'.');
        $account = Account::where('server_id', $serverId)->first();
        if ($account === null) {
            app(AccountBindings::class)->configure($serverId, $scenario, Environment::Test, $credentials);
            $account = Account::where('server_id', $serverId)->sole();
        }
        if (!DemoData::is($account) || $account->registrar_key !== $scenario || $account->environment !== 'test') {
            throw new \DomainException('Existing account is outside this offline demo. Use another server.');
        }
        // Synthetic costs never confer billing: both renewal invoice switches stay off.
        $server = Server::findOrFail($serverId);
        foreach ([RenewalBillingSettings::SCHEDULED, RenewalBillingSettings::MANUAL] as $gate) {
            $setting = $server->settings()->firstOrNew(['key' => $gate]);
            if (!$setting->exists || $setting->value !== false) {
                $setting->type = 'boolean';
                $setting->value = false;
                $setting->save();
            }
        }
        if ($account->balance_observation === null) {
            BalanceReads::record(AccountBindings::binding($account), new Money($balance, 'USD'), app(Clock::class)->now(), 'manual');
        }
        return ['server_id' => $serverId, 'registrar' => $scenario, 'environment' => 'test'];
    }

    /** Synthetic offer for one ending through the catalogue writer. Terms: retail (required), cost, days. */
    public static function seedOffer(int $serverId, string $ending, array $terms): array
    {
        $retail = $terms['retail'] ?? throw new \DomainException('Offer retail is required.');
        $binding = AccountBindings::binding(Account::where('server_id', $serverId)->sole());
        $tld = Tld::where('server_id', $serverId)->where('tld', $ending)->first();
        if ($tld === null || $tld->catalogue_retained_annual_retail === null) {
            $ports = CallerPorts::routed() ?? throw new \DomainException('Turn on the catalogue before seeding offers.');
            $query = new Query($binding, [$ending], 'register');
            $revision = static fn () => $ports->readOffers($query, Context::Staff)[0]->revision;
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
        return ['server_id' => $serverId, 'ending' => $ending, 'retail' => (string) $tld->catalogue_retained_annual_retail,
            'product_id' => app(NativeCatalogue::class)->product($tld, 'register')?->id, 'revision' => (int) $tld->catalogue_revision];
    }

    /** Demo holding for a consumer-made native registration service (its "domain" property names it). Idempotent. */
    public static function seedHolding(int $serviceId, string $scenario): array
    {
        [$status, $days] = self::HOLDINGS[$scenario] ?? throw new \DomainException('Unknown holding scenario: '.$scenario.'.');
        $service = Service::with('product')->findOrFail($serviceId);
        $name = $service->properties()->where('key', 'domain')->value('value') ?? throw new \DomainException('Service has no domain property.');
        $account = Account::where('server_id', $service->product?->server_id)->sole();
        $binding = AccountBindings::binding($account);
        $ending = substr($name, strpos($name, '.') + 1);
        $native = app(NativeCatalogue::class);
        $product = $native->product(Tld::where('server_id', $binding->serverId)->where('tld', $ending)->sole(), 'register');
        if ($product === null || $service->product_id !== $product->id || $service->plan_id !== $native->annualPlan($product)->id) {
            throw new \DomainException('Service is not a native registration for this offer.');
        }
        $id = DB::transaction(static function () use ($service, $name, $binding, $status, $days, $ending): int {
            $existing = Domain::where('domain', $name)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->service_id !== (int) $service->id || (int) $existing->user_id !== (int) $service->user_id
                    || !$binding->matches(AccountBindings::binding(Account::where('server_id', $existing->server_id)->sole()))
                    || $existing->provenance !== null || $existing->adoptionPending() || !DemoData::is($existing) || $existing->status !== $status) {
                    throw new \DomainException('Existing holding is not this fixture.');
                }
                HoldingLocks::take($existing);
                return (int) $existing->id;
            }
            // Structural native identity only: no invoice, payment, send seal or provider outcome is invented.
            $checkout = ['name' => $name, 'action' => 'register', 'user_id' => (int) $service->user_id, 'order_id' => (int) $service->order_id,
                'service_id' => (int) $service->id, 'product_id' => (int) $service->product_id, 'annual_plan_id' => (int) $service->plan_id];
            $domain = DomainReservations::reserve([
                'domain' => $name, 'service_id' => $service->id, 'user_id' => $service->user_id, 'server_id' => $binding->serverId,
                'registrar_key' => $binding->registrarKey, 'account_fingerprint' => $binding->fingerprint, 'status' => $status,
                'billing_managed' => true, 'provenance' => null,
                'provider_expires_at' => $days ? app(Clock::class)->now()->modify('+'.$days.' days')->format('Y-m-d') : null,
                'snapshot' => ['offline_demo' => true, 'checkout' => $checkout],
            ], [$ending]);
            HoldingLocks::take($domain);
            return (int) $domain->id;
        });
        return ['holding' => 'holding:'.$id, 'service_id' => (int) $service->id, 'domain' => $name, 'status' => $status];
    }

    /** Synthetic held or unverified transfer request on a demo holding. Idempotent per holding. */
    public static function seedRequest(string $holdingRef, string $scenario): array
    {
        [$state, $code] = self::REQUESTS[$scenario] ?? throw new \DomainException('Unknown request scenario: '.$scenario.'.');
        [$id, $state, $code] = DB::transaction(static function () use ($holdingRef, $state, $code): array {
            $domain = Domain::whereKey(self::id($holdingRef, 'holding'))->firstOrFail();
            if (!DemoData::is($domain)) { throw new \DomainException('Requests are seeded only on demo holdings.'); }
            HoldingLocks::take($domain);
            $key = 'demo-fixture:'.$domain->domain;
            if ($existing = Operation::where('operation_key', $key)->lockForUpdate()->first()) {
                if ((int) $existing->domain_id !== (int) $domain->id || !DemoData::is($existing)) {
                    throw new \DomainException('Existing request is not this fixture.');
                }
                // A retry returns the request as it is now, which may have moved on since it was seeded.
                return [(int) $existing->id, $existing->state, $existing->safe_code];
            }
            return [(int) Operation::create(\operationRow([
                'domain_id' => $domain->id, 'service_id' => $domain->service_id, 'server_id' => $domain->server_id,
                'registrar_key' => $domain->registrar_key, 'account_fingerprint' => $domain->account_fingerprint,
                'authority_generation' => $domain->authority_generation, 'operation_key' => $key, 'action' => 'transfer',
                'state' => $state, 'safe_code' => $code, 'policy' => ['offline_demo' => true], 'funding_basis' => 'offline_demo',
            ]))->id, $state, $code];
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
     * requests and their native services belong to the scope's users. The consumer then removes its native rows.
     * Scope: users (native user ids) and names (domain names), both required.
     */
    public static function cleanup(array $scope): array
    {
        if (DB::transactionLevel() === 0) { throw new \LogicException('Fixture cleanup runs inside the consumer transaction.'); }
        $users = array_map('intval', $scope['users'] ?? []);
        $names = $scope['names'] ?? [];
        if (!$users || !$names) { throw new \DomainException('Cleanup needs the fixture users and names.'); }
        $domains = DB::table('domains_domains')->whereIn('domain', $names)->orderBy('id')->lockForUpdate()->get(['id', 'user_id']);
        if ($foreign = $domains->first(static fn ($row) => !in_array((int) $row->user_id, $users, true))) {
            throw new \DomainException('Cleanup blocked: holding:'.$foreign->id.' belongs to another user.');
        }
        $domainIds = $domains->pluck('id')->all();
        $ops = DB::table('domains_operations')->whereIn('domain_id', $domainIds)->orderBy('id')->lockForUpdate()->get(['id', 'service_id']);
        $foreign = DB::table('services')->whereIn('id', $ops->pluck('service_id')->filter()->all())->whereNotIn('user_id', $users)->value('id');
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

    /**
     * The Domains part of the paused-site check: one digest over whole request and holding rows and producer ledgers on
     * the scope's servers plus the global ledgers, whether nothing is running, and the open requests with whether each
     * was never sent. Whole rows are hashed here and never returned.
     */
    public static function lifecycleSnapshot(array $scope): array
    {
        $state = self::lifecycleState($scope, false);
        $open = array_values(array_filter($state['requests'], static fn ($row) => !in_array($row['state'], self::TERMINAL, true)));
        $paused = array_filter($open, static fn ($row) => !($row['state'] === 'held' || self::paymentWait($row)) || !$row['never_sent']
            || $row['retry_lane'] !== null) === [] && !self::ledgersBusy($state['ledgers']);
        return ['digest' => self::digest($state), 'paused' => $paused, 'requests' => array_map(static fn ($row) => [
            'request' => 'request:'.$row['id'], 'state' => $row['state'], 'safe_code' => $row['safe_code'],
            'invoice_id' => $row['invoice_id'] === null ? null : (int) $row['invoice_id'], 'never_sent' => $row['never_sent']], $open)];
    }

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
        $state = self::lifecycleState($scope, true);
        if (!hash_equals(self::digest($state), $expectedDigest)) { throw new \DomainException('Domains state changed since the snapshot. Take a new snapshot.'); }
        $rows = array_column($state['requests'], null, 'id');
        foreach ($ids as $i => $id) {
            $row = $rows[$id] ?? throw new \DomainException('request:'.$id.' is outside the scope.');
            if (!self::paymentWait($row) || !$row['never_sent']) { throw new \DomainException('request:'.$id.' is not never-sent unpaid work.'); }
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
        $after = self::lifecycleState($scope, true);
        if (self::digest(self::without($after, $holdings)) !== self::digest(self::without($state, $holdings))) {
            throw new \DomainException('Containment changed more than the named orders. Roll back and take a new snapshot.');
        }
        return ['closed' => $refs, 'digest' => self::digest($after)];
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

    private static function lifecycleState(array $scope, bool $lock): array
    {
        $servers = array_map('intval', $scope['servers'] ?? []);
        if (!$servers) { throw new \DomainException('Lifecycle scope needs the Domains servers.'); }
        $read = static function (string $table, array $columns, string $order = 'id', bool $global = false) use ($servers, $lock): array {
            $query = DB::table($table)->useWritePdo()->select($columns)->orderBy($order)
                ->when(!$global, static fn ($q) => $q->whereIn('server_id', $servers));
            return array_map(static fn ($row) => (array) $row, ($lock ? $query->lockForUpdate() : $query)->get()->all());
        };
        // Holdings before requests, the Domains lock order.
        $holdings = $read('domains_domains', ['*']);
        $requests = $read('domains_operations', ['*']);
        $requestIds = array_map('intval', array_column($requests, 'id'));
        $starts = OperationAttempts::latestAcquisitions($requestIds, $lock);
        // Management keeps its timestamps on attempt rows, so any management attempt counts as possibly sent.
        $managed = OperationAttempts::latestManagement($requestIds, $lock);
        $renewals = OperationAttempts::sealedMany($requestIds, StepKey::renew());
        foreach ($requests as &$row) {
            $row['never_sent'] = $row['completed_at'] === null && ($starts[(int) $row['id']]['start'] ?? null) === null
                && !isset($managed[(int) $row['id']]) && !isset($renewals[(int) $row['id']]);
        }
        unset($row);
        $ledgers = [];
        foreach (Registry::tables() as $table) {
            $columns = Schema::getColumnListing($table);
            // A ledger without server_id, such as the public read pool, is global and read whole. Holdings and requests
            // are read above, so a request's own due time does not make its table a producer ledger.
            if (in_array($table, ['domains_domains', 'domains_operations'], true) || !array_intersect($columns, self::LEDGER_COLUMNS)) { continue; }
            if ($table === 'domains_accounts') {
                // Account identity secrets are not producer state.
                $columns = array_values(array_filter($columns, static fn ($c) => in_array($c, ['id', 'server_id'], true) || str_starts_with($c, 'offer_')));
            }
            $ledgers[$table] = $read($table, $columns, $columns[0], !in_array('server_id', $columns, true));
        }
        return compact('requests', 'holdings', 'ledgers');
    }

    /** Waiting for payment: a paid transfer still missing its code is not unpaid work and keeps the site from pausing. */
    private static function paymentWait(array $row): bool
    { return $row['state'] === 'waiting' && $row['safe_code'] !== Operations::CODE_WAIT; }

    private static function ledgersBusy(array $ledgers): bool
    {
        foreach ($ledgers as $rows) {
            foreach ($rows as $row) {
                foreach ($row as $key => $value) {
                    if ((in_array($key, ['claim', 'offer_claim'], true) && $value !== null)
                        || (in_array($key, ['lease_until', 'offer_lease'], true) && $value !== null && (int) $value !== 0)
                        || (in_array($key, ['leases', 'active'], true) && $value !== null && json_decode((string) $value, true) !== [])) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private static function digest(array $state): string
    {
        $canonical = static function ($value) use (&$canonical) {
            if (!is_array($value)) { return is_int($value) || is_float($value) ? (string) $value : $value; }
            if (!array_is_list($value)) { ksort($value); }
            return array_map($canonical, $value);
        };
        return hash('sha256', json_encode($canonical($state), JSON_THROW_ON_ERROR));
    }

    private static function id(string $ref, string $kind): int
    {
        if (!preg_match('/^'.$kind.':([1-9][0-9]*)$/D', $ref, $m)) { throw new \DomainException('Expected a '.$kind.' reference.'); }
        return (int) $m[1];
    }
}
