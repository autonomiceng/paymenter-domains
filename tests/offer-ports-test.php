<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';

use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Projection, Writer};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferPorts;
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier, Clock};
use Paymenter\Extensions\Servers\Domains\Data\{Environment, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLiveCallSchema, TestReservationPolicy};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{CallConsumer, RegistrarRegistry};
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
TestReservationPolicy::admit(Environment::Test, 'OFFER-FIXTURE', 'GetBalance', CallConsumer::Staff);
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
$lease = $normalMinute->reserve($binding, RequestOrigin::Background, 25);
$normalMinute->release($binding, RequestOrigin::Background, $lease);
$minute = static function () use ($binding): array {
    $row = DB::table('domains_read_budgets')->where('server_id', $binding->serverId)->first();
    return [(int) $row->used, json_decode($row->leases, true)[AccountReadBudget::BACKGROUND]['calls']];
};
for ($i=0; $i<25; ++$i) { TestReservationPolicy::admit(Environment::Test, 'offer-fixture', 'GetBalance', CallConsumer::Staff); }
$attempts = 0;
config(['domains.provider_send_guard' => static function () use (&$attempts): never {
    $attempts++; throw new RuntimeException('Synthetic no-send boundary');
}]);
$writer = new Writer(new Projection(new NativeCatalogue()), $clock,
    static function (): void {}, static fn () => false);
$worker = $ports->worker($writer);
foreach ([RequestOrigin::Background, RequestOrigin::Interactive] as $origin) {
    $worker->sync($binding, $origin); $worker->accountTurn($binding->serverId);
    same([0, 25], $minute(), 'Catalogue '.$origin->value.' cannot reserve beyond our 25-read account minute ceiling');
    same(null, $worker->status($binding)['tried_at'], 'Exhausted catalogue minute defers before any feed attempt');
}
same(0, $attempts, 'Minute admission refuses both origins before reaching the no-send wire guard');
$lease = $normalMinute->reserve($binding, RequestOrigin::Interactive, 1);
$normalMinute->release($binding, RequestOrigin::Interactive, $lease);
same([1, 25], $minute(), 'Ordinary interactive checkout retains its normal allowance above the catalogue ceiling');
config(['domains.provider_send_guard' => null]);
// Price reads stop at their share of all the day's calls; the whole day still stops at our cap.
$reset = static function (int $day, int $older): void {
    config([TestReservationPolicy::PER_DAY => $day, TestReservationPolicy::PER_MINUTE => 100000]);
    DB::table(EnomLiveCallSchema::TABLE)->update(['used'=>$older]);
};
$sends = static function (int $count, bool $catalogue): int {
    for ($sent = 0; $sent < $count; $sent++) {
        try { TestReservationPolicy::admit(Environment::Test, 'offer-fixture', 'GetTLDList', $catalogue ? CallConsumer::Catalogue : CallConsumer::Staff); } catch (EnomSendRefused|ReadDeferred) { return $sent; }
    }
    return $sent;
};
$reset(1000, 400);
same(25, $ports->allowance($binding, RequestOrigin::Interactive), 'Price reads still go after search has used its whole share');
$reset(100, 45);
same(5, $ports->allowance($binding, RequestOrigin::Interactive), 'The allowance stops at what the share has left');
same(5, $sends(6, true), 'Price reads stop at their share');
same([0, 50], [$ports->allowance($binding, RequestOrigin::Interactive), $sends(51, false)], 'Other work still goes after the price share is used, up to our cap');
same(100, TestReservationPolicy::usage('offer-fixture')['day'], 'Refused sends are not counted');
$ends = json_decode(DB::table(EnomLiveCallSchema::TABLE)->latest('day')->value('call_counts'), true);
same([true, $ends['day_until']], [$ends['day_until'] > 0, $ends['catalogue_until']], 'The version before daily shares can still read the counter');
// A login's 24 hours start on the first send.
$at = static function (string $time) use ($clock): void {
    $clock->at = $time;
    Carbon\Carbon::setTestNow($clock->now());
};
$at('2030-01-01T23:57:00Z');
config([TestReservationPolicy::PER_DAY => 10]);
same(10, $sends(11, false), 'Ordinary sends fill the login window');
$at('2030-01-02T00:01:00Z');
same(0, $sends(1, false), 'Midnight cannot reopen a capped TEST login');
$at('2030-01-02T23:57:01Z');
same(5, $sends(6, true), 'The next window opens the whole day and its price share');
DB::table(EnomLiveCallSchema::TABLE)->update(['call_counts'=>null]);
same([0, null], [$sends(1, false), TestReservationPolicy::usage('offer-fixture')['day']], 'A lost expiry cannot reopen a login or look like zero usage');
echo "offer ports: ok\n";
$nativeSuccessful = true;
