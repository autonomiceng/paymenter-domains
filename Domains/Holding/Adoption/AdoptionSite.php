<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Adoption;

use Paymenter\Extensions\Servers\Domains\Contracts\Reads;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;

/** An imported test name can become billable. Check the shop again when deriving renewal authority. */
final class AdoptionSite
{
    public static function allows(?string $environment): bool
    {
        return $environment === 'live' || ($environment === 'test' && DemoData::testPayments() && !Reads::hasLiveAccount());
    }
}
