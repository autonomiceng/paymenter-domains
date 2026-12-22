<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/storefront.php';
require dirname(__DIR__).'/Domains/routes/web.php';
require dirname(__DIR__).'/Domains/routes/owned.php';
storefrontViews();
$domain=new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(name:'example.com',status:'Active',tone:'ok',expiry:'2027-11-20',renewal:'On',renewalPrice:'$14.00',actions:['show'=>'/domains/1'],progress:[],setup:[],transfer:[],management:[],testEnvironment:false,renewNow:['url'=>'/domains/1/renew','terms'=>[1]]);
foreach([true,false] as $renewOpen){
    request()->query->set('edit',$renewOpen?'renew':'');
    $html=view('domains::management.owner-renew',['domain'=>$domain,'renewOpen'=>$renewOpen,'summary'=>null,'support'=>null,'keys'=>['renew'=>str_repeat('a',64)],'renewalChoices'=>[]])->render();
    $dom=storefrontDom($html);
    if($renewOpen){
        same(1,$dom->query('//dialog[@open]//a[@href="/domains/1" and normalize-space(.)="Cancel" and not(ancestor::noscript)]')->length,'Server-opened renewal has a usable Cancel link when inline scripts are blocked');
    }else{
        same(1,$dom->query('//dialog//button[@data-dialog-close and normalize-space(.)="Cancel"]')->length,'Script-opened renewal retains its close button');
    }
}
// A cancelled domain leads to Keep service where the host panel offers it, else to support.
$ending=new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($domain),'renewal'=>'Off','renewalOff'=>'cancellation','renewNow'=>[],'actions'=>['show'=>'/domains/1','keep'=>'/services/1']]);
$link=static fn()=>array_map(fn($a)=>[trim($a->textContent),$a->getAttribute('href')],iterator_to_array(storefrontDom(view('domains::management.owner-renew',['domain'=>$ending,'summary'=>null,'support'=>'/support','keys'=>[]])->render())->query('//dt[starts-with(normalize-space(.),"Auto-renew")]/following-sibling::dd[1]//a')));
same([['Contact support','/support']],$link(),'Without the panel action the row leads to support');
mkdir($panel=storage_path('framework/testing/panel-views/services'),0775,true);file_put_contents($panel.'/cancellation-actions.blade.php','');
app('view')->addLocation(dirname($panel));app('view')->getFinder()->flush();
same([['Keep service','/services/1']],$link(),'With the panel action the row leads to Keep service');
// With Auto-renew off no later renewal is promised.
foreach(['On'=>1,'Off'=>0] as $renewal=>$rows){
    $next=new Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($domain),'renewal'=>$renewal]);
    $html=view('domains::management.owner-renew',['domain'=>$next,'summary'=>null,'support'=>null,'keys'=>['renew'=>str_repeat('a',64)],'renewalChoices'=>['next_annual'=>'14.00']])->render();
    same($rows,storefrontDom($html)->query('//dialog//dt[normalize-space(.)="Next annual renewal"]')->length,'The dialog names the next annual renewal only while Auto-renew is '.$renewal);
}
$nativeSuccessful=true;echo "Renewal dialog cancellation passed.\n";
