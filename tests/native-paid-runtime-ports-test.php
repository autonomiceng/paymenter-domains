<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
$compositionCalls=0;
$runtimeCompositionWitness=static function()use(&$compositionCalls):void {$compositionCalls++;};
require __DIR__.'/Support/native-paid-fixture.php';
// A delivered wake on an unpaid order can stop before building a runtime.
$probe=$new(placeholderComFixtureName('paid-worker-ports-placeholder.com'),paid:false);
$compositionCalls=0;$before=$writer->calls;
$work->operation((int)$probe->id);
same(0,$compositionCalls,'An unpaid worker wake builds no registrar runtime');
same($before,$writer->calls,'An unpaid worker wake makes no acquisition send');
StoredWait::unpaid($probe,'pending')->check('Unpaid worker wake preserves the retained order');
$nativeSuccessful=true;
echo "Native paid runtime ports: ok\n";
