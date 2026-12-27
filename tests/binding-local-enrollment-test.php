<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native binding coverage.
declare(strict_types=1);
require __DIR__.'/Support/binding-local.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LocalAccountEnrollment};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{RegistrarFactories, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{Environment as WireEnvironment, RequestContext as WireContext};
// A Live key rotation keeps the day's calls and spend, so a new key never gives back capacity already used.
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new \Paymenter\Extensions\Servers\Domains\Tests\FakeClock(new DateTimeImmutable('2026-11-11T12:00:00Z')));
$liveConfig=array_combine($keys=['domains.enom_identity.environment','domains.enom_live.accounts','domains.namesilo_live.accounts'],array_map(static fn($k)=>config($k),$keys));config(['domains.enom_identity.environment'=>'live']);
foreach(['enom','namesilo'] as $provider){
    $server=Server::create(['name'=>'Synthetic rotation account','type'=>'server','extension'=>'Domains','enabled'=>true]);$service=$provider==='enom'?$bindings:$local;
    $configure=static fn(string $key)=>$service->configure($server->id,$provider,Environment::Live,$provider==='enom'?['uid'=>'account-a','token'=>$key]:['api_key'=>$key],$provider==='namesilo'?$review($server->id):null);
    $binding=$configure($provider==='enom'?'A1':'placeholder-lineage-key-one');$identity=Account::where('server_id',$server->id)->sole()->stable_identity;
    config(['domains.'.$provider.'_live.accounts'=>[$identity=>['fingerprint'=>$binding->fingerprint,'daily_call_cap'=>3,'daily_spend_limit_usd'=>'1.00']]]);
    $policy=$provider==='enom'?new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\EnomLiveReservationPolicy:new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\NameSiloLiveReservationPolicy;
    (new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations($policy))->reserve($binding,new \Paymenter\Extensions\Servers\Domains\Data\Money('0.75','USD'));
    $rotated=$configure($provider==='enom'?'A2':'placeholder-lineage-key-two');
    same(['used'=>1,'spend_micros'=>750000],(new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations($policy))->usage($rotated),$provider.': a new key keeps the day\'s calls and spend');
    $refused=false;try{(new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations($policy))->reserve($rotated,new \Paymenter\Extensions\Servers\Domains\Data\Money('0.250001','USD'));}catch(\Paymenter\Extensions\Servers\Domains\Registrars\Contract\CallRefused){$refused=true;}
    same(true,$refused,$provider.': spend past the day\'s limit is refused after the rotation');
}
config($liveConfig);$wire->calls=[];app()->forgetInstance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class);
foreach ([10, 11, 12] as $id) { Server::forceCreate(['id' => $id, 'name' => 'Local registrar', 'type' => 'server', 'extension' => 'Domains', 'enabled' => true]); }
// Exercise the actual server query, including its prefix match and exact audit exception.
expect(is_file(dirname(__DIR__).'/Domains/Staff/Settings/SettingsInventory.php'), 'Enrollment needs the settings inventory');
$enrollment = new ReflectionMethod(AccountBindings::class, 'freshEnrollment');
$server = Server::findOrFail(10);
foreach ([...array_keys(SettingsInventory::entries()), 'domains_staff_settings_audit.1', 'domains_future_key'] as $key) {
    $setting = $server->settings()->create(['key'=>$key, 'value'=>'1', 'type'=>'string']);
    $fresh = true;
    try { $enrollment->invoke($local, 10); }
    catch (DomainException $error) {
        same(AccountBindings::FRESH_SERVER, $error->getMessage(), 'Only retained state can refuse enrollment here');
        $fresh = false;
    }
    $setting->delete();
    same(!str_starts_with($key, 'domains_') || in_array($key, ['domains_setup_note', 'domains_staff_settings_audit'], true),
        $fresh, 'Fresh enrollment with server setting '.$key);
}
$before = count($wire->calls);
$reject(fn () => $local->configure(10, 'namesilo', Environment::Live, ['api_key' => 'placeholder-key-one']));
same($before, count($wire->calls), 'Local enrollment requires staff review before authentication');
$firstReview = $review(10);
$localBinding = $local->configure(10, 'namesilo', Environment::Live, ['api_key' => 'placeholder-key-one'], $firstReview);
same([[WireEnvironment::Live, WireContext::Interactive, 'getAccountBalance', [], 10000]], $wire->calls, 'Enrollment only authenticates through one bounded balance read');
foreach ([Environment::Live, Environment::Test] as $bootEnvironment) {
    config(['domains.namesilo_account.environment' => $bootEnvironment->value]);
    $bootRegistry = new RegistrarRegistry;
    RegistrarFactories::bootstrapNameSilo($bootRegistry, $wire);
    $before = count($wire->calls); $authenticated = false;
    try { $bootRegistry->authenticate('namesilo', $bootEnvironment, ['api_key' => 'placeholder-bootstrap-key']); $authenticated = true; }
    catch (DomainException) { /* Report missing bootstrap transport/composition through the assertion below. */ }
    expect($authenticated, 'The bootstrap-built authenticator must authenticate through the injected transport');
    same([[$bootEnvironment === Environment::Live ? WireEnvironment::Live : WireEnvironment::Sandbox,
        WireContext::Interactive, 'getAccountBalance', [], 10000]], array_slice($wire->calls, $before), 'Bootstrap authenticates once in the configured environment with a bounded balance read');
}
config(['domains.namesilo_account.environment' => 'live']);
$a = Account::where('server_id', 10)->sole(); $identity = $a->stable_identity;
expect(str_starts_with($identity, LocalAccountEnrollment::PREFIX), 'Local lineage is explicit, random and separate from provider identity');
expect(!str_contains($identity, 'placeholder-key'), 'Credentials never become local identity');
same([false, null], [$a->processing_enabled, $a->live_site], 'Authentication grants neither processing nor a live site');
$before = count($wire->calls);
DB::flushQueryLog();
DB::enableQueryLog();
try {
    expect($local->configurationAvailable(10), 'The original local composition accepts its saved account');
    $serverReads = array_filter(DB::getQueryLog(), static fn (array $query): bool =>
        str_contains($query['query'], 'from "extensions"'));
    same(2, count($serverReads), 'Status and credential validation each read the server once');
} finally {
    DB::disableQueryLog();
    DB::flushQueryLog();
}
expect(!$bindings->configurationAvailable(10), 'A registry without local enrollment must refuse the saved local account');
same('configuration_unavailable', $bindings->configurationStatus(10), 'Readiness reports the missing local composition safely');
$reject(fn () => $bindings->reader(10));
same($before, count($wire->calls), 'Composition refusal performs no authentication');
$revision = $local->credentialRevision($localBinding);
$local->requireCredentialRevision($localBinding, $revision);
same($before, count($wire->calls), 'Credential checks never contact the registrar');
foreach (Server::findOrFail(10)->settings()->get() as $setting) {
    expect($setting->encrypted, 'Enrollment secrets, revision and audit are encrypted on first save');
    expect(!str_contains($setting->getRawOriginal('value'), 'placeholder-key-one'), 'Enrollment stores no plaintext credentials');
}
$facts = json_decode(Server::findOrFail(10)->settings()->where('key', LocalAccountEnrollment::KEY)->sole()->value, true, 8, JSON_THROW_ON_ERROR);
same(false, $facts['provider_confirmed_account'], 'Authentication makes no provider identity assertion');
$guardClock = new \Paymenter\Extensions\Servers\Domains\Support\SystemClock;
$guardContext = new \Paymenter\Extensions\Servers\Domains\Data\RequestContext($localBinding,
    \Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Interactive, $guardClock->now()->modify('+10 seconds'),
    new \Paymenter\Extensions\Servers\Domains\Data\RequestBudget(1), $guardClock);
Accounts::checkNameSiloAccount($localBinding, $guardContext);
same(1, $guardContext->budget->remaining(), 'Local Live account guard reads nothing');
$local->setProcessing(10, true, syntheticActivation());
$rotated = $local->configure(10, 'namesilo', Environment::Live, ['api_key' => 'placeholder-key-two'], $review(10));
same($localBinding->fingerprint, $rotated->fingerprint, 'Key rotation retains local budget and holding lineage');
same([$identity, 'https://live.example.com', true], [$a->fresh()->stable_identity, $a->fresh()->live_site, (bool) $a->fresh()->getRawOriginal('processing_enabled')], 'Rotation preserves identity, site and the saved choice');
same(false, $a->fresh()->processing_enabled, 'An account whose approval does not name the new key reads off until staff turn requests on again');
$reject(fn () => $local->requireCredentialRevision($localBinding, $revision));
foreach (['same-key' => ['placeholder-key-two'], 'A-B-A' => ['placeholder-key-one', 'placeholder-key-two']] as $scenario => $keys) {
    $holdingRevision = $local->holdingCredentialRevision($localBinding);
    $previousRevision = $local->credentialRevision($localBinding);
    foreach ($keys as $key) { $replacement = $local->configure(10, 'namesilo', Environment::Live, ['api_key' => $key], $review(10)); }
    expect($previousRevision !== $local->credentialRevision($localBinding), 'Reviewed replacement creates a new persisted revision');
    same($localBinding->fingerprint, $replacement->fingerprint, 'Same-key replacement retains holding identity');
    DB::transaction(static function () use ($local, $localBinding, $holdingRevision, $scenario): void {
        expect(!hash_equals($holdingRevision, $local->holdingCredentialRevision($localBinding)), $scenario.' replacement must refuse the captured holding revision despite identical final key bytes');
        same($local->credentialRevision($localBinding), $local->holdingCredentialRevision($localBinding), 'Local holding fence retains the persisted credential revision');
    });
}
$secondRevision = $local->credentialRevision($localBinding);
expect($secondRevision !== $revision, 'Rotation replaces the credential revision');
$reject(fn () => $local->configure(10, 'namesilo', Environment::Live, ['api_key' => 'placeholder-key-one'], $firstReview));
$before = count($wire->calls);
$reject(fn () => $local->configure(10, 'namesilo', Environment::Test, ['api_key' => 'placeholder-key-three'], $review(10)));
same($before, count($wire->calls), 'Environment repurpose refuses before authentication');
$reject(fn () => $local->configure(11, 'namesilo', Environment::Live, ['api_key' => 'placeholder-key-two'], $review(11)));
same($before, count($wire->calls), 'Duplicate key cannot create a new local budget lineage');
$wire->during = static function (): void { Server::findOrFail(10)->settings()->create(['key' => 'domains_setup_note', 'value' => 'Concurrent staff edit', 'type' => 'string']); };
$reject(fn () => $local->configure(10, 'namesilo', Environment::Live, ['api_key' => 'placeholder-key-three'], $review(10)));
same($secondRevision, $local->credentialRevision($localBinding), 'Concurrent setting edit cannot overwrite a newer reviewed snapshot');
$beforeRows = Account::count();
$wire->body = '{"request":{"operation":"getAccountBalance"},"reply":{"code":110,"detail":"placeholder-key-rejected"}}';
ini_set('zend.exception_ignore_args', '0');
try { $local->configure(11, 'namesilo', Environment::Live, ['api_key' => 'placeholder-key-rejected'], $review(11)); expect(false, 'Rejected authentication accepted'); }
catch (DomainException $error) {
    same('Registrar refused the key.', $error->getMessage(), 'A documented key refusal keeps its safe reason');
    same(null, $error->getPrevious(), 'Authentication retains no credential-bearing cause');
    expect(!str_contains(print_r($error->getTrace(), true), 'placeholder-key-rejected'), 'Authentication failure trace hides credentials');
}
ini_set('zend.exception_ignore_args', '1');
same($beforeRows, Account::count(), 'Failed authentication creates no account');
expect(!Server::findOrFail(11)->settings()->whereIn('key', ['domains_credentials', LocalAccountEnrollment::KEY])->exists(), 'Failed authentication saves no secrets');
// A registrar that does not answer is not a refused key: staff are told to try again, nothing is saved.
foreach (['HTTP 503 page' => [503, '<html><body>Service Unavailable</body></html>', false], 'deadline' => [200, '', true]] as $case => [$status, $body, $timeout]) {
    [$wire->status, $wire->body, $wire->timeout] = [$status, $body, $timeout];
    $before = count($wire->calls); $audit = count(StaffSettingsReview::historyRows(Server::findOrFail(11)));
    try { $local->configure(11, 'namesilo', Environment::Live, ['api_key' => 'placeholder-key-unanswered'], $review(11)); expect(false, $case.' accepted'); }
    catch (DomainException $error) {
        same('Registrar key could not be confirmed.', $error->getMessage(), $case.' says the registrar did not answer');
        same(null, $error->getPrevious(), $case.' retains no cause');
    }
    same($before + 1, count($wire->calls), $case.' sends one read and no retry');
    same($beforeRows, Account::count(), $case.' creates no account');
    expect(!Server::findOrFail(11)->settings()->whereIn('key', ['domains_credentials', LocalAccountEnrollment::KEY])->exists(), $case.' saves no secrets');
    $rows = StaffSettingsReview::historyRows(Server::findOrFail(11));
    same([$audit + 2, 'authentication_refused'], [count($rows), end($rows)['phase'] ?? null], $case.' audit still records the refusal');
}
[$wire->status, $wire->timeout] = [200, false];
$malformedKey = "placeholder-key-\xFF";
$malformedError = null;
$before = count($wire->calls);
$previousIgnoreArgs = ini_set('zend.exception_ignore_args', '0');
try { $local->configure(11, 'namesilo', Environment::Live, ['api_key' => $malformedKey], $review(11)); }
catch (Throwable $error) { $malformedError = $error; }
finally { ini_set('zend.exception_ignore_args', $previousIgnoreArgs); }
expect($malformedError !== null, 'Malformed credential is refused');
for ($error = $malformedError; $error !== null; $error = $error->getPrevious()) {
    expect(!str_contains($error->getMessage(), $malformedKey), 'Malformed credential is absent from exception messages');
    expect(!str_contains(print_r($error->getTrace(), true), $malformedKey), 'Malformed credential is absent from exception trace arguments');
}
same(InvalidArgumentException::class, $malformedError::class, 'Malformed credential uses the safe validation exception');
same('Registrar credentials invalid.', $malformedError->getMessage(), 'Malformed credential uses the existing safe validation error');
same(null, $malformedError->getPrevious(), 'Malformed credential retains no original exception');
same($before, count($wire->calls), 'Malformed credential is rejected before authentication');
$wire->body = '{"request":{"operation":"getAccountBalance"},"reply":{"code":300,"detail":"synthetic","balance":"0.00"}}';
$other = $local->configure(12, 'namesilo', Environment::Live, ['api_key' => 'placeholder-key-other'], $review(12));
expect(!$other->matches($localBinding), 'Independent local accounts have distinct random lineage');
// A new connection that is refused saves nothing. Only the cases that say so read the key.
$newServer = static fn (): Server => Server::create(['name' => 'Synthetic refused account', 'type' => 'server', 'extension' => 'Domains', 'enabled' => true]);
$connect = static fn (Server $s, string $key = 'placeholder-key-new', ?StaffSettingsReview $with = null, Environment $to = Environment::Live) =>
    $local->configure($s->id, 'namesilo', $to, ['api_key' => $key], $with ?? $review($s->id));
$refused = static function (callable $work, Server $s, int $reads, string $why, ?string $message = null) use ($wire): void {
    $before = count($wire->calls); $caught = null;
    try { $work(); } catch (Throwable $error) { $caught = $error; }
    expect($caught instanceof DomainException || $caught instanceof LogicException, $why.' is refused');
    if ($message !== null) { same($message, $caught->getMessage(), $why); }
    same([$reads, false, 0], [count($wire->calls) - $before, Account::where('server_id', $s->id)->exists(),
        $s->settings()->whereIn('key', ['domains_credentials', LocalAccountEnrollment::KEY])->count()], $why.' saves nothing');
};
$empty = $newServer();
$refused(fn () => $connect($empty, to: Environment::Test), $empty, 0, 'An account in an environment this site does not connect');
$good = $wire->body;
foreach (['another operation' => '{"request":{"operation":"orderDetails"},"reply":{"code":300,"detail":"synthetic","balance":"0.00"}}',
    'no balance' => '{"request":{"operation":"getAccountBalance"},"reply":{"code":300,"detail":"synthetic"}}',
    'an empty balance' => '{"request":{"operation":"getAccountBalance"},"reply":{"code":300,"detail":"synthetic","balance":null}}',
    'a balance that is no amount' => '{"request":{"operation":"getAccountBalance"},"reply":{"code":300,"detail":"synthetic","balance":"NaN"}}'] as $case => $body) {
    $wire->body = $body;
    $refused(fn () => $connect($empty), $empty, 1, 'A reply with '.$case, 'Registrar key could not be confirmed.');
}
$wire->body = $good;
foreach (['domains_domains' => ['service_id' => 9001, 'user_id' => 1, 'domain' => 'retained.example.test', 'sld' => 'retained', 'tld' => 'example.test', 'status' => 'active'],
    'domains_tlds' => ['tld' => 'example.test'],
    'domains_prices' => ['tld' => 'example.test', 'action' => 'register', 'term' => 1, 'currency' => 'USD', 'unit' => 'year', 'source' => 'synthetic', 'observed_at' => '2026-01-01 00:00:00'],
    'domains_operations' => ['domain_id' => 9001, 'service_id' => 9001, 'operation_key' => 'retained', 'action' => 'register', 'state' => 'held'],
    'domains_runtime_turns' => ['producer' => 'operation']] as $table => $row) {
    if ($table !== 'domains_runtime_turns') { $row += ['registrar_key' => 'namesilo', 'account_fingerprint' => str_repeat('a', 64)]; }
    DB::table($table)->insert(['server_id' => $empty->id] + $row);
    $refused(fn () => $connect($empty), $empty, 0, 'A server that still holds '.$table, AccountBindings::FRESH_SERVER);
    DB::table($table)->where('server_id', $empty->id)->delete();
}
$otherAction = new StaffSettingsReview((int) $staff->id, $empty->id, null, 'probe',
    StaffSettingsReview::ticket((int) $staff->id, $empty->id, null, 'probe', StaffSettingsReview::stamp($empty->id, null)), 'Review another action');
$refused(fn () => $connect($empty, with: $review(12)), $empty, 0, 'A review of another account');
$refused(fn () => $connect($empty, with: $otherAction), $empty, 0, 'A review of another action');
$refused(fn () => $connect($empty, with: new StaffSettingsReview((int) $staff->id, $empty->id, null, 'configure', 'invalid ticket', 'Review with a bad ticket')), $empty, 0, 'A review without its ticket');
$refused(fn () => DB::transaction(fn () => $connect($empty)), $empty, 0, 'A connection inside a transaction');
// What changed while the key was read is checked again before saving.
$permissions = $staff->role->permissions;
$wire->during = static function () use ($staff): void { $staff->role->update(['permissions' => ['admin.domains.view']]); };
$refused(fn () => $connect($empty), $empty, 1, 'A permission removed during the read');
$staff->role->update(['permissions' => $permissions]);
$wire->during = static function () use ($empty): void { DB::table('domains_runtime_turns')->insert(['server_id' => $empty->id, 'producer' => 'operation']); };
$refused(fn () => $connect($empty), $empty, 1, 'Domains state saved during the read');
DB::table('domains_runtime_turns')->where('server_id', $empty->id)->delete();
$racing = $newServer();
$wire->during = static function () use ($connect, $racing): void { $connect($racing, 'placeholder-key-racing'); };
$refused(fn () => $connect($empty, 'placeholder-key-racing'), $empty, 2, 'A key another account took during the read');
Server::findOrFail(12)->update(['enabled' => false]);
$refused(fn () => $connect($empty, 'placeholder-key-other'), $empty, 0, 'The key of a switched-off account');
Server::findOrFail(12)->update(['enabled' => true]);
$copy = $newServer(); $saved = Server::findOrFail(12)->settings()->whereIn('key', [LocalAccountEnrollment::KEY, 'domains_credentials', 'domains_verified_credentials'])->get();
foreach ($saved as $row) { $copy->settings()->create(['key' => $row->key, 'encrypted' => true, 'type' => 'string', 'value' => $row->value]); }
$before = count($wire->calls);
$reject(fn () => $connect($copy));
same([$before, false], [count($wire->calls), Account::where('server_id', $copy->id)->exists()], 'A copied record does not connect another server');
// The record decides: an account whose record does not match in every part reads nothing.
$record = Server::findOrFail(12)->settings()->where('key', LocalAccountEnrollment::KEY)->sole(); $original = $record->value;
foreach (['contract' => 'provider_confirmed', 'binding' => $localBinding->fingerprint, 'identity' => $identity, 'provider_confirmed_account' => true,
    'credential_revision' => 'short', 'key_fingerprint' => LocalAccountEnrollment::keyFingerprint(['api_key' => 'placeholder-key-two'])] as $field => $value) {
    $record->value = json_encode([$field => $value] + json_decode($original, true)); $record->save();
    expect(!$local->configurationAvailable(12), 'An edited record is refused: '.$field);
    $reject(fn () => $local->reader(12)); $reject(fn () => $local->credentialRevision($other));
}
$record->value = $original; $record->save();
expect($local->configurationAvailable(12), 'The original record reads again');
$claiming = new RegistrarRegistry;
$claiming->register('namesilo', ['api_key'], new class($identity) implements \Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier {
    public function __construct(private string $identity) {}
    public function verify(Environment $environment, #[SensitiveParameter] array $credentials): string { return $this->identity; }
}, $factory);
$reject(fn () => $claiming->verify('namesilo', $empty->id, Environment::Live, ['api_key' => 'placeholder-key-new']));
same($before, count($wire->calls), 'Record and identity checks never contact the registrar');
config(['app.url' => 'https://copied.example.com']);
$before = count($wire->calls);
$reject(fn () => $local->configure(10, 'namesilo', Environment::Live, ['api_key' => 'placeholder-key-three'], $review(10)));
same($before, count($wire->calls), 'Copied site cannot rotate or recover the original live binding');
$reject(fn () => $local->requireCredentialRevision($localBinding, $secondRevision));
config(['app.url' => 'https://live.example.com']);
$credentialSetting = Server::findOrFail(10)->settings()->where('key', 'domains_credentials')->sole();
$credentialSetting->value = '{"api_key":"placeholder-key-tampered"}'; $credentialSetting->save();
expect(!$local->configurationAvailable(10), 'Unreviewed credential changes cannot authenticate the binding');
$reject(fn () => $local->requireCredentialRevision($localBinding, $secondRevision));
foreach (StaffSettingsReview::historyRows(Server::findOrFail(10)) as $entry) {
    expect(!str_contains(json_encode($entry, JSON_THROW_ON_ERROR), 'placeholder-key'), 'Audit contains no key or raw balance response');
}
echo "binding-local-enrollment-test.php passed\n";$nativeSuccessful=true;
