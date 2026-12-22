<?php
// One committed native renewal holding seed; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$renewalGroup='seed';
// Refusals need five distinct holdings. Other isolated groups restore the same five.
// The race follows the cap on its live test database, so it needs two distinct holdings.
$isolatedCases=['one','two','three','four','five'];
$raceCases=['race','issuance'];
$renewalCases=[...$isolatedCases,...$raceCases];
require __DIR__.'/enom-renewal-holders.php';
$ids=array_map(static fn($domain)=>$domain->id,$holders);
file_put_contents($receipt.'.renewal-holders',json_encode([
    'isolated'=>array_values(array_intersect_key($ids,array_flip($isolatedCases))),
    'race'=>array_intersect_key($ids,array_flip($raceCases)),
    'at'=>$clock->now()->format(DATE_ATOM),
],JSON_THROW_ON_ERROR));
$nativeSuccessful=true;
echo "Committed native renewal holdings seeded once.\n";
