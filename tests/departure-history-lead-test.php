<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Registrar and payment transports are synthetic.
declare(strict_types=1);
require __DIR__.'/departure-confirm.php';

$nativeSuccessful=false;
// Staff confirmed the departure above, which cancelled the unpaid renewal and closed its request unsent.
$held=$d->fresh();$closed=(int)$renewal->id;
same([['operation_id'=>$closed,'invoice_id'=>(int)$invoice->id,'outcome'=>'cancelled_unpaid']],$held->renewal_policy['departure']['invoices'],'The departure saved the closed renewal');
echo "A confirmed departure saves the renewal invoice it cancelled.\n";
$nativeSuccessful=true;
