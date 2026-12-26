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
    same([$enabled,null,$before],[$state->enabled,$op->invoice_id,Invoice::count()],'domain.privacy: No separate privacy charge');
}
Cache::flush();$state->fault='refused';
$op=$management->run($submit($d,$driver,'privacy_disable')->id,$driver);
same(['rejected','management_provider_refused',true],[$op->state,$op->safe_code,$d->fresh()->renewal_policy['privacy']],'A refused disable preserves the previous choice');
// The refusal is saved before the readback, so a failed readback settles later without a second send.
Cache::flush();$state->calls=[];$sent=false;
$state->during=$arm=static function(string $command)use($state,&$arm,&$sent):void {
    if ($sent) { $state->fault=$command; return; }
    $sent=$command==='DisableServices'; $state->during=$arm;
};
$op=$submit($d,$driver,'privacy_disable');
same('uncertain',$management->run($op->id,$driver)->state,'A refusal without a readback is not settled');
$state->fault='';Cache::flush();$clock->instant=$clock->now()->modify('+16 minutes');
same(['rejected','management_provider_refused',1],[$management->reconcile($op->id,$driver)->state,$op->fresh()->safe_code,count(array_filter($state->calls,static fn($call)=>$call[0]==='DisableServices'))],'The next read ends the refused change');
$state->fault='';$state->enabled=$state->privacy=false;$state->calls=[];Cache::flush();
$op=$management->run($submit($d,$driver,'privacy_enable')->id,$driver);
expect(in_array('GetWPPSInfo',array_column($state->calls,0),true),'Check the current service before any change');
same([],array_values(array_intersect(['EnableServices','PurchaseServices','RenewServices'],array_column($state->calls,0))),'Enom must verify an existing entitlement before enabling');
$nativeSuccessful=true;echo "Privacy toggles passed\n";
