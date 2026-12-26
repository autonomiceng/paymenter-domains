<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

/** A site in Test mode at Enom. */
function enomTestSite(): void
{
    config(['domains.enom_identity.environment' => 'test']);
}
