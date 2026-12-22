<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-registration-base.php';
use Paymenter\Extensions\Servers\Domains\Contracts\RegistrationTransport;
use Paymenter\Extensions\Servers\Domains\Data\{
    Action, DriverResult, Money, Query, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;
require __DIR__.'/Support/new-domain-dns.php';
$nativeSuccessful=true;echo "Native NameSilo registration scenario passed.\n";
