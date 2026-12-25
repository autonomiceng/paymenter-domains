<?php
// Nightly: the ICANN expiry notices in every other state where we hold the name. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/reminders.php';
$enable();
require __DIR__.'/Support/required-notices.php';
$requiredNotices(['cancelled','held','unknown-price','missing-invoice','invalid-invoice','renewal-paused','payment-processing','orders-off',
    'paid-suspended','paid-orders-off','unconfirmed']);
echo "Required expiry notices go out once in every other held state.\n";$nativeSuccessful=true;
