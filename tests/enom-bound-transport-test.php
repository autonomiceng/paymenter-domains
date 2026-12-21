<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/enom-test-counter.php';
require __DIR__.'/Support/enom-wire.php';

use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Registrars\Transport;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;

Runtime::register();
expect(!app()->bound(Transport::class), 'The transport is unbound after extension registration');
resetWire();
$fake = new class implements Transport {
    public array $calls = [];

    public function exchange(string $url, #[\SensitiveParameter] ?string $body, array $headers, int $timeoutMs, int $bodyLimit): array
    {
        parse_str($body ?? '', $form);
        $this->calls[] = [$url, $form['Command'] ?? null];
        return ['status' => 200, 'body' => '<interface-response><Command>GETBALANCE</Command><ErrCount>0</ErrCount><Done>true</Done>'
            .'<AvailableBalance>12.34</AvailableBalance></interface-response>'];
    }
};
app()->instance(Transport::class, $fake);
$verifier = new AccountVerifier(Environment::Test);
same('synthetic-uid', $verifier->verify(Environment::Test, ['uid' => 'synthetic-uid', 'token' => 'synthetic-token']),
    'Enom verifies the account with the fake reply');
same([['https://resellertest.enom.com/interface.asp', 'GetBalance']], $fake->calls, 'The bound transport receives one Enom call');
same([], $GLOBALS['enomWire']['forms'], 'The bound transport bypasses cURL dispatch');
$nativeSuccessful = true;
