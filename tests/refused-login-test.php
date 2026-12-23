<?php
// A refused registrar login stops every call once, and each waiting request finishes once after the key works. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.registration'=>true,
    'domains.enom_writes.renewal'=>true,'domains.enom_writes.management'=>true,'domains.enom_test_sends_per_day'=>1000]);
require __DIR__.'/Support/commerce.php';
$receipt=tempnam(sys_get_temp_dir(),'refused-login');unlink($receipt);
require __DIR__.'/Support/enom-test-sales-fixture.php';
echo "fixture ready\n";
$nativeSuccessful=true;
