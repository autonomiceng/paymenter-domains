<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;

use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;

/** Catalogue deployment checks for the retained operation paths. */
final class TestCatalogue
{
    public static function enabled(AccountBinding $binding): bool
    { return Offers::enomCatalogueReadable($binding); }

    public static function testDeployment(AccountBinding $binding): bool
    { return Offers::enomTestDeployment($binding); }
}
