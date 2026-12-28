<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The one notice of a renewal invoice to pay: every case of what Auto Pay does, its card, a failed payment and the last day.
declare(strict_types=1);
require __DIR__.'/native-app.php';
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, OwnedDomain};
$good=['name'=>'the good card','warning'=>null];$old=['name'=>'the old card','warning'=>'OLD CARD.'];
$first=['retry'=>false,'day'=>'2027-01-02'];$retry=['retry'=>true,'retry_day'=>'2027-01-02'];
// Auto Pay and its card, then the notice before anything failed, in the last week, and once a payment failed.
$cases=[
    'off'=>[null,[],null,'near','failed'],
    'off for this invoice'=>[false,[],null,'near','failed'],
    'paused'=>[false,['auto_pay_paused'=>true],null,'near','failed'],
    'on, with no day'=>[true,['undated'=>true],null,'near','failed'],
    'an older gateway covers it'=>[true,['undated'=>false],null,null,'planned'],
    'first charge ahead'=>[true,['collection'=>$first+['card'=>$good]],null,null,'planned'],
    'first charge, card expired'=>[true,['collection'=>$first+['card'=>$old]],'card','card','card'],
    'first charge, no host words'=>[true,['collection'=>$first],null,null,'planned'],
    'will try again'=>[true,['collection'=>$retry+['card'=>$good]],null,null,'planned'],
    'will try again, card expired'=>[true,['collection'=>$retry+['card'=>$old]],'card','card','card'],
    // A plan the gateway no longer covers promises nothing.
    'a plan without cover'=>[false,['collection'=>$first+['card'=>$old]],null,'near','failed'],
];
foreach($cases as $case=>[$covers,$facts,$calm,$lastWeek,$afterFailure]){foreach([false,true] as $near){foreach([null,'IT FAILED.'] as $failure){
    $d=new OwnedDomain('renew.example','Active','ok','2027-01-20','On',null,['show'=>'/domains/1'],[],[],[],false,autoPayCovers:$covers,
        invoiceLink:array_filter(['name'=>'INV-11','url'=>'/invoices/11','status'=>'pending','action'=>'pay','pay_by'=>'THE LAST MOMENT','failure'=>$failure],static fn($v)=>$v!==null)+['near'=>$near]+$facts,renewNow:['invoice'=>'/invoices/11']);
    $notice=DomainPage::payNotice($d,DomainPage::sheet($d));$text=$notice['text']??'';
    $kind=$failure!==null?$afterFailure:($near?$lastWeek:$calm);
    $where=$case.($near?', last week':'').($failure?', failed':'').': '.json_encode($notice);
    same([$kind===null?null:($kind==='planned'?'prog':'warn'),$kind!==null&&$kind!=='planned'],[$notice['tone']??null,isset($notice['action'])],'The tone, and Pay in every notice the customer must act on. '.$where);
    same($kind==='card',str_contains($text,'OLD CARD.'),'A card that will fail is always named. '.$where);
    same($kind!==null&&$kind!=='planned'&&($failure!==null||$near),str_contains($text,'THE LAST MOMENT'),'The last moment, once it is near or something went wrong. '.$where);
    same($failure!==null&&$kind!=='card',str_contains($text,'IT FAILED.'),'What failed. '.$where);
    same($kind==='planned'&&isset($facts['collection']),str_contains($text,'Jan 2, 2027'),'What Auto Pay does next. '.$where);
}}}
$nativeSuccessful=true;
echo "pay notice: PASS\n";
