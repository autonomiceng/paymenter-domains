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
    same([$enabled,null,$before],[$state->enabled,$op->invoice_id,Invoice::count()],'No separate privacy charge');
}
$nativeSuccessful=true;echo "Privacy toggles passed\n";
