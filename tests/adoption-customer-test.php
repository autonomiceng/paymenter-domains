<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/adoption-customer-fixture.php';
// Display, the native replacement payment, refund and retry, and the renewal share one adopted customer.
adoptionCustomerScenario('display','replacements','renewal');
$nativeSuccessful=true;echo "Adopted customer display, original history, native replacements and the retained renewal debt passed.\n";
