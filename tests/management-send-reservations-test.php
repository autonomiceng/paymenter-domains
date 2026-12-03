<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native bounded management transport with local cURL fakes.
// Offline production transport with namespace-local cURL fakes; no sockets.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/enom-wire.php';
require __DIR__.'/Support/WireLimit.php';
require_once __DIR__.'/Support/fixture-cases.php';
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, $error::class.': '.$error->getMessage()."\n".$error->getTraceAsString()."\n"); exit(1);
});
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Services\{EnomTestManagement, EnomTestSendLimitSchema, Rdap, RenewalAcceptance, Runtime, TransferPrecheck, WriteAcceptance, WriteFeatures};

app()->instance(Clock::class, $clock);
EnomTestSendLimitSchema::install();
$sends = static fn (): int => DB::table(EnomTestSendLimitSchema::SENDS)->count();
$nativePolicy = ['domains.enom_identity.environment' => 'test', 'domains.enom_catalogue.enabled' => true,
    'domains.enom_writes.management' => true, 'domains.enom_test_sends_per_day' => 1000, 'domains.enom_test_sends_per_minute' => 100000];
$previousPolicy = array_map(static fn ($key) => config($key), array_combine(array_keys($nativePolicy), array_keys($nativePolicy)));
// One case per provider operation, each on its own holding: the lock mutation and the nameserver mutation.
$reservation = static function (string $action, array $payload) use ($holding, $nativePolicy, $previousPolicy, $product, $bindings, $clock, $exchange, $state, $user, $sends): void {
    [$d, $original] = $holding(placeholderComFixtureName('bound-native-'.$action.'-placeholder.com'));
    config($nativePolicy);
    $binding = $original->capabilities()->binding;
    $setting = $product->server->settings()->firstOrNew(['key' => EnomTestManagement::KEY]);
    $setting->encrypted = true; $setting->type = 'string';
    $setting->value = json_encode(['fingerprint' => $binding->fingerprint, ...EnomTestManagement::protocol()]);
    $setting->save();
    app()->instance(Runtime::class, new Runtime);
    app()->instance(ReadLimiter::class, new WireLimit(1000));
    $factory = RuntimeFactory::make($binding, $bindings, $clock, new WriteFeatures(management: true),
        new WriteAcceptance($binding,catalogue: $GLOBALS['caps']??null), new RenewalAcceptance($binding), new TransferPrecheck(new Rdap(static fn () => null)),
        static fn () => ['uid' => 'account-enom', 'token' => 'synthetic-offline-token'],
        managementAccepted: true, testManagement: true);
    ['management' => $engine, 'management_protocol' => $driver] = $factory();
    Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire([
        'reply' => static function (array $form) use ($exchange): string {
            $command = $form['Command'];
            unset($form['Command'], $form['UID'], $form['PW'], $form['ResponseType']);
            return $exchange('https://resellertest.enom.com/interface.asp', $command, $form, 25000);
        },
    ]);
    $state->apply = false;
    $op = $engine->request($user, $d->id, $action, $payload, hash('sha256', 'native-bound-'.$action), $driver);
    $baseline = $sends();
    for ($i = 1; $i <= 5; $i++) {
        $state->during = static function () use ($op): void { Cache::put('domains-write-slot:'.$op->account_fingerprint, true, 25); };
        same('queued', $engine->run($op->id, $driver)->state, 'Native mutation reservation survives a pre-seal deferral');
        same($baseline + $i, $sends(), 'Deferred preparation counts only its read; the unsent mutation counts nothing');
        same($i, count($GLOBALS['enomWire']['forms']), 'Only the preparation read reaches fake cURL');
        Cache::flush();
    }
    same('uncertain', $engine->run($op->id, $driver)->state, 'Sixth native preparation seals once');
    for ($i = 1; $i < 20; $i++) { $engine->reconcile($op->id, $driver); }
    same(47, count($GLOBALS['enomWire']['forms']), 'Physical lifetime maximum for '.$action);
    same($baseline + 47, $sends(), 'Every physical send counted once for '.$action);
    same(1, count(array_filter($GLOBALS['enomWire']['forms'], static fn ($form) => in_array($form['Command'], ['SetRegLock', 'ModifyNS'], true))), 'Exactly one physical mutation');
    $engine->reconcile($op->id, $driver); $engine->run($op->id, $driver);
    same(47, count($GLOBALS['enomWire']['forms']), 'At the lifetime limit, no more physical sends');
    same($baseline + 47, $sends(), 'At the lifetime limit, nothing more is counted');
    // Nothing can run: the engine says why, so no page has to guess.
    $refused = null; same([], $engine->available($user, $d->fresh(), $driver, [$action], $refused), 'An unresolved request blocks edits');
    same((int) $op->id, $refused, 'The refusal names the request that blocks');
    $setting->value = json_encode(null); $setting->save();
    $refused = null; same([], $engine->available($user, $d->fresh(), $driver, [$action], $refused), 'The Off switch blocks edits');
    same(Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement::SWITCH_OFF, $refused, 'The refusal names the switch, not the request');
    app()->offsetUnset(Runtime::class);
    config($previousPolicy);
};
// Pin each case to the prepared read and Carbon clocks explicitly, whatever a reset restores.
$pinned = [$clock->now(), Carbon\Carbon::getTestNow(), Carbon\CarbonImmutable::getTestNow()];
$pin = static function () use ($clock, $pinned): void { [$clock->instant, $native, $immutable] = $pinned; Carbon\Carbon::setTestNow($native); Carbon\CarbonImmutable::setTestNow($immutable); };
nativeFixtureCases([
    'lock' => static function () use ($pin, $reservation): void { $pin(); $reservation('lock', ['locked' => false]); },
    'nameservers' => static function () use ($pin, $reservation): void { $pin(); $reservation('nameservers', ['nameservers' => ['ns3.example.com', 'ns4.example.com']]); },
], compact('clock', 'state', 'product', 'user', 'bindings', 'management', 'guard'));
$nativeSuccessful = true;
echo "Management native lifetime bound: each action uses at most 47 physical sends, each counted once; at-limit refusal passed.\n";
