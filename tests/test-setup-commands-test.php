<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// The installed TEST setup commands on the native console with a synthetic registrar: every guard refuses with its
// fix and changes nothing, a repeated configure is a no-op, and readiness reads saved facts without registrar reads.
require __DIR__.'/Support/current-catalogue.php';
use App\Models\{Role, Server, User};
use Illuminate\Support\Facades\{Artisan, DB};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
use Paymenter\Extensions\Servers\Domains\Console\{TestConfigure, TestEnroll, TestPrepare, TestReadiness};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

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
$refuses($run(TestConfigure::class, $configure, '{"token":"account-enom"}'), 'this site runs in production', 'run TEST setup only on a demo or local site', 'Production');
app()['env'] = 'testing';
config(['domains.enom_identity.environment' => 'live']);
$refuses($run(TestReadiness::class, $configure), 'domains.enom_identity.environment is not test', 'set it to test', 'A live identity');
config(['domains.enom_identity.environment' => 'test']);
$refuses($run(TestPrepare::class, ['server' => '999999', 'endings' => ['com:1'], '--staff' => $staff->email]), 'server 999999 is not an enabled Domains server', 'name the id', 'An unknown server');
$off = Server::withoutEvents(static fn () => Server::create(['name' => 'Synthetic disabled', 'type' => 'server', 'extension' => 'Domains', 'enabled' => false]));
$before = $state();
$refuses($run(TestReadiness::class, ['server' => (string) $off->id]), 'server '.$off->id.' is not an enabled Domains server', 'name the id', 'A disabled server');
$refuses($run(TestConfigure::class, ['server' => (string) $server, '--staff' => 'nobody@example.test'], '{"token":"account-enom"}'), 'no single staff user', 'pass --staff=<email>', 'An unknown staff user');
$refuses($run(TestConfigure::class, $configure, 'not json'), 'standard input is not a JSON object', 'pipe one JSON object', 'Credentials that are not JSON');
$refuses($run(TestConfigure::class, $configure, '{"token":"another-account"}'), 'server '.$server.' already has a different registrar account or credentials', 'use a fresh Domains server', 'Different credentials on a configured server');
$refuses($run(TestEnroll::class, $configure, '{"api_key":"key","label":"x"}'), 'standard input must hold only api_key', 'pipe {"api_key"', 'Extra enrollment fields');
$refuses($run(TestPrepare::class, $configure + ['endings' => ['com:11']]), '"com:11" is not a new ending:longest-years pair', 'name each ending once', 'A term above ten years');
$refuses($run(TestPrepare::class, $configure + ['endings' => ['com:1', 'com:2']]), '"com:2" is not a new ending:longest-years pair', 'name each ending once', 'A repeated ending');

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

// Readiness on the native console reads saved facts only. This fixture installs Domains without booting its runtime.
Artisan::registerCommand(new TestReadiness);
$code = Artisan::call('domains:test-readiness', ['server' => $server, '--staff' => $staff->email, '--json' => true]);
$facts = json_decode(trim(Artisan::output()), true, 16, JSON_THROW_ON_ERROR);
same($before, $state(), 'Readiness changes nothing and reads no registrar');
same([$server, 'enom', 'test', $account->account_fingerprint], [$facts['server_id'], $facts['registrar'], $facts['environment'], $facts['account_fingerprint']], 'Readiness names the account');
$problems = array_values(array_filter($facts['checks'], static fn ($c) => $c['status'] !== 'ok'));
same($problems ? 1 : 0, $code, 'Readiness exits 1 exactly when a check has a problem');
expect(array_filter($problems, static fn ($c) => $c['fix'] === '') === [], 'Every readiness problem names its fix');
expect(count($facts['endings']) <= Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TestSetup::ENDINGS && is_int($facts['refresh_units']), 'Readiness reads a bounded list of sold endings');
$nativeSuccessful = true;
