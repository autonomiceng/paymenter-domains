<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Offline native management boundary.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/owner-management.php';

// The default nameservers above now answer. Both the form and stored readback use the actual host records.
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress;
use Illuminate\Support\Facades\Cache;
$readZone=static function()use($d,$state,$driver,$clock){
    ObservationRecords::save($d->fresh(),['dns'=>['state'=>'complete','records'=>$state->dns],'srv'=>['state'=>'complete','records'=>[]]],$clock->now(),$driver->observationCapabilities());
};
$forward=static fn()=>$owners->present($d->fresh())->management['forwarding']??null;
$other=['name'=>'mail','type'=>'TXT','address'=>'keep','mx_pref'=>10];
$state->dns=[$other];$readZone();same(null,$forward(),'An existing record rules out setup');
$state->dns=[['type'=>'URL','name'=>'www','address'=>'https://example.org','mx_pref'=>10]];$readZone();
same([null,[]],[$forward()['state'],$forward()['actions']],'An individual redirect stays in the DNS list');
$state->dns=[];$readZone();same(false,$forward()['state'],'Empty domain can start forwarding');
foreach (['ftp://example.org','https:///path','https://example.org/'.str_repeat('a',2048)] as $invalid) {
    commerceReject(fn()=>$driver->validate('forwarding',['before'=>false,'target'=>$invalid],$d->domain));
}
$first='https://example.org';$next='http://example.org/shop?q=1';
// A refused address comes back in the form it was typed in, and nothing else does.
$session->forget(['_old_input','domains_failed_form']);$typed='ftp://typed.example.org';
$controller->manage($r=$post('forwarding',['digest'=>$forward()['digest'],'target'=>$typed,'password'=>'PRIVATE']),$d->id,'forwarding');
same(['target'=>$typed],$session->get('_old_input'),'Only the address is kept');
$field=static fn()=>storefrontDom((new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($r,$d->id)->render())->query('//input[@name="target"]')->item(0)?->getAttribute('value');
same($typed,$field(),'The form keeps the address');
$session->put('domains_failed_form','another form');same('',$field(),'Another form\'s address stays out');$session->forget(['_old_input','domains_failed_form']);
// A nameserver form opened while forwarding was off, sent once the forward is queued.
$open=$post('nameservers',['nameservers'=>"ns1.example.net\nns2.example.net"]);
foreach ([[$first,'','succeeded'],[false,'refused','rejected'],[$next,'','succeeded'],[false,'','succeeded'],[$first,'SetHosts','uncertain']] as [$target,$fault,$expected]) {
    Cache::flush();$state->calls=[];$state->fault=$fault;$row=$forward();
    $input=['digest'=>$row['digest']]+($target?['target'=>$target]:['stop'=>'1']);
    $controller->manage($post('forwarding',$input),$d->id,'forwarding');
    $op=$d->operations()->where('action','forwarding')->latest('id')->firstOrFail();
    $queued=$owners->present($d->fresh())->management;
    same([[],[]],[$queued['dns']['actions'],$queued['nameservers']['actions']],'A queued forward withholds competing editors');
    // A failed read, of the records or of everything, leaves the running change on the page without its form.
    $kept=$d->fresh()->observation;
    foreach (['records'=>static fn()=>ObservationRecords::failPrimary($d->fresh(),$clock->now()),'all'=>static fn()=>$d->fresh()->update(['observation'=>null])] as $lost=>$lose) {
        $lose();$left=$forward();same([null,true,[],$op->id],[$left['state'],$left['unread'],$left['actions'],$left['progress']['id']],'The running change stays: '.$lost);
        $d->fresh()->update(['observation'=>$kept]);
    }
    if ($open) {
        $had=$d->operations()->where('action','nameservers')->count();
        $controller->manage($open,$d->id,'nameservers');$open=null;
        same($had,$d->operations()->where('action','nameservers')->count(),'A queued forward refuses a nameserver form opened before it');
    }
    same($expected,$management->run($op->id,$driver)->state,'Forwarding outcome');
    $management->run($op->id,$driver);
    same(1,count(array_filter($state->calls,fn($call)=>$call[0]==='SetHosts')),'A forward uses one host save');
    $progress=ManagementProgress::for($d->fresh())['forwarding'];
    same([$expected==='rejected',$expected==='uncertain'],[$progress['refused'],$progress['unknown']],'The row separates refusal and uncertainty');
    $saved=OwnerRecords::forDomain($d->fresh())['dns'];
    same($fault?$row['state']:$target,OwnerRecords::pair($saved),'Both sources agree after readback');
    if ($expected==='succeeded' && $target===$first) {
        $state->dns[]=$other;$readZone();
        same($first,$forward()['state'],'An unrelated record leaves the existing forward visible');
    }
    if (!$target && !$fault) {
        same([$other],$state->dns,'Stop keeps other records');
        $stopped=$forward();
        same([false,[]],[$stopped['state']??null,$stopped['actions']??null],'Stop stays visible without setup when another record remains');
        $state->dns=[];$readZone();
    }
}
