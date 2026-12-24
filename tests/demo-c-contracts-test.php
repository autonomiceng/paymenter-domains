<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
foreach (['enom','namesilo'] as $registrar) {
    $binding=new AccountBinding($registrar,1,Environment::Test,'synthetic-account');
    $facts=['terms'=>['register'=>[1,2],'renew'=>[1],'transfer'=>[1]],'registryFields'=>[],
        'renewalSafe'=>true,'requiresNameservers'=>false,'autoRenewOnly'=>false,'source'=>'synthetic',
        'observedAt'=>'2026-11-01T00:00:00+00:00','freshUntil'=>'2026-12-01T00:00:00+00:00'];
    same([1],OfferState::facts(json_encode($facts))->terms['renew'],'Old annual facts survive for '.$registrar);
    $driver=$registrar==='enom'?new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($binding,static fn()=>throw new RuntimeException('No wire')):
        new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Management($binding,static fn()=>throw new RuntimeException('No wire'));
    expect($driver instanceof \Paymenter\Extensions\Servers\Domains\Contracts\ObservationReader,'Management provides the compatible read port');
    $contract=$driver->observationCapabilities();
    same($registrar.'-records-1',$contract['revision'],'Provider names its read contract');
    same('supported',$contract['families']['glue'],'Current glue discovery retained');
    same('supported',$contract['families']['ds'],'Read discovery is independent of DS mutation');
}
echo "Demo C contracts passed.\n";
