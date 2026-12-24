<?php
// Funded locally enrolled registration; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-registration-fixture.php';
require_once __DIR__.'/Support/namesilo-local-acquisition.php';
$guard=(object)['preflightDelay'=>0];
$paidCount=0;
$original=$exchange;
$exchange=static function($origin,$command,$params,$timeout)use($guard,$original,&$paidCount,$clock):string {
    if($command==='contactAdd'&&($guard->preflightDelay??0)>0){$clock->instant=$clock->now()->modify('+'.$guard->preflightDelay.' seconds');$guard->preflightDelay=0;}
    if(in_array($command,['registerDomain','renewDomain','transferDomain'],true)){$paidCount++;}
    return $original($origin,$command,$params,$timeout);
};
$make=static function(string $case)use($nsNew,$makeEngine,$binding,$exchange,$registration):array {
    $op=$nsNew(placeholderComFixtureName('local-guard-'.$case.'-placeholder.com'));
    $op->update(['payload'=>['nameservers'=>['ns1.provider.example','ns2.provider.example']]+$op->payload+['privacy'=>false]]);
    $registration->query=\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims::query($op,$op->domain);$makeEngine($binding,$exchange);
    return [$op,$GLOBALS['engine']];
};
assertLocalNameSiloAcquisition($make,$binding,$clock,$guard,static function()use(&$paidCount){return $paidCount;},$claims);
echo "Local NameSilo funded registration guard passed\n";$nativeSuccessful=true;
