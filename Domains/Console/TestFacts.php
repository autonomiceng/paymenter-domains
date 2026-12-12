<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

use App\Models\Server;
use Illuminate\Support\Facades\Schema;
use Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TestOfferFacts;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Offers, RegistrarFactories, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, LocalAccountEnrollment, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Support\DemoData;

final class TestFacts extends TestConsole
{
    protected $signature = 'domains:test-facts {server? : Domains server id} {--ending= : Include saved registration pricing for this server and TLD}';
    protected $description = 'Print local TEST account and catalogue facts as JSON without provider requests';

    protected function runTest(): int
    {
        $server = $this->argument('server') === null ? null : $this->testServer((int) $this->argument('server'));
        $this->step = 'reading saved account facts';
        // Saved-work callers may register only the console commands, without loading native runtime hooks.
        if (!app()->bound(RegistrarRegistry::class)) {
            $registry = new RegistrarRegistry;
            RegistrarFactories::bootstrap($registry);
            app()->instance(RegistrarRegistry::class, $registry);
        }
        if (!app()->bound(Clock::class)) { app()->instance(Clock::class, new \Paymenter\Extensions\Servers\Domains\Data\SystemClock); }
        $accounts = Schema::hasTable((new Account)->getTable()) ? Account::orderBy('server_id')->get() : collect();
        $extra = [];
        if (($ending = $this->option('ending')) !== null) {
            $account = $server ? $accounts->firstWhere('server_id', $server->id) : null;
            $offer = $account ? TestOfferFacts::read($account, $ending) : null;
            if ($offer === null) {
                throw new TestRefused('no matching TEST offer', 'name a TEST server and one of its saved TLDs');
            }
            $extra['offer'] = $offer;
        }
        $rows = $accounts->map(self::account(...));
        $enom = $accounts->where('registrar_key', 'enom')->where('environment', 'test');
        $this->line(json_encode(['account' => $server === null ? null : $rows->firstWhere('server_id', (int) $server->id),
            'accounts' => $rows->all(), 'configuration' => $server === null ? null : app(AccountBindings::class)->configurationStatus((int) $server->id),
            'catalogue' => CatalogueActivation::initializationState()['state'],
            'local_enrollment' => $rows->contains('local_enrollment', true) || Server::where('extension', 'Domains')->whereHas('settings', static fn ($q) => $q->where('key', LocalAccountEnrollment::KEY))->exists(),
            'enom_usage' => $enom->count() === 1 ? Offers::enomTestUsage($enom->sole()) : null, ...$extra], JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }

    private static function account(Account $account): array
    {
        $id = (int) $account->server_id;
        $binding = AccountBindings::binding($account);
        $bindings = app(AccountBindings::class);
        $registry = app(RegistrarRegistry::class);
        $status = $bindings->configurationStatus($id);
        $reads = true;
        try { $registry->requireDomainReads($account->registrar_key); } catch (\DomainException|\InvalidArgumentException) { $reads = false; }
        if ($status === 'matched' && $account->registrar_key === 'namesilo' && config('domains.namesilo_account.environment') === 'test') {
            try { $facts = Offers::testFactChecks($binding, $bindings->credentialRevision($binding), app(Clock::class)); }
            catch (\Throwable) { $facts = null; }
            if ($facts === null || !$facts('com')) { $status = 'namesilo_test_facts_missing'; }
        }
        return ['server_id' => $id, 'registrar' => $account->registrar_key, 'environment' => $account->environment,
            'synthetic' => DemoData::is($account),
            // This conservative operator hint is not holding or purchase authority.
            'synthetic_hint' => preg_match('/(?:^|[-_])demo[-_:]|_domains_demo|offline[-_ ]demo|offline-v[0-9]|synthetic|(?:^|[^a-z])(?:fake|mock)(?:[^a-z]|$)/i', $account->stable_identity) === 1,
            'processing' => (bool) $account->processing_enabled,
            'configuration' => $status, 'domain_reads' => $reads,
            'endpoint' => $registry->testReaderOrigin($binding),
            'balance_only' => !$reads && Offers::balanceEnrolled($account) && !app(RuntimePorts::class)->registered($account),
            'local_enrollment' => $account->registrar_key === 'namesilo' && $account->environment === 'test'
                && (LocalAccountEnrollment::enrolled($account) || Server::find($id)?->settings()->where('key', LocalAccountEnrollment::KEY)->exists())];
    }
}
