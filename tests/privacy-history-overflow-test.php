<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic native nameserver page evidence.
declare(strict_types=1);
require __DIR__.'/Support/nameserver-pages.php';
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
$afterLockChecks=$clock->now()->modify('+61 seconds');
[$requested,$driver]=$holding('requested-page-placeholder.com',NameserverEvidence::requested(['ns1.example.net','ns2.example.net'],'registration_request',$clock->now()));
$clock->instant=$afterLockChecks;
Auth::setUser($viewer);
$pages($requested,null,'Requested registration evidence stays unconfirmed');
$summary=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($user,(int)$requested->id,$clock->now()->getTimestamp());
same('requested',$summary->nameservers['state'],'Requested registration evidence keeps its summary label');
same('refreshed',$observer->run($requested->id),'Privacy fixture has its own current snapshot');
$state->privacy=true; $state->enabled=false;
foreach (['privacy_enable'=>true,'privacy_disable'=>false] as $action=>$enabled) {
    Cache::flush(); $toggle=$submit($requested,$driver,$action);
    same('succeeded',$management->run($toggle->id,$driver)->state,'Enom privacy toggle has confirmed readback');
    same($enabled,$owners->present($requested->fresh())->management['privacy']['state'],'Customer reads confirmed Enom privacy');
    same($enabled?'On':null,DomainDecisions::for($requested->fresh())['WHOIS privacy']['value']??null,'Staff sees Enom privacy only while it is on');
}
Cache::flush();$toggle=$submit($requested,$driver,'privacy_enable');
same('succeeded',$management->run($toggle->id,$driver)->state,'Privacy overflow retains the latest real enable readback');
$privacyOverflow=$requested->fresh()->observation;
$history($requested,$driver,'Privacy history uses unsent retired operations');
foreach (['matched'=>null,'name'=>'other.example.com','generation'=>2,'account_fingerprint'=>str_repeat('f',64),'legacy'=>null] as $field=>$value) {
    $saved=$privacyOverflow;
    if ($field==='legacy') { unset($saved['sections']['privacy']['name'],$saved['sections']['privacy']['generation'],$saved['sections']['privacy']['account_fingerprint']); }
    elseif ($field!=='matched') { $saved['sections']['privacy'][$field]=$value; }
    $requested->fresh()->update(['observation'=>$saved]);
    for ($cycle=0;$cycle<2;$cycle++) {
        $overflowFlag($requested,'privacy','privacy',$cycle===0 && $field==='matched','Overflow privacy '.$field.' cycle '.$cycle);
        $clock->instant=$clock->now()->modify('+61 seconds');
        same('refreshed',$observer->run($requested->id),'Repeated overflow privacy sync '.$field);
        $overflowFlag($requested,'privacy','privacy',false,'A newer registrar read supersedes the toggle after a sync '.$field.' cycle '.$cycle);
    }
}
// The registrar changes the setting outside the panel and refuses our request to turn it back on.
Cache::flush();$state->fault='';$state->enabled=false;
same('succeeded',$management->run($submit($requested,$driver,'privacy_enable')->id,$driver)->state,'A later local change takes effect');
$overflowFlag($requested,'privacy','privacy',true,'A local change supersedes an older sync');
Cache::flush();$state->enabled=false;$state->fault='refused';
$op=$management->run($submit($requested,$driver,'privacy_enable')->id,$driver);
same('rejected',$op->state,'The registrar refuses to restore protection');
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection::save($requested->fresh(),null,\Paymenter\Extensions\Servers\Domains\Data\TransferStatus::Unknown,$clock->now());
$overflowFlag($requested,'privacy','privacy',false,'A sync without privacy keeps the refusal readback');
$nativeSuccessful=true;echo "Privacy history overflow passed\n";
