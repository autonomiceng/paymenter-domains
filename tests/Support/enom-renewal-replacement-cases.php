<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
$renewalGroup='replacement';
$renewalCases=['replacement'];
require __DIR__.'/enom-renewal-holders.php';
fixtureRules($server, ['early_renewal'=>true]);
require __DIR__.'/enom-renewal-execution-fixture.php';
require __DIR__.'/enom-renewal-replacement.php';

$nativeSuccessful=true;
echo "Installed renewal replacement passed.\n";
