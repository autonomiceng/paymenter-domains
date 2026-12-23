<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic real-Blade record states.
require_once __DIR__.'/reserved-fixtures.php';
use Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain;
$records=['ds'=>[['key_tag'=>27578,'algorithm'=>13,'digest_type'=>2,'digest'=>str_repeat('A',64)]],
    'glue'=>[['host'=>'ns1.'.placeholderComFixtureName((str_repeat('a',51).'-placeholder').'.com'),'ip'=>'2606:4700:4700::1111']]];
$section=static function(string $kind,?array $rows)use($records):array {
    $s=['label'=>['ds'=>'DNSSEC','glue'=>'Glue records'][$kind],'records'=>$rows,'actions'=>[]];
    $actions=$kind==='ds'?['ds_add','ds_delete']:['glue_add','glue_update','glue_delete'];
    foreach($actions as$a){$s['actions'][$a]='/domains/1/manage/'.$a;}$s['url']=reset($s['actions']);
    return $s;
};
$draw=static function(array $sections,array $errors=[])use($enom):string {
    app('view')->share('errors',(new Illuminate\Support\ViewErrorBag)->put('default',new Illuminate\Support\MessageBag($errors)));
    $d=new OwnedDomain(...[...get_object_vars($enom),'management'=>$sections]);
    return view('domains::show',['domain'=>$d])->render();
};
foreach(['ds','glue']as$kind){
    $group=['ds'=>'ds-records','glue'=>'glue-hosts'][$kind];
    $pages[$group]=$draw([$kind=>$section($kind,$records[$kind])]);
    $pages[$group.'-held']=$draw([$kind=>$section($kind,null)]);
    $fields=$kind==='ds'?['ds.key_tag','ds.digest']:['glue.host','glue.ip'];
    $errorSection=$section($kind,$records[$kind]);
    if($kind==='glue'){$errorSection['retry']=['action'=>'glue_update','values'=>['host'=>$records['glue'][0]['host'],'ip'=>'bad-address']];}
    if($kind==='ds'){$errorSection['retry']=['action'=>'ds_add','values'=>['ds'=>['key_tag'=>'65536','algorithm'=>'13','digest_type'=>'2','digest'=>'bad-digest']]];}
    $pages[$group.'-errors']=$draw([$kind=>$errorSection],(new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerFormValidation($fields))->messages($enom->name,[],'enom'));
}
$pages['ns-contact-errors']=$draw($ns->management,['nameservers'=>'Check the nameservers.','contact.first_name'=>'Check this contact detail.','contact.state_province'=>'Check this contact detail.','contact.phone'=>'Check this contact detail.']);
$pages['unsupported']=$draw($ns->management);
$pages['shared-regression']=$draw($enom->management);
app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
// Reveal native details for the standalone review fixtures, preserving all actual form markup.
foreach(['ds-records','glue-hosts']as$name){$pages[$name]=str_replace('<details class="domains-more"','<details open class="domains-more"',$pages[$name]);}
