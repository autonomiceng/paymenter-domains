<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;
use Paymenter\Extensions\Servers\Domains\Data\{DriverResult, RequestContext};
/** A reader that answers registration availability for several names in one registrar call. */
interface AvailabilityList
{
    /**
     * @param list<string> $names canonical names
     * @return array<string, DriverResult> one result per name; a name the reply leaves out or garbles is unknown
     */
    public function availabilityList(array $names, RequestContext $context): array;
}
