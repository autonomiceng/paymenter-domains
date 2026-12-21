<?php
// Synthetic acceptance/profile/correction contract; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/reserved-fixtures.php';
require __DIR__.'/namesilo-registration-fixture.php';
require __DIR__.'/owner-pages.php';
storefrontViews();
use Paymenter\Extensions\Servers\Domains\Contracts\RegistrationTransport;
use Paymenter\Extensions\Servers\Domains\Data\{
    Action, DriverResult, Money, Query, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;
// The current nameservers the customer and staff domain pages show.
$ownerNameservers = static fn ($result): ?array => \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::storedNameservers($result->domain->fresh());
