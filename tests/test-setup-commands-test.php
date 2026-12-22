<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// The demo TEST setup commands on the native console with a synthetic registrar: every guard refuses with its
// fix and changes nothing without echoing caller input, a repeated configure is a no-op, DNS tools change only through
// their staff review, readiness reads saved facts for the endings the catalogue sells without registrar reads, and the
// full catalogue widens what an account sells.
require __DIR__.'/Support/current-catalogue.php';
use App\Models\{Role, Server, User};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Sleep;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferTerms;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting, Context, Edit, Intent, Query, StaffCatalogue};
use Paymenter\Extensions\Servers\Domains\Tests\Console\{TestCatalogue, TestConfigure, TestEnroll, TestPrepare, TestProof, TestReadiness};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TestSetup;
use Paymenter\Extensions\Servers\Domains\Models\{Account, DnsTemplate, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{RegistrarFactories, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

$demoConsole = require __DIR__.'/Support/demo-console.php';
config(['domains.enom_identity.environment' => 'test']);
$account = Account::where('registrar_key', 'enom')->orderBy('server_id')->firstOrFail();
$server = (int) $account->server_id;
$role = Role::create(['name' => 'Synthetic TEST setup', 'permissions' => array_keys(Staff::permissions())]);
$staff = User::create(['first_name' => 'Synthetic', 'last_name' => 'Setup', 'email' => 'test-setup@example.test', 'password' => 'synthetic-password', 'role_id' => $role->id]);
$run = static function (string $class, array $arguments, ?string $stdin = null): array {
    $input = new ArrayInput($arguments);
    if ($stdin !== null) { $stream = fopen('php://memory', 'r+'); fwrite($stream, $stdin); rewind($stream); $input->setStream($stream); }
    $command = app($class); $command->setLaravel(app()); $output = new BufferedOutput;
    return [$command->run($input, $output), $output->fetch()];
};
$state = static fn (): array => [Account::orderBy('server_id')->get()->toArray(), DB::table('settings')->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all(), $GLOBALS['reads']->calls];
$refuses = static function (array $result, string $what, string $fix, string $label) use ($state, &$before): void {
    same(1, $result[0], $label.' exits 1');
    expect(str_contains($result[1], 'Refused: '.$what) && str_contains($result[1], 'Fix: '.$fix), $label.' names what happened and the fix: '.trim($result[1]));
    $after = $state();
    foreach (['accounts', 'settings', 'registrar reads'] as $i => $part) { same($before[$i], $after[$i], $label.' changes no '.$part); }
};
$before = $state();
$configure = ['server' => (string) $server, '--staff' => $staff->email];

app()['env'] = 'production';
try {
    $demoConsole();
    throw new LogicException('Production opened the demo console');
} catch (RuntimeException) {
    // Refuse registration before running a command.
}
$refuses($run(TestConfigure::class, $configure, '{"token":"account-enom"}'), 'this site runs in production', 'run TEST setup only on a demo or local site', 'Production');
app()['env'] = 'testing';
config(['domains.enom_identity.environment' => 'live']);
$refuses($run(TestReadiness::class, $configure), 'domains.enom_identity.environment is not test', 'set it to test', 'A live identity');
config(['domains.enom_identity.environment' => 'test']);
$refuses($run(TestPrepare::class, ['server' => '999999', 'endings' => ['com:1'], '--staff' => $staff->email]), 'the server id given is not an enabled Domains server', 'name the id', 'An unknown server');
// Mistyped arguments may hold pasted private text, so refusals never repeat them.
$quiet = static function (array $result, string $label): array { expect(!str_contains($result[1], 'pasted-private'), $label.' does not repeat the argument'); return $result; };
$refuses($quiet($run(TestReadiness::class, ['server' => 'pasted-private-text']), 'A pasted server'), 'the server id given is not an enabled Domains server', 'name the id', 'A pasted server');
$off = Server::withoutEvents(static fn () => Server::create(['name' => 'Synthetic disabled', 'type' => 'server', 'extension' => 'Domains', 'enabled' => false]));
$before = $state();
$refuses($run(TestReadiness::class, ['server' => (string) $off->id]), 'the server id given is not an enabled Domains server', 'name the id', 'A disabled server');
$refuses($run(TestConfigure::class, ['server' => (string) $server, '--staff' => 'nobody@example.test'], '{"token":"account-enom"}'), 'no single staff user', 'pass --staff=<email>', 'An unknown staff user');
$refuses($run(TestConfigure::class, $configure, 'not json'), 'standard input is not a JSON object', 'pipe one JSON object', 'Credentials that are not JSON');
$refuses($run(TestConfigure::class, $configure, '{"token":"another-account"}'), 'server '.$server.' already has a different registrar account or credentials', 'use a fresh Domains server', 'Different credentials on a configured server');
$refuses($run(TestEnroll::class, $configure, '{"api_key":"key","label":"x"}'), 'standard input must hold only api_key', 'pipe {"api_key"', 'Extra enrollment fields');
$refuses($run(TestPrepare::class, $configure + ['endings' => ['com:11']]), 'an ending given is not a new ending:longest-years pair', 'name each ending once', 'A term above ten years');
$refuses($run(TestPrepare::class, $configure + ['endings' => ['com:1', 'com:2']]), 'an ending given is not a new ending:longest-years pair', 'name each ending once', 'A repeated ending');
$refuses($quiet($run(TestPrepare::class, $configure + ['endings' => ['pasted-private-text']]), 'A pasted ending'), 'an ending given is not a new ending:longest-years pair', 'name each ending once', 'A pasted ending');
$refuses($quiet($run(TestProof::class, ['server' => (string) $server, '--also' => ['pasted-private-text']]), 'A pasted --also server'), 'a server id given with --also is not a TEST Domains server', 'pass only Domains server ids', 'A pasted --also server');

// A live account on the server refuses before anything else reads it.
$live = Server::withoutEvents(static fn () => Server::create(['name' => 'Synthetic live', 'type' => 'server', 'extension' => 'Domains', 'enabled' => true]));
Account::withVerifiedBindingWrite(static fn () => Account::create(['server_id' => $live->id, 'registrar_key' => 'enom', 'environment' => 'live', 'stable_identity' => 'synthetic-live', 'processing_enabled' => false]));
$before = $state();
$refuses($run(TestReadiness::class, ['server' => (string) $live->id, '--staff' => $staff->email]), 'server '.$live->id.' holds a live registrar account', 'use a server whose account is in the TEST environment', 'A live account');
$fresh = Server::withoutEvents(static fn () => Server::create(['name' => 'Synthetic fresh', 'type' => 'server', 'extension' => 'Domains', 'enabled' => true]));
$before = $state();
$refuses($run(TestPrepare::class, ['server' => (string) $fresh->id, 'endings' => ['com:1'], '--staff' => $staff->email]), 'server '.$fresh->id.' has no Enom TEST account, which prepare, refresh and readiness read', 'run domains:test-configure first', 'Prepare before configure');

// The same credentials again change nothing.
same([0, "Enom TEST account already configured with these credentials. Nothing changed.\n"], $run(TestConfigure::class, $configure, '{"token":"account-enom"}'), 'A repeated configure is a no-op');
same($before, $state(), 'A repeated configure changes nothing');

// DNS tools change only through their own staff review: its permission is required and the change is recorded.
$dnsTools = static fn (): bool => filter_var(Server::findOrFail($server)->settings()->where('key', 'domains_dns_tools')->value('value'), FILTER_VALIDATE_BOOLEAN);
$review = static fn (User $actor): StaffSettingsReview => new StaffSettingsReview((int) $actor->id, $server, null, 'dns_tools',
    StaffSettingsReview::ticket((int) $actor->id, $server, null, 'dns_tools', StaffSettingsReview::stamp($server, null)), 'Synthetic DNS tools review');
$writes = new StaffSettingsWrites($bindings);
$limited = User::create(['first_name' => 'Synthetic', 'last_name' => 'Limited', 'email' => 'test-setup-limited@example.test', 'password' => 'synthetic-password',
    'role_id' => Role::create(['name' => 'Synthetic without DNS tools', 'permissions' => array_values(array_diff(array_keys(Staff::permissions()), ['admin.domains.settings.dns_tools']))])->id]);
$refused = null;
try { $writes->run($review($limited), ['enabled' => true]); } catch (DomainException $error) { $refused = $error->getMessage(); }
same(['Current staff permissions required.', false], [$refused, $dnsTools()], 'Staff without the DNS tools permission cannot turn DNS tools on');
// Prepare checks every right it may need before any feed or facts read, and names the missing one.
$before = $state();
[$code, $out] = $run(TestPrepare::class, ['server' => (string) $server, 'endings' => ['com:1'], '--staff' => $limited->email]);
expect($code === 1 && str_contains($out, 'lacks admin.domains.settings.dns_tools, so nothing was read or changed'), 'Prepare without the DNS tools right names it before any read: '.trim($out));
same($before, $state(), 'Prepare without the DNS tools right reads no registrar and changes nothing');
$writes->run($review($staff), ['enabled' => true]);
$entry = array_values(array_filter(StaffSettingsReview::historyRows(Server::findOrFail($server)), static fn ($e) => $e['action'] === StaffSettingsReview::ACTIONS['dns_tools']));
same([true, 1, (int) $staff->id, true], [$dnsTools(), count($entry), $entry[0]['actor_id'] ?? null, $entry[0]['input']['enabled'] ?? null], 'The DNS tools review turns them on and records who did it');
$before = $state();

// Readiness on the native console reads saved facts only. This fixture installs Domains without booting its runtime.
$console = $demoConsole();
$readiness = static function () use ($server, $staff, $console): array {
    $code = $console->call('domains:test-readiness', ['server' => $server, '--staff' => $staff->email, '--json' => true]);
    return [$code, json_decode(trim($console->output()), true, 16, JSON_THROW_ON_ERROR)];
};
[$code, $facts] = $readiness();
same($before, $state(), 'Readiness changes nothing and reads no registrar');
same([$server, 'enom', 'test', $account->account_fingerprint], [$facts['server_id'], $facts['registrar'], $facts['environment'], $facts['account_fingerprint']], 'Readiness names the account');
$problems = array_values(array_filter($facts['checks'], static fn ($c) => $c['status'] !== 'ok'));
same($problems ? 1 : 0, $code, 'Readiness exits 1 exactly when a check has a problem');
expect(array_filter($problems, static fn ($c) => $c['fix'] === '') === [], 'Every readiness problem names its fix');
expect(is_int($facts['refresh_units']), 'Readiness counts the next refresh reads');
same(['ok'], array_column(array_filter($facts['checks'], static fn ($c) => $c['check'] === 'dns_tools'), 'status'), 'Readiness checks the DNS tools setting prepare turns on');
same(['com'], array_column($facts['endings'], 'ending'), 'Readiness reads the ending the account sells');
// Current facts that rule out registration leave no storefront offer, so readiness and refresh stop waiting on the ending.
$com = Tld::where(['server_id' => $server, 'tld' => 'com'])->sole(); $comFacts = $com->catalogue_facts;
$com->update(['catalogue_facts' => \Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::json([...json_decode($comFacts, true), 'autoRenewOnly' => true])]);
same([], array_column($readiness()[1]['endings'], 'ending'), 'Readiness leaves out .com once its facts allow automatic renewal only');
$com->update(['catalogue_facts' => $comFacts]);

// Stopped renewals end sales of .com by the catalogue's sold rule even though its seller still takes registrations.
$binding = AccountBindings::binding($account);
$ports->apply(Edit::override($binding, 'com', new Intent(sell: true, longest: 3, transfers: true, stops: ['renew'])),
    $ports->readOffers(new Query($binding, ['com'], 'register'), Context::Staff)[0]->revision);
[$code, $facts] = $readiness();
same([1, []], [$code, $facts['endings']], 'Readiness does not count an ending the catalogue no longer sells');

// Reboot the registrar bindings on the same database, as a retained OTE deployment does.
require __DIR__.'/Support/namesilo-enrollment-wire.php';
$GLOBALS['enrollmentCalls'] = 0;
$boot = static function (bool $legacy): void {
    config(['domains.namesilo_sandbox_enrollment.enabled' => $legacy, 'domains.namesilo_account.environment' => $legacy ? null : 'test']);
    RegistrarFactories::bootstrap($registry = new RegistrarRegistry);
    app()->instance(RegistrarRegistry::class, $registry);
    app()->instance(AccountBindings::class, new AccountBindings($registry));
    app()->forgetInstance(StaffSettingsWrites::class);
    CallerRouting::reset();
};
$boot(true);
$enroll = ['server' => (string) $fresh->id, '--staff' => $staff->email];
$key = '{"api_key":"synthetic-ote-key"}';
[$code, $out] = $run(TestEnroll::class, $enroll, $key);
same(0, $code, 'Ordinary enrollment creates a legacy account: '.$out);
$ote = Account::where('server_id', $fresh->id)->sole();
$upgrade = $enroll + ['--upgrade' => true];
$before = $state();
same(1, $run(TestEnroll::class, $upgrade, $key)[0], 'Upgrade requires the local TEST runtime');
$boot(false);
same(1, $quiet($run(TestEnroll::class, $upgrade, '{"api_key":"pasted-private-text"}'), 'Different key')[0], 'Upgrade refuses key rotation');
same($before, $state(), 'Refused upgrades leave the account and reviews untouched');
same(1, $GLOBALS['enrollmentCalls'], 'Refusals do not authenticate');
[$code, $out] = $run(TestEnroll::class, $upgrade, $key);
same(0, $code, 'Upgrade authenticates the retained key: '.$out);
$upgraded = $ote->fresh();
same([$ote->stable_identity, $ote->account_fingerprint, false, 'matched', 2],
    [$upgraded->stable_identity, $upgraded->account_fingerprint, (bool) $upgraded->processing_enabled,
        app(AccountBindings::class)->configurationStatus($fresh->id), $GLOBALS['enrollmentCalls']],
    'One authentication keeps the original binding, verifies the local marker and leaves Orders off');
$before = $state();
same(0, $run(TestEnroll::class, $upgrade, $key)[0], 'A matched upgrade succeeds again');
same([$before, 2], [$state(), $GLOBALS['enrollmentCalls']], 'A matched upgrade makes no writes or requests');

// The upgraded account must prepare and sell its own ending, with no Enom registration switch.
require __DIR__.'/Support/namesilo-write-wire.php';
require_once __DIR__.'/Support/site-dns-default.php';
$GLOBALS['nsPhysical'] = [];
// OTE answers availability for each name unless the test makes its ending one OTE never answers.
$GLOBALS['nsSilent'] = [];
$GLOBALS['nsReply'] = static fn (string $command, array $p) => json_encode(['request' => ['operation' => $command],
    'reply' => ['code' => 300, 'detail' => 'success', ...($command === 'checkRegisterAvailability'
        ? ['available' => array_map(static fn (string $name) => ['domain' => $name, 'price' => '10.00', 'premium' => 0, 'duration' => 1],
            array_values(array_filter(explode(',', $p['domains']), static fn (string $name) => !in_array(explode('.', $name)[1], $GLOBALS['nsSilent'], true))))]
        : ['net' => ['registration' => '10.00', 'renew' => '12.00', 'transfer' => '11.00']])]]);
config(['cache.default' => 'database', 'session.driver' => 'database', 'queue.default' => 'database',
    'queue.connections.database.driver' => 'database', 'queue.connections.database.retry_after' => 900]);
Schema::create('cache_locks', static function ($t): void { $t->string('key')->primary(); $t->string('owner'); $t->integer('expiration'); });
Schema::create('cache', static function ($t): void { $t->string('key')->primary(); $t->mediumText('value'); $t->integer('expiration'); });
$template = DB::transaction(fn () => DnsTemplate::create(['name' => 'Synthetic TEST', 'enabled' => true, 'edited_by' => $staff->id,
    'nameservers' => ['ns1.provider.example', 'ns2.provider.example'], 'reason' => 'Review default nameservers']));
siteDnsFixture($template->id);
$before = $state();
$refuses($run(TestPrepare::class, $enroll + ['endings' => ['com:1'], '--first-free' => true]), 'every ending given already has another seller',
    'name an ending no other account sells', 'First free with only the Enom-sold .com');
[$code, $out] = $run(TestPrepare::class, $enroll + ['endings' => ['com:1', 'net:1'], '--first-free' => true]);
same(0, $code, 'Prepare the upgraded NameSilo catalogue: '.$out);
expect(str_contains($out, 'catalogue prepared: net.'), 'First free skips .com, which Enom sells, and names the ending it sold: '.trim($out));
$check = $enroll + ['--json' => true];
[$code, $out] = $run(TestReadiness::class, $check);
same(0, $code, 'NameSilo purchase readiness with the installed TEST runtime: '.$out);
$facts = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
same(['namesilo', $ote->account_fingerprint, ['net']], [$facts['registrar'], $facts['account_fingerprint'], array_column($facts['endings'], 'ending')],
    'Readiness names the same account and its sold ending');
// A good read whose prices are still being saved passes while the sold prices are current. A failed read never does.
$saved = (array) DB::table('domains_accounts')->where('server_id', $fresh->id)->first(['offer_work', 'offer_lease', 'offer_feed_succeeded_at', 'offer_feed_failure']);
$at = app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimestamp();
$syncing = ['offer_work' => json_encode(['catalogue_generation' => \Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation::generation(), 'feed_due' => $at + 86400, 'pending' => ['{}', '{}']]),
    'offer_lease' => 0, 'offer_feed_succeeded_at' => $at, 'offer_feed_failure' => null];
$feedCheck = static function (array $values) use ($fresh, $syncing, $run, $check): array {
    DB::table('domains_accounts')->where('server_id', $fresh->id)->update([...$syncing, ...$values]);
    [$code, $out] = $run(TestReadiness::class, $check); $facts = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
    return [$code, $facts['feed']['state'], $facts['feed']['remaining'] ?? null, array_column($facts['checks'], 'status', 'check')['feed']];
};
same([0, 'queued', 2, 'ok'], $feedCheck([]), 'Readiness accepts a price sync waiting for its next turn and counts what is left');
same([0, 'running', 2, 'ok'], $feedCheck(['offer_lease' => $at + 300]), 'Readiness accepts a running price sync');
same([1, 'queued', 2, 'problem'], $feedCheck(['offer_feed_failure' => 'read_exception']), 'Readiness refuses a failed read');
same([1, 'queued', 2, 'problem'], $feedCheck(['offer_feed_succeeded_at' => null]), 'Readiness refuses prices that were never read');
$ages = DB::table('domains_prices')->where(['server_id' => $fresh->id, 'tld' => 'net'])->get(['id', 'observed_at', 'fresh_until']);
DB::table('domains_prices')->whereIn('id', $ages->pluck('id'))->update(['observed_at' => gmdate('Y-m-d H:i:s', $at - 200 * 3600), 'fresh_until' => gmdate('Y-m-d H:i:s', $at - 3600)]);
same([1, 'queued', 2, 'problem'], $feedCheck([]), 'Readiness refuses a price sync in progress once a sold price is out of date');
foreach ($ages as $age) { DB::table('domains_prices')->where('id', $age->id)->update((array) $age); }
DB::table('domains_accounts')->where('server_id', $fresh->id)->update($saved);

// Selling the full catalogue turns TEST transfers back on and widens the ending NameSilo already sells, from registration
// at one year to registration and transfer at every term, with no registrar reads. A rerun changes nothing, and an
// account whose transfers this site cannot turn on refuses with the reason and changes nothing.
$sale = static function (Server $server, string $ending): array {
    $tld = Tld::where(['server_id' => $server->id, 'tld' => $ending])->sole(); $catalogue = StaffCatalogue::routed();
    return [$catalogue->setting($tld, 'register'), $catalogue->setting($tld, 'transfer'), $catalogue->setting($tld, 'max_years')];
};
$transfers = static fn (Account $account): bool => RegistrarRegistry::settings(AccountBindings::binding($account->fresh()))->purchaseAccepted('transfer');
$writes->run(new StaffSettingsReview((int) $staff->id, (int) $fresh->id, null, 'test_transfer', StaffSettingsReview::ticket((int) $staff->id,
    (int) $fresh->id, null, 'test_transfer', StaffSettingsReview::stamp((int) $fresh->id, null)), 'Synthetic transfers off'), ['accept' => false]);
same([[true, false, 1], false], [$sale($fresh, 'net'), $transfers($ote)], 'Prepare sold .net for one-year registration and transfers are off');
// A retained site with TEST transfers off, where a live account also offers every TEST ending: .net, which NameSilo TEST
// sells, and .org, which the live account sells. Nothing is sold, so prices, settings and staff history stay as they are,
// and both endings give the live reason, not "sold by another account".
$liveAccount = Account::where('server_id', $live->id)->sole();
$liveOffer = ['server_id' => $live->id, 'registrar_key' => 'enom', 'account_fingerprint' => $liveAccount->account_fingerprint];
$copy = static fn (Model $row, array $fill): Model => tap($row->replicate()->forceFill($fill))->save();
$netTld = Tld::where(['server_id' => $fresh->id, 'tld' => 'net'])->sole();
$overlap = [$liveNet = $copy($netTld, $liveOffer), $copy($netTld, ['tld' => 'org']), $copy($netTld, ['tld' => 'org'] + $liveOffer)];
$copyRow = static fn (string $table, array $fill): int => DB::table($table)->insertGetId([...array_diff_key((array) DB::table($table)
    ->where(['server_id' => $fresh->id, 'tld' => 'net'])->orderBy('id')->first(), ['id' => 0]), ...$fill]);
$livePolicy = $copyRow('domains_sales_policies', ['tld' => 'org'] + $liveOffer);
$livePrice = $copyRow('domains_prices', $liveOffer);
$untouched = static fn (): array => [$sale($fresh, 'net'), $transfers($ote), DB::table('domains_prices')->where('id', $livePrice)->value('revision'),
    $liveNet->fresh()->catalogue_revision, $state(), DB::table(Audit::TABLE)->count()];
$before = $untouched();
[$code, $out] = $run(TestCatalogue::class, $enroll);
same($before, $untouched(), 'TEST transfers, settings, staff history and both .net offers stay as they were');
same([0, 0, 0, ['net' => TestSetup::LIVE_OFFER, 'org' => TestSetup::LIVE_OFFER]],
    [$code, ...array_values(array_intersect_key(json_decode($out, true, flags: JSON_THROW_ON_ERROR), array_flip(['saved', 'other_seller', 'refused'])))],
    'The full catalogue refuses .net and .org because a live account also offers them: '.$out);
DB::table('domains_sales_policies')->where('id', $livePolicy)->delete();
DB::table('domains_prices')->where('id', $livePrice)->delete();
foreach ($overlap as $row) { $row->delete(); }
[$code, $out] = $run(TestCatalogue::class, $enroll);
same([0, ['server_id' => (int) $fresh->id, 'registrar' => 'namesilo', 'saved' => 1, 'unchanged' => 0, 'other_seller' => 0, 'refused' => []]],
    [$code, json_decode($out, true, flags: JSON_THROW_ON_ERROR)], 'The full catalogue saves .net: '.$out);
same([[true, true, 10], true], [$sale($fresh, 'net'), $transfers($ote)], '.net sells registration at every term and transfers, with TEST transfers on');
$before = $state();
$rerun = json_decode($run(TestCatalogue::class, $enroll)[1], true, flags: JSON_THROW_ON_ERROR);
same([0, 1, $before], [$rerun['saved'], $rerun['unchanged'], $state()], 'A rerun finds .net unchanged and changes nothing');
// An ending OTE never answers availability checks for is refused with that reason while .org answers, and its running
// sale stops so searches skip it. Once OTE answers again, a rerun sells it again.
$copy($netTld, ['tld' => 'org']);
$sold = static fn (): array => array_column(app(Storefront::class)->catalogueEndings(), 'tld');
$GLOBALS['nsSilent'] = ['net', 'org'];
[$code, $out] = $run(TestCatalogue::class, $enroll);
expect($code === 1 && str_contains($out, 'answered no availability check'), 'With no ending answering, the run refuses: '.trim($out));
same(['net'], $sold(), 'A run where no check answers leaves .net on sale');
$GLOBALS['nsSilent'] = ['net'];
[$code, $out] = $run(TestCatalogue::class, $enroll);
$summary = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
same([0, 0, TestSetup::UNANSWERED], [$code, $summary['saved'], $summary['refused']['net'] ?? null], 'The full catalogue refuses .net when OTE does not answer its check: '.$out);
same([], $sold(), 'The storefront no longer sells or suggests .net');
$GLOBALS['nsSilent'] = [];
config(['domains.hidden_endings' => ['net']]);
[$code, $out] = $run(TestCatalogue::class, $enroll);
same([0, OfferTerms::HIDDEN, []], [$code, json_decode($out, true)['refused']['net'] ?? $out, $sold()], 'A hidden .net is a refused row, not a failed run: '.$out);
config(['domains.hidden_endings' => []]);
// A stopped .net that answers again goes through Set up sales like any other ending: once its registrar terms stop
// listing transfers it is saved for registration alone.
$facts = $netTld->fresh()->catalogue_facts;
$noTransfers = json_decode($facts, true);
$noTransfers['terms']['transfer'] = [];
$netTld->fresh()->forceFill(['catalogue_facts' => json_encode($noTransfers)])->save();
[$code, $out] = $run(TestCatalogue::class, $enroll);
same([0, 1, [1, 0], ['net']], [$code, json_decode($out, true)['saved'] ?? $out, array_values((array) DB::table('domains_sales_policies')
    ->where('tld', 'net')->first(['register_enabled', 'transfer_enabled'])), $sold()],
    'A stopped .net without transfer terms is saved for registration alone: '.$out);
$netTld->fresh()->forceFill(['catalogue_facts' => $facts])->save();
// A run that finds the account's read budget used up waits for the next minute instead of failing.
DB::table('domains_read_budgets')->where('server_id', $fresh->id)->update(['used' => 60, 'window_at' => (int) (microtime(true) * 1e6)]);
Sleep::fake();
Sleep::whenFakingSleep(static fn () => DB::table('domains_read_budgets')->where('server_id', $fresh->id)->update(['window_at' => 0]));
same([0, ['net']], [$run(TestCatalogue::class, $enroll)[0], $sold()], 'A rerun with an answer sells .net again after waiting for the read budget');
Sleep::assertSleptTimes(1);
Sleep::fake(false);
[$code, $out] = $run(TestCatalogue::class, $configure);
expect($code === 1 && str_contains($out, 'TEST transfer deployment is unavailable. Fix:'), 'Enom without the TEST transfer deployment refuses with the reason: '.trim($out));
same($before, $state(), 'The refused Enom run changes nothing');
config(['domains.namesilo_test.catalogue' => false]);
same(1, $run(TestReadiness::class, $check)[0], 'A previously prepared account is unavailable without its TEST runtime');
// Seven runs check their endings in one list; the two silent runs then recheck each silent ending alone.
same(['getPrices', ...array_fill(0, 10, 'checkRegisterAvailability')], $GLOBALS['nsPhysical'],
    'Preparation reads the account feed; each NameSilo full-catalogue run checks its endings in one list, and each unanswered one alone');
$nativeSuccessful = true;
