<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real Blade distinguishes a paid registration from an active domain with no changes.
require __DIR__.'/native-app.php'; require __DIR__.'/Support/storefront.php';
use Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain;
storefrontViews();
$domain=new OwnedDomain('example.com','Pending registration','info',null,'',null,['show'=>'/domains/1'],[],[],[],[],false,order:['state'=>'paid','kind'=>'registration']);
// The state History gives while it has no steps; null when it says nothing.
$says=static fn(OwnedDomain $of,array $more=[]):?string=>domainPage(view('domains::partials.activity',['domain'=>$of]+$more)->render())['history'][0]['state']??null;
same('in_progress',$says($domain),'Pending registration History explains the work in progress');
$transfer=new OwnedDomain(...[...get_object_vars($domain),'status'=>'Pending transfer','order'=>['state'=>'paid','kind'=>'transfer']]);
same('in_progress',$says($transfer),'Paid transfer History explains the work in progress');
foreach(['Pending registration'=>'under_review','Under review'=>null] as $status=>$said){
    $review=new OwnedDomain(...[...get_object_vars($domain),'status'=>$status,'order'=>['state'=>'paid','kind'=>'registration','progress'=>'held']]);
    same($said,$says($review),'Held work reads under review once on the page: '.$status);
    same('',trim(view('domains::partials.activity',['domain'=>$review,'notice'=>['text'=>'This registration is under review.']])->render()),'The page notice already says it: '.$status);
}
$active=new OwnedDomain(...[...get_object_vars($domain),'status'=>'Active','order'=>[]]);
same('',trim(view('domains::partials.activity',['domain'=>$active])->render()),'History shows only with entries');
$nativeSuccessful=true;echo "Registration history passed.\n";
