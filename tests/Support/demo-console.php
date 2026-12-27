<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Tests\Console;

use App\Models\{Server, User};
use Illuminate\Console\Application;
use Illuminate\Support\Facades\Schema;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CatalogueActivation, OfferScheduler};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation, SalesPolicy};
use Paymenter\Extensions\Servers\Domains\Tests\{LifecycleProof, TestOfferFacts, TestSetup};
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Offers, RegistrarFactories, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PriceCatalogue;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LocalAccountEnrollment};
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{SettingsInventory, SiteRules, StaffSettingsReview, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Support\DemoData;

require_once __DIR__.'/LifecycleProof.php';
require_once __DIR__.'/TestOfferFacts.php';
require_once __DIR__.'/TestSetup.php';

/** What happened and the fix, printed as one line. */
final class TestRefused extends \RuntimeException
{
    public function __construct(string $what, string $fix)
    { parent::__construct('Refused: '.$what.'. Fix: '.$fix.'.'); }
}

/** Shared refusal and output handling for demo TEST commands. */
abstract class TestConsole extends \Illuminate\Console\Command
{
    protected string $step = 'checking the site';

    abstract protected function runTest(): int;

    final public function handle(): int
    {
        try {
            if (app()->environment('production')) {
                throw new TestRefused('this site runs in production', 'run TEST setup only on a demo or local site');
            }
            if (config('domains.enom_identity.environment') !== 'test') {
                throw new TestRefused('domains.enom_identity.environment is not test', 'set it to test in the site config and run again');
            }
            return $this->runTest();
        } catch (TestRefused $refused) {
            $this->writeRefusal($refused->getMessage());
        } catch (\DomainException|\InvalidArgumentException $refused) {
            // Domains refusals are fixed text without credentials or provider replies.
            // A refused key fails again on a plain retry; name what to check, as the account page does.
            $fix = $refused->getMessage() === \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator::REFUSED
                ? 'check the key, its account type and any IP limit set on it, then run the command again' : 'resolve that, then run the command again';
            $this->writeRefusal('Refused while '.$this->step.': '.rtrim($refused->getMessage(), '.').'. Fix: '.$fix.'.');
        } catch (\Throwable $error) {
            report($error);
            $this->writeRefusal('Refused while '.$this->step.': unexpected error, recorded in the application log. Fix: read the log entry, then run the command again.');
        }
        return self::FAILURE;
    }

    /** Both setup commands save site rules that affect every registrar. */
    protected function requireTestAccounts(): void
    {
        if (Account::where('environment', Environment::Live->value)->exists()) {
            throw new TestRefused('this site has a Live registrar account', 'use a site with only Test registrar accounts');
        }
    }

    protected function testServer(int $id): Server
    {
        $server = Server::find($id);
        if (!$server || $server->extension !== 'Domains' || !$server->enabled) {
            throw new TestRefused('the server id given is not an enabled Domains server', 'name the id of an enabled Domains server');
        }
        if (\Illuminate\Support\Facades\Schema::hasTable((new Account)->getTable()) && Account::where('server_id', $server->id)->where('environment', '!=', 'test')->exists()) {
            throw new TestRefused('server '.$server->id.' holds a live registrar account', 'use a server whose account is in the TEST environment');
        }
        return $server;
    }

    protected function staff(): User
    {
        $users = User::where('email', (string) $this->option('staff'))->limit(2)->get();
        if ($users->count() !== 1) {
            throw new TestRefused('no single staff user has the email given with --staff', 'pass --staff=<email> of a staff user with Domains settings permissions');
        }
        return $users->first();
    }

    private function writeRefusal(string $text): void
    { $this->getOutput()->getErrorStyle()->writeln($text); }
}

/**
 * Registrar TEST setup from the console, for demo and local sites only. Each command refuses on a production site,
 * outside the TEST identity, or on a server that is not an enabled Domains server, and every refusal names its fix.
 * Commands change only staff settings through the reviewed Domains writers; they create no domain, order or invoice.
 */
abstract class TestCommand extends TestConsole
{
    abstract protected function work(Server $server): int;

    final protected function runTest(): int
    {
        return $this->work($this->testServer((int) $this->argument('server')));
    }

    protected function enomAccount(Server $server): Account
    {
        $account = Account::where('server_id', $server->id)->where('registrar_key', 'enom')->first();
        if (!$account) {
            throw new TestRefused('server '.$server->id.' has no Enom TEST account, which prepare, refresh and readiness read', 'run domains:test-configure first');
        }
        return $account;
    }

    /** Credentials come from standard input only, never from arguments the process list shows. */
    protected function credentials(): array
    {
        $this->step = 'reading credentials';
        $stream = $this->input instanceof \Symfony\Component\Console\Input\StreamableInputInterface ? $this->input->getStream() : null;
        try { $input = json_decode((string) stream_get_contents($stream ?? STDIN, 65536), true, 4, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { $input = null; }
        if (!is_array($input) || array_is_list($input)) {
            throw new TestRefused('standard input is not a JSON object of credentials', 'pipe one JSON object with the registrar credential fields');
        }
        return $input;
    }

}

/** Verifies and saves Enom TEST credentials through the reviewed account binding. Running it again with the same
 * credentials changes nothing; different credentials on a configured server refuse. */
final class TestConfigure extends TestCommand
{
    protected $signature = 'domains:test-configure {server : Domains server id} {--staff= : Email of the staff user the review records}';
    protected $description = 'Configure the Enom TEST account on a demo or local site; credentials are read as JSON from standard input';

    protected function work(Server $server): int
    {
        $staff = $this->staff();
        $bindings = app(AccountBindings::class);
        $credentials = $bindings->credentialInput('enom', $this->credentials());
        if ($account = Account::where('server_id', $server->id)->first()) {
            self::requireSame($server, $account, 'enom', $credentials, $bindings);
            $this->line('Enom TEST account already configured with these credentials. Nothing changed.');
            return self::SUCCESS;
        }
        $this->step = 'verifying the Enom TEST credentials';
        $review = new StaffSettingsReview((int) $staff->id, (int) $server->id, null, 'configure',
            StaffSettingsReview::ticket((int) $staff->id, (int) $server->id, null, 'configure', StaffSettingsReview::stamp((int) $server->id, null)),
            'Configure the Enom TEST account from the console');
        $bindings->configure((int) $server->id, 'enom', Environment::Test, $credentials, $review);
        $this->line('Enom TEST account verified and saved. Processing stays off until domains:test-prepare.');
        return self::SUCCESS;
    }

    /** The saved account must be this registrar in TEST with exactly these encrypted credentials. */
    public static function requireSame(Server $server, Account $account, string $registrar, #[\SensitiveParameter] array $credentials, AccountBindings $bindings): void
    {
        $same = $account->registrar_key === $registrar && $account->environment === 'test'
            && $bindings->configurationAvailable((int) $server->id) && self::sameCredentials($server, $credentials);
        if (!$same) {
            throw new TestRefused('server '.$server->id.' already has a different registrar account or credentials',
                'use a fresh Domains server, or review the saved account in the staff panel');
        }
    }

    public static function sameCredentials(Server $server, #[\SensitiveParameter] array $credentials): bool
    {
        $stored = $server->settings()->where('key', SettingsInventory::CREDENTIALS)->first();
        return $stored && $stored->encrypted && json_decode((string) $stored->value, true, 8) === $credentials;
    }
}

/** Connects a NameSilo OTE key through the reviewed account writer, or through the balance-only sandbox enrollment where
 * the site still turns that on. Running it again with the same key changes nothing; a different key refuses. */
final class TestEnroll extends TestCommand
{
    protected $signature = 'domains:test-enroll {server : Domains server id} {--staff= : Email of the staff user the review records}
        {--label=Demo NameSilo OTE : Account label staff see} {--upgrade : Verify the retained OTE key for local TEST orders}';
    protected $description = 'Enroll the NameSilo OTE account on a demo or local site; the key is read as JSON from standard input';

    protected function work(Server $server): int
    {
        $staff = $this->staff();
        $bindings = app(AccountBindings::class);
        $input = $this->credentials();
        if (array_keys($input) !== ['api_key']) { throw new TestRefused('standard input must hold only api_key', 'pipe {"api_key": "..."}'); }
        $id = (int) $server->id;
        $account = Account::where('server_id', $id)->first();
        if ($this->option('upgrade')) {
            $this->step = 'upgrading the NameSilo OTE enrollment';
            if (!$account || $account->registrar_key !== 'namesilo' || !Offers::balanceEnrolled($account)) {
                throw new TestRefused('this server has no NameSilo TEST OTE enrollment', 'name the server already enrolled with this OTE key');
            }
            if (config('domains.namesilo_account.environment') !== 'test' || config('domains.namesilo_sandbox_enrollment.enabled') === true
                || !$bindings->hasRegistrar('namesilo') || !app(RegistrarRegistry::class)->localEnrollment('namesilo')) {
                throw new TestRefused('local NameSilo TEST enrollment is unavailable', 'set domains.namesilo_account.environment to test and disable sandbox enrollment before boot');
            }
            if (Offers::balanceOnly($id)) {
                if (!TestConfigure::sameCredentials($server, $input)) {
                    throw new TestRefused('the key differs from the encrypted OTE credentials', 'supply the key retained on this server');
                }
                $review = new StaffSettingsReview((int) $staff->id, $id, null, 'configure',
                    StaffSettingsReview::ticket((int) $staff->id, $id, null, 'configure', StaffSettingsReview::stamp($id, null)),
                    'Upgrade the NameSilo OTE account to TEST from the console');
                $bindings->configure($id, 'namesilo', Environment::Test, $input, $review);
                $this->line('NameSilo TEST account verified and saved. Orders are off.');
                return self::SUCCESS;
            }
        }
        if ($account) {
            TestConfigure::requireSame($server, $account, 'namesilo', $input, $bindings);
            $this->line('NameSilo OTE account already enrolled with this key. Nothing changed.');
            return self::SUCCESS;
        }
        if ($bindings->hasRegistrar('namesilo') && app(RegistrarRegistry::class)->localEnrollment('namesilo')) {
            $this->step = 'connecting the NameSilo OTE key';
            $review = new StaffSettingsReview((int) $staff->id, $id, null, 'configure',
                StaffSettingsReview::ticket((int) $staff->id, $id, null, 'configure', StaffSettingsReview::stamp($id, null)),
                'Connect the NameSilo OTE account from the console');
            $bindings->configure($id, 'namesilo', Environment::Test, $input, $review);
            $this->line('NameSilo TEST account verified and saved. Orders are off.');
            return self::SUCCESS;
        }
        $this->step = 'enrolling the NameSilo OTE key';
        $review = new StaffSettingsReview((int) $staff->id, (int) $server->id, null, 'enroll_sandbox',
            StaffSettingsReview::ticket((int) $staff->id, (int) $server->id, null, 'enroll_sandbox', StaffSettingsReview::stamp((int) $server->id, null)),
            'Enroll the NameSilo OTE account from the console');
        app(StaffSettingsWrites::class)->run($review, ['environment' => 'test', 'label' => (string) $this->option('label'),
            'api_key' => $input['api_key'], 'confirmed' => true]);
        $this->line('NameSilo OTE account enrolled. It reads balances only; customer processing stays off.');
        return self::SUCCESS;
    }
}

/** Reviewed staff choices for a TEST demo. Reads the account feed and each named ending's facts once. */
final class TestPrepare extends TestCommand
{
    protected $signature = 'domains:test-prepare {server : Domains server id} {endings* : Endings to sell as ending:longest-years, for example com:10}
        {--staff= : Email of the staff user the reviews record} {--first-free : Sell only the first ending given that no other account sells}';
    protected $description = 'Prepare the TEST catalogue, renewal settings and processing on a demo or local site';

    public static function nameSiloAccount(Server $server): ?Account
    {
        $account = Account::where('server_id', $server->id)->where('registrar_key', 'namesilo')->first();
        if ($account && !RegistrarFactories::runtimeAvailable(AccountBindings::binding($account))) {
            throw new TestRefused('the NameSilo TEST catalogue is unavailable',
                'enable the local TEST catalogue and upgrade any balance-only enrollment with domains:test-enroll --upgrade');
        }
        return $account;
    }

    protected function work(Server $server): int
    {
        $this->requireTestAccounts();
        $endings = [];
        foreach ((array) $this->argument('endings') as $token) {
            if (!preg_match('/^([a-z0-9][a-z0-9.-]{0,62}):([1-9]|10)$/D', (string) $token, $m) || isset($endings[$m[1]])) {
                throw new TestRefused('an ending given is not a new ending:longest-years pair', 'name each ending once as ending:years from 1 to 10, for example com:10');
            }
            $endings[$m[1]] = (int) $m[2];
        }
        $account = self::nameSiloAccount($server) ?? $this->enomAccount($server);
        $name = $account->registrar_key === 'namesilo' ? 'NameSilo' : 'Enom';
        $this->step = 'preparing the '.$name.' TEST catalogue';
        if ($this->option('first-free')) {
            // A saved seller keeps its ending even while its sales are paused, so only an ending with none, or this one, is free.
            $sellers = SalesPolicy::whereIn('tld', array_keys($endings))->pluck('server_id', 'tld');
            $endings = array_slice(array_filter($endings, static fn ($ending) => ($sellers[$ending] ?? $server->id) === $server->id, ARRAY_FILTER_USE_KEY), 0, 1, true)
                ?: throw new TestRefused('every ending given already has another seller', 'name an ending no other account sells');
        }
        (new TestSetup($account, $this->staff()))->prepare($endings);
        $this->line($name.' TEST catalogue prepared: '.implode(', ', array_keys($endings)).'. Processing is on and every offer resolves to this seller.');
        return self::SUCCESS;
    }
}

/**
 * Sells every ending the account's feed prices for registration and transfer at every term, widening endings it already
 * sells, after turning on TEST transfers. Endings another account sells keep that seller; run it for each account. Prints
 * one JSON summary that lists each refused ending with the reason staff see.
 */
final class TestCatalogue extends TestCommand
{
    protected $signature = 'domains:test-catalogue {server : Domains server id} {--staff= : Email of the staff user the reviews record}';
    protected $description = 'Sell every TEST ending this account prices, for registration and transfer at every term, on a demo or local site';

    protected function work(Server $server): int
    {
        $account = TestPrepare::nameSiloAccount($server) ?? $this->enomAccount($server);
        // A Set up sales review of 25 endings peaks near the CLI's default 128M (Enom TEST, Dec 17).
        ini_set('memory_limit', '512M');
        $this->step = 'setting up sales for every ending';
        $sold = (new TestSetup($account, $this->staff()))->sellAll();
        $this->line(json_encode(['server_id' => (int) $server->id, 'registrar' => $account->registrar_key, 'saved' => count($sold['saved']),
            'unchanged' => count($sold['unchanged']), 'other_seller' => count($sold['other_seller']), 'refused' => (object) $sold['refused']], JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}

/** The demo's rules for every registrar account, saved through the reviewed writer. A second run changes nothing. */
final class TestRules extends TestConsole
{
    protected $signature = 'domains:test-rules {--staff= : Email of the staff user the review records}';
    protected $description = 'Save the demo rules for prices, orders, renewals and reminder emails on a demo or local site';

    protected function runTest(): int
    {
        $this->requireTestAccounts();
        $staff = $this->staff();
        $this->step = 'saving the demo rules';
        $changed = TestSetup::siteRules($staff);
        $this->line(json_encode(['changed' => $changed, 'rules' => array_map(static fn (string $rule) => SiteRules::describe($rule, SiteRules::read($rule)),
            array_combine(array_keys(SiteRules::CHOICES), array_keys(SiteRules::CHOICES)))], JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}

/** One account feed read and each sold ending's facts. A failed or deferred read refuses; nothing retries it. */
final class TestRefresh extends TestCommand
{
    protected $signature = 'domains:test-refresh {server : Domains server id} {--staff= : Email of the staff user allowed to sync prices}';
    protected $description = 'Refresh Enom TEST catalogue prices on a demo or local site, then check every sold offer';

    protected function work(Server $server): int
    {
        $account = $this->enomAccount($server);
        $identity = static fn (): array => [CatalogueActivation::generation(),
            app(AccountBindings::class)->offerCredentialRevision(AccountBindings::binding($account->fresh()))];
        $before = $identity();
        CatalogueActivation::active($before[0]);
        $catalogue = new TestSetup($account, $this->staff());
        $units = $catalogue->refreshUnits();
        $this->step = 'refreshing the Enom TEST catalogue';
        $catalogue->refresh($before[0]);
        if ($identity() !== $before) {
            throw new TestRefused('the catalogue generation or account credentials changed during the refresh', 'check the account on the registrar page, then run again');
        }
        $this->line('Enom TEST catalogue refreshed with an estimated '.$units.' Enom sends; every sold offer resolves to this seller.');
        return self::SUCCESS;
    }
}

/**
 * Saved TEST readiness, read without provider requests: the account identity and credential revision digest, the
 * catalogue generation, the feed and each sold ending's facts state, the earliest price expiry of each sold ending,
 * and one check per setup step with its fix. Exits 1 on any problem.
 */
final class TestReadiness extends TestCommand
{
    protected $signature = 'domains:test-readiness {server : Domains server id} {--staff= : Email of a staff user who can view the catalogue}
        {--json : Print the facts and checks as JSON}';
    protected $description = 'Check saved TEST setup on a demo or local site without registrar requests';

    protected function work(Server $server): int
    {
        $account = TestPrepare::nameSiloAccount($server) ?? $this->enomAccount($server);
        $binding = AccountBindings::binding($account);
        $facts = ['server_id' => (int) $server->id, 'registrar' => $binding->registrarKey, 'environment' => $binding->environment->value,
            'account_fingerprint' => $binding->fingerprint];
        $checks = [];
        $check = static function (string $name, bool $ok, string $fix) use (&$checks): void {
            $checks[] = ['check' => $name, 'status' => $ok ? 'ok' : 'problem', 'fix' => $ok ? '' : $fix];
        };
        $this->step = 'reading saved TEST setup';
        $setup = new TestSetup($account, $this->staff());
        $scheduler = OfferScheduler::routed() ?? throw new TestRefused('the catalogue is not active', 'finish Domains installation first');
        $generation = CatalogueActivation::generation();
        CatalogueActivation::active($generation);
        $feed = $scheduler->status($binding);
        $facts += ['catalogue_generation' => $generation, 'credential_revision' => app(AccountBindings::class)->offerCredentialRevision($binding),
            'feed' => ['state' => $feed['state'], 'succeeded_at' => $feed['succeeded_at'] ?? null, 'remaining' => $feed['remaining'] ?? 0], 'refresh_units' => $binding->registrarKey === 'namesilo' ? 1 : $setup->refreshUnits()];
        $blocker = StaffSettingsWrites::processingBlocker($account);
        $check('processing', (bool) $account->processing_enabled, 'run domains:test-prepare');
        $check('runtime', $blocker === null, (string) $blocker);
        $settings = RegistrarRegistry::settings($binding);
        $nameSilo = $binding->registrarKey === 'namesilo';
        $check('registration', Offers::salesFeature($binding, 'register', true),
            'turn on TEST registration and the '.($nameSilo ? 'NameSilo' : 'Enom').' catalogue in the site config');
        $check('renewal_review', $settings->featureAccepted('renewal'), 'run domains:test-prepare');
        $check('management_review', $settings->featureAccepted('management'), 'run domains:test-prepare');
        $check('owner_renewals', SiteRules::on('early_renewal'), 'run domains:test-rules');
        $refresh = $nameSilo ? 'sync NameSilo prices in the staff panel' : 'run domains:test-refresh';
        // Prices from a good read are applied over several turns. The saved ones still sell until they expire.
        $syncing = in_array($feed['state'], ['queued', 'running'], true) && isset($feed['succeeded_at']) && empty($feed['failure']);
        if ($syncing) { $refresh = 'wait for the price sync to finish, then run this again'; }
        $now = app(Clock::class)->now();
        $endings = []; $fresh = true;
        foreach ($setup->selected() as $ending) {
            $until = null;
            try {
                $seller = app(Storefront::class)->offer($ending, 'register', 1)['selection']->serverId === (int) $server->id;
                $until = min(array_map(static fn (string $action) => app(PriceCatalogue::class)
                    ->current((int) $server->id, $binding->fingerprint, $ending, $action, 1, 'USD', $now)->freshUntil, ['register', 'renew']));
            } catch (\DomainException) { $seller = false; }
            $endings[] = ['ending' => $ending, 'facts' => $scheduler->status($binding, $ending)['state'],
                'price_fresh_until' => $until?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
            $fresh = $fresh && $until !== null && $until > $now;
            $check('offer:'.$ending, $seller && $until !== null && $until > $now, $refresh);
        }
        $check('feed', $feed['state'] === 'ready' || $syncing && $fresh, $refresh);
        $check('sold_endings', $endings !== [], 'run domains:test-prepare with the endings to sell');
        return $this->finish($facts + ['endings' => $endings, 'checks' => $checks]);
    }

    private function finish(array $out): int
    {
        $problems = array_filter($out['checks'], static fn ($c) => $c['status'] !== 'ok');
        if ($this->option('json')) { $this->line(json_encode($out, JSON_THROW_ON_ERROR)); }
        else {
            foreach ($problems as $c) { $this->line($c['check'].': problem. Fix: '.$c['fix'].'.'); }
            if ($out['feed']['remaining']) { $this->line('Price sync: '.$out['feed']['remaining'].' TLDs left.'); }
            $this->line('TEST readiness: '.count($out['checks']).' checks, '.count($problems).' problems.');
        }
        return $problems ? self::FAILURE : self::SUCCESS;
    }
}

/**
 * Whether the named servers can pause: the lifecycle digest, whether nothing runs, and each open request with whether
 * it was never sent. A sent acquisition, any management attempt or an unreleased sealed renewal, current or not,
 * keeps the site from pausing. Reads at most LifecycleProof::ROWS rows per table. Exits 1 when not paused, with the fix.
 */
final class TestProof extends TestCommand
{
    protected $signature = 'domains:test-proof {server : Domains server id} {--also=* : Further Domains server ids in the same scope} {--observe : Refuse queued work instead of reporting scheduler work}';
    protected $description = 'Print the paused-site proof for TEST servers as JSON without changing anything';

    protected function work(Server $server): int
    {
        $servers = [(int) $server->id];
        foreach ((array) $this->option('also') as $id) {
            if (!Server::whereKey((int) $id)->where('extension', 'Domains')->exists()
                || \Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', (int) $id)->where('environment', '!=', 'test')->exists()) {
                throw new TestRefused('a server id given with --also is not a TEST Domains server', 'pass only Domains server ids without a live account with --also');
            }
            $servers[] = (int) $id;
        }
        $this->step = 'reading the lifecycle proof';
        $proof = LifecycleProof::snapshot(['servers' => array_values(array_unique($servers))], siteWide: true, observe: (bool) $this->option('observe'));
        if (!$proof['paused']) {
            $proof['fix'] = 'Let the queue worker finish running work and resolve each open request listed here on the Domains page, then run domains:test-proof again.';
        }
        $this->line(json_encode($proof, JSON_THROW_ON_ERROR));
        return $proof['paused'] ? self::SUCCESS : self::FAILURE;
    }
}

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
        if (!app()->bound(Clock::class)) { app()->instance(Clock::class, new \Paymenter\Extensions\Servers\Domains\Support\SystemClock); }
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
        // Inspect the declared TEST reader without creating a driver or sending a request.
        $entry = (new \ReflectionProperty($registry, 'entries'))->getValue($registry)[$binding->registrarKey] ?? null;
        $reads = $entry !== null && !$entry[4];
        $overrides = (new \ReflectionProperty($registry, 'boundReaders'))->getValue($registry);
        $endpoint = null;
        if ($binding->environment === Environment::Test && ($entry[8] ?? null) === Environment::Test && !isset($overrides[$binding->fingerprint])) {
            $endpoint = match ($binding->registrarKey) {
                'enom' => \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Environment::Test->origin(),
                'namesilo' => \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment::Sandbox->origin(),
            };
        }
        return ['server_id' => $id, 'registrar' => $account->registrar_key, 'environment' => $account->environment,
            'synthetic' => DemoData::is($account),
            // This conservative operator hint is not holding or purchase authority.
            'synthetic_hint' => preg_match('/(?:^|[-_])demo[-_:]|_domains_demo|offline[-_ ]demo|offline-v[0-9]|synthetic|(?:^|[^a-z])(?:fake|mock)(?:[^a-z]|$)/i', $account->stable_identity) === 1,
            'processing' => (bool) $account->processing_enabled,
            'configuration' => $status, 'domain_reads' => $reads,
            'endpoint' => $endpoint,
            'balance_only' => !$reads && Offers::balanceEnrolled($account) && !app(RuntimePorts::class)->registered($account),
            'local_enrollment' => $account->registrar_key === 'namesilo' && $account->environment === 'test'
                && (LocalAccountEnrollment::enrolled($account) || Server::find($id)?->settings()->where('key', LocalAccountEnrollment::KEY)->exists())];
    }
}

/** A native purchase candidate and retained provider proof, not proof of payment settlement. */
final class TestPurchase extends TestConsole
{
    protected $signature = 'domains:test-purchase {name : Domain name} {user : Native user id}';
    protected $description = 'Read saved TEST purchase outcomes and receipt references as JSON';

    protected function runTest(): int
    {
        $this->step = 'reading the saved purchase';
        $domains = Domain::where('domain', (string) $this->argument('name'))->where('user_id', (int) $this->argument('user'))->nativeOwner((int) $this->argument('user'))->limit(2)->get();
        $out = ['outcome' => $domains->isEmpty() ? 'absent' : 'ambiguous', 'candidate' => null, 'proof' => null, 'renewal_invoice_ids' => []];
        if ($domains->count() === 1) {
            $domain = $domains->sole();
            $account = Account::where('server_id', $domain->server_id)->first();
            if (!$account || $account->environment !== 'test' || DemoData::is($account) || DemoData::is($domain)
                || $account->registrar_key !== $domain->registrar_key || $account->account_fingerprint !== $domain->account_fingerprint
                || !$domain->server?->enabled || $domain->server->extension !== 'Domains') {
                throw new TestRefused('the holding is not on a non-demo TEST account', 'choose a holding on a matching TEST account');
            }
            $register = $domain->operations()->where('action', 'register')->limit(2)->get();
            if ($register->count() === 1) {
                $op = $register->sole();
                $out['outcome'] = match (true) {
                    RequestStatus::key($op->state) === 'completed' => 'completed',
                    in_array($op->state, RequestStatus::FINISHED, true) => 'closed',
                    RequestStatus::needsStaff($op->state, $op->safe_code) => 'stopped',
                    default => 'waiting',
                };
                $out['candidate'] = ['holding_id' => (int) $domain->id, 'request' => 'request:'.$op->id,
                    'service_id' => (int) $domain->service_id, 'order_id' => (int) $domain->service->order_id,
                    'invoice_id' => $op->invoice_id === null ? null : (int) $op->invoice_id, 'registrar' => $domain->registrar_key];
                $out['proof'] = self::receipt($domain, $op, $account);
                $out['renewal_invoice_ids'] = $domain->operations()->where('action', 'renew')->orderBy('id')->limit(3)
                    ->pluck('invoice_id')->filter()->map(static fn ($id) => (int) $id)->values()->all();
            }
        }
        $this->line(json_encode($out, JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }

    private static function receipt(Domain $domain, Operation $op, Account $account): ?array
    {
        if ($domain->status !== 'active' || !$domain->provider_expires_at || $domain->service?->status !== 'active'
            || !in_array($domain->provenance, [null, 'purchased'], true) || $op->funding_basis !== 'paid_invoice'
            || !$op->invoice_id || !$op->invoice_item_id || !$op->completed_at || !$op->confirmed_expires_at
            || $op->confirmed_expires_at > $domain->provider_expires_at) { return null; }
        $binding = AccountBindings::binding($account);
        $historical = clone $domain;
        $historical->provider_expires_at = $op->confirmed_expires_at;
        if (!RenewalAuthority::completed($op, $historical, $binding)
            || !$domain->operations()->whereIn('action', ['register', 'renew'])->where('state', 'succeeded')->get()
                ->contains(static fn (Operation $candidate) => $candidate->completed_at !== null && $candidate->confirmed_expires_at !== null
                    && RenewalAuthority::completed($candidate, $domain, $binding))) { return null; }
        return ['holding_id' => (int) $domain->id, 'service_id' => (int) $domain->service_id,
            'order_id' => (int) $domain->service->order_id, 'invoice_id' => (int) $op->invoice_id,
            'invoice_item_id' => (int) $op->invoice_item_id, 'server_id' => (int) $domain->server_id,
            'registrar' => $domain->registrar_key, 'name' => $domain->domain, 'expires' => $domain->provider_expires_at->format('Y-m-d')];
    }
}

// A single portable helper for local scripts and streamed, read-only checks.
// Resolve on this console only. Saved-work checks do not boot the application providers.
return static function (): Application {
    if (!app()->runningInConsole() || !app()->environment('local', 'testing')) {
        throw new \RuntimeException('The Domains demo console requires a local or testing CLI.');
    }
    $console = new Application(app(), app('events'), 'demo');
    foreach ([TestConfigure::class, TestEnroll::class, TestPrepare::class, TestRules::class, TestCatalogue::class, TestRefresh::class,
        TestReadiness::class, TestProof::class, TestFacts::class, TestPurchase::class] as $command) {
        $console->resolve($command);
    }
    return $console;
};
