<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic native composition; no network.
declare(strict_types=1);
require __DIR__.'/management.php';
// Registrar record editors require observed registrar delegation; DNS inventory can still be unknown.
$recordHolding=$holding;
$holding=static function(string $name,?\Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence $nameservers=null)use($recordHolding,$state,$clock){
    $nameservers??=\Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence::observed(['dns1.name-services.com','dns2.name-services.com'],'enom_getdns',$clock->now());
    $state->ns=$nameservers->nameservers;
    return $recordHolding($name,$nameservers);
};
require __DIR__.'/owner-pages.php';
require_once __DIR__.'/dns-page-forms.php';
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnerActionController,OwnedDomainController};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\OwnerSetup;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
// The last read shows these nameservers answering for the domain.
$answers=static function(array $hosts)use(&$d,$clock):void{$d=$d->fresh();$d->observation=\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection::recordNameservers($d,\Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence::observed($hosts,'enom_getdns',$clock->now()));$d->save();};
$ports=new OwnerPorts(function($b)use(&$driver){return $driver;});
$owners=new OwnedDomains($clock,$ports,$management);
$controller=new OwnerActionController($owners,new OwnerSetup($clock,$ports),new TransferInputs($clock,new Refunds($clock)),$management,$ports);
$session=app('request')->session();$session->put('_token','records-csrf');
$post=static function(string $action,array $data=[],bool $json=false)use(&$d,$user,$session):Request {
    $url='/domains/'.$d->id.'/manage/'.$action;$data=['confirmed'=>'1',...$data];
    $keyRequest=Request::create($url,'POST');$keyRequest->setLaravelSession($session);
    $data['_request_key']=FormKeys::issue($keyRequest,'owner:'.$d->id.':'.$action);
    $raw=$json?json_encode($data,JSON_THROW_ON_ERROR):http_build_query($data,'','&',PHP_QUERY_RFC1738);
    $r=Request::create($url,'POST',$json?[]:$data,[],[],['CONTENT_TYPE'=>$json?'application/json':'application/x-www-form-urlencoded'],$raw);
    $r->setUserResolver(fn()=>$user);$r->setLaravelSession($session);
    return $r;
};
[$dns,$dnsOpen,$dnsSend,$dnsKey]=dnsPageForms($owners,$management,$ports,$session,$user,static function()use(&$d){return $d;});
$page=static function()use(&$d,$owners,$post):string { return (new OwnedDomainController($owners))->show($post('glue_add'),$d->id)->render(); };
$ds=['key_tag'=>'27578','algorithm'=>'13','digest_type'=>'2','digest'=>str_repeat('A',64)];
