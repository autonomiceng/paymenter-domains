<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
use App\Models\Invoice;
use Illuminate\Support\Facades\Cache;

[$d,$driver]=$holding(placeholderComFixtureName('manage-privacy-placeholder.com'));
$state->privacy=$state->enabled=true;
$before=Invoice::count();
foreach (['privacy_disable'=>false,'privacy_enable'=>true] as $action=>$enabled) {
    Cache::flush();
    $op=$submit($d,$driver,$action);
    same('succeeded',$management->run($op->id,$driver)->state,'Existing protection changes at the registrar');
    same($enabled,$d->fresh()->renewal_policy['privacy'],'Confirmed choice survives a later save');
    same([$enabled,null,$before],[$state->enabled,$op->invoice_id,Invoice::count()],'No separate privacy charge');
}
Cache::flush();$state->fault='refused';
$op=$management->run($submit($d,$driver,'privacy_disable')->id,$driver);
same(['rejected','management_provider_refused',true],[$op->state,$op->safe_code,$d->fresh()->renewal_policy['privacy']],'A refused disable preserves the previous choice');
$state->fault='';$state->enabled=$state->privacy=false;$state->calls=[];Cache::flush();
$op=$management->run($submit($d,$driver,'privacy_enable')->id,$driver);
expect(in_array('GetWPPSInfo',array_column($state->calls,0),true),'Check the current service before any change');
same([],array_values(array_intersect(['EnableServices','PurchaseServices','RenewServices'],array_column($state->calls,0))),'Enom must verify an existing entitlement before enabling');
$nativeSuccessful=true;echo "Privacy toggles passed\n";
