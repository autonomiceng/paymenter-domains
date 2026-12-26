<?php
// The expiry notices ICANN requires, once for each outcome; the other held states run at night. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/reminders.php';
$enable();
require __DIR__.'/Support/required-notices.php';
// One state for each outcome: a held name gets the plain and expired notices, a complimentary one its own, a paid
// renewal still on its way only the expired one, and a departed name none. The other held states run at night.
$requiredNotices(['suspended','complimentary','paid-queued','left']);
echo "Required expiry notices go out once for a held, complimentary, paid or departed name.\n";$nativeSuccessful=true;
