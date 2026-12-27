<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-registration-base.php';
$makeEngine($binding,$exchange);
require __DIR__.'/Support/namesilo-profile-authority.php';
$nativeSuccessful=true;echo "Native NameSilo registration scenario passed.\n";
