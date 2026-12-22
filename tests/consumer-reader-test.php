<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/ConsumerFixtures.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
require_once __DIR__.'/Support/reserved-fixtures.php';

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\RegistrarBalances;
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Capabilities, Disposition, DriverResult, Environment, Evidence, ResultReason, SendState};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{Environment as WireEnvironment, ReadCommand, Transport};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Driver, ReadAdapter};
use Paymenter\Extensions\Servers\Domains\Tests\{ConsumerFixtures as Fixtures, FakeRegistrar};

$credentials = ['uid'=>'demo-enom', 'token'=>'fixture-only'];
$verifier = new class($credentials) implements AccountVerifier {
    public function __construct(private array $expected) {}
    public function verify(Environment $environment, array $credentials): string
    {
        if ($environment !== Environment::Test || $credentials !== $this->expected) { throw new DomainException('Synthetic only.'); }
        return $credentials['uid'];
    }
};
$name = placeholderComFixtureName('demo-placeholder.com');
$wire = new class($name) implements Transport {
    public int $calls = 0;
    public function __construct(private string $name) {}
    public function send(WireEnvironment $environment, ReadCommand $command, array $parameters, string $uid, string $token, int $timeoutMs): string
    {
        same(ReadCommand::Check, $command, 'Probe only checks registration availability');
        $this->calls++;
        // Only the synthetic name matches this reply.
        return '<interface-response><Command>Check</Command><ErrCount>0</ErrCount><Done>true</Done><Domains><Domain><Name>'
            .$this->name.'</Name><RRPCode>210</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP></Domain></Domains></interface-response>';
    }
};
Fixtures::registerRegistrar('enom', ['uid','token'], $verifier, static function (AccountBinding $binding, array $input) use ($wire, $verifier) {
    $uid = $verifier->verify($binding->environment, $input);
    return new Driver(new ReadAdapter($binding, $uid, $input['token'], $wire), ['com']);
});
Runtime::register();
(new Installation)->install();
$server = Server::withoutEvents(fn()=>Server::create(['name'=>'Demo', 'extension'=>'Domains', 'type'=>'server', 'enabled'=>true]));
Fixtures::seedAccount($server->id, 'enom', $credentials);
$before = Fixtures::accountStateDigest($server->id);
$other = ['uid'=>'another', 'token'=>'another'];
try { Fixtures::seedAccount($server->id, 'verified_test_enom', $other); throw new LogicException('Accepted unrelated credentials'); }
catch (RuntimeException) {}
same($before, Fixtures::accountStateDigest($server->id), 'Failed verification leaves stored account and settings intact');
foreach ([[$credentials, true], [$other, false], [$other, true]] as [$input, $different]) {
    try { Fixtures::demoReaderProbe($server->id, $name, $input, $different); throw new LogicException('Unexpected reader'); }
    catch (RuntimeException $error) { expect(!str_contains($error->getMessage(), 'another'), 'No credentials in refusal'); }
}
same(0, $wire->calls, 'Refusals precede the availability check');
foreach ([null, $credentials] as $input) {
    same(['matched'=>true, 'available'=>true], Fixtures::demoReaderProbe($server->id, $name, $input), 'Exact TEST reader');
    same(['matched'=>true, 'available'=>null], Fixtures::demoReaderProbe($server->id, 'example.com', $input), 'No invented availability');
}
same(4, $wire->calls, 'Each accepted probe uses the registered reader once');
// The second synthetic reader is installed after runtime registration, as on an extension-first boot.
Fixtures::registerRegistrar('namesilo', ['api_key'], new class implements AccountVerifier {
    public function verify(Environment $environment, array $credentials): string
    {
        if ($environment !== Environment::Test || $credentials !== ['api_key'=>'demo-namesilo']) { throw new DomainException; }
        return 'demo-namesilo';
    }
}, static fn(AccountBinding $binding)=>new FakeRegistrar($binding, new Capabilities($binding, []),
    new DriverResult($binding, Disposition::Unknown, SendState::PossiblySent, ResultReason::Unverified, new Evidence)));
$clock = app(Clock::class);
$silo = Server::withoutEvents(fn()=>Server::create(['name'=>'Demo NameSilo', 'type'=>'server', 'extension'=>'Domains', 'enabled'=>true]));
Fixtures::seedAccount($silo->id, 'namesilo', ['api_key'=>'demo-namesilo']);
same(['matched'=>true, 'available'=>null], Fixtures::demoReaderProbe($silo->id, 'example.com'), 'Reader installed after runtime registration');
$reads = count(FakeRegistrar::$readClaims);
foreach ([[$server, 'enom', '$42.17', 'https://cp.enom.com/', 'https://cp.enom.com/'],
    [$silo, 'namesilo', '$7.25', 'https://ote.namesilo.com/cart/add-funds', 'https://www.namesilo.com/cart/add-funds']] as [$server, $key, $amount, $testUrl, $liveUrl]) {
    $savedAccount = Account::where('server_id', $server->id)->sole();
    same(['test', 'demo-'.$key, $amount, $testUrl, $liveUrl], [$savedAccount->environment, $savedAccount->stable_identity,
        RegistrarBalances::facts($savedAccount, $clock->now())['balance'], RegistrarBalances::fundsUrl($key, 'test'),
        RegistrarBalances::fundsUrl($key, 'live')], 'Demo balance and funding destinations survive an account reload');
}
same($reads, count(FakeRegistrar::$readClaims), 'Balance facts require no additional reader calls');
same(4, $wire->calls, 'Enom balance stays local too');
echo "Consumer reader probes passed.\n";
$nativeSuccessful = true;
