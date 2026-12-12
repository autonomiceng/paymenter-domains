<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment,Support};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\DsFacts;
$now=new DateTimeImmutable('2026-11-04T12:00:00+00:00');
$proof=['source'=>'synthetic_registry','version'=>'rule-1','reviewed_at'=>'2026-11-01T00:00:00+00:00','valid_until'=>'2026-12-01T00:00:00+00:00'];
foreach (['enom','namesilo'] as $registrar) {
    $binding=new AccountBinding($registrar,1,Environment::Test,'synthetic-account');
    $facts=['terms'=>['register'=>[1,2],'renew'=>[1],'transfer'=>[1]],'registryFields'=>[],
        'renewalSafe'=>true,'requiresNameservers'=>false,'autoRenewOnly'=>false,'source'=>'synthetic',
        'observedAt'=>$proof['reviewed_at'],'freshUntil'=>$proof['valid_until']];
    same([1],OfferState::facts(json_encode($facts))->terms['renew'],'Old annual facts survive for '.$registrar);
    $driver=$registrar==='enom'?new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($binding,static fn()=>throw new RuntimeException('No wire')):
        new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Management($binding,static fn()=>throw new RuntimeException('No wire'));
    expect($driver instanceof \Paymenter\Extensions\Servers\Domains\Contracts\ObservationReader,'Management provides the compatible read port');
    $contract=$driver->observationCapabilities();
    same($registrar.'-records-1',$contract['revision'],'Provider names its read contract');
    same('supported',$contract['families']['glue'],'Current glue discovery retained');
    same('supported',$contract['families']['ds'],'Read discovery is independent of DS mutation');
    same(null,$driver->dsMutationPolicy('example.com'),'No new DS mutation policy installed');
    if($registrar==='namesilo'){same([],$driver->dsRegistryFacts($now),'Default DS deployment facts stay empty');same(Support::Unsupported,$driver->capabilities()->get('ds')->support,'NameSilo DS remains Off');}
}
same([],DsFacts::read([], $now),'Default deployment map grants nothing');
$ds=$proof+['suffix'=>'com','input'=>'ds','algorithms'=>[13],'digest_types'=>[2],
    'combinations'=>[['algorithm'=>13,'digest_type'=>2]],'expiry_policy'=>'refuse'];
$map=['format'=>1,'entries'=>['com'=>$ds]];
same(['com'=>$ds],DsFacts::read($map,$now),'Versioned reviewed DS facts can be read without enabling writes');
foreach ([['format'=>9,'entries'=>['com'=>$ds]],['com'=>$ds],['format'=>1,'entries'=>'bad']] as $bad) {
    same([],DsFacts::read($bad,$now),'Unknown/legacy DS map grants nothing');
}
foreach (['input'=>'unknown','algorithms'=>['13'],'combinations'=>[], 'expiry_policy'=>'ignore','suffix'=>'net',
    'valid_until'=>$now->format(DATE_ATOM),'reviewed_at'=>'2027-01-01T00:00:00+00:00'] as $key=>$bad) {
    $copy=$map;$copy['entries']['com'][$key]=$bad;same([],DsFacts::read($copy,$now),'Invalid DS facts close '.$key);
}
echo "Demo C contracts passed.\n";
