<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
[$d,$driver]=$holding(placeholderComFixtureName('manage-dispatch-day-placeholder.com')); $state->privacy=false;
$check=static function(string $action,array $input,array $prepared) use ($driver): void {
    commerceReject(fn()=>$driver->requireFrozen($action,$input,$prepared));
};
$check('lock',['locked'=>false],['locked'=>false,'old_ip'=>'192.0.2.1']);
$terms=['base'=>'2027-10-18','expected'=>'2028-10-18'];
$check('privacy_renew',['privacy_terms'=>$terms],['privacy_terms'=>['base'=>'2027-10-19','expected'=>'2028-10-18']]);
$check('privacy_renew',['privacy_terms'=>$terms],['privacy_terms'=>['base'=>'2027-10-18','expected'=>'2028-10-19']]);
$nativeSuccessful=true; echo "Management preparation obligation boundaries passed\n";
