<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Test support only.
declare(strict_types=1);
require_once __DIR__.'/raw-input.php';
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDnsController;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
/** The DNS records page: open it, and send its form the way a browser does, with what it carries now unless $data says otherwise. */
function dnsPageForms($owners,$management,$ports,$session,$user,Closure $domain): array
{
    $dns=new OwnedDnsController($owners,$management,$ports);
    $open=static function(array $query=[])use($domain,$dns,$user,$session) {
        $r=Request::create('/domains/'.$domain()->id.'/dns','GET',$query);$r->setUserResolver(fn()=>$user);$r->setLaravelSession($session);return $dns->show($r,$domain()->id);
    };
    $send=static function(array $data,?\App\Models\User $as=null)use($domain,$dns,$open,$user,$session) {
        $id=$domain()->id;$keys=Request::create('/domains/'.$id.'/dns','POST');$keys->setLaravelSession($session);
        $data+=['_request_key'=>FormKeys::issue($keys,'owner:'.$id.':dns'),'shown'=>$data['record']['type']??''];$data['digest']??=$open()->getOriginalContent()->getData()['page']->digest;
        $r=Request::create('/domains/'.$id.'/dns','POST',$data,[],[],['CONTENT_TYPE'=>'application/x-www-form-urlencoded'],http_build_query($data,'','&',PHP_QUERY_RFC1738));
        nativeNormalizeInput($r);$r->setUserResolver(fn()=>$as??$user);$r->setLaravelSession($session);return $dns->save($r,$id);
    };
    $key=static fn(string $type,?string $value=null)=>collect($open()->getOriginalContent()->getData()['page']->list)->first(fn($item)=>$item['row']['type']===$type&&($value===null||$item['row']['value']===$value))['key'];
    return [$dns,$open,$send,$key];
}
