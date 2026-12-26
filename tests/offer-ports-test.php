<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';

use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Projection, Writer};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\{CredentialFeed, OfferPorts};
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier, Clock};
use Paymenter\Extensions\Servers\Domains\Data\{Environment, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLiveCallSchema, TestReservationPolicy};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCallLimit;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\OfferTransport;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ReadCommand, Transport, Environment as EnomEnvironment};

expect(is_file(dirname(__DIR__).'/Domains/Catalogue/Feed/OfferPorts.php'), 'Production offer ports compose verified credentials and our admitted read allowance');
(new Installation)->install();
$registry = new RegistrarRegistry;
$registry->register('enom', ['uid', 'token'], new class implements AccountVerifier {
    public function verify(Environment $environment, array $credentials): string { return $credentials['uid']; }
}, static fn () => throw new LogicException('No provider reader may be resolved.'));
$bindings = new AccountBindings($registry);
$server = Server::create(['name' => 'Synthetic offer account', 'extension' => 'Domains', 'type' => 'server', 'enabled' => true]);
$binding = $bindings->configure($server->id, 'enom', Environment::Test, ['uid' => 'offer-fixture', 'token' => 'synthetic-first']);
$clock = new class implements Clock {
    public string $at = '2026-11-02T20:00:00Z';
    public function now(): DateTimeImmutable { return new DateTimeImmutable($this->at); }
};
app()->instance(Clock::class, $clock);
$ports = new OfferPorts($bindings, $clock);
config([TestReservationPolicy::PER_DAY => 100, TestReservationPolicy::PER_MINUTE => 60]);
config(['domains.enom_identity.environment'=>null]);
same(0, $ports->allowance($binding, RequestOrigin::Background), 'A site outside Test mode cannot admit automatic offer reads');
try { $ports->feed($binding); throw new LogicException('Feed constructed outside Test mode'); } catch (DomainException) {}
config(['domains.enom_identity.environment'=>'test']);
same(25, $ports->allowance($binding, RequestOrigin::Background), 'Our catalogue allowance also reserves minute headroom');
TestReservationPolicy::admit(Environment::Test, 'OFFER-FIXTURE', 'GetBalance');
same(25, $ports->allowance($binding, RequestOrigin::Interactive), 'Manual sync shares catalogue headroom instead of consuming checkout capacity');
$revision = $ports->revision($binding);
same(5, $ports->feed($binding)->priceReads(), 'The real Enom factory composes the bounded five-read feed without sending');
$wire = new class implements Transport {
    public int $calls = 0;
    public function send(EnomEnvironment $environment, ReadCommand $command, array $parameters, string $uid, string $token, int $timeoutMs): string
    { $this->calls++; return 'synthetic response'; }
};
$transport = new OfferTransport($bindings, $binding, $revision, $wire);
foreach (['domains.enom_identity.environment'=>'live'] as $key=>$disabled) {
    $saved=config($key);config([$key=>$disabled]);
    try { $transport->send(EnomEnvironment::Test, ReadCommand::Tlds, [], 'offer-fixture', 'synthetic-first', 1000); throw new LogicException('Disabled deployment sent'); } catch (DomainException) {}
    same(0,$wire->calls,'Physical offer sends recheck the site mode');config([$key=>$saved]);
}
same('synthetic response', $transport->send(EnomEnvironment::Test, ReadCommand::Tlds, [], 'offer-fixture', 'synthetic-first', 1000), 'A current offer transport reaches only the explicit fake wire');
$bindings->configure($server->id, 'enom', Environment::Test, ['uid' => 'offer-fixture', 'token' => 'synthetic-second']);
expect($revision !== $ports->revision($binding), 'Verified rotation changes the offer credential revision without changing account identity');
try { $bindings->offerCredentials($binding, $revision); throw new LogicException('Old revision accepted'); }
catch (DomainException) {}
try { $transport->send(EnomEnvironment::Test, ReadCommand::Tlds, [], 'offer-fixture', 'synthetic-first', 1000); throw new LogicException('Old transport sent'); }
catch (DomainException) {}
same(1, $wire->calls, 'Same-identity rotation refuses the old transport before another physical read');
$currentGeneration = 4;
$capturedGeneration = $currentGeneration;
$generationGuard = static function () use (&$currentGeneration, $capturedGeneration): void {
    if ($currentGeneration !== $capturedGeneration) { throw new DomainException('Synthetic generation changed.'); }
};
$transport = new OfferTransport($bindings, $binding, $ports->revision($binding), $wire, $generationGuard);
$transport->send(EnomEnvironment::Test, ReadCommand::Tlds, [], 'offer-fixture', 'synthetic-second', 1000);
$currentGeneration++;
$refusedGeneration = false;
try { $transport->send(EnomEnvironment::Test, ReadCommand::Tlds, [], 'offer-fixture', 'synthetic-second', 1000); }
catch (DomainException) { $refusedGeneration = true; }
same(true, $refusedGeneration, 'Generation fence is rechecked for every physical read in a group');
same(2, $wire->calls, 'A changed generation refuses before a second physical wire send');
config([TestReservationPolicy::PER_DAY => 'bad']);
same(0, $ports->allowance($binding, RequestOrigin::Background), 'Unreadable local allowance fails closed');
// The factory's worker must reserve our cumulative minute cap for manual Sync as well as daily work.
config([TestReservationPolicy::PER_DAY => 1000, TestReservationPolicy::PER_MINUTE => 60]);
$normalMinute = new AccountReadBudget($clock);
$lease = $normalMinute->reserve($binding, RequestOrigin::Interactive, 25);
$normalMinute->release($binding, RequestOrigin::Interactive, $lease);
for ($i=0; $i<25; ++$i) { TestReservationPolicy::admit(Environment::Test, 'offer-fixture', 'GetBalance'); }
$attempts = 0;
config(['domains.provider_send_guard' => static function () use (&$attempts): never {
    $attempts++; throw new RuntimeException('Synthetic no-send boundary');
}]);
$writer = new Writer(new Projection(new NativeCatalogue()), $clock,
    static function (): void {}, static fn () => false);
$worker = $ports->worker($writer);
foreach ([RequestOrigin::Background, RequestOrigin::Interactive] as $origin) {
    $worker->sync($binding, $origin); $worker->accountTurn($binding->serverId);
    same(25, (int) DB::table('domains_read_budgets')->where('server_id', $binding->serverId)->value('used'), 'Catalogue '.$origin->value.' cannot reserve beyond our 25-read account minute ceiling');
    same(null, $worker->status($binding)['tried_at'], 'Exhausted catalogue minute defers before any feed attempt');
}
same(0, $attempts, 'Minute admission refuses both origins before reaching the no-send wire guard');
$lease = $normalMinute->reserve($binding, RequestOrigin::Interactive, 1);
$normalMinute->release($binding, RequestOrigin::Interactive, $lease);
same(26, (int) DB::table('domains_read_budgets')->where('server_id', $binding->serverId)->value('used'), 'Ordinary interactive checkout retains its normal allowance above the catalogue ceiling');
config(['domains.provider_send_guard' => null]);
// Our catalogue share counts catalogue sends only; the whole day still stops at our cap.
$reset = static function (int $day, int $older): void {
    config([TestReservationPolicy::PER_DAY => $day, TestReservationPolicy::PER_MINUTE => 100000]);
    DB::table(EnomLiveCallSchema::TABLE)->update(['used'=>$older,'catalogue_used'=>0]);
};
// The real feed's read scope, driven without a provider send.
$scope = (new ReflectionProperty(CredentialFeed::class, 'scope'))->getValue($ports->feed($binding));
$sends = static function (int $count, bool $catalogue) use ($scope): int {
    $admit = static fn () => TestReservationPolicy::admit(Environment::Test, 'offer-fixture', 'GetTLDList');
    for ($sent = 0; $sent < $count; $sent++) {
        try { $catalogue ? $scope($admit) : $admit(); } catch (EnomTestCallLimit) { return $sent; }
    }
    return $sent;
};
$reset(1000, 909);
same(25, $ports->allowance($binding, RequestOrigin::Interactive), 'Catalogue reads still go at 909 of 1000 sends when none are catalogue sends');
same(10, $sends(10, true), 'Catalogue sends go at 909 of 1000 total sends');
same(919, TestReservationPolicy::usage('offer-fixture')['day'], 'Each catalogue send counts once toward the whole day');
same(25, $ports->allowance($binding, RequestOrigin::Interactive), 'Catalogue reads still go at 919 of 1000 sends with 10 catalogue sends');
$reset(100, 50);
same(30, $sends(31, true), 'Catalogue sends stop once they reach our 30% share');
same(0, $ports->allowance($binding, RequestOrigin::Interactive), 'No catalogue allowance once catalogue sends reach our share');
same(20, $sends(25, false), 'Other work still goes after the catalogue share is used, up to our cap');
$reset(100, 95);
same(5, $ports->allowance($binding, RequestOrigin::Interactive), 'Catalogue allowance also stops at the room left under our cap');
same(5, $sends(6, true), 'Catalogue sends stop at our cap even under their share');
same([0, 0], [$sends(1, false), $ports->allowance($binding, RequestOrigin::Interactive)], 'Everything stops at our cap');
same(100, TestReservationPolicy::usage('offer-fixture')['day'], 'Refused sends are not counted');
// A login's 24 hours start on the first send. Its catalogue share starts on the first catalogue send.
$at = static function (string $time) use ($clock): void {
    $clock->at = $time;
    Carbon\Carbon::setTestNow($clock->now());
};
$at('2030-01-01T23:57:00Z');
config([TestReservationPolicy::PER_DAY => 10]);
same(7, $sends(7, false), 'Ordinary sends start the login window');
$at('2030-01-01T23:59:00Z');
same(3, $sends(3, true), 'A later catalogue group fills both windows');
$at('2030-01-02T00:01:00Z');
same(0, $sends(1, false), 'Midnight cannot reopen a capped TEST login');
$at('2030-01-02T23:57:01Z');
same([1, 0], [$sends(1, false), $sends(1, true)], 'Catalogue stays closed when only the login window expires');
$at('2030-01-02T23:59:01Z');
same(3, $sends(4, true), 'The catalogue share reopens only after its own 24 hours');
DB::table(EnomLiveCallSchema::TABLE)->update(['call_counts'=>null]);
same([0, null], [$sends(1, false), TestReservationPolicy::usage('offer-fixture')['day']], 'A lost expiry cannot reopen a login or look like zero usage');
echo "offer ports: ok\n";
$nativeSuccessful = true;
