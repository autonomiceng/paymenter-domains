<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

/** A site in Test mode at Enom. It offers everything Test mode has; a case about one feature being off for the site turns it off itself. */
function enomTestSite(): void
{
    config(['domains.enom_identity.environment' => 'test', 'domains.enom_catalogue.enabled' => true,
        'domains.enom_writes' => ['registration' => true, 'transfer' => true, 'renewal' => true, 'management' => true]]);
}
