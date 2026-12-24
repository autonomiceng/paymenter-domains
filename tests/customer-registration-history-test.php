<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real Blade draws the History of a domain and of an order as one list, newest first.
require __DIR__.'/native-app.php'; require __DIR__.'/Support/storefront.php';
use Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain;
storefrontViews();
$order=['event'=>'ordered','label'=>'Order received','tone'=>'ok','date'=>'2026-10-20T09:00:00+00:00','invoice'=>null];
$domain=new OwnedDomain('example.com','Pending registration','info',null,'',null,['show'=>'/domains/1'],[],[],[],[],false,order:['state'=>'paid','kind'=>'registration'],events:[$order]);
$says=static fn(OwnedDomain $of):array=>array_map(static fn($step)=>[$step['state'],$step['links']],domainPage(view('domains::partials.activity',['domain'=>$of])->render())['history']??[]);
same([['ordered',[]]],$says($domain),'An order under way has its first event');
$renewed=['event'=>'renewed','label'=>'Domain renewed','tone'=>'ok','date'=>'2026-10-22T09:00:00+00:00','invoice'=>['INV-9','/invoices/9']];
$active=new OwnedDomain(...[...get_object_vars($domain),'status'=>'Active','order'=>[],'events'=>[$order,$renewed],'progress'=>[['label'=>'Nameservers','state'=>'Completed','date'=>'2026-10-21T09:00:00+00:00']],
    'history'=>[['number'=>'INV-9','status'=>'Paid','url'=>'/invoices/9','date'=>'2026-10-22'],['number'=>'INV-1','status'=>'Paid','url'=>'/invoices/1','date'=>'2025-10-22']]]);
same([['renewed',['/invoices/9']],['completed',[]],['ordered',[]],['paid',['/invoices/1']]],$says($active),'Events, changes and older invoices in one order, each invoice once');
$nativeSuccessful=true;echo "Registration history passed.\n";
